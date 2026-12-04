<?php

namespace App\Modules\Fleet\Services;

use App\Modules\Core\Exceptions\ApiProblem;
use App\Modules\Fleet\Support\FleetAccess;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Véhicules, documents de bord, chauffeurs et carburant (module FLT).
 *
 * - RG-43 : chaque plein complet donne une consommation (L/100 km) depuis
 *   le plein complet précédent ; un écart de plus de 30 % à la moyenne
 *   du véhicule est signalé comme anomalie.
 * - RG-44 : availability() dit si les documents exigés (assurance,
 *   contrôle technique) couvrent une période.
 *
 * Le module Maintenance passe par markInMaintenance / releaseFromMaintenance.
 */
class VehicleService
{
    public const STATUSES = ['DISPONIBLE', 'EN_MISSION', 'EN_MAINTENANCE', 'IMMOBILISE', 'REFORME'];

    public const FUEL_TYPES = ['PLEIN', 'DOTATION', 'BON_CARBURANT'];

    public function __construct(private readonly FleetAccess $access) {}

    /** @param  array<string, mixed>  $input */
    public function createVehicle(int $userId, array $input): int
    {
        return $this->guard(function () use ($userId, $input) {
            $site = $this->site((int) $input['home_site_id']);
            $this->access->authorizeSite($userId, (int) $site->id, 'fleet.manage');

            return (int) DB::table('vehicles')->insertGetId([
                'organization_id' => $site->organization_id,
                'plate_number' => $this->plate((string) $input['plate_number']),
                'home_site_id' => $site->id,
            ] + $this->vehicleFields($input));
        });
    }

    /** @param  array<string, mixed>  $input */
    public function updateVehicle(int $userId, int $id, array $input): void
    {
        $this->guard(function () use ($userId, $id, $input) {
            $vehicle = $this->lockVehicle($userId, $id);
            $this->access->authorizeSite($userId, (int) $vehicle->home_site_id, 'fleet.manage');
            if ($vehicle->status === 'REFORME') {
                throw $this->invalidState('vehicle_reformed');
            }
            $fields = $this->vehicleFields($input);
            if (isset($input['plate_number'])) {
                $fields['plate_number'] = $this->plate((string) $input['plate_number']);
            }
            if (isset($input['home_site_id'])) {
                $site = $this->site((int) $input['home_site_id']);
                if ((int) $site->organization_id !== (int) $vehicle->organization_id) {
                    throw $this->rule('home_site_id', 'SITE_INVALIDE');
                }
                $this->access->authorizeSite($userId, (int) $site->id, 'fleet.manage');
                $fields['home_site_id'] = $site->id;
            }
            if (isset($input['status'])) {
                // Seuls l'immobilisation et la remise en service se font à la main.
                $allowed = ['DISPONIBLE' => ['IMMOBILISE'], 'IMMOBILISE' => ['DISPONIBLE'], 'REFORME' => ['DISPONIBLE', 'IMMOBILISE']];
                if ($input['status'] !== $vehicle->status && ! in_array($vehicle->status, $allowed[$input['status']] ?? [], true)) {
                    throw $this->invalidState('vehicle_status');
                }
                $fields['status'] = $input['status'];
            }
            if ($fields !== []) {
                DB::table('vehicles')->where('id', $id)->update($fields);
            }
        });
    }

    /** @param  array{doc_type:string, reference?:string|null, valid_from:string, valid_to:string}  $input */
    public function addDocument(int $userId, int $vehicleId, array $input): void
    {
        $this->guard(function () use ($userId, $vehicleId, $input) {
            $vehicle = $this->lockVehicle($userId, $vehicleId);
            $this->access->authorizeSite($userId, (int) $vehicle->home_site_id, 'fleet.manage');
            DB::table('vehicle_documents')->insert([
                'vehicle_id' => $vehicleId, 'doc_type' => $input['doc_type'], 'reference' => $this->text($input['reference'] ?? null),
                'valid_from' => $input['valid_from'], 'valid_to' => $input['valid_to'],
            ]);
        });
    }

    /** @param  array<string, mixed>  $input */
    public function saveDriver(int $userId, ?int $id, array $input): int
    {
        return $this->guard(function () use ($userId, $id, $input) {
            if ($id === null) {
                $orgId = (int) $input['organization_id'];
            } else {
                $driver = DB::table('drivers')->where('id', $id)->lockForUpdate()->first();
                if ($driver === null || ! in_array((int) $driver->organization_id, $this->access->orgIds($userId, 'fleet.read'), true)) {
                    throw new ApiProblem('INTROUVABLE', 404);
                }
                $orgId = (int) $driver->organization_id;
            }
            $this->access->authorizeOrg($userId, $orgId, 'fleet.manage');
            if (array_key_exists('user_id', $input) && $input['user_id'] !== null
                && ! DB::table('users')->where(['id' => $input['user_id'], 'organization_id' => $orgId])->exists()) {
                throw $this->rule('user_id', 'UTILISATEUR_INVALIDE');
            }
            $fields = [];
            foreach (['full_name', 'license_number', 'license_categories', 'license_valid_to', 'user_id', 'is_active'] as $key) {
                if (array_key_exists($key, $input)) {
                    $fields[$key] = is_string($input[$key]) ? trim($input[$key]) : $input[$key];
                }
            }
            if ($id === null) {
                return (int) DB::table('drivers')->insertGetId(['organization_id' => $orgId] + $fields);
            }
            if ($fields !== []) {
                DB::table('drivers')->where('id', $id)->update($fields);
            }

            return $id;
        });
    }

