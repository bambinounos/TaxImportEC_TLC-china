<?php

namespace Tests\Unit;

use App\Models\Calculation;
use App\Models\CalculationItem;
use App\Models\User;
use App\Services\TaxCalculationService;
use Tests\TestCase;

class TaxCalculationServiceTest extends TestCase
{
    public function test_compound_tariff_cascade_advalorem_plus_specific_per_kg(): void
    {
        $user = User::factory()->create();
        $calc = Calculation::create([
            'name' => 'Test Llantas Camión Mixto',
            'user_id' => $user->id,
            'use_tlc_china' => false,
            'calculation_year' => 2026,
            'proration_method' => 'weight',
            'freight_cost' => 0,
            'insurance_rate' => 0,
            'profit_margin_percent' => 50,
            'additional_costs_pre_tax' => [],
            'additional_costs_post_tax' => [],
        ]);

        // 4011201090: 1% Ad-Valorem + USD 0.83 / kg Peso Neto
        // 10 llantas x $100 FOB = $1,000 CIF; peso 50 kg c/u = 500 kg -> Específico = 500 * 0.83 = $415.00; AdValorem = $10.00 -> Arancel Total = $425.00
        $item = CalculationItem::create([
            'calculation_id' => $calc->id,
            'part_number' => 'TIRE-12R22.5',
            'description_en' => 'RADIAL TRUCK TIRE 12R22.5',
            'hs_code' => '4011201090',
            'unit_weight' => 50.0,
            'quantity' => 10,
            'unit_price_fob' => 100.00,
            'total_fob_value' => 1000.00,
            'cif_value' => 1000.00,
            'total_cost' => 1000.00,
            'unit_cost' => 100.00,
            'sale_price' => 1000.00,
            'unit_sale_price' => 100.00,
        ]);

        app(TaxCalculationService::class)->calculateTaxes($calc);
        $item->refresh();

        $this->assertEqualsWithDelta(1000.00, (float) $item->cif_value, 0.01);
        $this->assertEqualsWithDelta(1.00, (float) $item->tariff_rate, 0.01);
        $this->assertEqualsWithDelta(0.83, (float) $item->specific_tariff_rate, 0.01);
        $this->assertEqualsWithDelta(415.00, (float) $item->specific_tariff_amount, 0.01);
        $this->assertEqualsWithDelta(425.00, (float) $item->tariff_amount, 0.01);
        $this->assertEqualsWithDelta(5.00, (float) $item->fodinfa_amount, 0.01);
        // Base IVA = 1000 + 425 + 5 = 1430 -> 15% = 214.50
        $this->assertEqualsWithDelta(214.50, (float) $item->iva_amount, 0.01);
        $this->assertEqualsWithDelta(644.50, (float) $item->total_taxes, 0.01);
    }

    public function test_senae_liberations_0672_0001_and_0021_apply_full_legal_exemptions(): void
    {
        $user = User::factory()->create();
        $calc = Calculation::create([
            'name' => 'Test Liberaciones TPNG',
            'user_id' => $user->id,
            'use_tlc_china' => false,
            'calculation_year' => 2026,
            'proration_method' => 'price',
            'freight_cost' => 0,
            'insurance_rate' => 0,
            'profit_margin_percent' => 20,
            'additional_costs_pre_tax' => [],
            'additional_costs_post_tax' => [],
        ]);

        // 1) TPNG 0001 Sector Público sobre bus 8702109090 (10% MFN) -> Arancel 0%, IVA 0%, FODINFA 0.5%
        $busPub = CalculationItem::create([
            'calculation_id' => $calc->id,
            'part_number' => 'BUS-GAD-01',
            'description_en' => 'PUBLIC SECTOR DIESEL BUS',
            'hs_code' => '8702109090',
            'liberation_code' => '0001',
            'quantity' => 1,
            'unit_price_fob' => 50000.00,
            'total_fob_value' => 50000.00,
            'cif_value' => 50000.00,
            'total_cost' => 50000.00,
            'unit_cost' => 50000.00,
            'sale_price' => 50000.00,
            'unit_sale_price' => 50000.00,
        ]);

        // 2) TPNG 0021 Donación sobre mismo ítem -> Arancel 0%, FODINFA 0%, ICE 0%, IVA 0%
        $donation = CalculationItem::create([
            'calculation_id' => $calc->id,
            'part_number' => 'DON-01',
            'description_en' => 'HUMANITARIAN DONATION VEHICLE',
            'hs_code' => '8702109090',
            'liberation_code' => '0021',
            'quantity' => 1,
            'unit_price_fob' => 10000.00,
            'total_fob_value' => 10000.00,
            'cif_value' => 10000.00,
            'total_cost' => 10000.00,
            'unit_cost' => 10000.00,
            'sale_price' => 10000.00,
            'unit_sale_price' => 10000.00,
        ]);

        app(TaxCalculationService::class)->calculateTaxes($calc);
        $busPub->refresh();
        $donation->refresh();

        $this->assertEqualsWithDelta(0.0, (float) $busPub->tariff_amount, 0.01);
        $this->assertEqualsWithDelta(250.0, (float) $busPub->fodinfa_amount, 0.01);
        $this->assertEqualsWithDelta(0.0, (float) $busPub->iva_amount, 0.01);

        $this->assertEqualsWithDelta(0.0, (float) $donation->total_taxes, 0.01);
    }

    public function test_ice_calculation_works_for_dutiable_products(): void
    {
        $user = User::factory()->create();
        $calc = Calculation::create([
            'name' => 'Test ICE Perfumes',
            'user_id' => $user->id,
            'use_tlc_china' => false,
            'calculation_year' => 2026,
            'proration_method' => 'price',
            'freight_cost' => 0,
            'insurance_rate' => 0,
            'profit_margin_percent' => 30,
            'additional_costs_pre_tax' => [],
            'additional_costs_post_tax' => [],
        ]);

        // 3303000000 Perfumes y aguas de tocador -> tiene ICE en SENAE
        $perfume = CalculationItem::create([
            'calculation_id' => $calc->id,
            'part_number' => 'PERF-01',
            'description_en' => 'PERFUME SPRAY',
            'hs_code' => '3303000000',
            'quantity' => 10,
            'unit_price_fob' => 10.00,
            'total_fob_value' => 100.00,
            'cif_value' => 100.00,
            'total_cost' => 100.00,
            'unit_cost' => 10.00,
            'sale_price' => 100.00,
            'unit_sale_price' => 10.00,
        ]);

        app(TaxCalculationService::class)->calculateTaxes($calc);
        $perfume->refresh();

        $this->assertGreaterThan(0.0, (float) $perfume->ice_rate, '3303000000 debe aplicar tasa ICE > 0%');
        $this->assertGreaterThan(0.0, (float) $perfume->ice_amount, 'El monto de ICE debe calcularse sobre (CIF + Arancel)');
    }
}
