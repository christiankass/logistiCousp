<?php

use App\Modules\Stock\Http\Controllers\StockController;
use App\Modules\Stock\Http\Controllers\StockOperationController;
use Illuminate\Support\Facades\Route;

// Préfixe /api/v1 et groupe « api » ajoutés par ModuleServiceProvider.
Route::middleware('auth:sanctum')->prefix('stock')->group(function () {
    Route::get('/balances', [StockController::class, 'balances'])->name('stock.balances');
    Route::get('/movements', [StockController::class, 'movements'])->name('stock.movements');
    Route::get('/fefo', [StockController::class, 'fefo'])->name('stock.fefo');

    // Idempotency-Key obligatoire sur tout POST qui crée un mouvement (docs/06-api.md §6.1).
    Route::middleware('idempotent')->group(function () {
        Route::post('/receipts', [StockOperationController::class, 'receipt'])->name('stock.receipts');
        Route::post('/issues', [StockOperationController::class, 'issue'])->name('stock.issues');
        Route::post('/movements/{movement}/reverse', [StockOperationController::class, 'reverse'])
            ->whereNumber('movement')->name('stock.movements.reverse');
    });
});
