<?php

use App\Modules\Stock\Http\Controllers\InventoryController;
use App\Modules\Stock\Http\Controllers\StockController;
use App\Modules\Stock\Http\Controllers\StockOperationController;
use App\Modules\Stock\Http\Controllers\TransferController;
use Illuminate\Support\Facades\Route;

// Préfixe /api/v1 et groupe « api » ajoutés par ModuleServiceProvider.
Route::middleware('auth:sanctum')->prefix('stock')->group(function () {
    Route::get('/balances', [StockController::class, 'balances'])->name('stock.balances');
    Route::get('/movements', [StockController::class, 'movements'])->name('stock.movements');
    Route::get('/fefo', [StockController::class, 'fefo'])->name('stock.fefo');

    // Inventaires (RG-17).
    Route::get('/inventories', [InventoryController::class, 'index'])->name('stock.inventories.index');
    Route::get('/inventories/options', [InventoryController::class, 'options'])->name('stock.inventories.options');
    Route::post('/inventories', [InventoryController::class, 'store'])->middleware('idempotent')->name('stock.inventories.store');
    Route::get('/inventories/{id}', [InventoryController::class, 'show'])->whereNumber('id')->name('stock.inventories.show');
    Route::patch('/inventories/{id}/counts', [InventoryController::class, 'count'])->whereNumber('id')->name('stock.inventories.count');
    Route::post('/inventories/{id}/submit', [InventoryController::class, 'submit'])->whereNumber('id')->name('stock.inventories.submit');
    Route::post('/inventories/{id}/validate', [InventoryController::class, 'validate'])->whereNumber('id')->name('stock.inventories.validate');
    Route::post('/inventories/{id}/cancel', [InventoryController::class, 'cancel'])->whereNumber('id')->name('stock.inventories.cancel');

    // Transferts entre entrepôts (RG-16).
    Route::get('/transfers', [TransferController::class, 'index'])->name('stock.transfers.index');
    Route::get('/transfers/options', [TransferController::class, 'options'])->name('stock.transfers.options');
    Route::post('/transfers', [TransferController::class, 'store'])->middleware('idempotent')->name('stock.transfers.store');
    Route::get('/transfers/{id}', [TransferController::class, 'show'])->whereNumber('id')->name('stock.transfers.show');
    Route::post('/transfers/{id}/submit', [TransferController::class, 'submit'])->whereNumber('id')->name('stock.transfers.submit');
    Route::post('/transfers/{id}/validate', [TransferController::class, 'validate'])->whereNumber('id')->name('stock.transfers.validate');
    Route::post('/transfers/{id}/ship', [TransferController::class, 'ship'])->whereNumber('id')->middleware('idempotent')->name('stock.transfers.ship');
    Route::post('/transfers/{id}/receive', [TransferController::class, 'receive'])->whereNumber('id')->middleware('idempotent')->name('stock.transfers.receive');
    Route::post('/transfers/{id}/cancel', [TransferController::class, 'cancel'])->whereNumber('id')->name('stock.transfers.cancel');

    // Idempotency-Key obligatoire sur tout POST qui crée un mouvement (docs/06-api.md §6.1).
    Route::middleware('idempotent')->group(function () {
        Route::post('/receipts', [StockOperationController::class, 'receipt'])->name('stock.receipts');
        Route::post('/issues', [StockOperationController::class, 'issue'])->name('stock.issues');
        Route::post('/movements/{movement}/reverse', [StockOperationController::class, 'reverse'])
            ->whereNumber('movement')->name('stock.movements.reverse');
    });
});
