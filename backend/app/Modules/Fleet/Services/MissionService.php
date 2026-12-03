<?php

namespace App\Modules\Fleet\Services;

use App\Modules\Core\Exceptions\ApiProblem;
use App\Modules\Fleet\Support\FleetAccess;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Missions (docs/05-algorithmes.md §5.6).
 *
 * DEMANDEE → PLANIFIEE (véhicule + chauffeur, RG-42 et RG-44) → EN_COURS
 * (compteur de départ) → TERMINEE (compteur de retour ≥ départ, RG-43)
 * → CLOTUREE. REJETEE et ANNULEE sont motivées.
 */
class MissionService
{
    public const STATUSES = ['DEMANDEE', 'PLANIFIEE', 'EN_COURS', 'TERMINEE', 'CLOTUREE', 'REJETEE', 'ANNULEE'];

    public function __construct(
        private readonly FleetAccess $access,
        private readonly VehicleService $vehicles,
    ) {}

    /** @param  array{origin_site_id:int, purpose:string, destination:string, planned_start:string, planned_end:string, emergency_operation_id?:int|null}  $input */
    public function request(int $userId, array $input): int
    {
        return $this->guard(function () use ($userId, $input) {
            $site = DB::table('sites')->where(['id' => (int) $input['origin_site_id'], 'is_active' => true])->first();
            if ($site === null) {
                throw $this->vehicles->rule('origin_site_id', 'SITE_INVALIDE');
            }
            $this->access->authorizeSite($userId, (int) $site->id, 'mission.request');
            [$from, $to] = $this->period($input['planned_start'], $input['planned_end']);
            $emergency = $input['emergency_operation_id'] ?? null;
            if ($emergency !== null && ! DB::table('emergency_operations')->where(['id' => $emergency, 'organization_id' => $site->organization_id])
                ->whereIn('status', ['PREPARATION', 'ACTIVE', 'DESESCALADE'])->exists()) {
                throw $this->vehicles->rule('emergency_operation_id', 'URGENCE_INVALIDE');
            }

            return (int) DB::table('missions')->insertGetId([
                'organization_id' => $site->organization_id,
                'number' => DB::selectOne('SELECT sigls.next_document_number(?, ?) AS n', [(int) $site->organization_id, 'MIS'])->n,
                'purpose' => trim($input['purpose']),
                'destination' => trim($input['destination']),
                'requested_by' => $userId,
                'origin_site_id' => $site->id,
                'emergency_operation_id' => $emergency,
                'planned_period' => $this->range($from, $to),
                'status' => 'DEMANDEE',
            ]);
        });
    }

    /**
     * Planification : véhicule disponible, documents valides sur toute la
     * période (RG-44), chauffeur actif au permis valide ; la contrainte
     * d'exclusion refuse tout chevauchement (RG-42).
     *
     * @param  array{vehicle_id:int, driver_id:int, planned_start?:string|null, planned_end?:string|null}  $input
     */
    public function plan(int $userId, int $id, array $input): void
    {
        $this->guard(function () use ($userId, $id, $input) {
            $mission = $this->lockVisible($userId, $id);
            $this->access->authorizeSite($userId, (int) $mission->origin_site_id, 'mission.plan');
            if ($mission->status !== 'DEMANDEE') {
                throw $this->vehicles->invalidState('mission_not_requested');
            }
            [$from, $to] = isset($input['planned_start'], $input['planned_end'])
                ? $this->period($input['planned_start'], $input['planned_end'])
                : $this->currentPeriod($mission);

            $vehicle = DB::table('vehicles')->where(['id' => (int) $input['vehicle_id'], 'organization_id' => $mission->organization_id])->lockForUpdate()->first();
            if ($vehicle === null) {
                throw $this->vehicles->rule('vehicle_id', 'VEHICULE_INVALIDE');
            }
            if (in_array($vehicle->status, ['EN_MAINTENANCE', 'IMMOBILISE', 'REFORME'], true)) {
                throw $this->unavailable('vehicle_id', __('fleet.rules.VEHICULE_HORS_SERVICE', ['status' => __("fleet.vehicle_status.{$vehicle->status}")]));
            }
            $missing = $this->vehicles->missingDocuments((int) $vehicle->id, $from->toDateString(), $to->toDateString());
            if ($missing !== []) {
                throw $this->unavailable('vehicle_id', __('fleet.rules.RG-44', [
                    'documents' => implode(', ', array_map(fn ($d) => __("fleet.document_type.{$d}"), $missing)),
                ]), 'RG-44');
            }
            $driver = DB::table('drivers')->where(['id' => (int) $input['driver_id'], 'organization_id' => $mission->organization_id, 'is_active' => true])->first();
            if ($driver === null) {
                throw $this->vehicles->rule('driver_id', 'CHAUFFEUR_INVALIDE');
            }
            if ($driver->license_valid_to < $to->toDateString()) {
                throw $this->vehicles->rule('driver_id', 'PERMIS_EXPIRE');
            }

            DB::table('missions')->where('id', $id)->update([
                'vehicle_id' => $vehicle->id, 'driver_id' => $driver->id, 'planned_period' => $this->range($from, $to), 'status' => 'PLANIFIEE',
            ]);
        });
    }

