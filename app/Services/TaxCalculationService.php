<?php

namespace App\Services;

use App\Models\Calculation;
use App\Models\CalculationItem;
use App\Models\IceTax;
use App\Models\SenaeLiberation;
use App\Models\SystemSetting;
use App\Models\TariffCode;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

class TaxCalculationService
{
    protected ?Collection $cachedActiveIceTaxes = null;

    public function calculateTaxes(Calculation $calculation): void
    {
        Log::info('TaxCalculationService: Starting calculation', [
            'calculation_id' => $calculation->id,
            'pre_tax_total' => $calculation->getTotalAdditionalCostsPreTax(),
            'post_tax_total' => $calculation->getTotalAdditionalCostsPostTax(),
        ]);

        $calculation->load(['items.tariffCode.tlcSchedules', 'items.senaeLiberation']);
        $this->cachedActiveIceTaxes = IceTax::where('is_active', true)->get();

        // Actualizar total_fob_value antes del prorrateo
        $calculation->total_fob_value = $calculation->items->sum('total_fob_value');

        foreach ($calculation->items as $item) {
            try {
                $this->calculateItemTaxes($item, $calculation);
            } catch (\Exception $e) {
                Log::error('Tax calculation failed for item', [
                    'item_id' => $item->id,
                    'part_number' => $item->part_number,
                    'error' => $e->getMessage(),
                ]);
                throw $e;
            }
        }

        $this->updateCalculationTotals($calculation);

        Log::info('TaxCalculationService: Calculation completed', [
            'calculation_id' => $calculation->id,
            'final_total_cost' => $calculation->total_final_cost,
        ]);
    }

    protected function calculateItemTaxes(CalculationItem $item, Calculation $calculation): void
    {
        $item->total_fob_value = (float) $item->quantity * (float) $item->unit_price_fob;

        $this->proratePreTaxCosts($item, $calculation);

        $item->cif_value = $item->total_fob_value
            + $item->prorated_freight
            + $item->prorated_insurance
            + $item->prorated_additional_pre_tax;

        $tariffCode = $this->resolveTariffCode($item);
        $liberation = $this->resolveActiveLiberation($item);

        $this->calculateTariff($item, $calculation, $tariffCode, $liberation);
        $this->calculateFodinfa($item, $tariffCode, $liberation);
        $this->calculateIce($item, $tariffCode, $liberation);
        $this->calculateIva($item, $tariffCode, $liberation);

        $item->total_taxes = $item->tariff_amount + $item->fodinfa_amount + $item->ice_amount + $item->iva_amount;

        $this->proratePostTaxCosts($item, $calculation);

        $qty = max(0.0001, (float) $item->quantity);
        $item->total_cost = $item->cif_value + $item->total_taxes + $item->prorated_additional_post_tax;
        $item->unit_cost = $item->total_cost / $qty;

        $marginPercent = $item->profit_margin_percent ?? $calculation->profit_margin_percent;
        $profitMargin = ((float) $marginPercent) / 100;
        $item->sale_price = $item->total_cost * (1 + $profitMargin);
        $item->unit_sale_price = $item->sale_price / $qty;

        $item->save();
    }

    protected function proratePreTaxCosts(CalculationItem $item, Calculation $calculation): void
    {
        $totalForProration = (float) $calculation->items->sum('total_fob_value');

        if ($totalForProration <= 0) {
            $item->prorated_freight = 0;
            $item->prorated_insurance = 0;
            $item->prorated_additional_pre_tax = 0;

            return;
        }

        $prorationFactor = $this->getProrationFactor($item, $calculation, $totalForProration);

        $item->prorated_freight = (float) $calculation->freight_cost * $prorationFactor;
        $item->prorated_insurance = (float) $item->total_fob_value * (((float) $calculation->insurance_rate) / 100);

        $totalAdditionalPreTax = $calculation->getTotalAdditionalCostsPreTax();
        $item->prorated_additional_pre_tax = $totalAdditionalPreTax * $prorationFactor;
    }