    /**
     * Relevé de carburant. Renvoie l'identifiant et l'éventuelle anomalie
     * de consommation (RG-43).
     *
     * @param  array<string, mixed>  $input
     * @return array{id:int, anomaly:?array{consumption:float, average:float, deviation:float}}
     */
    public function recordFuel(int $userId, array $input): array
    {
        return $this->guard(function () use ($userId, $input) {
            $vehicle = $this->lockVehicle($userId, (int) $input['vehicle_id']);
            $driverId = $this->access->driverIdOf($userId);
            $mission = null;
            if (isset($input['mission_id'])) {
                $mission = DB::table('missions')->where(['id' => $input['mission_id'], 'vehicle_id' => $vehicle->id])->first();
                if ($mission === null) {
                    throw $this->rule('mission_id', 'MISSION_INVALIDE');
                }
            }
            $isDriver = $mission !== null && $driverId !== null && (int) $mission->driver_id === $driverId;
            if (! $isDriver) {
                $this->access->authorizeSite($userId, (int) $vehicle->home_site_id, 'fuel.record');
            }
            if ($vehicle->status === 'REFORME') {
                throw $this->invalidState('vehicle_reformed');
            }
            $odometer = (int) $input['odometer_km'];
            $last = (int) DB::table('fuel_records')->where('vehicle_id', $vehicle->id)->max('odometer_km');
            if ($odometer < $last) {
                throw $this->rule('odometer_km', 'ODOMETRE_RECUL', ['km' => $last]);
            }
            $id = (int) DB::table('fuel_records')->insertGetId([
                'organization_id' => $vehicle->organization_id,
                'vehicle_id' => $vehicle->id,
                'mission_id' => $mission?->id,
                'record_type' => $input['record_type'] ?? 'PLEIN',
                'liters' => $input['liters'],
                'unit_price' => $input['unit_price'] ?? null,
                'currency' => mb_strtoupper((string) ($input['currency'] ?? 'CDF')),
                'odometer_km' => $odometer,
                'station' => $this->text($input['station'] ?? null),
                'voucher_number' => $this->text($input['voucher_number'] ?? null),
                'is_full_tank' => (bool) ($input['is_full_tank'] ?? true),
                'recorded_by' => $userId,
                'occurred_at' => $input['occurred_at'] ?? now(),
            ]);
            if ($odometer > (int) $vehicle->current_odometer_km) {
                DB::table('vehicles')->where('id', $vehicle->id)->update(['current_odometer_km' => $odometer]);
            }
            $intervals = $this->consumption((int) $vehicle->id)['intervals'];
            $mine = collect($intervals)->firstWhere('fuel_record_id', $id);

            return ['id' => $id, 'anomaly' => $mine !== null && $mine['anomaly'] ? [
                'consumption' => $mine['l_per_100km'], 'average' => (float) $mine['average_before'], 'deviation' => (float) $mine['deviation'],
            ] : null];
        });
    }

    /**
     * Consommation par intervalle entre deux pleins complets (RG-43) :
     * litres versés depuis le plein précédent (inclus le plein qui ferme
     * l'intervalle) / km parcourus × 100. La moyenne de référence est celle
     * des intervalles précédents.
     *
     * @return array{average:?float, intervals:list<array{fuel_record_id:int, from_km:int, to_km:int, liters:float, l_per_100km:float, average_before:?float, deviation:?float, anomaly:bool}>}
     */
    public function consumption(int $vehicleId): array
    {
        $records = DB::table('fuel_records')->where('vehicle_id', $vehicleId)->orderBy('odometer_km')->orderBy('occurred_at')->orderBy('id')->get();
        $ratio = (float) config('sigls.fleet.fuel_anomaly_ratio', 0.30);
        $intervals = [];
        $rates = [];
        $start = null;
        $liters = 0.0;
        foreach ($records as $r) {
            if ($start === null) {
                if ($r->is_full_tank) {
                    $start = (int) $r->odometer_km;
                }

                continue;
            }
            $liters += (float) $r->liters;
            if (! $r->is_full_tank) {
                continue;
            }
            $km = (int) $r->odometer_km - $start;
            if ($km > 0) {
                $rate = round($liters / $km * 100, 2);
                $avg = $rates === [] ? null : round(array_sum($rates) / count($rates), 2);
                $deviation = $avg === null || $avg == 0.0 ? null : round(($rate - $avg) / $avg, 3);
                $intervals[] = [
                    'fuel_record_id' => (int) $r->id, 'from_km' => $start, 'to_km' => (int) $r->odometer_km, 'liters' => round($liters, 2),
                    'l_per_100km' => $rate, 'average_before' => $avg, 'deviation' => $deviation,
                    'anomaly' => $deviation !== null && abs($deviation) > $ratio,
                ];
                $rates[] = $rate;
            }
            $start = (int) $r->odometer_km;
            $liters = 0.0;
        }

        return ['average' => $rates === [] ? null : round(array_sum($rates) / count($rates), 2), 'intervals' => $intervals];
    }

