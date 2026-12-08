<?php

namespace App\Modules\Assets\Services;

use App\Modules\Assets\Support\AssetAccess;
use App\Modules\Core\Exceptions\ApiProblem;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Patrimoine : enregistrement, affectation, retour, transfert et réforme
 * des équipements (docs/05-algorithmes.md §5.5).
 *
 * - RG-40 : numéro d'inventaire unique ORG-SITE-CAT-AAAA-NNNNN, encodé
 *   dans le QR code (qr_payload).
 * - RG-41 : une seule affectation active (index unique) ; la réforme exige
 *   un PV approuvé par un autre utilisateur que son auteur (RG-02) et elle
 *   est définitive (trigger assets_reformed_guard).
 * - Chaque changement d'état laisse un événement immuable (asset_events).
 *
 * Le module Maintenance passe par markBroken / markInRepair / restore pour
 * changer l'état d'un équipement (RG-45).
 */
class AssetService
{
    public const STATUSES = ['DISPONIBLE', 'AFFECTE', 'EN_PANNE', 'EN_REPARATION', 'REFORME'];

    public const CONDITIONS = ['NEUF', 'BON', 'MOYEN', 'MAUVAIS', 'HORS_USAGE'];

    public const DISPOSAL_MODES = ['DESTRUCTION', 'VENTE', 'DON', 'RECYCLAGE'];

    public const QR_PREFIX = 'SIGLS:PAT:';

    public function __construct(private readonly AssetAccess $access) {}

    /**
     * $capability : asset.manage, ou it.manage quand le module Parc
     * informatique enregistre ou gère son matériel (même règles, même
     * numérotation, même journal).
     *
     * @param  array<string, mixed>  $input
     */
    public function register(int $userId, array $input, string $capability = 'asset.manage'): int
    {
        return $this->guard(function () use ($userId, $input, $capability) {
            $site = $this->site((int) $input['site_id']);
            $orgId = (int) $site->organization_id;
            $this->access->authorizeSite($userId, (int) $site->id, $capability);
            $category = DB::table('categories')->where('id', (int) $input['category_id'])->first();
            if ($category === null) {
                throw $this->rule('category_id', 'CATEGORIE_INVALIDE');
            }
            $this->checkDepartment($orgId, $input['department_id'] ?? null);
            $this->checkProduct($input['product_id'] ?? null);

            $year = (int) now()->format('Y');
            $seq = (int) DB::selectOne(<<<'SQL'
                INSERT INTO number_sequences (organization_id, doc_type, year, last_value) VALUES (?, 'PAT', ?, 1)
                ON CONFLICT (organization_id, doc_type, year) DO UPDATE SET last_value = number_sequences.last_value + 1
                RETURNING last_value
                SQL, [$orgId, $year])->last_value;
            $orgCode = (string) DB::table('organizations')->where('id', $orgId)->value('code');
            $number = sprintf('%s-%s-%s-%d-%05d', $orgCode, $site->code, $category->code, $year, $seq);

            $id = (int) DB::table('assets')->insertGetId([
                'organization_id' => $orgId,
                'inventory_number' => $number,
                'qr_payload' => self::QR_PREFIX.$number,
                'category_id' => $category->id,
                'site_id' => $site->id,
                'status' => 'DISPONIBLE',
            ] + $this->fields($input));
            $this->event($id, $userId, 'CREATION', null, 'DISPONIBLE', ['inventory_number' => $number]);

            return $id;
        });
    }

    /** @param  array<string, mixed>  $input */
    public function update(int $userId, int $id, array $input, string $capability = 'asset.manage'): void
    {
        $this->guard(function () use ($userId, $id, $input, $capability) {
            $asset = $this->lockVisible($userId, $id);
            $this->access->authorizeSite($userId, (int) $asset->site_id, $capability);
            $this->assertNotReformed($asset);
            if (array_key_exists('category_id', $input)) {
                throw $this->rule('category_id', 'CATEGORIE_FIGEE');
            }
            if (array_key_exists('department_id', $input)) {
                $this->checkDepartment((int) $asset->organization_id, $input['department_id']);
            }
            $this->checkProduct($input['product_id'] ?? null);
            $fields = $this->fields($input);
            if ($fields !== []) {
                DB::table('assets')->where('id', $id)->update($fields);
            }
        });
    }

