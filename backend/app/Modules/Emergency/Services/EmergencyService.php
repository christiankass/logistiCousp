<?php

namespace App\Modules\Emergency\Services;

use App\Modules\Core\Exceptions\ApiProblem;
use App\Modules\Core\Support\Notifier;
use App\Modules\Emergency\Support\EmergencyAccess;
use App\Modules\Requests\Services\RequestService;
use App\Modules\Stock\Services\StockService;
use Illuminate\Support\Facades\DB;

/**
 * Opérations d'urgence du COUSP : ouverture, besoins, équipes déployées,
 * mobilisation du stock par des demandes rattachées (circuit court,
 * RG-50), préemption des réservations ordinaires (RG-50) et clôture avec
 * bilan (RG-51).
 *
 * PREPARATION → ACTIVE ⇄ DESESCALADE → CLOTUREE.
 */
class EmergencyService
{
    public const STATUSES = ['PREPARATION', 'ACTIVE', 'DESESCALADE', 'CLOTUREE'];

    public const OPEN = ['PREPARATION', 'ACTIVE', 'DESESCALADE'];

    private const TRANSITIONS = [
        'PREPARATION' => ['ACTIVE', 'CLOTUREE'],
        'ACTIVE' => ['DESESCALADE', 'CLOTUREE'],
        'DESESCALADE' => ['ACTIVE', 'CLOTUREE'],
    ];

    public function __construct(
        private readonly EmergencyAccess $access,
        private readonly RequestService $requests,
        private readonly StockService $stock,
        private readonly Notifier $notifier,
    ) {}

    /**
     * @param  array{organization_id?:int|null, name:string, hazard:string, province_id:int, zone_description?:string|null, status?:string, coordinator_id?:int|null}  $input
     */
    public function open(int $userId, array $input): int
    {
        return DB::transaction(function () use ($userId, $input) {
            $orgs = $this->access->orgIds($userId, 'emergency.manage');
            $orgId = isset($input['organization_id']) ? (int) $input['organization_id'] : (count($orgs) === 1 ? $orgs[0] : 0);
            if ($orgId === 0) {
                throw $orgs === [] ? ApiProblem::forbidden() : $this->rule('organization_id', 'ORGANISATION_REQUISE');
            }
            $this->access->authorize($userId, $orgId, 'emergency.manage');
            $province = DB::table('provinces')->where('id', (int) $input['province_id'])->first();
            if ($province === null) {
                throw $this->rule('province_id', 'PROVINCE_INVALIDE');
            }
            $coordinator = (int) ($input['coordinator_id'] ?? $userId);
            if ($coordinator !== $userId && ! $this->access->can($coordinator, $orgId, 'emergency.manage')) {
                throw $this->rule('coordinator_id', 'COORDONNATEUR_INVALIDE');
            }
            $status = $input['status'] ?? 'ACTIVE';
            $code = $this->code($input['hazard'], (string) $province->code);

            $id = (int) DB::table('emergency_operations')->insertGetId([
                'organization_id' => $orgId, 'code' => $code, 'name' => trim($input['name']), 'hazard' => $input['hazard'],
                'province_id' => $province->id, 'zone_description' => $this->text($input['zone_description'] ?? null),
                'status' => $status, 'coordinator_id' => $coordinator,
            ]);

            $recipients = array_diff($this->notifier->usersWithRoles($orgId, ['COORD_COUSP', 'RESP_LOG', 'AGENT_LOG', 'GEST_STOCK', 'RESP_ENTREPOT', 'DG']), [$userId]);
            $this->notifier->send($recipients, 'URGENCE', 'emergency.opened', [
                'code' => $code, 'name' => trim($input['name']), 'hazard' => __("emergency.hazard.{$input['hazard']}"), 'province' => $province->name,
            ], "/emergencies/{$id}", 'CRITIQUE', "emergency.opened.{$id}");

            return $id;
        });
    }

    /** @param  array{name?:string, zone_description?:string|null, coordinator_id?:int}  $input */
    public function update(int $userId, int $id, array $input): void
    {
        DB::transaction(function () use ($userId, $id, $input) {
            $op = $this->lockOpen($userId, $id, 'emergency.manage');
            $changes = [];
            if (isset($input['name'])) {
                $changes['name'] = trim($input['name']);
            }
            if (array_key_exists('zone_description', $input)) {
                $changes['zone_description'] = $this->text($input['zone_description']);
            }
            if (isset($input['coordinator_id'])) {
                if (! $this->access->can((int) $input['coordinator_id'], (int) $op->organization_id, 'emergency.manage')) {
                    throw $this->rule('coordinator_id', 'COORDONNATEUR_INVALIDE');
                }
                $changes['coordinator_id'] = (int) $input['coordinator_id'];
            }
            if ($changes !== []) {
                DB::table('emergency_operations')->where('id', $id)->update($changes);
            }
        });
    }

