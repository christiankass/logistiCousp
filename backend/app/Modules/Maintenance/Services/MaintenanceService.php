<?php

namespace App\Modules\Maintenance\Services;

use App\Modules\Assets\Services\AssetService;
use App\Modules\Assets\Support\AssetAccess;
use App\Modules\Core\Exceptions\ApiProblem;
use App\Modules\Core\Support\Access;
use App\Modules\Core\Support\Notifier;
use App\Modules\Fleet\Services\VehicleService;
use App\Modules\Fleet\Support\FleetAccess;
use App\Modules\Maintenance\Support\MaintenanceAccess;
use App\Modules\Stock\Services\StockService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Tickets de maintenance (docs/05-algorithmes.md §5.5).
 *
 * OUVERT → AFFECTE (technicien ou prestataire) → EN_COURS ⇄ EN_ATTENTE_PIECES
 * → RESOLU → VALIDE ; ANNULE avant le début des travaux. Une validation
 * rejetée renvoie le ticket EN_COURS.
 *
 * RG-45 : une panne (ticket correctif) passe l'équipement EN_PANNE ; le
 * début des travaux le passe EN_REPARATION ; la validation le remet dans
 * son statut antérieur (DISPONIBLE ou AFFECTE). Un véhicule passe
 * EN_MAINTENANCE au signalement d'une panne (ou au début des travaux s'il
 * était en mission) et retrouve son statut à la validation.
 */
class MaintenanceService
{
    public const STATUSES = ['OUVERT', 'AFFECTE', 'EN_COURS', 'EN_ATTENTE_PIECES', 'RESOLU', 'VALIDE', 'ANNULE'];

    public const TYPES = ['CORRECTIVE', 'PREVENTIVE'];

    /** Statuts où des travaux sont en cours ou attendus. */
    public const ACTIVE = ['OUVERT', 'AFFECTE', 'EN_COURS', 'EN_ATTENTE_PIECES', 'RESOLU'];

    public function __construct(
        private readonly MaintenanceAccess $access,
        private readonly AssetService $assets,
        private readonly AssetAccess $assetAccess,
        private readonly VehicleService $vehicles,
        private readonly FleetAccess $fleetAccess,
        private readonly StockService $stock,
        private readonly Access $stockAccess,
        private readonly Notifier $notifier,
    ) {}

    /**
     * Signalement d'une panne ou demande d'entretien.
     *
     * @param  array{asset_id?:int|null, vehicle_id?:int|null, ticket_type?:string, priority?:string, description:string}  $input
     */
    public function report(int $userId, array $input): int
    {
        return DB::transaction(function () use ($userId, $input) {
            [$target, $siteId] = $this->target($userId, $input);
            $this->access->authorizeSite($userId, $siteId, 'maintenance.report');
            $type = $input['ticket_type'] ?? 'CORRECTIVE';
            if ($type === 'PREVENTIVE') {
                $this->access->authorizeSite($userId, $siteId, 'maintenance.manage');
            }

            return $this->open($userId, $target, $type, $input['priority'] ?? 'NORMALE', trim($input['description']), null);
        });
    }

    /**
     * Affectation à un technicien du site (maintenance.work) ou à un
     * prestataire externe ; réaffectation possible tant que les travaux
     * n'ont pas commencé.
     *
     * @param  array{technician_id?:int|null, external_provider?:string|null, scheduled_for?:string|null}  $input
     */
    public function assign(int $userId, int $id, array $input): void
    {
        DB::transaction(function () use ($userId, $id, $input) {
            $ticket = $this->lockVisible($userId, $id);
            $site = $this->access->siteOf($ticket);
            $this->access->authorizeSite($userId, $site, 'maintenance.manage');
            if (! in_array($ticket->status, ['OUVERT', 'AFFECTE'], true)) {
                throw $this->invalidState('not_assignable');
            }
            $technician = $input['technician_id'] ?? null;
            $provider = trim((string) ($input['external_provider'] ?? ''));
            if ($technician === null && $provider === '') {
                throw $this->rule('technician_id', 'INTERVENANT_REQUIS');
            }
            if ($technician !== null && ! $this->access->canOnSite((int) $technician, $site, 'maintenance.work')) {
                throw $this->rule('technician_id', 'TECHNICIEN_INVALIDE');
            }
            DB::table('maintenance_tickets')->where('id', $id)->update([
                'technician_id' => $technician, 'external_provider' => $provider === '' ? null : $provider,
                'scheduled_for' => $input['scheduled_for'] ?? null, 'status' => 'AFFECTE',
            ]);
            if ($technician !== null && (int) $technician !== $userId) {
                $this->notifier->send([(int) $technician], 'MAINTENANCE', 'maintenance.assigned',
                    ['number' => $ticket->number, 'target' => $this->targetLabel($ticket), 'description' => mb_substr((string) $ticket->description, 0, 200)],
                    "/maintenance/{$id}", $ticket->priority === 'CRITIQUE' ? 'CRITIQUE' : 'INFO');
            }
        });
    }

