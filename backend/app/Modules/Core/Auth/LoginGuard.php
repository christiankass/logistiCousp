<?php

namespace App\Modules\Core\Auth;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Journal des tentatives de connexion (sigls.login_history) et verrouillage
 * d'un compte pendant 15 minutes après 5 échecs consécutifs (US-101).
 *
 * Le compteur porte sur l'adresse e-mail saisie : il fonctionne aussi pour
 * une adresse inconnue, sans révéler si le compte existe. Les tentatives
 * refusées pendant le verrouillage sont journalisées mais ne prolongent pas
 * le verrouillage.
 */
class LoginGuard
{
    public const MAX_FAILURES = 5;

    public const LOCK_MINUTES = 15;

    public const REASON_INVALID = 'IDENTIFIANTS_INVALIDES';

    public const REASON_LOCKED = 'COMPTE_VERROUILLE';

    public const REASON_INACTIVE = 'COMPTE_INACTIF';

    /** Fin du verrouillage en cours pour cette adresse, ou null. */
    public function lockedUntil(string $email): ?CarbonImmutable
    {
        $since = CarbonImmutable::now()->subMinutes(self::LOCK_MINUTES);
        $lastSuccess = DB::table('login_history')
            ->where('email_tried', $email)->where('success', true)
            ->max('created_at');

        $failures = DB::table('login_history')
            ->where('email_tried', $email)
            ->where('success', false)
            ->where('failure_reason', self::REASON_INVALID)
            ->where('created_at', '>', $since)
            ->when($lastSuccess, fn ($q) => $q->where('created_at', '>', $lastSuccess))
            ->orderByDesc('created_at')
            ->limit(self::MAX_FAILURES)
            ->pluck('created_at');

        if ($failures->count() < self::MAX_FAILURES) {
            return null;
        }

        return CarbonImmutable::parse((string) $failures->first())->addMinutes(self::LOCK_MINUTES);
    }

    public function record(string $email, ?int $userId, bool $success, ?string $reason, ?string $ip, ?string $userAgent): void
    {
        DB::table('login_history')->insert([
            'user_id' => $userId,
            'email_tried' => $email,
            'success' => $success,
            'failure_reason' => $reason,
            'ip_address' => $ip,
            'user_agent' => $userAgent === null ? null : mb_substr($userAgent, 0, 500),
        ]);
    }
}
