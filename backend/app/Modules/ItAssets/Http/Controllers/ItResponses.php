<?php

namespace App\Modules\ItAssets\Http\Controllers;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Requêtes et formats communs aux contrôleurs du Parc informatique. */
trait ItResponses
{
    /** Matériel informatique : équipement du patrimoine + fiche technique + attribution en cours. */
    private function equipmentQuery(): Builder
    {
        $locale = app()->getLocale();

        return DB::table('it_assets as i')
            ->join('assets as a', 'a.id', '=', 'i.asset_id')
            ->join('sites as s', 's.id', '=', 'a.site_id')
            ->join('categories as c', 'c.id', '=', 'a.category_id')
            ->join('organizations as o', 'o.id', '=', 'a.organization_id')
            ->leftJoin('departments as d', 'd.id', '=', 'a.department_id')
            ->leftJoin('asset_assignments as aa', fn ($j) => $j->on('aa.asset_id', '=', 'a.id')->whereNull('aa.returned_at'))
            ->leftJoin('users as au', 'au.id', '=', 'aa.assignee_user_id')
            ->leftJoin('departments as ad', 'ad.id', '=', 'aa.department_id')
            ->select('a.*')
            ->addSelect('i.it_type', 'i.hostname', 'i.operating_system', 'i.processor', 'i.ram_gb', 'i.storage_gb', 'i.rack_location',
                'i.criticality', 'i.purchase_order_id', 'i.notes')
            ->selectRaw('host(i.ip_address) AS ip_address, i.mac_address::text AS mac_address')
            ->addSelect('s.code as site_code', 's.name as site_name', 'c.code as category_code', 'o.code as org_code',
                'd.code as dept_code', 'd.name as dept_name', 'au.full_name as assignee_name', 'ad.name as assignee_dept_name')
            ->selectRaw('sigls.label(c.name, ?) AS category_name', [$locale]);
    }

    /** @return array<string, mixed> */
    private function equipmentSummary(object $r): array
    {
        return [
            'id' => (int) $r->id,
            'inventory_number' => $r->inventory_number,
            'designation' => $r->designation,
            'brand' => $r->brand,
            'model' => $r->model,
            'serial_number' => $r->serial_number,
            'status' => $r->status,
            'condition' => $r->condition,
            'it_type' => $r->it_type,
            'hostname' => $r->hostname,
            'ip_address' => $r->ip_address,
            'operating_system' => $r->operating_system,
            'criticality' => $r->criticality,
            'warranty_end' => $r->warranty_end,
            'organization' => ['id' => (int) $r->organization_id, 'code' => $r->org_code],
            'site' => ['id' => (int) $r->site_id, 'code' => $r->site_code, 'name' => $r->site_name],
            'location_detail' => $r->location_detail,
            'assigned_to' => $r->assignee_name ?? $r->assignee_dept_name,
        ];
    }

    private function alertDays(): int
    {
        return max(1, (int) config('sigls.it.expiry_alert_days', 60));
    }

    /** Échéance d'une licence, d'un contrat ou d'une garantie : expired, soon ou ok. */
    private function expiry(?string $date): ?string
    {
        if ($date === null) {
            return null;
        }
        $today = now()->toDateString();

        return match (true) {
            $date < $today => 'expired',
            $date <= now()->addDays($this->alertDays())->toDateString() => 'soon',
            default => 'ok',
        };
    }

    private function iso(?string $value): ?string
    {
        return $value === null ? null : CarbonImmutable::parse($value)->utc()->toIso8601ZuluString();
    }

    private function userId(Request $request): int
    {
        return (int) $request->user()?->getAuthIdentifier();
    }
}
