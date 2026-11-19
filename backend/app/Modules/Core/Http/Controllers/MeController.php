<?php

namespace App\Modules\Core\Http\Controllers;

use App\Modules\Core\Models\User;
use App\Modules\Core\Support\UserProfile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** GET /me : profil, organisation, rôles × périmètres et modules actifs. */
class MeController
{
    public function __invoke(Request $request, UserProfile $profile): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return response()->json(['data' => $profile->of($user)]);
    }
}
