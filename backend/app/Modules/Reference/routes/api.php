<?php

use App\Modules\Reference\Http\Controllers\CatalogController;
use App\Modules\Reference\Http\Controllers\ProductController;
use App\Modules\Reference\Http\Controllers\WarehouseController;
use Illuminate\Support\Facades\Route;

// Préfixe /api/v1 et groupe « api » ajoutés par ModuleServiceProvider.
Route::middleware('auth:sanctum')->group(function () {
    Route::get('/warehouses', [WarehouseController::class, 'index'])->name('reference.warehouses.index');
    Route::get('/categories', [CatalogController::class, 'categories'])->name('reference.categories.index');
    Route::get('/units', [CatalogController::class, 'units'])->name('reference.units.index');

    Route::get('/products', [ProductController::class, 'index'])->name('reference.products.index');
    Route::post('/products', [ProductController::class, 'store'])->name('reference.products.store');
    Route::get('/products/{product}', [ProductController::class, 'show'])->whereNumber('product')->name('reference.products.show');
    Route::patch('/products/{product}', [ProductController::class, 'update'])->whereNumber('product')->name('reference.products.update');
});
