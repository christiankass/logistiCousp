<?php

namespace App\Modules\ItAssets\Services;

use App\Modules\Assets\Services\AssetService;
use App\Modules\Core\Exceptions\ApiProblem;
use App\Modules\ItAssets\Support\ItAccess;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Parc informatique : matériel (postes, serveurs, réseau…), licences
 * logicielles et contrats de garantie ou de support.
 *
 * Le module ne duplique pas les autres :
 * - le matériel est enregistré, attribué et repris par AssetService (numéro
 *   d'inventaire RG-40, QR code, une seule affectation active RG-41,
 *   historique) avec la capacité it.manage ; it_assets ajoute la fiche
 *   technique ;
 * - les pannes sont des tickets du module Maintenance ;
 * - l'achat se rattache à un bon de commande du module Approvisionnement.
 *
 * Règles propres au module :
 * - un nom d'hôte est unique dans l'organisation ;
 * - une licence n'est pas attribuée au-delà de son nombre de postes, ni
 *   deux fois au même poste ou à la même personne, ni après son échéance ;
 * - un contrat ne couvre que du matériel informatique de son organisation.
 */
class ItService
{
    /** Champs de l'équipement (assets) saisis depuis le Parc informatique. */
    public const ASSET_FIELDS = [
        'site_id', 'category_id', 'designation', 'brand', 'model', 'serial_number', 'acquisition_date', 'commissioning_date',
        'warranty_end', 'acquisition_value', 'currency', 'funding_source', 'condition', 'department_id', 'location_detail', 'useful_life_months',
    ];

    /** Champs de la fiche technique (it_assets). */
    public const TECH_FIELDS = [
        'it_type', 'hostname', 'ip_address', 'mac_address', 'operating_system', 'processor', 'ram_gb', 'storage_gb',
        'rack_location', 'criticality', 'purchase_order_id', 'notes',
    ];

    public function __construct(
        private readonly ItAccess $access,
        private readonly AssetService $assets,
    ) {}

    // ------------------------------------------------------------------
    // Matériel
    // ------------------------------------------------------------------

    /** @param  array<string, mixed>  $input */
    public function registerEquipment(int $userId, array $input): int
    {
        return $this->guard(function () use ($userId, $input) {
            $siteId = (int) $input['site_id'];
            $this->access->authorizeSite($userId, $siteId, 'it.manage');
            $assetId = $this->assets->register($userId, array_intersect_key($input, array_flip(self::ASSET_FIELDS)), 'it.manage');
            $orgId = (int) DB::table('assets')->where('id', $assetId)->value('organization_id');
            $tech = $this->techFields($input, $orgId);
            DB::table('it_assets')->insert(['asset_id' => $assetId, 'organization_id' => $orgId] + $tech + ['it_type' => $input['it_type']]);

            return $assetId;
        });
    }

    /** @param  array<string, mixed>  $input */
    public function updateEquipment(int $userId, int $assetId, array $input): void
    {
        $this->guard(function () use ($userId, $assetId, $input) {
            $it = $this->lockEquipment($userId, $assetId);
            $this->access->authorizeSite($userId, (int) $it->site_id, 'it.manage');
            $assetFields = array_intersect_key($input, array_flip(self::ASSET_FIELDS));
            unset($assetFields['site_id']);
            if ($assetFields !== []) {
                $this->assets->update($userId, $assetId, $assetFields, 'it.manage');
            }
            $tech = $this->techFields($input, (int) $it->organization_id);
            if ($tech !== []) {
                DB::table('it_assets')->where('asset_id', $assetId)->update($tech);
            }
        });
    }

    /** @param  array{assignee_user_id?:int|null, department_id?:int|null, note?:string|null}  $input */
    public function assignEquipment(int $userId, int $assetId, array $input): void
    {
        $this->guard(function () use ($userId, $assetId, $input) {
            $it = $this->lockEquipment($userId, $assetId);
            $this->access->authorizeSite($userId, (int) $it->site_id, 'it.manage');
            $this->assets->assign($userId, $assetId, $input, 'it.manage');
        });
    }

    public function returnEquipment(int $userId, int $assetId, string $condition, ?string $note): void
    {
        $this->guard(function () use ($userId, $assetId, $condition, $note) {
            $it = $this->lockEquipment($userId, $assetId);
            $this->access->authorizeSite($userId, (int) $it->site_id, 'it.manage');
            $this->assets->returnAsset($userId, $assetId, $condition, $note, 'it.manage');
            // Les licences nommées restent à la personne ; celles du poste restent installées.
        });
    }

