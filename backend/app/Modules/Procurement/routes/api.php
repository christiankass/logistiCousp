<?php

use App\Modules\Procurement\Http\Controllers\PurchaseOrderController;
use App\Modules\Procurement\Http\Controllers\PurchaseRequestController;
use App\Modules\Procurement\Http\Controllers\SupplierController;
use Illuminate\Support\Facades\Route;

// Module Approvisionnement (ACH). Préfixe /api/v1 et groupe « api » ajoutés par ModuleServiceProvider.
Route::middleware('auth:sanctum')->group(function () {
    Route::get('/suppliers', [SupplierController::class, 'index'])->name('suppliers.index');
    Route::post('/suppliers', [SupplierController::class, 'store'])->name('suppliers.store');
    Route::patch('/suppliers/{id}', [SupplierController::class, 'update'])->whereNumber('id')->name('suppliers.update');

    Route::prefix('purchase-requests')->group(function () {
        Route::get('/', [PurchaseRequestController::class, 'index'])->name('purchase-requests.index');
        Route::get('/options', [PurchaseRequestController::class, 'options'])->name('purchase-requests.options');
        Route::get('/{id}', [PurchaseRequestController::class, 'show'])->whereNumber('id')->name('purchase-requests.show');
        Route::patch('/{id}', [PurchaseRequestController::class, 'update'])->whereNumber('id')->name('purchase-requests.update');
        Route::post('/{id}/submit', [PurchaseRequestController::class, 'submit'])->whereNumber('id')->name('purchase-requests.submit');
        Route::post('/{id}/cancel', [PurchaseRequestController::class, 'cancel'])->whereNumber('id')->name('purchase-requests.cancel');
        Route::delete('/{id}/quotations/{quotation}', [PurchaseRequestController::class, 'deleteQuotation'])
            ->whereNumber(['id', 'quotation'])->name('purchase-requests.quotations.delete');
        Route::post('/{id}/quotations/{quotation}/select', [PurchaseRequestController::class, 'selectQuotation'])
            ->whereNumber(['id', 'quotation'])->name('purchase-requests.quotations.select');

        // Idempotency-Key obligatoire : ces POST créent une pièce ou une décision.
        Route::middleware('idempotent')->group(function () {
            Route::post('/', [PurchaseRequestController::class, 'store'])->name('purchase-requests.store');
            Route::post('/{id}/decisions', [PurchaseRequestController::class, 'decide'])->whereNumber('id')->name('purchase-requests.decisions');
            Route::post('/{id}/quotations', [PurchaseRequestController::class, 'addQuotation'])->whereNumber('id')->name('purchase-requests.quotations');
        });
    });

    Route::prefix('purchase-orders')->group(function () {
        Route::get('/', [PurchaseOrderController::class, 'index'])->name('purchase-orders.index');
        Route::get('/{id}', [PurchaseOrderController::class, 'show'])->whereNumber('id')->name('purchase-orders.show');
        Route::post('/{id}/approve', [PurchaseOrderController::class, 'approve'])->whereNumber('id')->name('purchase-orders.approve');
        Route::post('/{id}/send', [PurchaseOrderController::class, 'send'])->whereNumber('id')->name('purchase-orders.send');
        Route::post('/{id}/cancel', [PurchaseOrderController::class, 'cancel'])->whereNumber('id')->name('purchase-orders.cancel');
        Route::post('/{id}/close', [PurchaseOrderController::class, 'close'])->whereNumber('id')->name('purchase-orders.close');
        Route::post('/', [PurchaseOrderController::class, 'store'])->middleware('idempotent')->name('purchase-orders.store');
    });

    Route::get('/deliveries/{id}', [PurchaseOrderController::class, 'delivery'])->whereNumber('id')->name('deliveries.show');
    // Réception : crée les lots et les mouvements RECEPTION.
    Route::post('/deliveries', [PurchaseOrderController::class, 'receive'])->middleware('idempotent')->name('deliveries.store');
});