    /** Début des travaux : équipement EN_REPARATION, véhicule EN_MAINTENANCE. */
    public function start(int $userId, int $id): void
    {
        DB::transaction(function () use ($userId, $id) {
            $ticket = $this->lockVisible($userId, $id);
            $this->access->authorizeWork($userId, $ticket);
            if ($ticket->status !== 'AFFECTE') {
                throw $this->invalidState('not_assigned');
            }
            if ($ticket->asset_id !== null) {
                $this->assets->markInRepair($userId, (int) $ticket->asset_id, $ticket->number);
            } else {
                $this->immobilize($ticket);
            }
            DB::table('maintenance_tickets')->where('id', $id)->update(['status' => 'EN_COURS']);
        });
    }

    /** Travaux suspendus dans l'attente de pièces, puis repris. */
    public function hold(int $userId, int $id, bool $waiting): void
    {
        DB::transaction(function () use ($userId, $id, $waiting) {
            $ticket = $this->lockVisible($userId, $id);
            $this->access->authorizeWork($userId, $ticket);
            [$from, $to] = $waiting ? ['EN_COURS', 'EN_ATTENTE_PIECES'] : ['EN_ATTENTE_PIECES', 'EN_COURS'];
            if ($ticket->status !== $from) {
                throw $this->invalidState($waiting ? 'not_in_progress' : 'not_waiting');
            }
            DB::table('maintenance_tickets')->where('id', $id)->update(['status' => $to]);
        });
    }

    /**
     * Pièce utilisée : sortie du stock (FEFO, droit stock.issue sur
     * l'entrepôt, une ligne par lot) ou achat externe avec son coût.
     *
     * @param  array{warehouse_id?:int|null, product_id?:int|null, quantity:float|int|string, description?:string|null, unit_cost?:float|int|string|null}  $input
     * @return list<int>
     */
    public function addPart(int $userId, int $id, array $input): array
    {
        return DB::transaction(function () use ($userId, $id, $input) {
            $ticket = $this->lockVisible($userId, $id);
            $this->access->authorizeWork($userId, $ticket);
            if (! in_array($ticket->status, ['AFFECTE', 'EN_COURS', 'EN_ATTENTE_PIECES'], true)) {
                throw $this->invalidState('parts_closed');
            }

            if (! empty($input['warehouse_id'])) {
                if (empty($input['product_id'])) {
                    throw $this->rule('product_id', 'PRODUIT_REQUIS');
                }
                $this->stockAccess->authorizeWarehouse($userId, (int) $input['warehouse_id'], 'stock.issue');
                $warehouseOrg = (int) DB::table('warehouses')->where('id', (int) $input['warehouse_id'])->value('organization_id');
                if ($warehouseOrg !== (int) $ticket->organization_id) {
                    throw $this->rule('warehouse_id', 'ENTREPOT_INVALIDE');
                }
                $movements = $this->stock->issue($userId, [
                    'warehouse_id' => (int) $input['warehouse_id'],
                    'reason' => __('maintenance.stock_reason', ['number' => $ticket->number]),
                    'lines' => [['product_id' => (int) $input['product_id'], 'quantity' => $input['quantity']]],
                ]);
                $ids = [];
                foreach ($movements as $movementId) {
                    $m = DB::table('stock_movements as m')->join('products as p', 'p.id', '=', 'm.product_id')
                        ->where('m.id', $movementId)->select('m.quantity', 'm.unit_cost', 'p.name')->first();
                    $ids[] = (int) DB::table('maintenance_parts')->insertGetId([
                        'ticket_id' => $id, 'stock_movement_id' => $movementId, 'description' => mb_substr($this->label($m->name), 0, 200),
                        'quantity' => $m->quantity, 'unit_cost' => $m->unit_cost,
                    ]);
                }

                return $ids;
            }

            $description = trim((string) ($input['description'] ?? ''));
            if (mb_strlen($description) < 2) {
                throw $this->rule('description', 'DESCRIPTION_REQUISE');
            }

            return [(int) DB::table('maintenance_parts')->insertGetId([
                'ticket_id' => $id, 'description' => mb_substr($description, 0, 200), 'quantity' => $input['quantity'],
                'unit_cost' => $input['unit_cost'] ?? null,
            ])];
        });
    }

