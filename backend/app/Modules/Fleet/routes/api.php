<?php

use App\Modules\Fleet\Http\Controllers\MissionController;
use App\Modules\Fleet\Http\Controllers\VehicleController;
use Illuminate\Support\Facades\Route;

// Module Parc automobile (FLT). Préfixe /api/v1 et groupe « api » ajoutés par ModuleServiceProvider.
Route::middleware('auth:sanctum')->group(function () {
    Route::get('/vehicles', [VehicleController::class, 'index'])->name('vehicles.index');
    Route::get('/vehicles/options', [VehicleController::class, 'options'])->name('vehicles.options');
    Route::post('/vehicles', [VehicleController::class, 'store'])->name('vehicles.store');
    Route::get('/vehicles/{id}', [VehicleController::class, 'show'])->whereNumber('id')->name('vehicles.show');
    Route::patch('/vehicles/{id}', [VehicleController::class, 'update'])->whereNumber('id')->name('vehicles.update');
    Route::post('/vehicles/{id}/documents', [VehicleController::class, 'addDocument'])->whereNumber('id')->name('vehicles.documents');

    Route::get('/drivers', [VehicleController::class, 'drivers'])->name('drivers.index');
    Route::post('/drivers', [VehicleController::class, 'saveDriver'])->name('drivers.store');
    Route::patch('/drivers/{id}', [VehicleController::class, 'saveDriver'])->whereNumber('id')->name('drivers.update');

    Route::prefix('missions')->group(function () {
        Route::get('/', [MissionController::class, 'index'])->name('missions.index');
        Route::get('/{id}', [MissionController::class, 'show'])->whereNumber('id')->name('missions.show');
        foreach (['plan', 'reject', 'cancel', 'start', 'finish', 'close'] as $action) {
            Route::post("/{id}/{$action}", [MissionController::class, $action])->whereNumber('id')->name("missions.{$action}");
        }
        Route::post('/', [MissionController::class, 'store'])->middleware('idempotent')->name('missions.store');
    });

    // Idempotency-Key obligatoire : un relevé saisi deux fois (réseau instable) n'est compté qu'une fois.
    Route::post('/fuel-records', [MissionController::class, 'recordFuel'])->middleware('idempotent')->name('fuel-records.store');
});