    /** Changement de phase ; la clôture exige un bilan et libère le stock retenu. */
    public function transition(int $userId, int $id, string $to, ?string $notes): void
    {
        DB::transaction(function () use ($userId, $id, $to, $notes) {
            $op = $this->lockOpen($userId, $id, 'emergency.manage');
            if (! in_array($to, self::TRANSITIONS[$op->status] ?? [], true)) {
                throw $this->invalidState('transition');
            }
            $changes = ['status' => $to];
            if ($to === 'CLOTUREE') {
                $notes = trim((string) $notes);
                if (mb_strlen($notes) < 10) {
                    throw $this->rule('closing_notes', 'BILAN_REQUIS');
                }
                $changes += ['closing_notes' => $notes, 'ended_at' => now()];
                $holds = DB::table('stock_reservations')->where(['emergency_operation_id' => $id, 'status' => 'ACTIVE'])
                    ->whereNull('request_item_id')->orderBy('balance_id')->pluck('id');
                foreach ($holds as $hold) {
                    DB::table('stock_reservations')->where('id', $hold)->update(['status' => 'LIBEREE']);
                }
            }
            DB::table('emergency_operations')->where('id', $id)->update($changes);
        });
    }

    /** Besoin évalué pour un produit (remplace l'évaluation précédente). */
    public function saveNeed(int $userId, int $id, int $productId, float|int|string $quantity): void
    {
        DB::transaction(function () use ($userId, $id, $productId, $quantity) {
            $this->lockOpen($userId, $id, 'emergency.contribute');
            if (! DB::table('products')->where(['id' => $productId, 'is_active' => true])->exists()) {
                throw $this->rule('product_id', 'PRODUIT_INVALIDE');
            }
            $existing = DB::table('emergency_needs')->where(['operation_id' => $id, 'product_id' => $productId])->value('id');
            $row = ['qty_needed' => $quantity, 'assessed_by' => $userId, 'assessed_at' => now()];
            if ($existing !== null) {
                DB::table('emergency_needs')->where('id', $existing)->update($row);
            } else {
                DB::table('emergency_needs')->insert($row + ['operation_id' => $id, 'product_id' => $productId]);
            }
        });
    }

    public function deleteNeed(int $userId, int $id, int $needId): void
    {
        DB::transaction(function () use ($userId, $id, $needId) {
            $this->lockOpen($userId, $id, 'emergency.contribute');
            if (DB::table('emergency_needs')->where(['id' => $needId, 'operation_id' => $id])->delete() === 0) {
                throw new ApiProblem('INTROUVABLE', 404);
            }
        });
    }

    /** Déploiement d'un agent de l'organisation (RG-51). */
    public function deploy(int $userId, int $id, int $memberId, string $role, string $from, ?string $to): void
    {
        DB::transaction(function () use ($userId, $id, $memberId, $role, $from, $to) {
            $op = $this->lockOpen($userId, $id, 'emergency.contribute');
            $member = DB::table('users')->where(['id' => $memberId, 'organization_id' => $op->organization_id, 'status' => 'ACTIF'])->first();
            if ($member === null) {
                throw $this->rule('user_id', 'AGENT_INVALIDE');
            }
            if ($to !== null && $to < $from) {
                throw $this->rule('deployed_to', 'PERIODE_INVALIDE');
            }
            $overlap = DB::table('emergency_teams')->where(['operation_id' => $id, 'user_id' => $memberId])
                ->where(fn ($w) => $w->whereNull('deployed_to')->orWhere('deployed_to', '>=', $from))
                ->when($to !== null, fn ($q) => $q->where('deployed_from', '<=', $to))->exists();
            if ($overlap) {
                throw $this->rule('user_id', 'DEJA_DEPLOYE');
            }
            DB::table('emergency_teams')->insert([
                'operation_id' => $id, 'user_id' => $memberId, 'team_role' => $role, 'deployed_from' => $from, 'deployed_to' => $to,
            ]);
            $this->notifier->send([$memberId], 'URGENCE', 'emergency.deployed', [
                'code' => $op->code, 'name' => $op->name, 'role' => __("emergency.team_role.{$role}", [], $member->preferred_locale ?? null),
                'from' => $from,
            ], "/emergencies/{$id}", 'ATTENTION');
        });
    }

    /** Fin de déploiement (date de retour). */
    public function release(int $userId, int $id, int $memberId, string $from, string $to): void
    {
        DB::transaction(function () use ($userId, $id, $memberId, $from, $to) {
            $this->lockOpen($userId, $id, 'emergency.contribute');
            if ($to < $from) {
                throw $this->rule('deployed_to', 'PERIODE_INVALIDE');
            }
            $updated = DB::table('emergency_teams')->where(['operation_id' => $id, 'user_id' => $memberId, 'deployed_from' => $from])
                ->update(['deployed_to' => $to]);
            if ($updated === 0) {
                throw new ApiProblem('INTROUVABLE', 404);
            }
        });
    }