    /** Résolution : compte rendu obligatoire et coût de main-d'œuvre. */
    public function resolve(int $userId, int $id, string $notes, float $laborCost, ?string $currency): void
    {
        DB::transaction(function () use ($userId, $id, $notes, $laborCost, $currency) {
            $ticket = $this->lockVisible($userId, $id);
            $this->access->authorizeWork($userId, $ticket);
            if ($ticket->status !== 'EN_COURS') {
                throw $this->invalidState('not_in_progress');
            }
            DB::table('maintenance_tickets')->where('id', $id)->update(array_filter([
                'status' => 'RESOLU', 'resolution_notes' => trim($notes), 'labor_cost' => $laborCost, 'currency' => $currency,
                'resolved_at' => now(), 'resolved_by' => $userId, 'status_reason' => null,
            ], fn ($v, $k) => $v !== null || $k === 'status_reason', ARRAY_FILTER_USE_BOTH));
            // RG-45 : un gestionnaire du site, autre que l'intervenant, valide.
            $site = $this->access->siteOf($ticket);
            $managers = array_values(array_filter(
                $this->notifier->usersWithRoles((int) $ticket->organization_id, $this->stockAccess->rolesFor('maintenance.manage')),
                fn (int $id) => $id !== $userId && $id !== (int) $ticket->technician_id && $this->access->canOnSite($id, $site, 'maintenance.manage'),
            ));
            $this->notifier->send($managers, 'MAINTENANCE', 'maintenance.resolved',
                ['number' => $ticket->number, 'target' => $this->targetLabel($ticket),
                    'technician' => (string) DB::table('users')->where('id', $userId)->value('full_name')],
                "/maintenance/{$id}");
        });
    }

    /**
     * Validation de la réparation par un gestionnaire qui n'est ni le
     * technicien ni l'auteur de la résolution (RG-02). Approuvée : le bien
     * retrouve son statut antérieur (RG-45) et le plan préventif avance.
     * Rejetée : retour EN_COURS avec le motif.
     */
    public function validate(int $userId, int $id, bool $approve, ?string $comment): void
    {
        DB::transaction(function () use ($userId, $id, $approve, $comment) {
            $ticket = $this->lockVisible($userId, $id);
            $this->access->authorizeSite($userId, $this->access->siteOf($ticket), 'maintenance.manage');
            if ($ticket->status !== 'RESOLU') {
                throw $this->invalidState('not_resolved');
            }
            if ($userId === (int) $ticket->technician_id || $userId === (int) $ticket->resolved_by) {
                throw ApiProblem::forbidden('SEPARATION_TACHES');
            }
            if (! $approve) {
                if (mb_strlen(trim((string) $comment)) < 3) {
                    throw $this->rule('comment', 'MOTIF_REQUIS');
                }
                DB::table('maintenance_tickets')->where('id', $id)->update(['status' => 'EN_COURS', 'status_reason' => trim((string) $comment)]);

                return;
            }
            DB::table('maintenance_tickets')->where('id', $id)->update(['status' => 'VALIDE', 'validated_by' => $userId]);
            $this->release($userId, $ticket);
            if ($ticket->plan_id !== null) {
                $this->advancePlan((int) $ticket->plan_id);
            }
        });
    }

    /** Annulation motivée avant le début des travaux : le bien retrouve son statut. */
    public function cancel(int $userId, int $id, string $reason): void
    {
        DB::transaction(function () use ($userId, $id, $reason) {
            $ticket = $this->lockVisible($userId, $id);
            $this->access->authorizeSite($userId, $this->access->siteOf($ticket), 'maintenance.manage');
            if (! in_array($ticket->status, ['OUVERT', 'AFFECTE'], true)) {
                throw $this->invalidState('not_cancellable');
            }
            DB::table('maintenance_tickets')->where('id', $id)->update(['status' => 'ANNULE', 'status_reason' => trim($reason)]);
            $this->release($userId, $ticket);
        });
    }

    // ------------------------------------------------------------------
    // Plans préventifs
    // ------------------------------------------------------------------

