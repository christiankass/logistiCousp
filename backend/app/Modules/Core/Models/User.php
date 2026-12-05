<?php

namespace App\Modules\Core\Models;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

/**
 * Compte utilisateur (table sigls.users).
 *
 * @property int $id
 * @property int $organization_id
 * @property string $full_name
 * @property string $email
 * @property string $password_hash
 * @property CarbonImmutable|null $last_login_at
 * @property string $preferred_locale
 * @property string $status
 * @property string|null $status_reason
 * @property bool $must_change_password
 */
class User extends Authenticatable
{
    use HasApiTokens, Notifiable;

    protected $table = 'users';

    protected $fillable = [
        'organization_id', 'department_id', 'matricule', 'full_name', 'email',
        'phone', 'preferred_locale', 'password_hash', 'status',
    ];

    protected $hidden = ['password_hash', 'totp_secret_enc'];

    /** La table n'a pas de colonne remember_token (authentification par jeton). */
    protected $rememberTokenName = '';

    protected function casts(): array
    {
        return [
            'last_login_at' => 'immutable_datetime',
            'password_changed_at' => 'immutable_datetime',
            'status_changed_at' => 'immutable_datetime',
            'must_change_password' => 'boolean',
        ];
    }

    public function getAuthPasswordName(): string
    {
        return 'password_hash';
    }

    /** Langue de l'utilisateur, toujours fr ou en. */
    public function preferredLocale(): string
    {
        return $this->preferred_locale ?: config('sigls.default_locale');
    }
}
