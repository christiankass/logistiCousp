<?php

namespace App\Modules\Core\Http\Controllers;

use App\Modules\Core\Admin\InactiveAccountSuspender;
use App\Modules\Core\Auth\LoginGuard;
use App\Modules\Core\Exceptions\ApiProblem;
use App\Modules\Core\Models\User;
use App\Modules\Core\Support\UserProfile;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;

/**
 * POST /auth/login, /auth/logout et /auth/password (US-101, docs/06-api.md §6.1).
 *
 * La connexion renvoie un jeton Sanctum valable 12 h, à envoyer ensuite en
 * « Authorization: Bearer … ». Le second facteur TOTP (US-102) viendra
 * s'insérer entre la vérification du mot de passe et la remise du jeton.
 */
class AuthController
{
    public const TOKEN_HOURS = 12;

    /** Empreinte factice : même durée de vérification pour une adresse inconnue. */
    private const DUMMY_HASH = '$argon2id$v=19$m=65536,t=4,p=1$dEJFTGhTVW9HNndmcS96Zg$IoU0Ezv1ruwrlXA9t44MBcFKB5+/oAo4t7g6HULZ0tI';

    public function __construct(private readonly LoginGuard $guard) {}

    public function login(Request $request, UserProfile $profile): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'email', 'max:254'],
            'password' => ['required', 'string', 'max:1000'],
            'device_name' => ['sometimes', 'nullable', 'string', 'max:100'],
        ]);
        $email = mb_strtolower(trim($data['email']));
        $ip = $request->ip();
        $agent = $request->userAgent();

        $lockedUntil = $this->guard->lockedUntil($email);
        if ($lockedUntil !== null) {
            $this->guard->record($email, null, false, LoginGuard::REASON_LOCKED, $ip, $agent);
            $seconds = max(1, (int) ceil(CarbonImmutable::now()->diffInSeconds($lockedUntil, true)));
            throw new ApiProblem(LoginGuard::REASON_LOCKED, 429,
                detailParams: ['minutes' => (int) ceil($seconds / 60)],
                extra: ['retry_after' => $seconds],
                headers: ['Retry-After' => (string) $seconds],
            );
        }

        /** @var User|null $user */
        $user = User::query()->where('email', $email)->first();
        $valid = Hash::check($data['password'], $user !== null ? $user->password_hash : self::DUMMY_HASH);

        if ($user === null || ! $valid) {
            $this->guard->record($email, $user?->id, false, LoginGuard::REASON_INVALID, $ip, $agent);
            throw new ApiProblem(LoginGuard::REASON_INVALID, 401);
        }

        if ($user->status !== 'ACTIF') {
            $this->guard->record($email, $user->id, false, LoginGuard::REASON_INACTIVE, $ip, $agent);
            // RG-05 : message dédié quand la suspension vient de l'inactivité.
            if ($user->status === 'SUSPENDU' && $user->status_reason === InactiveAccountSuspender::REASON) {
                throw new ApiProblem('COMPTE_SUSPENDU_INACTIVITE', 403,
                    detailParams: ['days' => (int) config('sigls.accounts.inactivity_days', 90)]);
            }
            throw new ApiProblem(LoginGuard::REASON_INACTIVE, 403);
        }

        if (Hash::needsRehash($user->password_hash)) {
            $user->forceFill(['password_hash' => Hash::make($data['password'])]);
        }
        $user->forceFill(['last_login_at' => now()])->save();
        $this->guard->record($email, $user->id, true, null, $ip, $agent);

        $expiresAt = now()->addHours(self::TOKEN_HOURS);
        $token = $user->createToken($data['device_name'] ?? 'pwa', ['*'], $expiresAt);

        return response()->json([
            'token' => $token->plainTextToken,
            'token_type' => 'Bearer',
            'expires_at' => $expiresAt->toIso8601ZuluString(),
            'user' => $profile->of($user),
        ]);
    }

    /**
     * POST /auth/password : l'utilisateur connecté change son mot de passe.
     * Obligatoire à la première connexion et après une réinitialisation par
     * un administrateur (must_change_password) : tant que ce n'est pas fait,
     * EnsurePasswordChanged refuse les autres routes. Les autres jetons du
     * compte sont révoqués ; celui de la requête reste valable.
     */
    public function changePassword(Request $request, UserProfile $profile): JsonResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'string', 'max:1000'],
            'password' => ['required', 'string', 'max:200', 'confirmed', Password::min(12)->letters()->numbers()],
        ]);
        /** @var User $user */
        $user = $request->user();

        if (! Hash::check($data['current_password'], $user->password_hash)) {
            throw $this->passwordRule('current_password', 'MOT_DE_PASSE_ACTUEL_INCORRECT');
        }
        if (Hash::check($data['password'], $user->password_hash)) {
            throw $this->passwordRule('password', 'MOT_DE_PASSE_IDENTIQUE');
        }

        DB::transaction(function () use ($user, $data) {
            $user->forceFill([
                'password_hash' => Hash::make($data['password']),
                'password_changed_at' => now(),
                'must_change_password' => false,
            ])->save();
            // Jeton courant gardé (null pour un jeton transitoire, ex. Sanctum::actingAs).
            $currentId = data_get($user->currentAccessToken(), 'id');
            $user->tokens()
                ->when($currentId !== null, fn ($q) => $q->where('id', '<>', $currentId))
                ->delete();
        });

        return response()->json(['data' => $profile->of($user->refresh())]);
    }

    public function logout(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        // Authentification par jeton uniquement (pas de session) : on révoque celui-ci.
        $user->currentAccessToken()->delete();

        return response()->noContent();
    }

    private function passwordRule(string $field, string $code): ApiProblem
    {
        return new ApiProblem('REGLE_METIER', 422, [], [[
            'field' => $field, 'code' => $code, 'message' => __("app.users.{$code}"),
        ]]);
    }
}
