<?php

namespace App\Http\Controllers;

use App\Models\Calculation;
use App\Models\CalculationItem;
use App\Models\CalculationShare;
use App\Models\SenaeLiberation;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\AuditService;
use App\Services\CsvExportService;
use App\Services\CsvImportService;
use App\Services\TaxCalculationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

class CalculationController extends Controller
{
    protected TaxCalculationService $taxCalculationService;

    protected CsvImportService $csvImportService;

    protected CsvExportService $csvExportService;

    public function __construct(
        TaxCalculationService $taxCalculationService,
        CsvImportService $csvImportService,
        CsvExportService $csvExportService
    ) {
        $this->taxCalculationService = $taxCalculationService;
        $this->csvImportService = $csvImportService;
        $this->csvExportService = $csvExportService;
    }

    public function index(Request $request)
    {
        $search = $request->query('search', '');
        $search = is_string($search) ? trim($search) : '';

        $filter = function ($query) use ($search) {
            if ($search === '') {
                return;
            }

            $query->where(function ($q) use ($search) {
                $q->where('calculations.name', 'ilike', "%{$search}%")
                    ->orWhere('calculations.description', 'ilike', "%{$search}%")
                    ->orWhereHas('items', function ($iq) use ($search) {
                        $iq->where('part_number', 'ilike', "%{$search}%")
                            ->orWhere('description_en', 'ilike', "%{$search}%")
                            ->orWhere('description_es', 'ilike', "%{$search}%")
                            ->orWhere('hs_code', 'ilike', "%{$search}%");
                    });
            });
        };

        $calculations = Auth::user()->calculations()
            ->with(['items', 'shares'])
            ->tap($filter)
            ->orderBy('created_at', 'desc')
            ->paginate(10)
            ->withQueryString();

        $sharedCalculations = Auth::user()->sharedCalculations()
            ->with(['user', 'items'])
            ->tap($filter)
            ->orderBy('calculation_shares.created_at', 'desc')
            ->paginate(10, ['*'], 'shared_page')
            ->withQueryString();

        return view('calculations.index', compact('calculations', 'sharedCalculations', 'search'));
    }

    public function create()
    {
        try {
            return view('calculations.create');
        } catch (\Exception $e) {
            Log::error('Error in CalculationController@create: '.$e->getMessage(), [
                'user_id' => auth()->id(),
                'trace' => $e->getTraceAsString(),
            ]);

            return back()->with('error', 'Error al cargar el formulario de cálculo: '.$e->getMessage());
        }
    }

    public function createManual()
    {
        $liberations = SenaeLiberation::where('is_active', true)->orderBy('code')->get();

        return view('calculations.create-manual', compact('liberations'));
    }

