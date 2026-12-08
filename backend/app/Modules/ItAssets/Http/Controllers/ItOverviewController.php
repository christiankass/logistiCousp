<?php

namespace App\Modules\ItAssets\Http\Controllers;

use App\Modules\Core\Exceptions\ApiProblem;
use App\Modules\ItAssets\Support\ItAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Vue d'ensemble du parc (matériel par type et par état, pannes en cours,
 * licences, contrats et garanties à renouveler) et « Mon matériel » de
 * chaque agent.
 */
class ItOverviewController
{
    use ItResponses;

    public function __construct(private readonly ItAccess $access) {}

    /** GET /it/overview */
    public function overview(Request $request): JsonResponse
    {
        $userId = $this->userId($request);
        $sites = $this->access->siteIds($userId, 'it.read');
        $orgs = $this->access->orgIds($userId, 'it.read');
        if ($sites === [] || $orgs === []) {
            throw ApiProblem::forbidden();
        }
        $today = now()->toDateString();
        $horizon = now()->addDays($this->alertDays())->toDateString();

        $equipment = DB::table('it_assets as i')->join('assets as a', 'a.id', '=', 'i.asset_id')
            ->whereIn('a.site_id', $sites)->where('a.status', '<>', 'REFORME');
        $byType = (clone $equipment)->groupBy('i.it_type')->orderBy('i.it_type')->selectRaw('i.it_type, count(*) AS n')->get()
            ->map(fn ($r) => ['it_type' => $r->it_type, 'count' => (int) $r->n])->values();
        $byStatus = (clone $equipment)->groupBy('a.status')->selectRaw('a.status, count(*) AS n')->pluck('n', 'a.status')
            ->map(fn ($n) => (int) $n);

        $tickets = DB::table('maintenance_tickets as t')->join('it_assets as i', 'i.asset_id', '=', 't.asset_id')
            ->join('assets as a', 'a.id', '=', 't.asset_id')
            ->whereIn('a.site_id', $sites)->whereNotIn('t.status', ['VALIDE', 'ANNULE'])
            ->orderByRaw("CASE t.priority WHEN 'CRITIQUE' THEN 1 WHEN 'HAUTE' THEN 2 WHEN 'NORMALE' THEN 3 ELSE 4 END")->orderBy('t.created_at')
            ->limit(10)->get(['t.id', 't.number', 't.status', 't.priority', 't.description', 'a.id as asset_id', 'a.inventory_number', 'i.hostname', 'a.designation'])
            ->map(fn ($t) => ['id' => (int) $t->id, 'number' => $t->number, 'status' => $t->status, 'priority' => $t->priority,
                'description' => $t->description, 'asset' => ['id' => (int) $t->asset_id, 'inventory_number' => $t->inventory_number,
                    'designation' => $t->designation, 'hostname' => $t->hostname]])->values();
        $openTickets = DB::table('maintenance_tickets as t')->join('it_assets as i', 'i.asset_id', '=', 't.asset_id')
            ->join('assets as a', 'a.id', '=', 't.asset_id')->whereIn('a.site_id', $sites)->whereNotIn('t.status', ['VALIDE', 'ANNULE'])->count();

        $renewals = collect()
            ->concat(DB::table('software_licenses')->whereIn('organization_id', $orgs)->where('is_active', true)
                ->whereNotNull('valid_to')->where('valid_to', '<=', $horizon)->get(['id', 'number', 'name', 'valid_to'])
                ->map(fn ($l) => ['kind' => 'license', 'id' => (int) $l->id, 'number' => $l->number, 'label' => $l->name, 'date' => $l->valid_to]))
            ->concat(DB::table('it_contracts')->whereIn('organization_id', $orgs)->where('is_active', true)
                ->where('end_date', '<=', $horizon)->get(['id', 'number', 'title', 'end_date', 'contract_type'])
                ->map(fn ($c) => ['kind' => 'contract', 'id' => (int) $c->id, 'number' => $c->number, 'label' => $c->title, 'date' => $c->end_date]))
            ->concat((clone $equipment)->whereNotNull('a.warranty_end')->whereBetween('a.warranty_end', [$today, $horizon])
                ->get(['a.id', 'a.inventory_number', 'a.designation', 'a.warranty_end'])
                ->map(fn ($a) => ['kind' => 'warranty', 'id' => (int) $a->id, 'number' => $a->inventory_number, 'label' => $a->designation, 'date' => $a->warranty_end]))
            ->sortBy('date')->values()
            ->map(fn ($r) => $r + ['expiry' => $this->expiry($r['date'])]);

        $activeLicenses = DB::table('software_licenses')->whereIn('organization_id', $orgs)->where('is_active', true);
        $seatsUsed = DB::table('license_assignments as la')->join('software_licenses as l', 'l.id', '=', 'la.license_id')
            ->whereIn('l.organization_id', $orgs)->where('l.is_active', true)->whereNull('la.released_at')->count();

        return response()->json(['data' => [
            'equipment' => [
                'total' => (int) $byStatus->sum(),
                'by_type' => $byType,
                'by_status' => $byStatus,
                'workstations' => (int) $byType->whereIn('it_type', config('sigls.it.workstation_types'))->sum('count'),
                'infrastructure' => (int) $byType->whereIn('it_type', config('sigls.it.infrastructure_types'))->sum('count'),
            ],
            'open_tickets' => $openTickets,
            'tickets' => $tickets,
            'licenses' => ['active' => (clone $activeLicenses)->count(), 'seats' => (int) (clone $activeLicenses)->sum('seats'), 'seats_used' => $seatsUsed],
            'contracts_active' => DB::table('it_contracts')->whereIn('organization_id', $orgs)->where('is_active', true)->where('end_date', '>=', $today)->count(),
            'renewals' => $renewals,
            'alert_days' => $this->alertDays(),
            'can' => ['manage' => $this->access->siteIds($userId, 'it.manage') !== []],
        ]]);
    }

    /** GET /it/mine : matériel attribué à l'agent connecté et ses licences. */
    public function mine(Request $request): JsonResponse
    {
        $userId = $this->userId($request);
        $orgId = (int) DB::table('users')->where('id', $userId)->value('organization_id');
        if (! $this->access->enabledFor($orgId)) {
            throw ApiProblem::forbidden('MODULE_INACTIF');
        }
        $equipment = $this->equipmentQuery()->where('aa.assignee_user_id', $userId)->orderBy('a.inventory_number')->get();
        $assetIds = $equipment->pluck('id')->map(fn ($v) => (int) $v)->all();
        $licenses = DB::table('license_assignments as la')->join('software_licenses as l', 'l.id', '=', 'la.license_id')
            ->leftJoin('assets as a', 'a.id', '=', 'la.asset_id')
            ->whereNull('la.released_at')
            ->where(fn ($w) => $w->where('la.user_id', $userId)->orWhereIn('la.asset_id', $assetIds))
            ->orderBy('l.name')->get(['l.id', 'l.name', 'l.version', 'l.publisher', 'l.valid_to', 'a.inventory_number'])
            ->map(fn ($l) => ['id' => (int) $l->id, 'name' => $l->name, 'version' => $l->version, 'publisher' => $l->publisher,
                'valid_to' => $l->valid_to, 'expiry' => $this->expiry($l->valid_to), 'on_equipment' => $l->inventory_number])->values();

        return response()->json(['data' => [
            'equipment' => $equipment->map(fn ($r) => $this->equipmentSummary($r))->values(),
            'licenses' => $licenses,
            'can' => ['report' => $this->access->scopes->moduleEnabled($orgId, 'MNT')],
        ]]);
    }
}