    /**
     * Affectation à une personne et/ou à une direction (RG-41). Produit un
     * bon d'affectation numéroté.
     *
     * @param  array{assignee_user_id?:int|null, department_id?:int|null, note?:string|null}  $input
     */
    public function assign(int $userId, int $id, array $input, string $capability = 'asset.manage'): void
    {
        $this->guard(function () use ($userId, $id, $input, $capability) {
            $asset = $this->lockVisible($userId, $id);
            $this->access->authorizeSite($userId, (int) $asset->site_id, $capability);
            $this->assertNotReformed($asset);
            if ($asset->status !== 'DISPONIBLE') {
                throw new ApiProblem('DEJA_AFFECTE', 409, [], [[
                    'field' => 'status', 'code' => 'RG-41', 'message' => __('assets.state.not_available'),
                ]]);
            }
            $orgId = (int) $asset->organization_id;
            $assignee = $input['assignee_user_id'] ?? null;
            $department = $input['department_id'] ?? null;
            if ($assignee === null && $department === null) {
                throw $this->rule('assignee_user_id', 'BENEFICIAIRE_REQUIS');
            }
            if ($assignee !== null && ! DB::table('users')->where(['id' => $assignee, 'organization_id' => $orgId, 'status' => 'ACTIF'])->exists()) {
                throw $this->rule('assignee_user_id', 'BENEFICIAIRE_INVALIDE');
            }
            $this->checkDepartment($orgId, $department);

            $document = DB::selectOne('SELECT sigls.next_document_number(?, ?) AS n', [$orgId, 'AFF'])->n;
            DB::table('asset_assignments')->insert([
                'asset_id' => $id,
                'assignee_user_id' => $assignee,
                'department_id' => $department,
                'site_id' => $asset->site_id,
                'document_number' => $document,
                'assigned_by' => $userId,
            ]);
            $update = ['status' => 'AFFECTE'];
            if ($department !== null) {
                $update['department_id'] = $department;
            }
            DB::table('assets')->where('id', $id)->update($update);
            $this->event($id, $userId, 'AFFECTATION', $asset->status, 'AFFECTE', array_filter([
                'document_number' => $document, 'assignee_user_id' => $assignee, 'department_id' => $department,
                'note' => $this->text($input['note'] ?? null),
            ], fn ($v) => $v !== null));
        });
    }

    /** Retour d'un équipement affecté : l'affectation est close, l'état constaté est enregistré. */
    public function returnAsset(int $userId, int $id, string $condition, ?string $note, string $capability = 'asset.manage'): void
    {
        $this->guard(function () use ($userId, $id, $condition, $note, $capability) {
            $asset = $this->lockVisible($userId, $id);
            $this->access->authorizeSite($userId, (int) $asset->site_id, $capability);
            $active = DB::table('asset_assignments')->where('asset_id', $id)->whereNull('returned_at')->lockForUpdate()->first();
            if ($asset->status !== 'AFFECTE' || $active === null) {
                throw $this->invalidState('not_assigned');
            }
            DB::table('asset_assignments')->where('id', $active->id)->update(['returned_at' => DB::raw('now()'), 'return_condition' => $condition]);
            DB::table('assets')->where('id', $id)->update(['status' => 'DISPONIBLE', 'condition' => $condition]);
            $this->event($id, $userId, 'RETOUR', 'AFFECTE', 'DISPONIBLE', array_filter([
                'document_number' => $active->document_number, 'condition' => $condition, 'note' => $this->text($note),
            ], fn ($v) => $v !== null));
        });
    }

    /** Transfert vers un autre site de la même organisation (équipement non affecté). */
    public function transfer(int $userId, int $id, int $siteId, ?int $departmentId, ?string $location): void
    {
        $this->guard(function () use ($userId, $id, $siteId, $departmentId, $location) {
            $asset = $this->lockVisible($userId, $id);
            $this->access->authorizeSite($userId, (int) $asset->site_id, 'asset.manage');
            $this->assertNotReformed($asset);
            if ($asset->status === 'AFFECTE') {
                throw $this->invalidState('assigned_cannot_move');
            }
            $site = $this->site($siteId);
            if ((int) $site->organization_id !== (int) $asset->organization_id) {
                throw $this->rule('site_id', 'SITE_INVALIDE');
            }
            if ((int) $site->id === (int) $asset->site_id) {
                throw $this->rule('site_id', 'MEME_SITE');
            }
            $this->access->authorizeSite($userId, (int) $site->id, 'asset.manage');
            $this->checkDepartment((int) $asset->organization_id, $departmentId);
            DB::table('assets')->where('id', $id)->update([
                'site_id' => $site->id, 'department_id' => $departmentId, 'location_detail' => $this->text($location),
            ]);
            $this->event($id, $userId, 'TRANSFERT', $asset->status, $asset->status, [
                'from_site_id' => (int) $asset->site_id, 'to_site_id' => (int) $site->id,
            ]);
        });
    }

