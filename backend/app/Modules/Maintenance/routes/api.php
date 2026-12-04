<?php

use App\Modules\Maintenance\Http\Controllers\MaintenanceController;
use Illuminate\Support\Facades\Route;

// Module Maintenance (MNT). Préfixe /api/v1 et groupe « api » ajoutés par ModuleServiceProvider.
Route::middleware('auth:sanctum')->prefix('maintenance')->group(function () {
    Route::get('/tickets', [MaintenanceController::class, 'index'])->name('maintenance.tickets.index');
    Route::post('/tickets', [MaintenanceController::class, 'store'])->middleware('idempotent')->name('maintenance.tickets.store');
    Route::get('/tickets/{id}', [MaintenanceController::class, 'show'])->whereNumber('id')->name('maintenance.tickets.show');
    foreach (['assign', 'start', 'hold', 'resume', 'resolve', 'cancel'] as $action) {
        Route::post("/tickets/{id}/{$action}", [MaintenanceController::class, $action])->whereNumber('id')->name("maintenance.tickets.{$action}");
    }
    Route::post('/tickets/{id}/validate', [MaintenanceController::class, 'validateTicket'])->whereNumber('id')->name('maintenance.tickets.validate');
    // Idempotency-Key obligatoire : une pièce sortie du stock deux fois (réseau instable) n'est comptée qu'une fois.
    Route::post('/tickets/{id}/parts', [MaintenanceController::class, 'addPart'])->whereNumber('id')->middleware('idempotent')->name('maintenance.tickets.parts');

    Route::get('/plans', [MaintenanceController::class, 'plans'])->name('maintenance.plans.index');
    Route::post('/plans', [MaintenanceController::class, 'storePlan'])->name('maintenance.plans.store');
    Route::post('/plans/run', [MaintenanceController::class, 'runPlans'])->name('maintenance.plans.run');
    Route::patch('/plans/{id}', [MaintenanceController::class, 'updatePlan'])->whereNumber('id')->name('maintenance.plans.update');
});
