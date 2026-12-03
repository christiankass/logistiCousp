<?php

namespace App\Modules\Assets\Support;

use App\Modules\Core\Exceptions\ApiProblem;
use App\Modules\Core\Support\ScopeAccess;

/**
 * Qui voit et qui agit dans le module Patrimoine (RG-01, RG-02, RG-41).
 *
 * - Lecture : asset.read sur le site de l'équipement (module PAT actif).
 * - Enregistrement, modification, affectation, retour, transfert :
 *   asset.manage sur le site de l'équipement (et sur le site d'arrivée).
 * - Proposition de réforme : asset.dispose sur le site.
 * - Approbation de la réforme : asset.dispose.approve sur l'organisation,
 *   jamais par l'auteur de la proposition.
 */
class AssetAccess
{
    public const MODULE = 'PAT';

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

    public function authorizeSite(int $userId, int $siteId, string $capability): void
    {
        $this->scopes->authorizeSite($userId, $siteId, $capability, self::MODULE);
    }

    public function authorizeOrg(int $userId, int $orgId, string $capability): void
    {
        $this->scopes->authorizeOrg($userId, $orgId, $capability, self::MODULE);
    }

    /** Équipement visible, sinon 404 : on ne révèle pas son existence. */
    public function authorizeRead(int $userId, object $asset): void
    {
        if (! $this->canOnSite($userId, (int) $asset->site_id, 'asset.read')) {
            throw new ApiProblem('INTROUVABLE', 404);
        }
    }
}
