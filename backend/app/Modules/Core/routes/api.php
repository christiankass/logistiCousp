<?php

use App\Modules\Core\Http\Controllers\AuditLogController;
use App\Modules\Core\Http\Controllers\AuthController;
use App\Modules\Core\Http\Controllers\MeController;
use App\Modules\Core\Http\Controllers\MetaController;
use App\Modules\Core\Http\Controllers\ModuleAdminController;
use App\Modules\Core\Http\Controllers\NotificationController;
use App\Modules\Core\Http\Controllers\UserAdminController;
use App\Modules\Core\Http\Controllers\WorkflowController;
use Illuminate\Support\Facades\Route;

// Préfixe /api/v1 et groupe « api » ajoutés par ModuleServiceProvider.
Route::get('/meta', MetaController::class)->name('core.meta');

// Connexion (US-101) : limitée à 20 essais par minute et par adresse IP, en
// plus du verrouillage du compte après 5 échecs (LoginGuard).
Route::post('/auth/login', [AuthController::class, 'login'])
    ->middleware('throttle:20,1')->name('core.auth.login');

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/auth/logout', [AuthController::class, 'logout'])->name('core.auth.logout');
    // Changement de son mot de passe (obligatoire à la 1re connexion et après une réinitialisation).
    Route::post('/auth/password', [AuthController::class, 'changePassword'])->middleware('throttle:10,1')->name('core.auth.password');
    Route::get('/me', MeController::class)->name('core.me');

    // Notifications de l'utilisateur connecté.
    Route::get('/notifications', [NotificationController::class, 'index'])->name('core.notifications.index');
    Route::get('/notifications/unread-count', [NotificationController::class, 'count'])->name('core.notifications.count');
    Route::post('/notifications/read-all', [NotificationController::class, 'readAll'])->name('core.notifications.read_all');
    Route::post('/notifications/{id}/read', [NotificationController::class, 'read'])->whereNumber('id')->name('core.notifications.read');

    // Journal d'audit (RG-03).
    Route::get('/audit-logs', [AuditLogController::class, 'index'])->name('core.audit.index');
    Route::get('/audit-logs/options', [AuditLogController::class, 'options'])->name('core.audit.options');

    // Circuits de validation (RG-04).
    Route::get('/admin/workflows', [WorkflowController::class, 'index'])->name('core.workflows.index');
    Route::get('/admin/workflows/options', [WorkflowController::class, 'options'])->name('core.workflows.options');
    Route::post('/admin/workflows', [WorkflowController::class, 'store'])->middleware('idempotent')->name('core.workflows.store');
    Route::patch('/admin/workflows/{id}', [WorkflowController::class, 'update'])->whereNumber('id')->name('core.workflows.update');

    // Comptes et rôles × périmètres (US-103, US-104).
    Route::get('/admin/users', [UserAdminController::class, 'index'])->name('core.users.index');
    Route::get('/admin/users/options', [UserAdminController::class, 'options'])->name('core.users.options');
    Route::post('/admin/users', [UserAdminController::class, 'store'])->middleware('idempotent')->name('core.users.store');
    Route::get('/admin/users/{id}', [UserAdminController::class, 'show'])->whereNumber('id')->name('core.users.show');
    Route::patch('/admin/users/{id}', [UserAdminController::class, 'update'])->whereNumber('id')->name('core.users.update');
    Route::post('/admin/users/{id}/role-scopes', [UserAdminController::class, 'grant'])->whereNumber('id')->name('core.users.grant');
    Route::delete('/admin/users/{id}/role-scopes/{rid}', [UserAdminController::class, 'revoke'])->whereNumber(['id', 'rid'])->name('core.users.revoke');

    // Activation des modules par organisation (plateforme à modules activables).
    Route::get('/admin/modules', [ModuleAdminController::class, 'index'])->name('core.modules.index');
    Route::patch('/admin/organizations/{id}/modules/{code}', [ModuleAdminController::class, 'update'])
        ->whereNumber('id')->where('code', '[A-Z]{2,10}')->name('core.modules.update');
});