    /**
     * @param  array{asset_id?:int|null, vehicle_id?:int|null, name:string, interval_days?:int|null, interval_km?:int|null, last_done_at?:string|null, last_done_km?:int|null}  $input
     */
    public function createPlan(int $userId, array $input): int
    {
        return DB::transaction(function () use ($userId, $input) {
            [$target, $siteId] = $this->target($userId, $input);
            $this->access->authorizeSite($userId, $siteId, 'maintenance.manage');
            $this->checkIntervals($input, $target);
            $id = (int) DB::table('maintenance_plans')->insertGetId([
                'asset_id' => $target['asset_id'], 'vehicle_id' => $target['vehicle_id'], 'name' => trim($input['name']),
                'interval_days' => $input['interval_days'] ?? null, 'interval_km' => $input['interval_km'] ?? null,
                'last_done_at' => $input['last_done_at'] ?? null, 'last_done_km' => $input['last_done_km'] ?? null,
            ]);
            $this->schedulePlan($id);

            return $id;
        });
    }

    /** @param  array{name?:string, interval_days?:int|null, interval_km?:int|null, is_active?:bool}  $input */
    public function updatePlan(int $userId, int $id, array $input): void
    {
        DB::transaction(function () use ($userId, $id, $input) {
            $plan = DB::table('maintenance_plans')->where('id', $id)->lockForUpdate()->first();
            if ($plan === null || ! $this->access->canOnSite($userId, $this->access->siteOf($plan), 'maintenance.read')) {
                throw new ApiProblem('INTROUVABLE', 404);
            }
            $this->access->authorizeSite($userId, $this->access->siteOf($plan), 'maintenance.manage');
            $changes = array_intersect_key($input, array_flip(['name', 'interval_days', 'interval_km', 'is_active']));
            $merged = array_merge((array) $plan, $changes);
            $this->checkIntervals($merged, ['vehicle_id' => $plan->vehicle_id]);
            if (isset($changes['name'])) {
                $changes['name'] = trim($changes['name']);
            }
            DB::table('maintenance_plans')->where('id', $id)->update($changes);
            $this->schedulePlan($id);
        });
    }

    /**
     * Tickets préventifs des plans échus (date ou kilométrage atteints),
     * sans doublon tant qu'un ticket du plan est ouvert. Sans utilisateur
     * (job quotidien), l'auteur est le premier gestionnaire actif de
     * l'organisation.
     *
     * @param  list<int>|null  $siteIds  null : tous les sites
     * @return list<int> tickets créés
     */
    public function generateDue(?int $userId, ?array $siteIds = null): array
    {
        return DB::transaction(function () use ($userId, $siteIds) {
            $plans = DB::table('maintenance_plans as p')
                ->leftJoin('assets as a', 'a.id', '=', 'p.asset_id')
                ->leftJoin('vehicles as v', 'v.id', '=', 'p.vehicle_id')
                ->where('p.is_active', true)
                ->where(fn ($w) => $w->whereNull('a.id')->orWhereNotIn('a.status', ['REFORME']))
                ->where(fn ($w) => $w->whereNull('v.id')->orWhere('v.status', '<>', 'REFORME'))
                ->where(fn ($w) => $w->where('p.next_due_at', '<=', today()->toDateString())
                    ->orWhereRaw('v.current_odometer_km >= p.next_due_km'))
                ->whereNotExists(fn ($q) => $q->from('maintenance_tickets as t')->whereColumn('t.plan_id', 'p.id')->whereIn('t.status', self::ACTIVE))
                ->when($siteIds !== null, fn ($q) => $q->whereIn(DB::raw('COALESCE(a.site_id, v.home_site_id)'), $siteIds ?: [0]))
                ->select('p.*', DB::raw('COALESCE(a.organization_id, v.organization_id) AS organization_id'))
                ->orderBy('p.id')->get();

            $created = [];
            foreach ($plans as $plan) {
                $reporter = $userId ?? $this->defaultReporter((int) $plan->organization_id);
                if ($reporter === null) {
                    continue;
                }
                $target = ['asset_id' => $plan->asset_id, 'vehicle_id' => $plan->vehicle_id, 'organization_id' => (int) $plan->organization_id];
                $created[] = $this->open($reporter, $target, 'PREVENTIVE', 'NORMALE', $plan->name, (int) $plan->id);
            }

            return $created;
        });
    }

    // ------------------------------------------------------------------

    public function lockVisible(int $userId, int $id): object
    {
        $ticket = DB::table('maintenance_tickets')->where('id', $id)->lockForUpdate()->first();
        if ($ticket === null || ! $this->access->canRead($userId, $ticket)) {
            throw new ApiProblem('INTROUVABLE', 404);
        }

        return $ticket;
    }

