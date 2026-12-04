<?php

namespace App\Modules\Emergency\Support;

use App\Modules\Core\Exceptions\ApiProblem;
use App\Modules\Core\Support\ScopeAccess;

/**
 * Droits du module Urgences (RG-01) : les opérations et les expéditions
 * sont gérées au niveau de l'organisation (module URG actif).
 */
class EmergencyAccess
{
    public const MODULE = 'URG';

    public function __construct(public readonly ScopeAccess $scopes) {}

    /** @return list<int> */
    public function orgIds(int $userId, string $capability): array
    {
        return $this->scopes->orgIds($userId, $capability, self::MODULE);
    }

    public function can(int $userId, int $orgId, string $capability): bool
    {
        return in_array($orgId, $this->orgIds($userId, $capability), true);
    }

    public function authorize(int $userId, int $orgId, string $capability): void
    {
        $this->scopes->authorizeOrg($userId, $orgId, $capability, self::MODULE);
    }

    /** Lecture : 404 hors périmètre, pour ne pas révéler l'existence de l'opération. */
    public function authorizeRead(int $userId, int $orgId): void
    {
        if (! $this->can($userId, $orgId, 'emergency.read')) {
            throw new ApiProblem('INTROUVABLE', 404);
        }
    }
}
