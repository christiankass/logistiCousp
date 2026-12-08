<?php

namespace App\Modules\ItAssets\Support;

use App\Modules\Core\Exceptions\ApiProblem;
use App\Modules\Core\Support\ScopeAccess;

/**
 * Qui voit et qui agit dans le module Parc informatique (RG-01).
 *
 * - Matériel : it.read sur le site de l'équipement pour le consulter,
 *   it.manage pour l'enregistrer, le modifier, l'attribuer ou le reprendre.
 * - Licences et contrats : it.read / it.manage sur l'organisation.
 * - Le module doit être actif dans l'organisation (et le Patrimoine aussi,
 *   contrôle fait à l'activation des modules).
 */
class ItAccess
{
    public const MODULE = 'INF';

    public function __construct(public readonly ScopeAccess $scopes) {}

    /** @return list<int> */
    public function siteIds(int $userId, string $capability): array
    {
        return $this->scopes->siteIds($userId, $capability, self::MODULE);
    }

    /** @return list<int> */
    public function orgIds(int $userId, string $capability): array
    {
        return $this->scopes->orgIds($userId, $capability, self::MODULE);
    }

    public function canOnSite(int $userId, int $siteId, string $capability): bool
    {
        return in_array($siteId, $this->siteIds($userId, $capability), true);
    }

    public function canOnOrg(int $userId, int $orgId, string $capability): bool
    {
        return in_array($orgId, $this->orgIds($userId, $capability), true);
    }

    public function authorizeSite(int $userId, int $siteId, string $capability): void
    {
        $this->scopes->authorizeSite($userId, $siteId, $capability, self::MODULE);
    }

    public function authorizeOrg(int $userId, int $orgId, string $capability): void
    {
        $this->scopes->authorizeOrg($userId, $orgId, $capability, self::MODULE);
    }

    /** Matériel visible (it.read sur son site), sinon 404 : on ne révèle pas son existence. */
    public function authorizeReadSite(int $userId, int $siteId): void
    {
        if (! $this->canOnSite($userId, $siteId, 'it.read')) {
            throw new ApiProblem('INTROUVABLE', 404);
        }
    }

    /** Licence ou contrat visible (it.read sur l'organisation), sinon 404. */
    public function authorizeReadOrg(int $userId, int $orgId): void
    {
        if (! $this->canOnOrg($userId, $orgId, 'it.read')) {
            throw new ApiProblem('INTROUVABLE', 404);
        }
    }

    /** Le module est-il actif dans l'organisation de l'utilisateur (pour « Mon matériel ») ? */
    public function enabledFor(int $orgId): bool
    {
        return $this->scopes->moduleEnabled($orgId, self::MODULE);
    }
}