    public function storeManual(Request $request)
    {
        $request->validate([
            'calculation_name' => 'required|string|max:255',
            'use_tlc_china' => 'nullable|boolean',
            'calculation_year' => 'nullable|integer|min:2024|max:2050',
            'proration_method' => 'nullable|in:weight,price',
            'freight_cost' => 'nullable|numeric|min:0',
            'products' => 'required|array|min:1',
            'products.*.part_number' => 'nullable|string|max:255',
            'products.*.description_en' => 'required|string|max:255',
            'products.*.description_es' => 'nullable|string|max:255',
            'products.*.hs_code' => [
                'nullable',
                'string',
                'max:20',
                Rule::exists('tariff_codes', 'hs_code')->where('hierarchy_level', 10)->where('is_active', true),
            ],
            'products.*.quantity' => 'required|numeric|min:0.01',
            'products.*.unit_price_fob' => 'required|numeric|min:0.01',
            'products.*.unit_weight' => 'nullable|numeric|min:0',
            'products.*.ice_exempt' => 'nullable|boolean',
            'products.*.ice_exempt_reason' => 'nullable|string|max:255',
            'products.*.iva_exempt' => 'nullable|boolean',
            'products.*.iva_exempt_reason' => 'nullable|string|max:255',
            'products.*.liberation_code' => 'nullable|string|max:20',
            'products.*.tariff_exempt' => 'nullable|boolean',
            'products.*.tariff_exempt_reason' => 'nullable|string|max:255',
        ]);

        DB::beginTransaction();

        try {
            $calculation = Calculation::create([
                'name' => $request->calculation_name,
                'user_id' => auth()->id(),
                'use_tlc_china' => $request->boolean('use_tlc_china', false),
                'calculation_year' => (int) $request->input('calculation_year', date('Y')),
                'proration_method' => $request->input('proration_method', 'weight'),
                'freight_cost' => (float) $request->input('freight_cost', 0),
                'insurance_rate' => (float) SystemSetting::get('default_insurance_rate', 1.00),
                'profit_margin_percent' => (float) SystemSetting::get('default_profit_margin', 60.00),
                'additional_costs_pre_tax' => SystemSetting::get('default_additional_costs_pre_tax', []),
                'additional_costs_post_tax' => SystemSetting::get('default_additional_costs_post_tax', []),
            ]);

            foreach ($request->products as $productData) {
                $qty = (float) $productData['quantity'];
                $unitFob = (float) $productData['unit_price_fob'];
                $totalFobValue = $qty * $unitFob;

                $liberationCode = ! empty($productData['liberation_code']) ? trim($productData['liberation_code']) : null;
                $lib = $liberationCode
                    ? SenaeLiberation::where('code', $liberationCode)->where('is_active', true)->first()
                    : null;

                $defaultBasis = $lib
                    ? ("TPNG {$lib->code} - {$lib->description}".($lib->legal_basis ? " ({$lib->legal_basis})" : ''))
                    : null;

                $ivaExempt = ! empty($productData['iva_exempt']) || ($lib && $lib->exempts_iva);
                $ivaExemptReason = $productData['iva_exempt_reason'] ?? null;
                if ($ivaExempt && empty($ivaExemptReason) && $defaultBasis) {
                    $ivaExemptReason = $defaultBasis;
                }

                $tariffExempt = ! empty($productData['tariff_exempt']) || ($lib && $lib->exempts_tariff && (float) $lib->tariff_reduction_percent >= 100.0);
                $tariffExemptReason = $productData['tariff_exempt_reason'] ?? null;
                if ($tariffExempt && empty($tariffExemptReason) && $defaultBasis) {
                    $tariffExemptReason = $defaultBasis;
                }

                $iceExempt = ! empty($productData['ice_exempt']) || ($lib && $lib->exempts_ice);
                $iceExemptReason = $productData['ice_exempt_reason'] ?? null;
                if ($iceExempt && empty($iceExemptReason) && $defaultBasis) {
                    $iceExemptReason = $defaultBasis;
                }

                CalculationItem::create([
                    'calculation_id' => $calculation->id,
                    'part_number' => $productData['part_number'] ?? null,
                    'description_en' => $productData['description_en'],
                    'description_es' => $productData['description_es'] ?? null,
                    'hs_code' => ! empty($productData['hs_code']) ? trim($productData['hs_code']) : null,
                    'quantity' => $qty,
                    'unit_price_fob' => $unitFob,
                    'total_fob_value' => $totalFobValue,
                    'cif_value' => $totalFobValue,
                    'tariff_rate' => 0,
                    'specific_tariff_rate' => 0,
                    'specific_tariff_unit' => null,
                    'specific_tariff_amount' => 0,
                    'tariff_amount' => 0,
                    'fodinfa_rate' => 0.5,
                    'fodinfa_amount' => 0,
                    'ice_rate' => 0,
                    'ice_amount' => 0,
                    'iva_rate' => 15.0,
                    'iva_amount' => 0,
                    'total_taxes' => 0,
                    'total_cost' => $totalFobValue,
                    'unit_cost' => $unitFob,
                    'sale_price' => $totalFobValue,
                    'unit_sale_price' => $unitFob,
                    'unit_weight' => $productData['unit_weight'] ?? null,
                    'ice_exempt' => $iceExempt,
                    'ice_exempt_reason' => $iceExemptReason,
                    'iva_exempt' => $ivaExempt,
                    'iva_exempt_reason' => $ivaExemptReason,
                    'liberation_code' => $liberationCode,
                    'tariff_exempt' => $tariffExempt,
                    'tariff_exempt_reason' => $tariffExemptReason,
                ]);
            }

            $this->taxCalculationService->calculateTaxes($calculation);
            AuditService::log($calculation, 'created', 'Cálculo manual creado');

            DB::commit();

            return redirect()->route('calculations.show', $calculation)
                ->with('success', 'Cálculo manual creado y procesado exitosamente.');
        } catch (\Exception $e) {
            DB::rollBack();

            return back()->withInput()->with('error', 'Error al crear el cálculo manual: '.$e->getMessage());
        }
    }

