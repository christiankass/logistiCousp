<?php

use App\Modules\Emergency\Http\Controllers\EmergencyController;
use App\Modules\Emergency\Http\Controllers\ShipmentController;
use Illuminate\Support\Facades\Route;

// Module Urgences (URG). Préfixe /api/v1 et groupe « api » ajoutés par ModuleServiceProvider.
Route::middleware('auth:sanctum')->group(function () {
    Route::prefix('emergencies')->group(function () {
        Route::get('/', [EmergencyController::class, 'index'])->name('emergencies.index');
        Route::get('/options', [EmergencyController::class, 'options'])->name('emergencies.options');
        Route::post('/', [EmergencyController::class, 'store'])->middleware('idempotent')->name('emergencies.store');
        Route::get('/{id}', [EmergencyController::class, 'show'])->whereNumber('id')->name('emergencies.show');
        Route::patch('/{id}', [EmergencyController::class, 'update'])->whereNumber('id')->name('emergencies.update');
        Route::post('/{id}/status', [EmergencyController::class, 'transition'])->whereNumber('id')->name('emergencies.status');
        Route::post('/{id}/needs', [EmergencyController::class, 'saveNeed'])->whereNumber('id')->name('emergencies.needs');
        Route::delete('/{id}/needs/{need}', [EmergencyController::class, 'deleteNeed'])->whereNumber(['id', 'need'])->name('emergencies.needs.delete');
        Route::post('/{id}/teams', [EmergencyController::class, 'deploy'])->whereNumber('id')->name('emergencies.teams');
        Route::post('/{id}/teams/release', [EmergencyController::class, 'release'])->whereNumber('id')->name('emergencies.teams.release');
        Route::post('/{id}/mobilize', [EmergencyController::class, 'mobilize'])->whereNumber('id')->middleware('idempotent')->name('emergencies.mobilize');
        Route::post('/{id}/preempt', [EmergencyController::class, 'preempt'])->whereNumber('id')->middleware('idempotent')->name('emergencies.preempt');
        Route::get('/{id}/report', [EmergencyController::class, 'report'])->whereNumber('id')->name('emergencies.report');
    });

    Route::prefix('shipments')->group(function () {
        Route::get('/', [ShipmentController::class, 'index'])->name('shipments.index');
        Route::get('/candidates', [ShipmentController::class, 'candidates'])->name('shipments.candidates');
        Route::post('/', [ShipmentController::class, 'store'])->middleware('idempotent')->name('shipments.store');
        Route::get('/{id}', [ShipmentController::class, 'show'])->whereNumber('id')->name('shipments.show');
        Route::post('/{id}/events', [ShipmentController::class, 'event'])->whereNumber('id')->middleware('idempotent')->name('shipments.events');
    });
});