    /**
     * Proposition de réforme (PV numéroté). L'équipement reste en l'état
     * jusqu'à l'approbation.
     *
     * @param  array{reason:string, disposal_mode:string, residual_value?:float|int|string|null}  $input
     */
    public function proposeDisposal(int $userId, int $id, array $input): void
    {
        $this->guard(function () use ($userId, $id, $input) {
            $asset = $this->lockVisible($userId, $id);
            $this->access->authorizeSite($userId, (int) $asset->site_id, 'asset.dispose');
            $this->assertNotReformed($asset);
            if (DB::table('asset_disposals')->where('asset_id', $id)->exists()) {
                throw $this->invalidState('disposal_pending');
            }
            DB::table('asset_disposals')->insert([
                'asset_id' => $id,
                'pv_number' => DB::selectOne('SELECT sigls.next_document_number(?, ?) AS n', [(int) $asset->organization_id, 'PVR'])->n,
                'reason' => trim($input['reason']),
                'disposal_mode' => $input['disposal_mode'],
                'residual_value' => $input['residual_value'] ?? null,
                'proposed_by' => $userId,
            ]);
        });
    }

    /**
     * Décision sur la proposition de réforme. Approuvée : l'affectation
     * active est close et l'équipement passe définitivement en REFORME.
     * Rejetée (motif obligatoire) : la proposition est retirée.
     */
    public function decideDisposal(int $userId, int $id, string $decision, ?string $comment): void
    {
        $this->guard(function () use ($userId, $id, $decision, $comment) {
            $asset = $this->lockVisible($userId, $id);
            $this->assertNotReformed($asset);
            $disposal = DB::table('asset_disposals')->where('asset_id', $id)->lockForUpdate()->first();
            if ($disposal === null) {
                throw $this->invalidState('no_disposal');
            }
            if ((int) $disposal->proposed_by === $userId) {
                throw ApiProblem::forbidden('SEPARATION_TACHES');
            }
            $this->access->authorizeOrg($userId, (int) $asset->organization_id, 'asset.dispose.approve');
            $comment = $this->text($comment);

            if ($decision === 'REJETE') {
                if ($comment === null || mb_strlen($comment) < 3) {
                    throw $this->rule('comment', 'MOTIF_REQUIS');
                }
                // Le journal d'audit (RG-03) garde la proposition retirée et son auteur.
                DB::table('asset_disposals')->where('id', $disposal->id)->delete();

                return;
            }

            DB::table('asset_disposals')->where('id', $disposal->id)->update(['approved_by' => $userId, 'approved_at' => now()]);
            DB::table('asset_assignments')->where('asset_id', $id)->whereNull('returned_at')
                ->update(['returned_at' => DB::raw('now()'), 'return_condition' => 'HORS_USAGE']);
            $this->event($id, $userId, 'REFORME', $asset->status, 'REFORME', array_filter([
                'pv_number' => $disposal->pv_number, 'disposal_mode' => $disposal->disposal_mode, 'comment' => $comment,
            ], fn ($v) => $v !== null));
            DB::table('assets')->where('id', $id)->update(['status' => 'REFORME', 'condition' => 'HORS_USAGE']);
        });
    }

    /**
     * Panne déclarée par la Maintenance (RG-45) : renvoie le statut à
     * restaurer à la clôture du ticket.
     */
    public function markBroken(int $userId, int $assetId, string $ticketNumber): string
    {
        $asset = DB::table('assets')->where('id', $assetId)->lockForUpdate()->first();
        if ($asset === null) {
            throw new ApiProblem('INTROUVABLE', 404);
        }
        $this->assertNotReformed($asset);
        if (! in_array($asset->status, ['DISPONIBLE', 'AFFECTE'], true)) {
            throw $this->invalidState('already_down');
        }
        DB::table('assets')->where('id', $assetId)->update(['status' => 'EN_PANNE']);
        $this->event($assetId, $userId, 'PANNE', $asset->status, 'EN_PANNE', ['ticket' => $ticketNumber]);

        return (string) $asset->status;
    }

    public function markInRepair(int $userId, int $assetId, string $ticketNumber): void
    {
        $asset = DB::table('assets')->where('id', $assetId)->lockForUpdate()->first();
        if ($asset !== null && $asset->status === 'EN_PANNE') {
            DB::table('assets')->where('id', $assetId)->update(['status' => 'EN_REPARATION']);
            $this->event($assetId, $userId, 'REPARATION', 'EN_PANNE', 'EN_REPARATION', ['ticket' => $ticketNumber]);
        }
    }