    /**
     * Mobilisation : demande logistique rattachée à l'opération, soumise
     * aussitôt au circuit court d'urgence (RG-50).
     *
     * @param  array<string, mixed>  $input  champs d'une demande (department_id, items…)
     */
    public function mobilize(int $userId, int $id, array $input): int
    {
        return DB::transaction(function () use ($userId, $id, $input) {
            $op = $this->lockOpen($userId, $id, 'emergency.contribute');
            if ($op->status === 'PREPARATION') {
                throw $this->invalidState('not_active');
            }

            return $this->requests->create($userId, ['priority' => 'URGENTE'] + $input + ['emergency_operation_id' => $id, 'submit' => true]);
        });
    }

    /**
     * RG-50 : le coordonnateur retient du stock pour l'opération, en
     * reprenant au besoin les réservations ordinaires non préparées. Les
     * demandes touchées repassent en arbitrage et leurs auteurs sont
     * prévenus.
     *
     * @return array{held:string, wanted:string, released_requests:list<string>}
     */
    public function preempt(int $userId, int $id, int $warehouseId, int $productId, float|int|string $quantity): array
    {
        return DB::transaction(function () use ($userId, $id, $warehouseId, $productId, $quantity) {
            $op = $this->lockOpen($userId, $id, 'emergency.preempt');
            if ($op->status !== 'ACTIVE') {
                throw $this->invalidState('not_active');
            }
            if ((int) DB::table('warehouses')->where('id', $warehouseId)->value('organization_id') !== (int) $op->organization_id) {
                throw $this->rule('warehouse_id', 'ENTREPOT_INVALIDE');
            }
            $milli = StockService::milli($quantity);
            $ttl = ((int) config('sigls.requests.emergency_reservation_ttl_hours')).' hours';
            $result = $this->stock->preemptForOperation($id, $warehouseId, $productId, $milli, $userId, $ttl);
            if ($result['held'] === 0) {
                throw new ApiProblem('STOCK_INSUFFISANT', 409, [], [[
                    'field' => 'quantity', 'code' => 'STOCK_INSUFFISANT', 'message' => __('emergency.rules.RIEN_A_RETENIR'),
                ]]);
            }

            $numbers = [];
            foreach ($result['released_requests'] as $requestId) {
                $request = DB::table('logistics_requests')->where('id', $requestId)->first();
                $this->requests->returnToArbitration($requestId, __('emergency.preempted_reason', ['code' => $op->code]));
                $this->notifier->send([(int) $request->requester_id], 'URGENCE', 'emergency.preempted',
                    ['code' => $op->code, 'request' => $request->number], "/requests/{$requestId}", 'ATTENTION');
                $numbers[] = (string) $request->number;
            }

            return ['held' => StockService::fromMilli($result['held']), 'wanted' => StockService::fromMilli($milli), 'released_requests' => $numbers];
        });
    }

    public function lockVisible(int $userId, int $id): object
    {
        $op = DB::table('emergency_operations')->where('id', $id)->lockForUpdate()->first();
        if ($op === null) {
            throw new ApiProblem('INTROUVABLE', 404);
        }
        $this->access->authorizeRead($userId, (int) $op->organization_id);

        return $op;
    }

    /** @param  array<string, string|int>  $params */
    public function rule(string $field, string $code, array $params = []): ApiProblem
    {
        return new ApiProblem('REGLE_METIER', 422, [], [[
            'field' => $field, 'code' => $code, 'message' => __("emergency.rules.{$code}", $params),
        ]]);
    }

    public function invalidState(string $key): ApiProblem
    {
        return new ApiProblem('ETAT_INVALIDE', 409, [], [[
            'field' => 'status', 'code' => 'ETAT_INVALIDE', 'message' => __("emergency.state.{$key}"),
        ]]);
    }

    private function lockOpen(int $userId, int $id, string $capability): object
    {
        $op = $this->lockVisible($userId, $id);
        $this->access->authorize($userId, (int) $op->organization_id, $capability);
        if ($op->status === 'CLOTUREE') {
            throw $this->invalidState('closed');
        }

        return $op;
    }

    /** URG-AAAA-DANGER-PROVINCE, suffixé -2, -3… si le code existe déjà. */
    private function code(string $hazard, string $province): string
    {
        $base = sprintf('URG-%d-%s-%s', (int) now()->format('Y'), $hazard, strtoupper($province));
        $code = $base;
        for ($n = 2; DB::table('emergency_operations')->where('code', $code)->exists(); $n++) {
            $code = "{$base}-{$n}";
        }

        return $code;
    }

    private function text(mixed $value): ?string
    {
        $value = trim((string) ($value ?? ''));

        return $value === '' ? null : $value;
    }
}