    /** @param  array<string, string|int>  $params */
    public function rule(string $field, string $code, array $params = []): ApiProblem
    {
        return new ApiProblem('REGLE_METIER', 422, [], [[
            'field' => $field, 'code' => $code, 'message' => __("maintenance.rules.{$code}", $params),
        ]]);
    }

    public function invalidState(string $key): ApiProblem
    {
        return new ApiProblem('ETAT_INVALIDE', 409, [], [[
            'field' => 'status', 'code' => 'ETAT_INVALIDE', 'message' => __("maintenance.state.{$key}"),
        ]]);
    }

    /**
     * Bien visible de l'utilisateur (équipement ou véhicule) et son site.
     *
     * @param  array<string, mixed>  $input
     * @return array{0: array{asset_id:int|null, vehicle_id:int|null, organization_id:int}, 1:int}
     */
    private function target(int $userId, array $input): array
    {
        $assetId = $input['asset_id'] ?? null;
        $vehicleId = $input['vehicle_id'] ?? null;
        if (($assetId === null) === ($vehicleId === null)) {
            throw $this->rule('asset_id', 'BIEN_REQUIS');
        }
        if ($assetId !== null) {
            $asset = DB::table('assets')->where('id', (int) $assetId)->lockForUpdate()->first();
            if ($asset === null) {
                throw $this->rule('asset_id', 'BIEN_REQUIS');
            }
            $this->assetAccess->authorizeRead($userId, $asset);
            if ($asset->status === 'REFORME') {
                throw $this->rule('asset_id', 'BIEN_REFORME');
            }

            return [['asset_id' => (int) $asset->id, 'vehicle_id' => null, 'organization_id' => (int) $asset->organization_id], (int) $asset->site_id];
        }
        $vehicle = DB::table('vehicles')->where('id', (int) $vehicleId)->lockForUpdate()->first();
        if ($vehicle === null) {
            throw $this->rule('vehicle_id', 'BIEN_REQUIS');
        }
        $this->fleetAccess->authorizeVehicleRead($userId, $vehicle);
        if ($vehicle->status === 'REFORME') {
            throw $this->rule('vehicle_id', 'BIEN_REFORME');
        }

        return [['asset_id' => null, 'vehicle_id' => (int) $vehicle->id, 'organization_id' => (int) $vehicle->organization_id], (int) $vehicle->home_site_id];
    }

    /** @param  array{asset_id:int|null, vehicle_id:int|null, organization_id:int}  $target */
    private function open(int $userId, array $target, string $type, string $priority, string $description, ?int $planId): int
    {
        $number = DB::selectOne('SELECT sigls.next_document_number(?, ?) AS n', [$target['organization_id'], 'MNT'])->n;
        $previous = null;
        if ($type === 'CORRECTIVE') {
            if ($target['asset_id'] !== null) {
                $previous = $this->assets->markBroken($userId, $target['asset_id'], $number);   // RG-45
            } else {
                $status = DB::table('vehicles')->where('id', $target['vehicle_id'])->value('status');
                if ($status !== 'EN_MISSION' && $status !== 'EN_MAINTENANCE') {
                    $previous = $this->vehicles->markInMaintenance((int) $target['vehicle_id']);
                }
            }
        }

        return (int) DB::table('maintenance_tickets')->insertGetId([
            'organization_id' => $target['organization_id'], 'number' => $number,
            'asset_id' => $target['asset_id'], 'vehicle_id' => $target['vehicle_id'], 'plan_id' => $planId,
            'ticket_type' => $type, 'priority' => $priority, 'description' => $description,
            'previous_asset_status' => $previous, 'reported_by' => $userId, 'status' => 'OUVERT',
        ]);
    }

    /** Véhicule immobilisé au début des travaux s'il ne l'était pas encore. */
    private function immobilize(object $ticket): void
    {
        $status = DB::table('vehicles')->where('id', $ticket->vehicle_id)->value('status');
        if ($status === 'EN_MAINTENANCE') {
            return;
        }
        if ($status === 'EN_MISSION') {
            throw $this->invalidState('vehicle_on_mission');
        }
        $previous = $this->vehicles->markInMaintenance((int) $ticket->vehicle_id);
        DB::table('maintenance_tickets')->where('id', $ticket->id)->update(['previous_asset_status' => $ticket->previous_asset_status ?? $previous]);
    }

