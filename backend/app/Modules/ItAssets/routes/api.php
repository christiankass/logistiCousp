<?php

use App\Modules\ItAssets\Http\Controllers\ContractController;
use App\Modules\ItAssets\Http\Controllers\ItEquipmentController;
use App\Modules\ItAssets\Http\Controllers\ItOverviewController;
use App\Modules\ItAssets\Http\Controllers\LicenseController;
use Illuminate\Support\Facades\Route;

// Module Parc informatique (INF). Préfixe /api/v1 et groupe « api » ajoutés par ModuleServiceProvider.
Route::middleware('auth:sanctum')->prefix('it')->group(function () {
    Route::get('/overview', [ItOverviewController::class, 'overview'])->name('it.overview');
    Route::get('/mine', [ItOverviewController::class, 'mine'])->name('it.mine');
    Route::get('/options', [ItEquipmentController::class, 'options'])->name('it.options');

    Route::get('/equipment', [ItEquipmentController::class, 'index'])->name('it.equipment.index');
    Route::get('/equipment/{id}', [ItEquipmentController::class, 'show'])->whereNumber('id')->name('it.equipment.show');
    Route::patch('/equipment/{id}', [ItEquipmentController::class, 'update'])->whereNumber('id')->name('it.equipment.update');
    Route::post('/equipment/{id}/return', [ItEquipmentController::class, 'returnEquipment'])->whereNumber('id')->name('it.equipment.return');

    Route::get('/licenses', [LicenseController::class, 'index'])->name('it.licenses.index');
    Route::get('/licenses/{id}', [LicenseController::class, 'show'])->whereNumber('id')->name('it.licenses.show');
    Route::patch('/licenses/{id}', [LicenseController::class, 'update'])->whereNumber('id')->name('it.licenses.update');
    Route::post('/licenses/{id}/assignments/{assignment}/release', [LicenseController::class, 'release'])
        ->whereNumber('id')->whereNumber('assignment')->name('it.licenses.release');

    Route::get('/contracts', [ContractController::class, 'index'])->name('it.contracts.index');
    Route::get('/contracts/{id}', [ContractController::class, 'show'])->whereNumber('id')->name('it.contracts.show');
    Route::patch('/contracts/{id}', [ContractController::class, 'update'])->whereNumber('id')->name('it.contracts.update');

    // Idempotency-Key obligatoire : ces POST créent une pièce numérotée ou une attribution.
    Route::middleware('idempotent')->group(function () {
        Route::post('/equipment', [ItEquipmentController::class, 'store'])->name('it.equipment.store');
        Route::post('/equipment/{id}/assign', [ItEquipmentController::class, 'assign'])->whereNumber('id')->name('it.equipment.assign');
        Route::post('/licenses', [LicenseController::class, 'store'])->name('it.licenses.store');
        Route::post('/licenses/{id}/assignments', [LicenseController::class, 'assign'])->whereNumber('id')->name('it.licenses.assign');
        Route::post('/contracts', [ContractController::class, 'store'])->name('it.contracts.store');
    });
});
