<?php

namespace App\Providers;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * Charge les routes de chaque module (app/Modules/<Module>/routes/api.php)
 * sous le préfixe /api/v1 et le groupe de middlewares « api ».
 */
class ModuleServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if ($this->app->routesAreCached()) {
            return;
        }

        foreach (glob(app_path('Modules/*/routes/api.php')) ?: [] as $file) {
            Route::middleware('api')->prefix(config('sigls.api.prefix'))->group($file);
        }
    }
}
