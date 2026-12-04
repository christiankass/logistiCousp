<?php

namespace App\Modules\Fleet\Support;

use App\Modules\Core\Exceptions\ApiProblem;
use App\Modules\Core\Support\ScopeAccess;
use Illuminate\Support\Facades\DB;

/**
 * Droits du module Parc automobile (RG-01).
 *
 * - Véhicules : fleet.read / fleet.manage sur leur site d'attache.
 * - Chauffeurs : fleet.manage sur l'organisation.
 * - Missions : visibles sur le site de départ (fleet.read), par leur
 *   demandeur et par le chauffeur désigné ; planifiées par mission.plan
 *   sur le site de départ ; démarrées et terminées par le chauffeur
 *   désigné ou par mission.drive sur ce site.
 */
class FleetAccess
{
    public const MODULE = 'FLT';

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

    /** Fiche chauffeur de l'utilisateur (null s'il n'est pas chauffeur). */
    public function driverIdOf(int $userId): ?int
    {
        $id = DB::table('drivers')->where(['user_id' => $userId, 'is_active' => true])->value('id');

        return $id === null ? null : (int) $id;
    }

    public function canReadMission(int $userId, object $mission): bool
    {
        return (int) $mission->requested_by === $userId
            || ($mission->driver_id !== null && (int) $mission->driver_id === $this->driverIdOf($userId))
            || $this->canOnSite($userId, (int) $mission->origin_site_id, 'fleet.read');
    }

    public function canDrive(int $userId, object $mission): bool
    {
        return ($mission->driver_id !== null && (int) $mission->driver_id === $this->driverIdOf($userId))
            || $this->canOnSite($userId, (int) $mission->origin_site_id, 'mission.drive');
    }

    public function authorizeVehicleRead(int $userId, object $vehicle): void
    {
        if (! $this->canOnSite($userId, (int) $vehicle->home_site_id, 'fleet.read')) {
            throw new ApiProblem('INTROUVABLE', 404);
        }
    }
}
