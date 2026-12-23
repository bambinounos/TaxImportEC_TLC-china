<?php

use App\Http\Controllers\AdminController;
use App\Http\Controllers\CalculationController;
use App\Http\Controllers\CalculationItemController;
use App\Http\Controllers\TariffCodeViewController;
use App\Http\Controllers\UserController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

Route::middleware(['auth'])->group(function () {
    Route::get('/dashboard', function () {
        return view('dashboard');
    })->name('dashboard');

    // Rutas estáticas de creación manual ANTES de Route::resource para evitar colisión con {calculation} bigint
    Route::get('/calculations/create-manual', [CalculationController::class, 'createManual'])
        ->name('calculations.create-manual');
    Route::post('/calculations/manual', [CalculationController::class, 'storeManual'])
        ->name('calculations.store-manual');

    Route::resource('calculations', CalculationController::class)
        ->except(['edit'])
        ->where(['calculation' => '[0-9]+']);

    Route::post('/calculations/{calculation}/import-csv', [CalculationController::class, 'importCsv'])
        ->whereNumber('calculation')
        ->name('calculations.import-csv');
    Route::put('/calculations/{calculation}/local-expenses', [CalculationController::class, 'updateLocalExpenses'])
        ->whereNumber('calculation')
        ->name('calculations.update-local-expenses');
    Route::put('/calculations/{calculation}/profit-margin', [CalculationController::class, 'updateProfitMargin'])
        ->whereNumber('calculation')
        ->name('calculations.update-profit-margin');
    Route::post('/calculations/{calculation}/calculate', [CalculationController::class, 'calculate'])
        ->whereNumber('calculation')
        ->name('calculations.calculate');
    Route::get('/calculations/{calculation}/export-csv', [CalculationController::class, 'exportCsv'])
        ->whereNumber('calculation')
        ->name('calculations.export-csv');
    Route::get('/calculations/{calculation}/export-input-csv', [CalculationController::class, 'exportInputCsv'])
        ->whereNumber('calculation')
        ->name('calculations.export-input-csv');
    Route::get('/calculations/{calculation}/export-excel', [CalculationController::class, 'exportExcel'])
        ->whereNumber('calculation')
        ->name('calculations.export-excel');

    // Sharing routes
    Route::post('/calculations/{calculation}/share', [CalculationController::class, 'share'])
        ->whereNumber('calculation')
        ->name('calculations.share');
    Route::delete('/calculations/{calculation}/share/{user}', [CalculationController::class, 'revokeShare'])
        ->whereNumber('calculation')
        ->whereNumber('user')
        ->name('calculations.revoke-share');

    Route::resource('calculation-items', CalculationItemController::class)->only([
        'edit', 'update', 'destroy',
    ]);
    Route::post('/calculations/{calculation}/items', [CalculationItemController::class, 'store'])
        ->whereNumber('calculation')
        ->name('calculations.items.store');

    // Tariff codes viewer (for tariff_viewer and admin roles)
    Route::get('/tariff-codes', [TariffCodeViewController::class, 'index'])->name('tariff-codes.index');
    Route::get('/tariff-codes/{hsCode}', [TariffCodeViewController::class, 'show'])->name('tariff-codes.show');

    Route::prefix('admin')->name('admin.')->group(function () {
        Route::post('/clear-cache', [AdminController::class, 'clearCache'])->name('clear-cache');
        Route::get('/', [AdminController::class, 'index'])->name('index');
        Route::get('/tariff-codes', [AdminController::class, 'tariffCodes'])->name('tariff-codes');
        Route::get('/tariff-codes/create', [AdminController::class, 'createTariffCode'])->name('tariff-codes.create');
        Route::post('/tariff-codes', [AdminController::class, 'storeTariffCode'])->name('tariff-codes.store');
        Route::get('/tariff-codes/{hsCode}', [AdminController::class, 'showTariffCode'])->name('tariff-codes.show');
        Route::get('/tariff-codes/{hsCode}/edit', [AdminController::class, 'editTariffCode'])->name('tariff-codes.edit');
        Route::put('/tariff-codes/{hsCode}', [AdminController::class, 'updateTariffCode'])->name('tariff-codes.update');
        Route::delete('/tariff-codes/{hsCode}', [AdminController::class, 'destroyTariffCode'])->name('tariff-codes.destroy');
        Route::get('/tlc-schedules', [AdminController::class, 'tlcSchedules'])->name('tlc-schedules');
        Route::get('/local-expenses-config', [AdminController::class, 'localExpensesConfig'])->name('local-expenses-config');
        Route::post('/local-expenses-config', [AdminController::class, 'updateLocalExpensesConfig'])->name('local-expenses-config.update');
        Route::post('/mass-update-iva', [AdminController::class, 'massUpdateIvaRate'])->name('mass-update-iva');

        // User Management
        Route::resource('users', UserController::class)
            ->only(['index', 'show', 'edit', 'update', 'destroy'])
            ->where(['user' => '[0-9]+']);

        // SENAE Liberations (TPNG & Customs Exemption Codes)
        Route::get('/liberations', [AdminController::class, 'liberations'])->name('liberations.index');
        Route::post('/liberations', [AdminController::class, 'storeLiberation'])->name('liberations.store');
        Route::put('/liberations/{senaeLiberation}', [AdminController::class, 'updateLiberation'])->name('liberations.update');
        Route::delete('/liberations/{senaeLiberation}', [AdminController::class, 'destroyLiberation'])->name('liberations.destroy');

        Route::post('/favicon', [AdminController::class, 'updateFavicon'])->name('favicon.update');
    });
});

require __DIR__.'/auth.php';
