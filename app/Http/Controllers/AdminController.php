<?php

namespace App\Http\Controllers;

use App\Models\SystemSetting;
use App\Models\TariffCode;
use App\Models\TlcSchedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\View\View;

class AdminController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth');
        $this->middleware(function ($request, $next) {
            if (! auth()->user()->isAdmin()) {
                abort(403, 'Acceso denegado. Se requieren permisos de administrador.');
            }

            return $next($request);
        });
    }

    /**
     * Display the admin dashboard
     */
    public function index(): View
    {
        $stats = [
            'total_tariff_codes' => TariffCode::count(),
            'active_tariff_codes' => TariffCode::where('is_active', true)->count(),
            'total_tlc_schedules' => TlcSchedule::count(),
            'active_tlc_schedules' => TlcSchedule::where('is_active', true)->count(),
        ];

        return view('admin.index', compact('stats'));
    }

    /**
     * Display tariff codes management
     */
    public function tariffCodes(Request $request): View
    {
        $query = TariffCode::query();

        if ($request->filled('search')) {
            $search = $request->get('search');
            $query->where(function ($q) use ($search) {
                $q->where('hs_code', 'like', "%{$search}%")
                    ->orWhere('description_en', 'like', "%{$search}%")
                    ->orWhere('description_es', 'like', "%{$search}%");
            });
        }

        if ($request->filled('status')) {
            $query->where('is_active', $request->get('status') === 'active');
        }

        if ($request->filled('has_ice')) {
            $query->where('has_ice', $request->get('has_ice') === 'yes');
        }

        $tariffCodes = $query->with('tlcSchedules')
            ->orderBy('hierarchy_level')
            ->orderBy('hs_code')
            ->paginate(50);

        return view('admin.tariff-codes', compact('tariffCodes'));
    }

    /**
     * Show specific tariff code with TLC schedules
     */
    public function showTariffCode(string $hsCode): View
    {
        $tariffCode = TariffCode::where('hs_code', $hsCode)
            ->with(['tlcSchedules' => function ($query) {
                $query->orderBy('country_code')->orderBy('start_date');
            }])
            ->firstOrFail();

        return view('admin.tariff-code-detail', compact('tariffCode'));
    }

    /**
     * Show form for creating new tariff code
     */
    public function createTariffCode(): View
    {
        return view('admin.tariff-code-create');
    }

    /**
     * Store new tariff code
     */
    public function storeTariffCode(Request $request)
    {
        $request->validate([
            'hs_code' => 'required|string|max:20|unique:tariff_codes',
            'description_en' => 'required|string|max:500',
            'description_es' => 'required|string|max:500',
            'base_tariff_rate' => 'nullable|numeric|min:0|max:100',
            'specific_tariff_rate' => 'nullable|numeric|min:0|max:10000',
            'specific_tariff_unit' => 'nullable|string|max:40',
            'iva_rate' => 'required|numeric|min:0|max:100',
            'unit' => 'nullable|string|max:40',
            'hierarchy_level' => 'nullable|integer|in:4,6,10',
            'parent_code' => 'nullable|string|max:20',
            'order_number' => 'nullable|integer',
            'has_ice' => 'boolean',
            'ice_rate' => 'nullable|numeric|min:0|max:1000',
            'is_active' => 'boolean',
        ]);

        $hsClean = trim($request->hs_code);
        $lvl = $request->hierarchy_level ?? 10;
        $parentCode = $request->filled('parent_code')
            ? trim($request->parent_code)
            : ($lvl == 10 && strlen($hsClean) >= 6 ? substr($hsClean, 0, 6) : ($lvl == 6 && strlen($hsClean) >= 4 ? substr($hsClean, 0, 4) : null));

        TariffCode::create([
            'hs_code' => $hsClean,
            'description_en' => $request->description_en,
            'description_es' => $request->description_es,
            'base_tariff_rate' => $request->base_tariff_rate,
            'specific_tariff_rate' => $request->input('specific_tariff_rate', 0) ?: 0,
            'specific_tariff_unit' => $request->input('specific_tariff_unit'),
            'iva_rate' => $request->iva_rate ?? 15.0,
            'unit' => $request->unit,
            'hierarchy_level' => $lvl,
            'parent_code' => $parentCode,
            'order_number' => $request->order_number,
            'has_ice' => $request->boolean('has_ice', false),
            'ice_rate' => $request->input('ice_rate'),
            'is_active' => $request->boolean('is_active', true),
        ]);

        return redirect()->route('admin.tariff-codes')
            ->with('success', 'Código arancelario creado exitosamente.');
    }

    /**
     * Show form for editing tariff code
     */
    public function editTariffCode(string $hsCode): View
    {
        $tariffCode = TariffCode::where('hs_code', $hsCode)->firstOrFail();

        return view('admin.tariff-code-edit', compact('tariffCode'));
    }

    /**
     * Update tariff code
     */
    public function updateTariffCode(Request $request, string $hsCode)
    {
        $tariffCode = TariffCode::where('hs_code', $hsCode)->firstOrFail();

        $request->validate([
            'hs_code' => 'required|string|max:20|unique:tariff_codes,hs_code,'.$tariffCode->id,
            'description_en' => 'required|string|max:500',
            'description_es' => 'required|string|max:500',
            'base_tariff_rate' => 'nullable|numeric|min:0|max:100',
            'specific_tariff_rate' => 'nullable|numeric|min:0|max:10000',
            'specific_tariff_unit' => 'nullable|string|max:40',
            'iva_rate' => 'required|numeric|min:0|max:100',
            'unit' => 'nullable|string|max:40',
            'hierarchy_level' => 'nullable|integer|in:4,6,10',
            'parent_code' => 'nullable|string|max:20',
            'order_number' => 'nullable|integer',
            'has_ice' => 'boolean',
            'ice_rate' => 'nullable|numeric|min:0|max:1000',
            'is_active' => 'boolean',
        ]);

        $tariffCode->update([
            'hs_code' => trim($request->hs_code),
            'description_en' => $request->description_en,
            'description_es' => $request->description_es,
            'base_tariff_rate' => $request->base_tariff_rate,
            'specific_tariff_rate' => $request->has('specific_tariff_rate') ? ($request->input('specific_tariff_rate') ?: 0) : $tariffCode->specific_tariff_rate,
            'specific_tariff_unit' => $request->has('specific_tariff_unit') ? $request->input('specific_tariff_unit') : $tariffCode->specific_tariff_unit,
            'iva_rate' => $request->iva_rate,
            'unit' => $request->unit ?? $tariffCode->unit,
            'hierarchy_level' => $request->hierarchy_level ?? $tariffCode->hierarchy_level,
            'parent_code' => $request->parent_code ?? $tariffCode->parent_code,
            'order_number' => $request->order_number ?? $tariffCode->order_number,
            'has_ice' => $request->boolean('has_ice', false),
            'ice_rate' => $request->has('ice_rate') ? $request->input('ice_rate') : $tariffCode->ice_rate,
            'is_active' => $request->boolean('is_active', true),
        ]);

        return redirect()->route('admin.tariff-codes')
            ->with('success', 'Código arancelario actualizado exitosamente.');
    }

    /**
     * Delete tariff code
     */
    public function destroyTariffCode(string $hsCode)
    {
        $tariffCode = TariffCode::where('hs_code', $hsCode)->firstOrFail();

        try {
            $tariffCode->delete();

            return redirect()->route('admin.tariff-codes')
                ->with('success', 'Código arancelario eliminado exitosamente.');
        } catch (\Exception $e) {
            return redirect()->route('admin.tariff-codes')
                ->with('error', 'No se puede eliminar el código arancelario. Puede estar siendo utilizado en cálculos existentes.');
        }
    }

    /**
     * Display TLC schedules management
     */
    public function tlcSchedules(Request $request): View
    {
        $query = TlcSchedule::query()->with('tariffCode');

        if ($request->filled('search')) {
            $search = $request->get('search');
            $query->where('hs_code', 'like', "%{$search}%");
        }

        if ($request->filled('country')) {
            $query->where('country_code', $request->get('country'));
        }

        if ($request->filled('reduction_type')) {
            $query->where('reduction_type', $request->get('reduction_type'));
        }

        $tlcSchedules = $query->orderBy('hs_code')
            ->orderBy('country_code')
            ->paginate(50);

        $countries = TlcSchedule::distinct()->pluck('country_code');
        $reductionTypes = ['immediate', 'linear', 'staged', 'excluded'];

        return view('admin.tlc-schedules', compact('tlcSchedules', 'countries', 'reductionTypes'));
    }

    public function massUpdateIvaRate(Request $request)
    {
        $request->validate([
            'new_iva_rate' => 'required|numeric|min:0|max:100',
            'old_iva_rate' => 'nullable|numeric|min:0|max:100',
        ]);

        $query = TariffCode::query();

        if ($request->old_iva_rate !== null) {
            $query->where('iva_rate', $request->old_iva_rate);
        }

        $updated = $query->update(['iva_rate' => $request->new_iva_rate]);

        return redirect()->back()->with('success', "Actualizado IVA en {$updated} códigos arancelarios.");
    }

    public function localExpensesConfig()
    {
        $preTaxDefaults = SystemSetting::get('default_additional_costs_pre_tax', []);
        $postTaxDefaults = SystemSetting::get('default_additional_costs_post_tax', []);

        return view('admin.local-expenses-config', compact('preTaxDefaults', 'postTaxDefaults'));
    }

    public function updateLocalExpensesConfig(Request $request)
    {
        $request->validate([
            'pre_tax_costs' => 'nullable|array',
            'pre_tax_amounts' => 'nullable|array',
            'post_tax_costs' => 'nullable|array',
        ]);

        $preTaxCosts = [];
        if ($request->has('pre_tax_costs') && $request->has('pre_tax_amounts')) {
            foreach ($request->pre_tax_costs as $key => $name) {
                if (! empty($name) && isset($request->pre_tax_amounts[$key])) {
                    $preTaxCosts[$name] = (float) $request->pre_tax_amounts[$key];
                }
            }
        }

        $postTaxCosts = [];
        if ($request->has('post_tax_costs')) {
            foreach ($request->post_tax_costs as $key => $costData) {
                if (is_array($costData) && ! empty($costData['name']) && isset($costData['amount'])) {
                    $postTaxCosts[$costData['name']] = [
                        'amount' => (float) $costData['amount'],
                        'iva_applies' => isset($costData['iva_applies']) && $costData['iva_applies'],
                    ];
                }
            }
        }

        SystemSetting::set('default_additional_costs_pre_tax', $preTaxCosts, 'array');
        SystemSetting::set('default_additional_costs_post_tax', $postTaxCosts, 'array');

        return redirect()->back()->with('success', 'Configuración de gastos locales actualizada.');
    }

    public function updateFavicon(Request $request)
    {
        $request->validate(
            [
                'favicon' => 'required|file|max:2048|mimes:ico,png,jpg,jpeg|mimetypes:image/x-icon,image/vnd.microsoft.icon,image/png,image/jpeg',
            ],
            [
                'favicon.mimes' => 'CUSTOM ERROR: The file must be a valid ICO, PNG, or JPG.',
                'favicon.mimetypes' => 'CUSTOM ERROR: The file must be a valid ICO, PNG, or JPG.',
                'favicon.required' => 'CUSTOM ERROR: A file is required.',
            ]
        );

        try {
            $favicon = $request->file('favicon');
            $filename = 'favicon.'.$favicon->getClientOriginalExtension();
            $favicon->move(public_path('img'), $filename);

            SystemSetting::set('favicon_path', 'img/'.$filename);

            if (strtolower($favicon->getClientOriginalExtension()) === 'ico') {
                @copy(public_path('img/'.$filename), public_path('favicon.ico'));
            }

            Artisan::call('view:clear');
            Artisan::call('config:clear');
            Artisan::call('cache:clear');

            return redirect()->back()->with('success', 'Favicon actualizado exitosamente.');
        } catch (\Exception $e) {
            return redirect()->back()->with('error', 'No se pudo subir el favicon: '.$e->getMessage());
        }
    }

    public function clearCache()
    {
        try {
            Artisan::call('config:clear');
            Artisan::call('route:clear');
            Artisan::call('view:clear');
            Artisan::call('cache:clear');
            Artisan::call('event:clear');
            Artisan::call('optimize:clear');

            return redirect()->back()->with('success', 'Todos los cachés de la aplicación (config, route, view, app, event, compiled) han sido borrados exitosamente.');
        } catch (\Exception $e) {
            return redirect()->back()->with('error', 'No se pudo borrar la caché: '.$e->getMessage());
        }
    }

    public function liberations(Request $request): View
    {
        $query = \App\Models\SenaeLiberation::query();

        if ($request->filled('search')) {
            $search = $request->get('search');
            $query->where(function ($q) use ($search) {
                $q->where('code', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%")
                    ->orWhere('legal_basis', 'like', "%{$search}%");
            });
        }

        if ($request->filled('type')) {
            $query->where('type', $request->get('type'));
        }

        if ($request->filled('status')) {
            $query->where('is_active', $request->get('status') === 'active');
        }

        $liberations = $query->orderBy('code')->paginate(20)->withQueryString();

        return view('admin.liberations.index', compact('liberations'));
    }

    public function storeLiberation(Request $request): \Illuminate\Http\RedirectResponse
    {
        $validated = $request->validate([
            'code' => 'required|string|max:20|unique:senae_liberations,code',
            'type' => 'required|string|max:50',
            'description' => 'required|string|max:255',
            'legal_basis' => 'nullable|string',
            'exempts_iva' => 'nullable|boolean',
            'iva_reduction_percent' => 'nullable|numeric|min:0|max:100',
            'exempts_tariff' => 'nullable|boolean',
            'tariff_reduction_percent' => 'nullable|numeric|min:0|max:100',
            'exempts_ice' => 'nullable|boolean',
            'is_active' => 'nullable|boolean',
        ]);

        $validated['exempts_iva'] = $request->boolean('exempts_iva', true);
        $validated['iva_reduction_percent'] = $validated['exempts_iva'] ? ($request->input('iva_reduction_percent') ?: 100.00) : 0.00;
        $validated['exempts_tariff'] = $request->boolean('exempts_tariff', false);
        $validated['tariff_reduction_percent'] = $validated['exempts_tariff'] ? ($request->input('tariff_reduction_percent') ?: 100.00) : 0.00;
        $validated['exempts_ice'] = $request->boolean('exempts_ice', false);
        $validated['is_active'] = $request->boolean('is_active', true);

        \App\Models\SenaeLiberation::create($validated);

        return redirect()->route('admin.liberations.index')
            ->with('success', 'Código liberatorio creado exitosamente.');
    }

    public function updateLiberation(Request $request, \App\Models\SenaeLiberation $senaeLiberation): \Illuminate\Http\RedirectResponse
    {
        $validated = $request->validate([
            'code' => 'required|string|max:20|unique:senae_liberations,code,'.$senaeLiberation->id,
            'type' => 'required|string|max:50',
            'description' => 'required|string|max:255',
            'legal_basis' => 'nullable|string',
            'exempts_iva' => 'nullable|boolean',
            'iva_reduction_percent' => 'nullable|numeric|min:0|max:100',
            'exempts_tariff' => 'nullable|boolean',
            'tariff_reduction_percent' => 'nullable|numeric|min:0|max:100',
            'exempts_ice' => 'nullable|boolean',
            'is_active' => 'nullable|boolean',
        ]);

        $validated['exempts_iva'] = $request->boolean('exempts_iva', true);
        $validated['iva_reduction_percent'] = $validated['exempts_iva'] ? ($request->input('iva_reduction_percent') ?: 100.00) : 0.00;
        $validated['exempts_tariff'] = $request->boolean('exempts_tariff', false);
        $validated['tariff_reduction_percent'] = $validated['exempts_tariff'] ? ($request->input('tariff_reduction_percent') ?: 100.00) : 0.00;
        $validated['exempts_ice'] = $request->boolean('exempts_ice', false);
        $validated['is_active'] = $request->boolean('is_active', true);

        $senaeLiberation->update($validated);

        return redirect()->route('admin.liberations.index')
            ->with('success', 'Código liberatorio actualizado exitosamente.');
    }

    public function destroyLiberation(\App\Models\SenaeLiberation $senaeLiberation): \Illuminate\Http\RedirectResponse
    {
        $senaeLiberation->delete();

        return redirect()->route('admin.liberations.index')
            ->with('success', 'Código liberatorio eliminado exitosamente.');
    }
}