    /** RG-45 : retour au statut antérieur, sauf si un autre ticket immobilise encore le bien. */
    private function release(int $userId, object $ticket): void
    {
        $fresh = DB::table('maintenance_tickets')->where('id', $ticket->id)->first();
        $previous = $fresh->previous_asset_status;
        if ($ticket->asset_id !== null) {
            if ($previous !== null) {
                $this->assets->restore($userId, (int) $ticket->asset_id, $previous, $ticket->number);
            }

            return;
        }
        if ($previous === null) {
            return;   // ce ticket n'a pas immobilisé le véhicule
        }
        // Un autre ticket garde le véhicule immobilisé : il hérite du statut à restaurer.
        $other = DB::table('maintenance_tickets')->where('vehicle_id', $ticket->vehicle_id)->where('id', '<>', $ticket->id)
            ->where(fn ($w) => $w->whereIn('status', ['EN_COURS', 'EN_ATTENTE_PIECES', 'RESOLU'])
                ->orWhere(fn ($o) => $o->whereIn('status', ['OUVERT', 'AFFECTE'])->where('ticket_type', 'CORRECTIVE')))
            ->orderBy('id')->first();
        if ($other !== null) {
            DB::table('maintenance_tickets')->where('id', $other->id)->update(['previous_asset_status' => $other->previous_asset_status ?? $previous]);

            return;
        }
        $this->vehicles->releaseFromMaintenance((int) $ticket->vehicle_id, $previous);
    }

    /** Plan exécuté : dernière date et dernier kilométrage, puis prochaine échéance. */
    private function advancePlan(int $planId): void
    {
        $plan = DB::table('maintenance_plans')->where('id', $planId)->first();
        $km = $plan->vehicle_id === null ? null : (int) DB::table('vehicles')->where('id', $plan->vehicle_id)->value('current_odometer_km');
        DB::table('maintenance_plans')->where('id', $planId)->update(['last_done_at' => today()->toDateString(), 'last_done_km' => $km]);
        $this->schedulePlan($planId);
    }

    private function schedulePlan(int $planId): void
    {
        $plan = DB::table('maintenance_plans')->where('id', $planId)->first();
        $base = $plan->last_done_at === null ? CarbonImmutable::today() : CarbonImmutable::parse($plan->last_done_at);
        $nextAt = $plan->interval_days === null ? null : $base->addDays((int) $plan->interval_days)->toDateString();
        $nextKm = null;
        if ($plan->interval_km !== null && $plan->vehicle_id !== null) {
            $km = $plan->last_done_km ?? DB::table('vehicles')->where('id', $plan->vehicle_id)->value('current_odometer_km');
            $nextKm = (int) $km + (int) $plan->interval_km;
        }
        DB::table('maintenance_plans')->where('id', $planId)->update(['next_due_at' => $nextAt, 'next_due_km' => $nextKm]);
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $target
     */
    private function checkIntervals(array $input, array $target): void
    {
        if (empty($input['interval_days']) && empty($input['interval_km'])) {
            throw $this->rule('interval_days', 'INTERVALLE_REQUIS');
        }
        if (! empty($input['interval_km']) && ($target['vehicle_id'] ?? null) === null) {
            throw $this->rule('interval_km', 'KM_VEHICULE');
        }
    }

    private function defaultReporter(int $orgId): ?int
    {
        $id = DB::table('users as u')->join('user_role_scopes as urs', 'urs.user_id', '=', 'u.id')->join('roles as r', 'r.id', '=', 'urs.role_id')
            ->where(['u.organization_id' => $orgId, 'u.status' => 'ACTIF'])->whereIn('r.code', ['RESP_LOG', 'ADMIN'])
            ->orderByRaw("CASE r.code WHEN 'RESP_LOG' THEN 0 ELSE 1 END")->orderBy('u.id')->value('u.id');

        return $id === null ? null : (int) $id;
    }

    /** N° d'inventaire ou plaque du bien, pour les notifications. */
    private function targetLabel(object $ticket): string
    {
        return $ticket->asset_id !== null
            ? (string) DB::table('assets')->where('id', $ticket->asset_id)->value('inventory_number')
            : (string) DB::table('vehicles')->where('id', $ticket->vehicle_id)->value('plate_number');
    }

    private function label(mixed $name): string
    {
        if (is_string($name) && str_starts_with($name, '{')) {
            $decoded = json_decode($name, true);
            if (is_array($decoded)) {
                return (string) ($decoded[app()->getLocale()] ?? $decoded['fr'] ?? reset($decoded));
            }
        }

        return (string) $name;
    }
}