    protected function proratePostTaxCosts(CalculationItem $item, Calculation $calculation): void
    {
        $totalForProration = (float) $calculation->items->sum('total_fob_value');

        if ($totalForProration <= 0) {
            $item->prorated_additional_post_tax = 0;

            return;
        }

        $prorationFactor = $this->getProrationFactor($item, $calculation, $totalForProration);
        $totalAdditionalPostTax = $calculation->getTotalAdditionalCostsPostTax();

        $item->prorated_additional_post_tax = $totalAdditionalPostTax * $prorationFactor;
    }

    protected function getProrationFactor(CalculationItem $item, Calculation $calculation, float $totalForProration): float
    {
        if ($calculation->proration_method === 'weight') {
            $totalWeight = (float) $calculation->items->sum(function ($i) {
                return (float) $i->unit_weight * (float) $i->quantity;
            });

            if ($totalWeight > 0) {
                return ((float) $item->unit_weight * (float) $item->quantity) / $totalWeight;
            }
        }

        return (float) $item->total_fob_value / $totalForProration;
    }

    protected function calculateTariff(
        CalculationItem $item,
        Calculation $calculation,
        ?TariffCode $tariffCode,
        ?SenaeLiberation $liberation
    ): void {
        if ($item->tariff_exempt || ! $item->hs_code || ! $tariffCode) {
            $item->tariff_rate = 0;
            $item->specific_tariff_rate = 0;
            $item->specific_tariff_unit = $tariffCode?->specific_tariff_unit;
            $item->specific_tariff_amount = 0;
            $item->tariff_amount = 0;

            return;
        }

        $year = (int) ($calculation->calculation_year ?: date('Y'));

        if ($calculation->use_tlc_china) {
            $adValoremRate = $tariffCode->getEffectiveTariffRate('CHN', $year);
            $specificRate = $tariffCode->getEffectiveSpecificTariffRate('CHN', $year);
        } else {
            $adValoremRate = (float) ($tariffCode->base_tariff_rate ?? 0);
            $specificRate = (float) ($tariffCode->specific_tariff_rate ?? 0);
        }

        // Aplicar reducción por código liberatorio SENAE (ej. TPNG 0001 Sector Público / 0021 Donaciones)
        if ($liberation && $liberation->appliesToTariff()) {
            $reductionFactor = max(0.0, 1.0 - (((float) $liberation->tariff_reduction_percent) / 100.0));
            $adValoremRate *= $reductionFactor;
            $specificRate *= $reductionFactor;
        }

        $item->tariff_rate = $adValoremRate;
        $item->specific_tariff_rate = $specificRate;
        $item->specific_tariff_unit = $specificRate > 0 ? $tariffCode->specific_tariff_unit : null;

        $adValoremAmount = (float) $item->cif_value * ($adValoremRate / 100.0);
        $specificAmount = $this->computeSpecificTariffAmount($item, $specificRate, $tariffCode->specific_tariff_unit);

        $item->specific_tariff_amount = $specificAmount;
        $item->tariff_amount = $adValoremAmount + $specificAmount;
    }

    protected function computeSpecificTariffAmount(CalculationItem $item, float $specificRate, ?string $specificUnit): float
    {
        if ($specificRate <= 0) {
            return 0.0;
        }

        $unitUpper = strtoupper(trim((string) $specificUnit));
        $qty = (float) $item->quantity;

        // Si el arancel específico grava sobre peso (PESO NETO, KILOGRAMO BRUTO, KG)
        if ($unitUpper === '' || str_contains($unitUpper, 'PESO') || str_contains($unitUpper, 'KILO') || $unitUpper === 'KG') {
            $totalWeightKg = (float) ($item->unit_weight ?? 0) * $qty;

            return $specificRate * $totalWeightKg;
        }

        // En demás unidades físicas (NUMERO DE UNIDADES, PAR, LITRO, UNIDAD)
        return $specificRate * $qty;
    }

    protected function calculateFodinfa(
        CalculationItem $item,
        ?TariffCode $tariffCode,
        ?SenaeLiberation $liberation
    ): void {
        if ($liberation && $liberation->is_active && $liberation->exempts_fodinfa) {
            $item->fodinfa_rate = 0;
            $item->fodinfa_amount = 0;

            return;
        }

        $rate = $tariffCode && $tariffCode->fodinfa_rate !== null
            ? (float) $tariffCode->fodinfa_rate
            : 0.5;

        $item->fodinfa_rate = $rate;
        $item->fodinfa_amount = (float) $item->cif_value * ($rate / 100.0);
    }