    public function store(Request $request)
    {
        $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'use_tlc_china' => 'boolean',
            'calculation_year' => 'required|integer|min:2024|max:2050',
            'proration_method' => 'required|in:weight,price',
            'freight_cost' => 'required|numeric|min:0',
            'insurance_rate' => 'required|numeric|min:0|max:100',
            'profit_margin_percent' => 'required|numeric|min:0|max:1000',
            'additional_costs_pre_tax.*.name' => 'nullable|string|max:255',
            'additional_costs_pre_tax.*.amount' => 'nullable|numeric|min:0',
            'additional_costs_post_tax.*.name' => 'nullable|string|max:255',
            'additional_costs_post_tax.*.amount' => 'nullable|numeric|min:0',
            'additional_costs_post_tax.*.iva_applies' => 'nullable|boolean',
        ]);

        $preTaxCosts = [];
        if ($request->has('additional_costs_pre_tax')) {
            foreach ($request->additional_costs_pre_tax as $cost) {
                if (! empty($cost['name']) && isset($cost['amount'])) {
                    $preTaxCosts[$cost['name']] = (float) $cost['amount'];
                }
            }
        }

        $postTaxCosts = [];
        if ($request->has('additional_costs_post_tax')) {
            foreach ($request->additional_costs_post_tax as $cost) {
                if (! empty($cost['name']) && isset($cost['amount'])) {
                    $postTaxCosts[$cost['name']] = [
                        'amount' => (float) $cost['amount'],
                        'iva_applies' => isset($cost['iva_applies']) && $cost['iva_applies'],
                    ];
                }
            }
        }

        $calculation = Calculation::create([
            'name' => $request->name,
            'description' => $request->description,
            'user_id' => Auth::id(),
            'use_tlc_china' => $request->boolean('use_tlc_china'),
            'calculation_year' => $request->calculation_year,
            'proration_method' => $request->proration_method,
            'freight_cost' => $request->freight_cost,
            'insurance_rate' => $request->insurance_rate,
            'additional_costs_pre_tax' => $preTaxCosts,
            'additional_costs_post_tax' => $postTaxCosts,
            'profit_margin_percent' => $request->profit_margin_percent,
        ]);

        AuditService::log($calculation, 'created', 'Cálculo creado');

        return redirect()->route('calculations.show', $calculation)
            ->with('success', 'Cálculo creado exitosamente.');
    }

    public function update(Request $request, Calculation $calculation)
    {
        $this->authorize('update', $calculation);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'use_tlc_china' => 'nullable|boolean',
            'calculation_year' => 'required|integer|min:2024|max:2050',
            'proration_method' => 'required|in:weight,price',
            'freight_cost' => 'required|numeric|min:0',
            'insurance_rate' => 'required|numeric|min:0|max:100',
        ]);

        $calculation->update([
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'use_tlc_china' => $request->boolean('use_tlc_china'),
            'calculation_year' => (int) $validated['calculation_year'],
            'proration_method' => $validated['proration_method'],
            'freight_cost' => (float) $validated['freight_cost'],
            'insurance_rate' => (float) $validated['insurance_rate'],
        ]);

        $calculation = $calculation->fresh();
        $this->taxCalculationService->calculateTaxes($calculation);

        AuditService::log($calculation, 'updated', 'Parámetros globales del cálculo actualizados (Flete / Seguro / TLC / Año)');

        return redirect()->route('calculations.show', $calculation)
            ->with('success', 'Parámetros del cálculo actualizados e impuestos recalculados exitosamente.');
    }

    public function show(Calculation $calculation)
    {
        $this->authorize('view', $calculation);

        $calculation->load(['items.tariffCode', 'items.senaeLiberation', 'shares.sharedWithUser', 'auditLogs.user']);

        $availableUsers = User::where('id', '!=', Auth::id())
            ->where('is_active', true)
            ->whereNotIn('id', $calculation->shares->pluck('shared_with_user_id'))
            ->orderBy('name')
            ->get(['id', 'name', 'email']);

        $liberations = SenaeLiberation::where('is_active', true)->orderBy('code')->get();

        return view('calculations.show', compact('calculation', 'availableUsers', 'liberations'));
    }

    public function importCsv(Request $request, Calculation $calculation)
    {
        $this->authorize('update', $calculation);

        $request->validate([
            'csv_file' => 'required|file|mimes:csv,txt|max:10240',
        ]);

        DB::beginTransaction();

        try {
            $importData = $this->csvImportService->importFromCsv(
                $request->file('csv_file'),
                $calculation
            );

            if (! empty($importData['errors'])) {
                DB::rollBack();
                $errorMessage = 'La importación falló con '.count($importData['errors']).' error(es): '.implode('; ', $importData['errors']);

                return redirect()->route('calculations.show', $calculation)
                    ->with('error', $errorMessage);
            }

            foreach ($importData['toDelete'] as $item) {
                $item->delete();
            }

            $itemsToProcess = collect();
            foreach ($importData['toUpdate'] as $updateInfo) {
                $updateInfo['item']->fill($updateInfo['data']);
                $updateInfo['item']->save();
                $itemsToProcess->push($updateInfo['item']);
            }

            foreach ($importData['toCreate'] as $newItem) {
                $newItem->calculation_id = $calculation->id;
                $newItem->save();
                $itemsToProcess->push($newItem);
            }

            $calculation->setRelation('items', $itemsToProcess);

            if ($itemsToProcess->isNotEmpty()) {
                $this->taxCalculationService->calculateTaxes($calculation);
            } else {
                $this->taxCalculationService->calculateTaxes($calculation->fresh());
            }

            DB::commit();

            $parts = [];
            if (count($importData['toCreate']) > 0) {
                $parts[] = count($importData['toCreate']).' productos creados';
            }
            if (count($importData['toUpdate']) > 0) {
                $parts[] = count($importData['toUpdate']).' productos actualizados';
            }
            if (count($importData['toDelete']) > 0) {
                $parts[] = count($importData['toDelete']).' productos eliminados';
            }
            $successMessage = 'Importación completada. '.implode(', ', $parts).'.';

            if (! empty($importData['warnings'])) {
                $successMessage .= ' Se encontraron advertencias: '.implode('; ', $importData['warnings']);
            }

            return redirect()->route('calculations.show', $calculation)
                ->with('success', $successMessage);
        } catch (\Exception $e) {
            DB::rollBack();

            Log::error('Error during CSV import orchestration: '.$e->getMessage(), [
                'calculation_id' => $calculation->id,
                'trace' => $e->getTraceAsString(),
            ]);

            return redirect()->route('calculations.show', $calculation)
                ->with('error', 'Error inesperado durante la importación: '.$e->getMessage());
        }
    }

    public function calculate(Calculation $calculation)
    {
        $this->authorize('update', $calculation);

        try {
            $this->taxCalculationService->calculateTaxes($calculation);

            return redirect()->route('calculations.show', $calculation)
                ->with('success', 'Cálculo de impuestos completado exitosamente.');
        } catch (\Exception $e) {
            return redirect()->route('calculations.show', $calculation)
                ->with('error', 'Error durante el cálculo: '.$e->getMessage());
        }
    }

    public function exportCsv(Calculation $calculation)
    {
        $this->authorize('view', $calculation);

        try {
            $filename = $this->csvExportService->exportCalculationToCsv($calculation);

            return response()->download($filename)->deleteFileAfterSend();
        } catch (\Exception $e) {
            return redirect()->route('calculations.show', $calculation)
                ->with('error', 'Error durante la exportación: '.$e->getMessage());
        }
    }

    public function exportInputCsv(Calculation $calculation)
    {
        $this->authorize('view', $calculation);

        try {
            $filename = $this->csvExportService->exportCalculationInputTemplateCsv($calculation);

            return response()->download($filename)->deleteFileAfterSend();
        } catch (\Exception $e) {
            return redirect()->route('calculations.show', $calculation)
                ->with('error', 'Error durante la exportación de plantilla CSV: '.$e->getMessage());
        }
    }

    public function exportExcel(Calculation $calculation)
    {
        $this->authorize('view', $calculation);

        try {
            $filename = $this->csvExportService->exportCalculationToExcel($calculation);

            return response()->download($filename)->deleteFileAfterSend();
        } catch (\Exception $e) {
            return redirect()->route('calculations.show', $calculation)
                ->with('error', 'Error durante la exportación: '.$e->getMessage());
        }
    }

    public function updateLocalExpenses(Request $request, Calculation $calculation)
    {
        $this->authorize('update', $calculation);

        $request->validate([
            'additional_costs_pre_tax.*.name' => 'nullable|string|max:255',
            'additional_costs_pre_tax.*.amount' => 'nullable|numeric|min:0',
            'additional_costs_post_tax.*.name' => 'nullable|string|max:255',
            'additional_costs_post_tax.*.amount' => 'nullable|numeric|min:0',
            'additional_costs_post_tax.*.iva_applies' => 'nullable|boolean',
        ]);

        $preTaxCosts = [];
        if ($request->has('additional_costs_pre_tax')) {
            foreach ($request->additional_costs_pre_tax as $cost) {
                if (! empty($cost['name']) && isset($cost['amount'])) {
                    $preTaxCosts[$cost['name']] = (float) $cost['amount'];
                }
            }
        }

        $postTaxCosts = [];
        if ($request->has('additional_costs_post_tax')) {
            foreach ($request->additional_costs_post_tax as $cost) {
                if (! empty($cost['name']) && isset($cost['amount'])) {
                    $postTaxCosts[$cost['name']] = [
                        'amount' => (float) $cost['amount'],
                        'iva_applies' => isset($cost['iva_applies']) && $cost['iva_applies'],
                    ];
                }
            }
        }

        $calculation->update([
            'additional_costs_pre_tax' => $preTaxCosts,
            'additional_costs_post_tax' => $postTaxCosts,
        ]);

        $calculation = $calculation->fresh();
        $this->taxCalculationService->calculateTaxes($calculation);

        return redirect()->route('calculations.show', $calculation)
            ->with('success', 'Gastos locales actualizados y cálculo recalculado exitosamente.');
    }

    public function updateProfitMargin(Request $request, Calculation $calculation)
    {
        $this->authorize('update', $calculation);

        $request->validate([
            'profit_margin_percent' => 'required|numeric|min:0|max:1000',
        ]);

        $oldMargin = $calculation->profit_margin_percent;

        $calculation->update([
            'profit_margin_percent' => $request->profit_margin_percent,
        ]);

        $calculation = $calculation->fresh();

        AuditService::log($calculation, 'profit_margin_updated', 'Margen de ganancia global actualizado', [
            'old_margin' => $oldMargin,
            'new_margin' => $request->profit_margin_percent,
        ]);

        $this->taxCalculationService->calculateTaxes($calculation);

        return redirect()->route('calculations.show', $calculation)
            ->with('success', 'Margen de ganancia actualizado y cálculo recalculado exitosamente.');
    }

    public function destroy(Calculation $calculation)
    {
        $this->authorize('delete', $calculation);

        $calculation->delete();

        return redirect()->route('calculations.index')
            ->with('success', 'Cálculo eliminado exitosamente.');
    }

    public function share(Request $request, Calculation $calculation)
    {
        $this->authorize('share', $calculation);

        $request->validate([
            'shared_with_user_id' => 'required|exists:users,id',
            'permission' => 'required|in:view,edit',
        ]);

        if ($request->shared_with_user_id == $calculation->user_id) {
            return back()->with('error', 'No puedes compartir un cálculo con su propietario.');
        }

        $existing = CalculationShare::where('calculation_id', $calculation->id)
            ->where('shared_with_user_id', $request->shared_with_user_id)
            ->first();

        if ($existing) {
            $existing->update(['permission' => $request->permission]);
            $action = 'Permisos actualizados';
        } else {
            CalculationShare::create([
                'calculation_id' => $calculation->id,
                'shared_with_user_id' => $request->shared_with_user_id,
                'shared_by_user_id' => Auth::id(),
                'permission' => $request->permission,
            ]);
            $action = 'Cálculo compartido';
        }

        $sharedUser = User::find($request->shared_with_user_id);
        AuditService::log($calculation, 'shared', "{$action} con {$sharedUser->name} ({$request->permission})", [
            'shared_with' => $sharedUser->name,
            'permission' => $request->permission,
        ]);

        return back()->with('success', "{$action} con {$sharedUser->name} exitosamente.");
    }

    public function revokeShare(Calculation $calculation, User $user)
    {
        $this->authorize('share', $calculation);

        CalculationShare::where('calculation_id', $calculation->id)
            ->where('shared_with_user_id', $user->id)
            ->delete();

        AuditService::log($calculation, 'share_revoked', "Acceso revocado para {$user->name}", [
            'revoked_user' => $user->name,
        ]);

        return back()->with('success', "Acceso revocado para {$user->name}.");
    }
}
