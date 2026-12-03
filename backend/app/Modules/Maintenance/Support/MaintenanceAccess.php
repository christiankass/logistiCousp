<?php

namespace App\Modules\Maintenance\Support;

use App\Modules\Core\Exceptions\ApiProblem;
use App\Modules\Core\Support\ScopeAccess;
use Illuminate\Support\Facades\DB;

/**
 * Droits du module Maintenance (RG-01).
 *
 * Un ticket ou un plan suit le site de son bien : site de l'équipement ou
 * site d'attache du véhicule. Le ticket est aussi visible de son auteur et
 * du technicien affecté.
 */
class MaintenanceAccess
{
    public const MODULE = 'MNT';

    public function __construct(public readonly ScopeAccess $scopes) {}

    /** @return list<int> */
    public function siteIds(int $userId, string $capability): array
    {
        return $this->scopes->siteIds($userId, $capability, self::MODULE);
    }

    public function canOnSite(int $userId, int $siteId, string $capability): bool
    {
        return in_array($siteId, $this->siteIds($userId, $capability), true);
    }

    public function authorizeSite(int $userId, int $siteId, string $capability): void
    {
        $this->scopes->authorizeSite($userId, $siteId, $capability, self::MODULE);
    }

    /** Site du bien d'un ticket ou d'un plan (équipement ou véhicule). */
    public function siteOf(object $row): int
    {
        if ($row->asset_id !== null) {
            return (int) DB::table('assets')->where('id', $row->asset_id)->value('site_id');
        }

        return (int) DB::table('vehicles')->where('id', $row->vehicle_id)->value('home_site_id');
    }

    public function canRead(int $userId, object $ticket): bool
    {
        return (int) $ticket->reported_by === $userId
            || ($ticket->technician_id !== null && (int) $ticket->technician_id === $userId)
            || $this->canOnSite($userId, $this->siteOf($ticket), 'maintenance.read');
    }

    /** Le technicien affecté, ou un détenteur de maintenance.manage sur le site. */
    public function canWork(int $userId, object $ticket): bool
    {
        return ($ticket->technician_id !== null && (int) $ticket->technician_id === $userId)
            || $this->canOnSite($userId, $this->siteOf($ticket), 'maintenance.manage');
    }

    public function authorizeWork(int $userId, object $ticket): void
    {
        if (! $this->canWork($userId, $ticket)) {
            throw ApiProblem::forbidden();
        }
    }
}
