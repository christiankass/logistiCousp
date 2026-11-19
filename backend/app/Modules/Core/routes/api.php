<?php

use App\Modules\Core\Http\Controllers\AuthController;
use App\Modules\Core\Http\Controllers\MeController;
use App\Modules\Core\Http\Controllers\MetaController;
use Illuminate\Support\Facades\Route;

// Préfixe /api/v1 et groupe « api » ajoutés par ModuleServiceProvider.
Route::get('/meta', MetaController::class)->name('core.meta');

// Connexion (US-101) : limitée à 20 essais par minute et par adresse IP, en
// plus du verrouillage du compte après 5 échecs (LoginGuard).
Route::post('/auth/login', [AuthController::class, 'login'])
    ->middleware('throttle:20,1')->name('core.auth.login');

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/auth/logout', [AuthController::class, 'logout'])->name('core.auth.logout');
    Route::get('/me', MeController::class)->name('core.me');
});