    /** Clôture validée du ticket : retour au statut antérieur (DISPONIBLE ou AFFECTE). */
    public function restore(int $userId, int $assetId, string $previousStatus, string $ticketNumber): void
    {
        $asset = DB::table('assets')->where('id', $assetId)->lockForUpdate()->first();
        if ($asset === null || ! in_array($asset->status, ['EN_PANNE', 'EN_REPARATION'], true)) {
            return;
        }
        $target = in_array($previousStatus, ['DISPONIBLE', 'AFFECTE'], true) ? $previousStatus : 'DISPONIBLE';
        if ($target === 'AFFECTE' && DB::table('asset_assignments')->where('asset_id', $assetId)->whereNull('returned_at')->doesntExist()) {
            $target = 'DISPONIBLE';
        }
        DB::table('assets')->where('id', $assetId)->update(['status' => $target]);
        $this->event($assetId, $userId, 'REPARATION', $asset->status, $target, ['ticket' => $ticketNumber, 'closed' => true]);
    }

    /** Équipement verrouillé et visible de l'utilisateur, sinon 404. */
    public function lockVisible(int $userId, int $id): object
    {
        $asset = DB::table('assets')->where('id', $id)->lockForUpdate()->first();
        if ($asset === null) {
            throw new ApiProblem('INTROUVABLE', 404);
        }
        $this->access->authorizeRead($userId, $asset);

        return $asset;
    }

    /** @param  array<string, string|int>  $params */
    public function rule(string $field, string $code, array $params = []): ApiProblem
    {
        return new ApiProblem('REGLE_METIER', 422, [], [[
            'field' => $field, 'code' => $code, 'message' => __("assets.rules.{$code}", $params),
        ]]);
    }

    public function invalidState(string $key): ApiProblem
    {
        return new ApiProblem('ETAT_INVALIDE', 409, [], [[
            'field' => 'status', 'code' => 'ETAT_INVALIDE', 'message' => __("assets.state.{$key}"),
        ]]);
    }

    /** @param  array<string, mixed>  $details */
    private function event(int $assetId, int $userId, string $type, ?string $from, ?string $to, array $details = []): void
    {
        DB::table('asset_events')->insert([
            'asset_id' => $assetId, 'event_type' => $type, 'from_status' => $from, 'to_status' => $to,
            'details' => json_encode((object) $details, JSON_UNESCAPED_UNICODE), 'performed_by' => $userId,
        ]);
    }

    private function assertNotReformed(object $asset): void
    {
        if ($asset->status === 'REFORME') {
            throw $this->invalidState('reformed');
        }
    }

    private function site(int $siteId): object
    {
        $site = DB::table('sites')->where(['id' => $siteId, 'is_active' => true])->first();
        if ($site === null) {
            throw $this->rule('site_id', 'SITE_INVALIDE');
        }

        return $site;
    }

    private function checkDepartment(int $orgId, mixed $departmentId): void
    {
        if ($departmentId !== null && ! DB::table('departments')->where(['id' => (int) $departmentId, 'organization_id' => $orgId, 'is_active' => true])->exists()) {
            throw $this->rule('department_id', 'DIRECTION_INVALIDE');
        }
    }

    private function checkProduct(mixed $productId): void
    {
        if ($productId !== null && ! DB::table('products')->where('id', (int) $productId)->exists()) {
            throw $this->rule('product_id', 'PRODUIT_INVALIDE');
        }
    }

    /**
     * Champs descriptifs modifiables.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function fields(array $data): array
    {
        $out = [];
        foreach (['designation', 'brand', 'model', 'serial_number', 'funding_source', 'location_detail'] as $key) {
            if (array_key_exists($key, $data)) {
                $out[$key] = $this->text($data[$key]);
            }
        }
        foreach (['acquisition_date', 'commissioning_date', 'warranty_end', 'acquisition_value', 'useful_life_months', 'product_id', 'department_id'] as $key) {
            if (array_key_exists($key, $data)) {
                $out[$key] = $data[$key] === '' ? null : $data[$key];
            }
        }
        if (isset($data['currency'])) {
            $out['currency'] = mb_strtoupper((string) $data['currency']);
        }
        if (isset($data['condition'])) {
            $out['condition'] = $data['condition'];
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
                $state === '23505' && str_contains($message, 'asset_assignments_one_active') => new ApiProblem('DEJA_AFFECTE', 409, [], [[
                    'field' => 'status', 'code' => 'RG-41', 'message' => __('assets.state.not_available'),
                ]]),
                $state === '23505' && str_contains($message, 'assets_serial_uq') => $this->rule('serial_number', 'SERIE_EN_DOUBLE'),
                $state === '23514' && str_contains($message, 'commissioning_date') => $this->rule('commissioning_date', 'DATE_MISE_EN_SERVICE'),
                $state === '23514' && str_contains($message, 'approved_by') => ApiProblem::forbidden('SEPARATION_TACHES'),
                str_contains($message, 'réformé') => $this->invalidState('reformed'),
                default => $e,
            };
        }
    }
}
