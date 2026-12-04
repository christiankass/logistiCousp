<?php

use App\Modules\Assets\Http\Controllers\AssetController;
use Illuminate\Support\Facades\Route;

// Module Patrimoine (PAT). Préfixe /api/v1 et groupe « api » ajoutés par ModuleServiceProvider.
Route::middleware('auth:sanctum')->prefix('assets')->group(function () {
    Route::get('/', [AssetController::class, 'index'])->name('assets.index');
    Route::get('/options', [AssetController::class, 'options'])->name('assets.options');
    Route::get('/lookup', [AssetController::class, 'lookup'])->name('assets.lookup');
    Route::get('/{id}', [AssetController::class, 'show'])->whereNumber('id')->name('assets.show');
    Route::patch('/{id}', [AssetController::class, 'update'])->whereNumber('id')->name('assets.update');
    Route::post('/{id}/return', [AssetController::class, 'returnAsset'])->whereNumber('id')->name('assets.return');
    Route::post('/{id}/transfer', [AssetController::class, 'transfer'])->whereNumber('id')->name('assets.transfer');
    Route::post('/{id}/disposal/decision', [AssetController::class, 'decideDisposal'])->whereNumber('id')->name('assets.disposal.decision');

    // Idempotency-Key obligatoire : ces POST créent une pièce numérotée.
    Route::middleware('idempotent')->group(function () {
        Route::post('/', [AssetController::class, 'store'])->name('assets.store');
        Route::post('/{id}/assign', [AssetController::class, 'assign'])->whereNumber('id')->name('assets.assign');
        Route::post('/{id}/disposal', [AssetController::class, 'proposeDisposal'])->whereNumber('id')->name('assets.disposal');
    });
});
