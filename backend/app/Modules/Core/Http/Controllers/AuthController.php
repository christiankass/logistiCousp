<?php

namespace App\Modules\Core\Http\Controllers;

use App\Modules\Core\Auth\LoginGuard;
use App\Modules\Core\Exceptions\ApiProblem;
use App\Modules\Core\Models\User;
use App\Modules\Core\Support\UserProfile;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * POST /auth/login et /auth/logout (US-101, docs/06-api.md §6.1).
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
        $valid = Hash::check($data['password'], $user?->password_hash ?? self::DUMMY_HASH);

        if ($user === null || ! $valid) {
            $this->guard->record($email, $user?->id, false, LoginGuard::REASON_INVALID, $ip, $agent);
            throw new ApiProblem(LoginGuard::REASON_INVALID, 401);
        }

        if ($user->status !== 'ACTIF') {
            $this->guard->record($email, $user->id, false, LoginGuard::REASON_INACTIVE, $ip, $agent);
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

    public function logout(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        $token = $user->currentAccessToken();
        if ($token instanceof PersonalAccessToken) {
            $token->delete();
        }

        return response()->noContent();
    }
}