    public function reject(int $userId, int $id, string $reason): void
    {
        $this->guard(function () use ($userId, $id, $reason) {
            $mission = $this->lockVisible($userId, $id);
            $this->access->authorizeSite($userId, (int) $mission->origin_site_id, 'mission.plan');
            if ($mission->status !== 'DEMANDEE') {
                throw $this->vehicles->invalidState('mission_not_requested');
            }
            DB::table('missions')->where('id', $id)->update(['status' => 'REJETEE', 'status_reason' => trim($reason)]);
        });
    }

    /** Annulation par le demandeur ou un planificateur, avant le départ. */
    public function cancel(int $userId, int $id, string $reason): void
    {
        $this->guard(function () use ($userId, $id, $reason) {
            $mission = $this->lockVisible($userId, $id);
            if ((int) $mission->requested_by !== $userId) {
                $this->access->authorizeSite($userId, (int) $mission->origin_site_id, 'mission.plan');
            }
            if (! in_array($mission->status, ['DEMANDEE', 'PLANIFIEE'], true)) {
                throw $this->vehicles->invalidState('mission_not_cancellable');
            }
            DB::table('missions')->where('id', $id)->update(['status' => 'ANNULEE', 'status_reason' => trim($reason)]);
        });
    }

    /** Départ : compteur ≥ dernier relevé du véhicule, sinon motif obligatoire. */
    public function start(int $userId, int $id, int $odometer, ?float $fuel, ?string $note): void
    {
        $this->guard(function () use ($userId, $id, $odometer, $fuel, $note) {
            $mission = $this->lockVisible($userId, $id);
            if (! $this->access->canDrive($userId, $mission)) {
                throw ApiProblem::forbidden();
            }
            if ($mission->status !== 'PLANIFIEE') {
                throw $this->vehicles->invalidState('mission_not_planned');
            }
            $vehicle = DB::table('vehicles')->where('id', $mission->vehicle_id)->lockForUpdate()->first();
            if ($vehicle->status !== 'DISPONIBLE') {
                throw $this->unavailable('vehicle_id', __('fleet.rules.VEHICULE_HORS_SERVICE', ['status' => __("fleet.vehicle_status.{$vehicle->status}")]));
            }
            $note = trim((string) $note);
            if ($odometer < (int) $vehicle->current_odometer_km && mb_strlen($note) < 3) {
                throw $this->vehicles->rule('odometer_start', 'ODOMETRE_DEPART', ['km' => (int) $vehicle->current_odometer_km]);
            }
            DB::table('missions')->where('id', $id)->update([
                'status' => 'EN_COURS', 'odometer_start' => $odometer, 'fuel_start_l' => $fuel, 'departed_at' => now(),
                'odometer_note' => $note === '' ? null : $note,
            ]);
            DB::table('vehicles')->where('id', $vehicle->id)->update(['status' => 'EN_MISSION']);
        });
    }

