<?php

namespace App\Modules\Reference\Http\Controllers;

use App\Modules\Core\Support\Access;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** GET /warehouses : entrepôts visibles, avec ce que l'utilisateur peut y faire. */
class WarehouseController
{
    public function index(Request $request, Access $access): JsonResponse
    {
        $userId = (int) $request->user()?->getAuthIdentifier();
        $readable = $access->warehouseIds($userId, 'stock.read');
        $rights = [];
        foreach (['stock.receive', 'stock.issue', 'stock.reverse'] as $capability) {
            $rights[$capability] = $access->warehouseIds($userId, $capability);
        }

        $rows = DB::table('warehouses as w')
            ->join('sites as s', 's.id', '=', 'w.site_id')
            ->join('provinces as p', 'p.id', '=', 's.province_id')
            ->join('organizations as o', 'o.id', '=', 'w.organization_id')
            ->whereIn('w.id', $readable)
            ->orderBy('o.code')->orderBy('w.code')
            ->get([
                'w.id', 'w.code', 'w.name', 'w.warehouse_type', 'w.is_cold_chain', 'w.is_frozen', 'w.is_active',
                'o.id as organization_id', 'o.code as organization_code',
                's.id as site_id', 's.code as site_code', 's.name as site_name',
                'p.id as province_id', 'p.code as province_code', 'p.name as province_name',
            ]);

        return response()->json(['data' => $rows->map(fn ($w) => [
            'id' => (int) $w->id,
            'code' => $w->code,
            'name' => $w->name,
            'warehouse_type' => $w->warehouse_type,
            'is_cold_chain' => (bool) $w->is_cold_chain,
            'is_frozen' => (bool) $w->is_frozen,
            'is_active' => (bool) $w->is_active,
            'organization' => ['id' => (int) $w->organization_id, 'code' => $w->organization_code],
            'site' => ['id' => (int) $w->site_id, 'code' => $w->site_code, 'name' => $w->site_name],
            'province' => ['id' => (int) $w->province_id, 'code' => $w->province_code, 'name' => $w->province_name],
            'can' => [
                'receive' => in_array((int) $w->id, $rights['stock.receive'], true),
                'issue' => in_array((int) $w->id, $rights['stock.issue'], true),
                'reverse' => in_array((int) $w->id, $rights['stock.reverse'], true),
            ],
        ])->values()]);
    }
}