    protected function calculateIce(
        CalculationItem $item,
        ?TariffCode $tariffCode,
        ?SenaeLiberation $liberation
    ): void {
        if ($item->ice_exempt || ($liberation && $liberation->is_active && $liberation->exempts_ice)) {
            $item->ice_rate = 0;
            $item->ice_amount = 0;

            return;
        }

        if (! $item->hs_code || ! $tariffCode || ! $tariffCode->has_ice) {
            $item->ice_rate = 0;
            $item->ice_amount = 0;

            return;
        }

        $baseValue = (float) $item->cif_value + (float) $item->tariff_amount;

        // 1. Priorizar tasa oficial ICE Ad-Valorem de SENAE Live por subpartida de 10 dígitos
        if ($tariffCode->ice_rate !== null && (float) $tariffCode->ice_rate > 0) {
            $item->ice_rate = (float) $tariffCode->ice_rate;
            $item->ice_amount = $baseValue * ($item->ice_rate / 100.0);

            return;
        }

        // 2. Respaldo por tabla ice_taxes usando hs_prefixes
        $activeIceList = $this->cachedActiveIceTaxes ?? IceTax::where('is_active', true)->get();
        $iceTax = $activeIceList->first(fn (IceTax $ice) => $ice->matchesHsCode((string) $item->hs_code));

        if (! $iceTax) {
            $item->ice_rate = 0;
            $item->ice_amount = 0;

            return;
        }

        $item->ice_amount = $iceTax->calculateIceAmount($baseValue, (float) $item->quantity);

        if ($iceTax->base_type === 'advalorem' && $iceTax->advalorem_rate_percent) {
            $item->ice_rate = (float) $iceTax->advalorem_rate_percent;
        } else {
            $item->ice_rate = ($item->ice_amount > 0 && $baseValue > 0)
                ? ($item->ice_amount / $baseValue) * 100.0
                : 0.0;
        }
    }

    protected function calculateIva(
        CalculationItem $item,
        ?TariffCode $tariffCode,
        ?SenaeLiberation $liberation
    ): void {
        if ($item->iva_exempt) {
            $item->iva_rate = 0;
            $item->iva_amount = 0;

            return;
        }

        $ivaRate = $tariffCode && $tariffCode->iva_rate !== null
            ? (float) $tariffCode->iva_rate
            : (float) SystemSetting::get('default_iva_rate', 15.0);

        if ($liberation && $liberation->appliesToIva()) {
            $reductionFactor = max(0.0, 1.0 - (((float) $liberation->iva_reduction_percent) / 100.0));
            $ivaRate *= $reductionFactor;
        }

        $item->iva_rate = $ivaRate;

        $ivaBase = (float) $item->cif_value
            + (float) $item->tariff_amount
            + (float) $item->fodinfa_amount
            + (float) $item->ice_amount;

        $item->iva_amount = $ivaBase * ($ivaRate / 100.0);
    }

    protected function resolveTariffCode(CalculationItem $item): ?TariffCode
    {
        if (! $item->hs_code) {
            return null;
        }
        if ($item->relationLoaded('tariffCode')) {
            return $item->tariffCode;
        }

        return TariffCode::with('tlcSchedules')->where('hs_code', $item->hs_code)->first();
    }

    protected function resolveActiveLiberation(CalculationItem $item): ?SenaeLiberation
    {
        if (! $item->liberation_code) {
            return null;
        }
        $lib = $item->relationLoaded('senaeLiberation')
            ? $item->senaeLiberation
            : SenaeLiberation::where('code', $item->liberation_code)->first();

        return ($lib && $lib->is_active) ? $lib : null;
    }

    protected function updateCalculationTotals(Calculation $calculation): void
    {
        $calculation->load('items');

        $calculation->total_fob_value = $calculation->items->sum('total_fob_value');
        $calculation->total_cif_value = $calculation->items->sum('cif_value');
        $calculation->total_taxes = $calculation->items->sum('total_taxes');
        $calculation->total_final_cost = $calculation->items->sum('total_cost');

        $calculation->save();
    }
}
