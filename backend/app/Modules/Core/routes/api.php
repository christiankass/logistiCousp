<?php

use App\Modules\Core\Http\Controllers\MetaController;
use Illuminate\Support\Facades\Route;

// Préfixe /api/v1 et groupe « api » ajoutés par ModuleServiceProvider.
Route::get('/meta', MetaController::class)->name('core.meta');
