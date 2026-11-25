<?php

use App\Modules\Requests\Http\Controllers\RequestActionController;
use App\Modules\Requests\Http\Controllers\RequestController;
use Illuminate\Support\Facades\Route;

// Préfixe /api/v1 et groupe « api » ajoutés par ModuleServiceProvider.
Route::middleware('auth:sanctum')->prefix('requests')->group(function () {
    Route::get('/', [RequestController::class, 'index'])->name('requests.index');
    Route::get('/options', [RequestController::class, 'options'])->name('requests.options');
    Route::get('/{id}', [RequestController::class, 'show'])->whereNumber('id')->name('requests.show');
    Route::patch('/{id}', [RequestController::class, 'update'])->whereNumber('id')->name('requests.update');
    Route::get('/{id}/history', [RequestController::class, 'history'])->whereNumber('id')->name('requests.history');
    Route::get('/{id}/availability', [RequestController::class, 'availability'])->whereNumber('id')->name('requests.availability');

    Route::post('/{id}/submit', [RequestActionController::class, 'submit'])->whereNumber('id')->name('requests.submit');
    Route::post('/{id}/prepare', [RequestActionController::class, 'prepare'])->whereNumber('id')->name('requests.prepare');
    Route::post('/{id}/cancel', [RequestActionController::class, 'cancel'])->whereNumber('id')->name('requests.cancel');
    Route::post('/{id}/close', [RequestActionController::class, 'close'])->whereNumber('id')->name('requests.close');

    // Idempotency-Key obligatoire : ces POST créent une pièce, une réservation ou des mouvements.
    Route::middleware('idempotent')->group(function () {
        Route::post('/', [RequestController::class, 'store'])->name('requests.store');
        Route::post('/{id}/decisions', [RequestActionController::class, 'decide'])->whereNumber('id')->name('requests.decisions');
        Route::post('/{id}/ship', [RequestActionController::class, 'ship'])->whereNumber('id')->name('requests.ship');
        Route::post('/{id}/receipt', [RequestActionController::class, 'receipt'])->whereNumber('id')->name('requests.receipt');
    });
});