    /**
     * Documents exigés (RG-44) manquants ou expirés sur la période.
     *
     * @return list<string>
     */
    public function missingDocuments(int $vehicleId, string $from, string $to): array
    {
        $missing = [];
        foreach ((array) config('sigls.fleet.required_documents', ['ASSURANCE', 'CONTROLE_TECHNIQUE']) as $type) {
            $ok = DB::table('vehicle_documents')->where(['vehicle_id' => $vehicleId, 'doc_type' => $type])
                ->where('valid_from', '<=', substr($from, 0, 10))->where('valid_to', '>=', substr($to, 0, 10))->exists();
            if (! $ok) {
                $missing[] = (string) $type;
            }
        }

        return $missing;
    }

    /** Maintenance d'un véhicule : renvoie le statut à restaurer. */
    public function markInMaintenance(int $vehicleId): string
    {
        $vehicle = DB::table('vehicles')->where('id', $vehicleId)->lockForUpdate()->first();
        if ($vehicle === null) {
            throw new ApiProblem('INTROUVABLE', 404);
        }
        if (in_array($vehicle->status, ['EN_MISSION', 'REFORME'], true)) {
            throw $this->invalidState('vehicle_busy');
        }
        DB::table('vehicles')->where('id', $vehicleId)->update(['status' => 'EN_MAINTENANCE']);

        return (string) $vehicle->status;
    }

    public function releaseFromMaintenance(int $vehicleId, string $previous): void
    {
        DB::table('vehicles')->where(['id' => $vehicleId, 'status' => 'EN_MAINTENANCE'])
            ->update(['status' => in_array($previous, ['DISPONIBLE', 'IMMOBILISE'], true) ? $previous : 'DISPONIBLE']);
    }

    public function lockVehicle(int $userId, int $id): object
    {
        $vehicle = DB::table('vehicles')->where('id', $id)->lockForUpdate()->first();
        if ($vehicle === null) {
            throw new ApiProblem('INTROUVABLE', 404);
        }
        $this->access->authorizeVehicleRead($userId, $vehicle);

        return $vehicle;
    }

    /** @param  array<string, string|int>  $params */
    public function rule(string $field, string $code, array $params = []): ApiProblem
    {
        return new ApiProblem('REGLE_METIER', 422, [], [[
            'field' => $field, 'code' => $code, 'message' => __("fleet.rules.{$code}", $params),
        ]]);
    }

    public function invalidState(string $key): ApiProblem
    {
        return new ApiProblem('ETAT_INVALIDE', 409, [], [[
            'field' => 'status', 'code' => 'ETAT_INVALIDE', 'message' => __("fleet.state.{$key}"),
        ]]);
    }

    private function site(int $siteId): object
    {
        $site = DB::table('sites')->where(['id' => $siteId, 'is_active' => true])->first();
        if ($site === null) {
            throw $this->rule('home_site_id', 'SITE_INVALIDE');
        }

        return $site;
    }

    private function plate(string $plate): string
    {
        return mb_strtoupper(preg_replace('/\s+/', ' ', trim($plate)) ?? '');
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function vehicleFields(array $data): array
    {
        $out = [];
        foreach (['chassis_number', 'brand', 'model'] as $key) {
            if (array_key_exists($key, $data)) {
                $out[$key] = $this->text($data[$key]);
            }
        }
        foreach (['vehicle_type', 'fuel_type', 'tank_capacity_l', 'current_odometer_km'] as $key) {
            if (array_key_exists($key, $data)) {
                $out[$key] = $data[$key];
            }
        }

        return $out;
    }

    private function text(mixed $value): ?string
    {
        $value = trim((string) ($value ?? ''));

        return $value === '' ? null : $value;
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
                $state === '23505' && str_contains($message, 'plate_number') => $this->rule('plate_number', 'IMMATRICULATION_EN_DOUBLE'),
                $state === '23505' && str_contains($message, 'chassis_number') => $this->rule('chassis_number', 'CHASSIS_EN_DOUBLE'),
                $state === '23505' && str_contains($message, 'license_number') => $this->rule('license_number', 'PERMIS_EN_DOUBLE'),
                $state === '23505' && str_contains($message, 'drivers_user_id') => $this->rule('user_id', 'UTILISATEUR_DEJA_CHAUFFEUR'),
                $state === '23514' && str_contains($message, 'valid_to') => $this->rule('valid_to', 'PERIODE_INVALIDE'),
                default => $e,
            };
        }
    }
}