    /** Matériel informatique visible (it.read sur son site), verrouillé, sinon 404. */
    public function lockEquipment(int $userId, int $assetId): object
    {
        $row = DB::table('it_assets as i')->join('assets as a', 'a.id', '=', 'i.asset_id')
            ->where('i.asset_id', $assetId)->lockForUpdate()
            ->first(['i.*', 'a.site_id', 'a.status']);
        if ($row === null) {
            throw new ApiProblem('INTROUVABLE', 404);
        }
        $this->access->authorizeReadSite($userId, (int) $row->site_id);

        return $row;
    }

    // ------------------------------------------------------------------
    // Licences
    // ------------------------------------------------------------------

    /** @param  array<string, mixed>  $input */
    public function createLicense(int $userId, array $input): int
    {
        return $this->guard(function () use ($userId, $input) {
            $orgId = (int) $input['organization_id'];
            $this->access->authorizeOrg($userId, $orgId, 'it.manage');
            $fields = $this->licenseFields($input, $orgId);

            return (int) DB::table('software_licenses')->insertGetId([
                'organization_id' => $orgId,
                'number' => DB::selectOne('SELECT sigls.next_document_number(?, ?) AS n', [$orgId, 'LIC'])->n,
                'created_by' => $userId,
            ] + $fields);
        });
    }

    /** @param  array<string, mixed>  $input */
    public function updateLicense(int $userId, int $id, array $input): void
    {
        $this->guard(function () use ($userId, $id, $input) {
            $license = $this->lockLicense($userId, $id);
            $this->access->authorizeOrg($userId, (int) $license->organization_id, 'it.manage');
            $fields = $this->licenseFields($input, (int) $license->organization_id);
            if (isset($fields['seats']) && $fields['seats'] !== null && (int) $fields['seats'] < $this->seatsUsed($id)) {
                throw $this->rule('seats', 'POSTES_INSUFFISANTS', ['used' => $this->seatsUsed($id)]);
            }
            if ($fields !== []) {
                DB::table('software_licenses')->where('id', $id)->update($fields);
            }
        });
    }

    /**
     * Attribue un poste de la licence à un équipement informatique ou à
     * une personne de l'organisation.
     *
     * @param  array{asset_id?:int|null, user_id?:int|null}  $input
     */
    public function assignLicense(int $userId, int $id, array $input): void
    {
        $this->guard(function () use ($userId, $id, $input) {
            $license = $this->lockLicense($userId, $id);
            $orgId = (int) $license->organization_id;
            $this->access->authorizeOrg($userId, $orgId, 'it.manage');
            if (! $license->is_active) {
                throw $this->invalidState('license_inactive');
            }
            if ($license->valid_to !== null && $license->valid_to < now()->toDateString()) {
                throw $this->invalidState('license_expired');
            }
            if ($license->seats !== null && $this->seatsUsed($id) >= (int) $license->seats) {
                throw new ApiProblem('POSTES_EPUISES', 409, [], [[
                    'field' => 'seats', 'code' => 'POSTES_EPUISES', 'message' => __('it.state.no_seat_left', ['seats' => (int) $license->seats]),
                ]]);
            }
            $assetId = isset($input['asset_id']) ? (int) $input['asset_id'] : null;
            $personId = isset($input['user_id']) ? (int) $input['user_id'] : null;
            if (($assetId === null) === ($personId === null)) {
                throw $this->rule('asset_id', 'CIBLE_LICENCE');
            }
            if ($assetId !== null) {
                $target = DB::table('it_assets as i')->join('assets as a', 'a.id', '=', 'i.asset_id')
                    ->where(['i.asset_id' => $assetId, 'i.organization_id' => $orgId])->first(['a.status']);
                if ($target === null || $target->status === 'REFORME') {
                    throw $this->rule('asset_id', 'EQUIPEMENT_INVALIDE');
                }
            }
            if ($personId !== null && ! DB::table('users')->where(['id' => $personId, 'organization_id' => $orgId, 'status' => 'ACTIF'])->exists()) {
                throw $this->rule('user_id', 'BENEFICIAIRE_INVALIDE');
            }
            DB::table('license_assignments')->insert([
                'license_id' => $id, 'asset_id' => $assetId, 'user_id' => $personId, 'assigned_by' => $userId,
            ]);
        });
    }