    /** Retour : compteur de retour ≥ départ (RG-43), le véhicule redevient disponible. */
    public function finish(int $userId, int $id, int $odometer, ?float $fuel): void
    {
        $this->guard(function () use ($userId, $id, $odometer, $fuel) {
            $mission = $this->lockVisible($userId, $id);
            if (! $this->access->canDrive($userId, $mission)) {
                throw ApiProblem::forbidden();
            }
            if ($mission->status !== 'EN_COURS') {
                throw $this->vehicles->invalidState('mission_not_started');
            }
            if ($odometer < (int) $mission->odometer_start) {
                throw $this->vehicles->rule('odometer_end', 'RG-43', ['km' => (int) $mission->odometer_start]);
            }
            DB::table('missions')->where('id', $id)->update([
                'status' => 'TERMINEE', 'odometer_end' => $odometer, 'fuel_end_l' => $fuel, 'returned_at' => now(),
            ]);
            $vehicle = DB::table('vehicles')->where('id', $mission->vehicle_id)->lockForUpdate()->first();
            DB::table('vehicles')->where('id', $vehicle->id)->update([
                'status' => $vehicle->status === 'EN_MISSION' ? 'DISPONIBLE' : $vehicle->status,
                'current_odometer_km' => max($odometer, (int) $vehicle->current_odometer_km),
            ]);
        });
    }

    public function close(int $userId, int $id): void
    {
        $this->guard(function () use ($userId, $id) {
            $mission = $this->lockVisible($userId, $id);
            $this->access->authorizeSite($userId, (int) $mission->origin_site_id, 'mission.plan');
            if ($mission->status !== 'TERMINEE') {
                throw $this->vehicles->invalidState('mission_not_finished');
            }
            DB::table('missions')->where('id', $id)->update(['status' => 'CLOTUREE']);
        });
    }

    public function lockVisible(int $userId, int $id): object
    {
        $mission = DB::table('missions')->where('id', $id)->lockForUpdate()->first();
        if ($mission === null || ! $this->access->canReadMission($userId, $mission)) {
            throw new ApiProblem('INTROUVABLE', 404);
        }

        return $mission;
    }

    /** @return array{0:CarbonImmutable, 1:CarbonImmutable} */
    private function period(string $start, string $end): array
    {
        $from = CarbonImmutable::parse($start);
        $to = CarbonImmutable::parse($end);
        if ($to <= $from) {
            throw $this->vehicles->rule('planned_end', 'PERIODE_INVALIDE');
        }

        return [$from, $to];
    }

    /** @return array{0:CarbonImmutable, 1:CarbonImmutable} */
    private function currentPeriod(object $mission): array
    {
        $row = DB::selectOne('SELECT lower(planned_period) AS f, upper(planned_period) AS t FROM missions WHERE id = ?', [$mission->id]);

        return [CarbonImmutable::parse($row->f), CarbonImmutable::parse($row->t)];
    }

    private function range(CarbonImmutable $from, CarbonImmutable $to): string
    {
        return '['.$from->toIso8601String().','.$to->toIso8601String().')';
    }

    private function unavailable(string $field, string $message, string $code = 'VEHICULE_INDISPONIBLE'): ApiProblem
    {
        return new ApiProblem('VEHICULE_INDISPONIBLE', 409, [], [['field' => $field, 'code' => $code, 'message' => $message]]);
    }

    /**
     * @template T
     *
     * @param  \Closure(): T  $operation
     * @return T
     */
    private function guard(\Closure $operation): mixed
    {
        try {
            return DB::transaction($operation, 3);
        } catch (QueryException $e) {
            $state = (string) ($e->errorInfo[0] ?? $e->getCode());
            $message = $e->getMessage();

            throw match (true) {
                $state === '23P01' && str_contains($message, 'missions_vehicle_no_overlap') => $this->unavailable('vehicle_id', __('fleet.rules.RG-42_vehicle'), 'RG-42'),
                $state === '23P01' && str_contains($message, 'missions_driver_no_overlap') => new ApiProblem('DEJA_AFFECTE', 409, [], [[
                    'field' => 'driver_id', 'code' => 'RG-42', 'message' => __('fleet.rules.RG-42_driver'),
                ]]),
                default => $e,
            };
        }
    }
}
