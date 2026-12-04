<?php

namespace Tests\Feature\Emergency;

use App\Modules\Core\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Requests\RequestTestCase;

/**
 * Base des tests Urgences : module URG actif au COUSP seulement, une
 * cellule des opérations, un coordonnateur, un demandeur, un circuit
 * ordinaire (responsable logistique) et le circuit court d'urgence
 * (coordonnateur seul, RG-50), 100 paires de gants à l'entrepôt du COUSP.
 * $this->outsider est le responsable logistique du COUSP.
 */
abstract class EmergencyTestCase extends RequestTestCase
{
    protected User $coordinator;

    protected User $field;

    protected int $ops;

    protected int $province;

    protected function setUp(): void
    {
        parent::setUp();
        DB::statement('RESET ROLE');
        DB::table('organization_modules')->insert(['organization_id' => $this->cousp, 'module_code' => 'URG']);
        $site = (int) DB::table('warehouses')->where('id', $this->whCousp)->value('site_id');
        $this->ops = (int) DB::table('departments')->insertGetId([
            'organization_id' => $this->cousp, 'site_id' => $site, 'code' => 'OPS', 'name' => 'Cellule des opérations',
        ]);
        $this->workflow($this->cousp, [['RESP_LOG', 'ORGANISATION']]);
        $this->workflow($this->cousp, [['COORD_COUSP', 'ORGANISATION']], emergency: true);
        $this->coordinator = $this->userWith('coord@example.org', 'COORD_COUSP', 'ORGANISATION', $this->cousp, $this->cousp);
        $this->field = $this->userWith('terrain@example.org', 'DEMANDEUR', 'DIRECTION', $this->ops, $this->cousp);
        $this->stock($this->whCousp, $this->gloves, 'SANS-LOT', null, 100);
        $this->province = (int) (DB::table('provinces')->where('code', 'KN')->value('id')
            ?? DB::table('provinces')->insertGetId(['code' => 'KN', 'name' => 'Kinshasa']));
        DB::statement('SET ROLE '.config('sigls.database.app_role'));
    }

    protected function openOperation(string $status = 'ACTIVE'): int
    {
        return (int) $this->as($this->coordinator)->postIdempotent('/api/v1/emergencies', [
            'name' => 'Riposte choléra Kinshasa', 'hazard' => 'CHOLERA', 'province_id' => $this->province, 'status' => $status,
            'zone_description' => 'Zones de santé de Limete et Masina',
        ])->assertCreated()->json('data.id');
    }

    /** Demande ordinaire du terrain approuvée par la logistique : réserve les gants. */
    protected function approvedOrdinaryRequest(float $gloves): int
    {
        $id = (int) $this->as($this->field)->postIdempotent('/api/v1/requests', [
            'department_id' => $this->ops, 'preferred_warehouse_id' => $this->whCousp,
            'items' => [['product_id' => $this->gloves, 'qty_requested' => $gloves]], 'submit' => true,
        ])->assertCreated()->json('data.id');
        $this->as($this->outsider)->decide($id, ['decision' => 'APPROUVE'])->assertOk()->assertJsonPath('data.status', 'APPROUVEE');

        return $id;
    }

    protected function mobilize(int $op, float $gloves): TestResponse
    {
        return $this->postIdempotent("/api/v1/emergencies/{$op}/mobilize", [
            'department_id' => $this->ops, 'preferred_warehouse_id' => $this->whCousp,
            'items' => [['product_id' => $this->gloves, 'qty_requested' => $gloves]],
        ]);
    }

    /** @return list<object> */
    protected function notificationsOf(User $user): array
    {
        return $this->owner(fn () => DB::table('notifications')->where('user_id', $user->id)->orderBy('id')->get()->all());
    }
}