    public function releaseLicense(int $userId, int $id, int $assignmentId): void
    {
        $this->guard(function () use ($userId, $id, $assignmentId) {
            $license = $this->lockLicense($userId, $id);
            $this->access->authorizeOrg($userId, (int) $license->organization_id, 'it.manage');
            $updated = DB::table('license_assignments')->where(['id' => $assignmentId, 'license_id' => $id])->whereNull('released_at')
                ->update(['released_at' => now(), 'released_by' => $userId]);
            if ($updated === 0) {
                throw $this->invalidState('assignment_closed');
            }
        });
    }

    public function seatsUsed(int $licenseId): int
    {
        return DB::table('license_assignments')->where('license_id', $licenseId)->whereNull('released_at')->count();
    }

    public function lockLicense(int $userId, int $id): object
    {
        $license = DB::table('software_licenses')->where('id', $id)->lockForUpdate()->first();
        if ($license === null) {
            throw new ApiProblem('INTROUVABLE', 404);
        }
        $this->access->authorizeReadOrg($userId, (int) $license->organization_id);

        return $license;
    }

    // ------------------------------------------------------------------
    // Contrats de garantie, de support ou de maintenance
    // ------------------------------------------------------------------

    /** @param  array<string, mixed>  $input */
    public function createContract(int $userId, array $input): int
    {
        return $this->guard(function () use ($userId, $input) {
            $orgId = (int) $input['organization_id'];
            $this->access->authorizeOrg($userId, $orgId, 'it.manage');
            $fields = $this->contractFields($input, $orgId);
            $id = (int) DB::table('it_contracts')->insertGetId([
                'organization_id' => $orgId,
                'number' => DB::selectOne('SELECT sigls.next_document_number(?, ?) AS n', [$orgId, 'CTI'])->n,
                'created_by' => $userId,
            ] + $fields);
            $this->syncCoveredAssets($id, $orgId, $input['asset_ids'] ?? []);

            return $id;
        });
    }

    /** @param  array<string, mixed>  $input */
    public function updateContract(int $userId, int $id, array $input): void
    {
        $this->guard(function () use ($userId, $id, $input) {
            $contract = $this->lockContract($userId, $id);
            $orgId = (int) $contract->organization_id;
            $this->access->authorizeOrg($userId, $orgId, 'it.manage');
            $fields = $this->contractFields($input, $orgId);
            if ($fields !== []) {
                DB::table('it_contracts')->where('id', $id)->update($fields);
            }
            if (array_key_exists('asset_ids', $input)) {
                $this->syncCoveredAssets($id, $orgId, $input['asset_ids'] ?? []);
            }
        });
    }

    public function lockContract(int $userId, int $id): object
    {
        $contract = DB::table('it_contracts')->where('id', $id)->lockForUpdate()->first();
        if ($contract === null) {
            throw new ApiProblem('INTROUVABLE', 404);
        }
        $this->access->authorizeReadOrg($userId, (int) $contract->organization_id);

        return $contract;
    }

    /** @param  mixed  $assetIds */
    private function syncCoveredAssets(int $contractId, int $orgId, $assetIds): void
    {
        $ids = array_values(array_unique(array_map('intval', is_array($assetIds) ? $assetIds : [])));
        if ($ids !== []) {
            $known = DB::table('it_assets')->where('organization_id', $orgId)->whereIn('asset_id', $ids)->count();
            if ($known !== count($ids)) {
                throw $this->rule('asset_ids', 'EQUIPEMENT_INVALIDE');
            }
        }
        DB::table('it_contract_assets')->where('contract_id', $contractId)->whereNotIn('asset_id', $ids)->delete();
        foreach ($ids as $assetId) {
            DB::table('it_contract_assets')->insertOrIgnore(['contract_id' => $contractId, 'asset_id' => $assetId]);
        }
    }

