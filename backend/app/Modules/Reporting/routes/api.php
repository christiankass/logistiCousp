<?php

use App\Modules\Reporting\Http\Controllers\DashboardController;
use Illuminate\Support\Facades\Route;

// Module Tableaux de bord (BI). Préfixe /api/v1 et groupe « api » ajoutés par ModuleServiceProvider.
Route::middleware('auth:sanctum')->group(function () {
    Route::get('/dashboard/summary', [DashboardController::class, 'summary'])->name('dashboard.summary');
    Route::get('/dashboard/options', [DashboardController::class, 'options'])->name('dashboard.options');
    Route::get('/reports/{code}', [DashboardController::class, 'report'])->name('reports.show');
});
