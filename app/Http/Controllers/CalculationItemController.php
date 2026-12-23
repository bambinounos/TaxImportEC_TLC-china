<?php

namespace App\Http\Controllers;

use App\Models\Calculation;
use App\Models\CalculationItem;
use App\Models\SenaeLiberation;
use App\Services\AuditService;
use App\Services\TaxCalculationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

class CalculationItemController extends Controller
{
    protected TaxCalculationService $taxCalculationService;

    public function __construct(TaxCalculationService $taxCalculationService)
    {
        $this->taxCalculationService = $taxCalculationService;
    }

    public function store(Request $request, Calculation $calculation)
    {
        $this->authorize('update', $calculation);

        $request->validate([
            'part_number' => 'required|string|max:255|unique:calculation_items,part_number,NULL,id,calculation_id,'.$calculation->id,
            'description_en' => 'required|string|max:255',
            'description_es' => 'nullable|string|max:255',
            'hs_code' => [
                'nullable',
                'string',
                'max:20',
                Rule::exists('tariff_codes', 'hs_code')->where('hierarchy_level', 10)->where('is_active', true),
            ],
            'quantity' => 'required|numeric|min:0.01',
            'unit_price_fob' => 'required|numeric|min:0.01',
            'unit_weight' => 'nullable|numeric|min:0',
            'ice_exempt' => 'nullable|boolean',
            'ice_exempt_reason' => 'nullable|string|max:255',
            'iva_exempt' => 'nullable|boolean',
            'iva_exempt_reason' => 'nullable|string|max:255',
            'liberation_code' => 'nullable|string|max:20',
            'tariff_exempt' => 'nullable|boolean',
            'tariff_exempt_reason' => 'nullable|string|max:255',
            'profit_margin_percent' => 'nullable|numeric|min:0|max:1000',
        ]);

        DB::beginTransaction();

        try {
            $data = $request->all();
            $data['calculation_id'] = $calculation->id;
            $data['hs_code'] = ! empty($data['hs_code']) ? trim($data['hs_code']) : null;

            $data['total_fob_value'] = (float) $data['quantity'] * (float) $data['unit_price_fob'];
            $data['cif_value'] = $data['total_fob_value'];
            $data['total_cost'] = $data['total_fob_value'];
            $data['unit_cost'] = (float) $data['unit_price_fob'];
            $data['sale_price'] = $data['total_fob_value'];
            $data['unit_sale_price'] = (float) $data['unit_price_fob'];

            $data['ice_exempt'] = $request->boolean('ice_exempt');
            $data['iva_exempt'] = $request->boolean('iva_exempt');
            $data['tariff_exempt'] = $request->boolean('tariff_exempt');
            $data['liberation_code'] = ! empty($data['liberation_code']) ? trim($data['liberation_code']) : null;

            $this->applySenaeLiberationDefaults($data);

            $data['profit_margin_percent'] = $request->filled('profit_margin_percent')
                ? (float) $request->profit_margin_percent
                : null;

            $item = CalculationItem::create($data);

            AuditService::log($calculation, 'item_added', "Item agregado: {$item->part_number}");

            $this->taxCalculationService->calculateTaxes($calculation);

            DB::commit();

            return redirect()->route('calculations.show', $calculation)
                ->with('success', 'Item agregado exitosamente.');
        } catch (\Exception $e) {
            DB::rollBack();

            Log::error('Error creating manual item', [
                'calculation_id' => $calculation->id,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return back()->withInput()->with('error', 'Error al crear el item: '.$e->getMessage());
        }
    }

    public function edit(CalculationItem $calculationItem)
    {
        $this->authorize('update', $calculationItem->calculation);

        $liberations = SenaeLiberation::where('is_active', true)->orderBy('code')->get();

        return view('calculations.edit-item', compact('calculationItem', 'liberations'));
    }

    public function update(Request $request, CalculationItem $calculationItem)
    {
        $this->authorize('update', $calculationItem->calculation);

        $request->validate([
            'part_number' => 'required|string|max:255|unique:calculation_items,part_number,'.$calculationItem->id.',id,calculation_id,'.$calculationItem->calculation_id,
            'description_en' => 'required|string|max:255',
            'description_es' => 'nullable|string|max:255',
            'hs_code' => [
                'nullable',
                'string',
                'max:20',
                Rule::exists('tariff_codes', 'hs_code')->where('hierarchy_level', 10)->where('is_active', true),
            ],
            'quantity' => 'required|numeric|min:0.01',
            'unit_price_fob' => 'required|numeric|min:0.01',
            'unit_weight' => 'nullable|numeric|min:0',
            'ice_exempt' => 'nullable|boolean',
            'ice_exempt_reason' => 'nullable|string|max:255',
            'iva_exempt' => 'nullable|boolean',
            'iva_exempt_reason' => 'nullable|string|max:255',
            'liberation_code' => 'nullable|string|max:20',
            'tariff_exempt' => 'nullable|boolean',
            'tariff_exempt_reason' => 'nullable|string|max:255',
            'profit_margin_percent' => 'nullable|numeric|min:0|max:1000',
        ]);

        $data = $request->all();
        $data['hs_code'] = ! empty($data['hs_code']) ? trim($data['hs_code']) : null;
        $data['ice_exempt'] = $request->boolean('ice_exempt');
        $data['iva_exempt'] = $request->boolean('iva_exempt');
        $data['tariff_exempt'] = $request->boolean('tariff_exempt');
        $data['liberation_code'] = ! empty($data['liberation_code']) ? trim($data['liberation_code']) : null;

        $this->applySenaeLiberationDefaults($data);

        if (! $request->filled('use_custom_profit') || ! $request->filled('profit_margin_percent')) {
            $data['profit_margin_percent'] = null;
        }

        $calculationItem->update($data);

        AuditService::log($calculationItem->calculation, 'item_updated', "Item actualizado: {$calculationItem->part_number}");

        $this->taxCalculationService->calculateTaxes($calculationItem->calculation);

        return redirect()->route('calculations.show', $calculationItem->calculation)
            ->with('success', 'Item actualizado exitosamente.');
    }

    public function destroy(CalculationItem $calculationItem)
    {
        $this->authorize('update', $calculationItem->calculation);

        $calculation = $calculationItem->calculation;
        $calculationItem->delete();

        $this->taxCalculationService->calculateTaxes($calculation);

        return redirect()->route('calculations.show', $calculation)
            ->with('success', 'Item eliminado exitosamente.');
    }

    protected function applySenaeLiberationDefaults(array &$data): void
    {
        if (empty($data['liberation_code'])) {
            return;
        }

        $lib = SenaeLiberation::where('code', $data['liberation_code'])
            ->where('is_active', true)
            ->first();

        if (! $lib) {
            return;
        }

        $basis = "TPNG {$lib->code} - {$lib->description}".($lib->legal_basis ? " ({$lib->legal_basis})" : '');

        if ($lib->exempts_iva) {
            $data['iva_exempt'] = true;
            if (empty($data['iva_exempt_reason'])) {
                $data['iva_exempt_reason'] = $basis;
            }
        }

        if ($lib->exempts_tariff && (float) $lib->tariff_reduction_percent >= 100.0) {
            $data['tariff_exempt'] = true;
            if (empty($data['tariff_exempt_reason'])) {
                $data['tariff_exempt_reason'] = $basis;
            }
        }

        if ($lib->exempts_ice) {
            $data['ice_exempt'] = true;
            if (empty($data['ice_exempt_reason'])) {
                $data['ice_exempt_reason'] = $basis;
            }
        }
    }
}