    // ------------------------------------------------------------------
    // Champs et contrôles
    // ------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function techFields(array $data, int $orgId): array
    {
        $out = [];
        foreach (['hostname', 'operating_system', 'processor', 'rack_location', 'notes'] as $key) {
            if (array_key_exists($key, $data)) {
                $out[$key] = $this->text($data[$key]);
            }
        }
        foreach (['ip_address', 'ram_gb', 'storage_gb'] as $key) {
            if (array_key_exists($key, $data)) {
                $out[$key] = $data[$key] === '' ? null : $data[$key];
            }
        }
        if (array_key_exists('mac_address', $data)) {
            $mac = $this->text($data['mac_address']);
            $out['mac_address'] = $mac === null ? null : strtolower(str_replace('-', ':', $mac));
        }
        foreach (['it_type', 'criticality'] as $key) {
            if (isset($data[$key])) {
                $out[$key] = $data[$key];
            }
        }
        if (array_key_exists('purchase_order_id', $data)) {
            $out['purchase_order_id'] = $this->purchaseOrder($data['purchase_order_id'], $orgId);
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function licenseFields(array $data, int $orgId): array
    {
        $out = [];
        foreach (['name', 'publisher', 'version', 'license_key', 'notes'] as $key) {
            if (array_key_exists($key, $data)) {
                $out[$key] = $this->text($data[$key]);
            }
        }
        foreach (['seats', 'valid_from', 'valid_to', 'cost'] as $key) {
            if (array_key_exists($key, $data)) {
                $out[$key] = $data[$key] === '' ? null : $data[$key];
            }
        }
        foreach (['license_type', 'is_active'] as $key) {
            if (isset($data[$key])) {
                $out[$key] = $data[$key];
            }
        }
        if (isset($data['currency'])) {
            $out['currency'] = mb_strtoupper((string) $data['currency']);
        }
        if (array_key_exists('supplier_id', $data)) {
            $out['supplier_id'] = $this->supplier($data['supplier_id']);
        }
        if (array_key_exists('purchase_order_id', $data)) {
            $out['purchase_order_id'] = $this->purchaseOrder($data['purchase_order_id'], $orgId);
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function contractFields(array $data, int $orgId): array
    {
        $out = [];
        foreach (['title', 'supplier_reference', 'service_level', 'support_contact', 'notes'] as $key) {
            if (array_key_exists($key, $data)) {
                $out[$key] = $this->text($data[$key]);
            }
        }
        foreach (['start_date', 'end_date', 'cost'] as $key) {
            if (array_key_exists($key, $data)) {
                $out[$key] = $data[$key] === '' ? null : $data[$key];
            }
        }
        foreach (['contract_type', 'is_active'] as $key) {
            if (isset($data[$key])) {
                $out[$key] = $data[$key];
            }
        }
        if (isset($data['currency'])) {
            $out['currency'] = mb_strtoupper((string) $data['currency']);
        }
        if (array_key_exists('supplier_id', $data)) {
            $out['supplier_id'] = $this->supplier($data['supplier_id']);
        }
        if (array_key_exists('purchase_order_id', $data)) {
            $out['purchase_order_id'] = $this->purchaseOrder($data['purchase_order_id'], $orgId);
        }

        return $out;
    }

    private function supplier(mixed $id): ?int
    {
        if ($id === null || $id === '') {
            return null;
        }
        if (! DB::table('suppliers')->where('id', (int) $id)->exists()) {
            throw $this->rule('supplier_id', 'FOURNISSEUR_INVALIDE');
        }

        return (int) $id;
    }

    private function purchaseOrder(mixed $id, int $orgId): ?int
    {
        if ($id === null || $id === '') {
            return null;
        }
        if (! DB::table('purchase_orders')->where(['id' => (int) $id, 'organization_id' => $orgId])->exists()) {
            throw $this->rule('purchase_order_id', 'BON_COMMANDE_INVALIDE');
        }

        return (int) $id;
    }

    /** @param  array<string, string|int>  $params */
    public function rule(string $field, string $code, array $params = []): ApiProblem
    {
        return new ApiProblem('REGLE_METIER', 422, [], [[
            'field' => $field, 'code' => $code, 'message' => __("it.rules.{$code}", $params),
        ]]);
    }

    public function invalidState(string $key): ApiProblem
    {
        return new ApiProblem('ETAT_INVALIDE', 409, [], [[
            'field' => 'status', 'code' => 'ETAT_INVALIDE', 'message' => __("it.state.{$key}"),
        ]]);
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
                $state === '23505' && str_contains($message, 'it_assets_hostname_uq') => $this->rule('hostname', 'NOM_HOTE_EN_DOUBLE'),
                $state === '23505' && str_contains($message, 'license_assignments_') => new ApiProblem('DEJA_ATTRIBUEE', 409, [], [[
                    'field' => 'asset_id', 'code' => 'DEJA_ATTRIBUEE', 'message' => __('it.state.already_assigned'),
                ]]),
                $state === '23514' && str_contains($message, 'software_licenses') => $this->rule('valid_to', 'DATES_INCOHERENTES'),
                $state === '23514' && str_contains($message, 'it_contracts') => $this->rule('end_date', 'DATES_INCOHERENTES'),
                default => $e,
            };
        }
    }
}
