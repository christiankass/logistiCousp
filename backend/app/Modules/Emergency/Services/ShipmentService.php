<?php

namespace App\Modules\Emergency\Services;

use App\Modules\Core\Exceptions\ApiProblem;
use App\Modules\Core\Support\Notifier;
use App\Modules\Emergency\Support\EmergencyAccess;
use Illuminate\Support\Facades\DB;

/**
 * Expéditions vers le terrain : suivi d'un chargement (demande servie,
 * éventuellement transporté par une mission ou un transporteur externe)
 * par événements datés et géolocalisés.
 *
 * PREPAREE → EN_TRANSIT (points de passage) → LIVREE | LIVREE_AVEC_ECART | PERDUE.
 */
class ShipmentService
{
    public const STATUSES = ['PREPAREE', 'EN_TRANSIT', 'LIVREE', 'LIVREE_AVEC_ECART', 'PERDUE'];

    private const NEXT = [
        'PREPAREE' => ['EN_TRANSIT', 'PERDUE'],
        'EN_TRANSIT' => ['EN_TRANSIT', 'LIVREE', 'LIVREE_AVEC_ECART', 'PERDUE'],
    ];

    public function __construct(
        private readonly EmergencyAccess $access,
        private readonly Notifier $notifier,
    ) {}

    /** @param  array{request_id:int, mission_id?:int|null, carrier?:string|null, waybill_number?:string|null}  $input */
    public function create(int $userId, array $input): int
    {
        return DB::transaction(function () use ($userId, $input) {
            $request = DB::table('logistics_requests')->where('id', (int) $input['request_id'])->lockForUpdate()->first();
            if ($request === null || ! $this->access->can($userId, (int) $request->organization_id, 'emergency.read')) {
                throw $this->rule('request_id', 'DEMANDE_INVALIDE');
            }
            $this->access->authorize($userId, (int) $request->organization_id, 'shipment.manage');
            if (! in_array($request->status, ['APPROUVEE', 'EN_PREPARATION', 'EXPEDIEE'], true)) {
                throw $this->rule('request_id', 'DEMANDE_NON_SERVIE');
            }
            $mission = $input['mission_id'] ?? null;
            if ($mission !== null && ! DB::table('missions')->where(['id' => $mission, 'organization_id' => $request->organization_id])
                ->whereIn('status', ['PLANIFIEE', 'EN_COURS'])->exists()) {
                throw $this->rule('mission_id', 'MISSION_INVALIDE');
            }
            if ($mission === null && trim((string) ($input['carrier'] ?? '')) === '') {
                throw $this->rule('carrier', 'TRANSPORT_REQUIS');
            }
            $orgId = (int) $request->organization_id;
            $id = (int) DB::table('shipments')->insertGetId([
                'organization_id' => $orgId,
                'number' => DB::selectOne('SELECT sigls.next_document_number(?, ?) AS n', [$orgId, 'EXP'])->n,
                'request_id' => $request->id, 'mission_id' => $mission,
                'carrier' => $this->text($input['carrier'] ?? null), 'waybill_number' => $this->text($input['waybill_number'] ?? null),
                'created_by' => $userId,
            ]);
            DB::table('shipment_events')->insert(['shipment_id' => $id, 'status' => 'PREPAREE', 'recorded_by' => $userId]);

            return $id;
        });
    }

    /**
     * Événement de suivi : départ, point de passage, livraison (avec le nom
     * du réceptionnaire) ou perte (motif obligatoire).
     *
     * @param  array{status:string, location?:string|null, latitude?:float|null, longitude?:float|null, note?:string|null, received_by_name?:string|null}  $input
     */
    public function event(int $userId, int $id, array $input): void
    {
        DB::transaction(function () use ($userId, $id, $input) {
            $shipment = $this->lockVisible($userId, $id);
            $this->access->authorize($userId, (int) $shipment->organization_id, 'shipment.track');
            $to = $input['status'];
            if (! in_array($to, self::NEXT[$shipment->status] ?? [], true)) {
                throw new ApiProblem('ETAT_INVALIDE', 409, [], [[
                    'field' => 'status', 'code' => 'ETAT_INVALIDE', 'message' => __('emergency.state.shipment_'.strtolower($shipment->status)),
                ]]);
            }
            $note = $this->text($input['note'] ?? null);
            $receiver = $this->text($input['received_by_name'] ?? null);
            if (in_array($to, ['LIVREE', 'LIVREE_AVEC_ECART'], true) && $receiver === null) {
                throw $this->rule('received_by_name', 'RECEPTIONNAIRE_REQUIS');
            }
            if (in_array($to, ['LIVREE_AVEC_ECART', 'PERDUE'], true) && $note === null) {
                throw $this->rule('note', 'MOTIF_REQUIS');
            }
            DB::table('shipment_events')->insert([
                'shipment_id' => $id, 'status' => $to, 'location' => $this->text($input['location'] ?? null),
                'latitude' => $input['latitude'] ?? null, 'longitude' => $input['longitude'] ?? null, 'note' => $note, 'recorded_by' => $userId,
            ]);
            $changes = ['status' => $to];
            if ($to === 'EN_TRANSIT' && $shipment->dispatched_at === null) {
                $changes['dispatched_at'] = now();
            }
            if (in_array($to, ['LIVREE', 'LIVREE_AVEC_ECART'], true)) {
                $changes += ['delivered_at' => now(), 'received_by_name' => $receiver];
                $requester = DB::table('logistics_requests')->where('id', $shipment->request_id)->value('requester_id');
                if ($requester !== null) {
                    $this->notifier->send([(int) $requester], 'URGENCE', 'shipment.delivered', [
                        'number' => $shipment->number, 'status' => __("emergency.shipment_status.{$to}"), 'receiver' => $receiver,
                    ], "/shipments/{$id}", $to === 'LIVREE' ? 'INFO' : 'ATTENTION');
                }
            }
            DB::table('shipments')->where('id', $id)->update($changes);
        });
    }

    public function lockVisible(int $userId, int $id): object
    {
        $shipment = DB::table('shipments')->where('id', $id)->lockForUpdate()->first();
        if ($shipment === null || ! $this->access->can($userId, (int) $shipment->organization_id, 'emergency.read')) {
            throw new ApiProblem('INTROUVABLE', 404);
        }

        return $shipment;
    }

    private function rule(string $field, string $code): ApiProblem
    {
        return new ApiProblem('REGLE_METIER', 422, [], [[
            'field' => $field, 'code' => $code, 'message' => __("emergency.rules.{$code}"),
        ]]);
    }

    private function text(mixed $value): ?string
    {
        $value = trim((string) ($value ?? ''));

        return $value === '' ? null : $value;
    }
}
