<?php

namespace App\Modules\Stock\Services;

use App\Modules\Core\Exceptions\ApiProblem;
use App\Modules\Core\Support\Access;
use Illuminate\Support\Facades\DB;

/**
 * Inventaire physique (docs/05-algorithmes §5.4, US-701 à US-704).
 *
 * OUVERT → COMPTAGE → A_VALIDER → VALIDE, ou ANNULE.
 * - Un seul inventaire en cours par entrepôt ; un inventaire COMPLET gèle
 *   les sorties de l'entrepôt jusqu'à sa clôture (RG-17).
 * - Les lignes photographient le solde physique et le coût moyen de chaque
 *   lot à l'ouverture. Écart = compté − théorique, motif obligatoire.
 * - La validation, par un autre utilisateur que le créateur (RG-02), produit
 *   les ajustements (AJUSTEMENT_POSITIF / AJUSTEMENT_NEGATIF ; PERTE pour un
 *   lot devenu indisponible) qui corrigent l'erreur constatée sur le solde
 *   courant. Au-delà du seuil de valeur, le valideur doit aussi détenir le
 *   visa financier (inventory.finance).
 */
class InventoryService
{
    public const TYPES = ['COMPLET', 'TOURNANT', 'CIBLE'];

    public const STATUSES = ['OUVERT', 'COMPTAGE', 'A_VALIDER', 'VALIDE', 'ANNULE'];

    public const OPEN = ['OUVERT', 'COMPTAGE', 'A_VALIDER'];

    /** Nombre de produits d'un inventaire tournant sans liste imposée. */
    public const ROTATING_SIZE = 20;

    public function __construct(
        private readonly Access $access,
        private readonly StockService $stock,
    ) {}

    /**
     * @param  array{warehouse_id:int, inventory_type:string, product_ids?:list<int>|null, notes?:string|null}  $input
     */
    public function open(int $userId, array $input): int
    {
        $warehouseId = (int) $input['warehouse_id'];
        $this->access->authorizeWarehouse($userId, $warehouseId, 'inventory.manage');

        return $this->stock->guard(function () use ($userId, $input, $warehouseId) {
            $warehouse = $this->stock->lockWarehouse($warehouseId);
            if (DB::table('inventories')->where('warehouse_id', $warehouseId)->whereIn('status', self::OPEN)->exists()) {
                throw $this->invalidState('already_open');
            }
            $type = $input['inventory_type'];
            $products = array_values(array_unique(array_map('intval', $input['product_ids'] ?? [])));
            if ($type === 'CIBLE' && $products === []) {
                throw $this->rule('product_ids', 'PRODUITS_REQUIS');
            }
            if ($type === 'TOURNANT' && $products === []) {
                $products = $this->rotatingSelection($warehouseId);
            }

            $balances = DB::table('stock_balances')->where('warehouse_id', $warehouseId)
                ->where(fn ($q) => $q->where('qty_physical', '<>', 0)->orWhere('qty_reserved', '<>', 0))
                ->when($type !== 'COMPLET', fn ($q) => $q->whereIn('product_id', $products ?: [0]))
                ->orderBy('product_id')->orderBy('lot_id')->get(['lot_id', 'qty_physical', 'avg_unit_cost']);
            if ($balances->isEmpty()) {
                throw $this->rule('product_ids', 'RIEN_A_COMPTER');
            }

            $id = (int) DB::table('inventories')->insertGetId([
                'organization_id' => $warehouse->organization_id, 'warehouse_id' => $warehouseId,
                'number' => DB::selectOne('SELECT sigls.next_document_number(?, ?) AS n', [$warehouse->organization_id, 'INV'])->n,
                'inventory_type' => $type, 'created_by' => $userId, 'notes' => $this->text($input['notes'] ?? null),
            ]);
            DB::table('inventory_lines')->insert($balances->map(fn ($b) => [
                'inventory_id' => $id, 'lot_id' => $b->lot_id, 'qty_theoretical' => $b->qty_physical, 'unit_cost' => $b->avg_unit_cost,
            ])->all());
            if ($type === 'COMPLET') {
                DB::table('warehouses')->where('id', $warehouseId)->update(['is_frozen' => true]);
            }

            return $id;
        });
    }

    /**
     * Saisie des comptages (US-702). Un comptage peut être corrigé tant que
     * l'inventaire n'est pas soumis.
     *
     * @param  list<array{line_id:int, qty_counted:float|int|string|null, variance_reason?:string|null}>  $lines
     */
    public function count(int $userId, int $id, array $lines): void
    {
        DB::transaction(function () use ($userId, $id, $lines) {
            $inventory = $this->lock($userId, $id, 'inventory.manage');
            if (! in_array($inventory->status, ['OUVERT', 'COMPTAGE'], true)) {
                throw $this->invalidState('not_counting');
            }
            foreach ($lines as $i => $line) {
                $updated = DB::table('inventory_lines')->where(['id' => (int) $line['line_id'], 'inventory_id' => $id])->update([
                    'qty_counted' => $line['qty_counted'] === null ? null : StockService::fromMilli(StockService::milli($line['qty_counted'])),
                    'variance_reason' => $this->text($line['variance_reason'] ?? null),
                    'counted_by' => $line['qty_counted'] === null ? null : $userId,
                    'counted_at' => $line['qty_counted'] === null ? null : now(),
                ]);
                if ($updated === 0) {
                    throw $this->rule("lines.{$i}.line_id", 'LIGNE_INCONNUE');
                }
            }
            DB::table('inventories')->where('id', $id)->update(['status' => 'COMPTAGE']);
        });
    }

    /** Fin du comptage : tout est compté, chaque écart est motivé. */
    public function submit(int $userId, int $id): void
    {
        DB::transaction(function () use ($userId, $id) {
            $inventory = $this->lock($userId, $id, 'inventory.manage');
            if (! in_array($inventory->status, ['OUVERT', 'COMPTAGE'], true)) {
                throw $this->invalidState('not_counting');
            }
            $lines = DB::table('inventory_lines')->where('inventory_id', $id)->get();
            if ($lines->contains(fn ($l) => $l->qty_counted === null)) {
                throw $this->rule('lines', 'COMPTAGE_INCOMPLET', ['count' => (string) $lines->whereNull('qty_counted')->count()]);
            }
            foreach ($lines as $l) {
                if (StockService::milli($l->qty_counted) !== StockService::milli($l->qty_theoretical) && mb_strlen((string) $l->variance_reason) < 3) {
                    throw $this->rule("lines.{$l->id}.variance_reason", 'MOTIF_ECART');
                }
            }
            DB::table('inventories')->where('id', $id)->update(['status' => 'A_VALIDER', 'submitted_at' => now(), 'status_reason' => null]);
        });
    }

    /**
     * Validation (US-704) : APPROUVE génère les ajustements et dégèle
     * l'entrepôt ; RENVOYE rouvre le comptage avec un motif.
     */
    public function validate(int $userId, int $id, string $decision, ?string $comment): void
    {
        $this->stock->guard(function () use ($userId, $id, $decision, $comment) {
            $inventory = $this->lock($userId, $id, 'stock.read');
            $finance = in_array((int) $inventory->warehouse_id, $this->access->warehouseIds($userId, 'inventory.finance'), true);
            if (! $finance) {
                $this->access->authorizeWarehouse($userId, (int) $inventory->warehouse_id, 'inventory.validate');
            }
            if ($inventory->status !== 'A_VALIDER') {
                throw $this->invalidState('not_submitted');
            }
            if ((int) $inventory->created_by === $userId) {
                throw ApiProblem::forbidden('SEPARATION_TACHES');
            }
            if ($decision === 'RENVOYE') {
                if (mb_strlen(trim((string) $comment)) < 3) {
                    throw $this->rule('comment', 'MOTIF_REQUIS');
                }
                DB::table('inventories')->where('id', $id)->update(['status' => 'COMPTAGE', 'status_reason' => trim((string) $comment)]);

                return;
            }

            $summary = $this->summary($id);
            $threshold = (float) config('sigls.stock.inventory_finance_threshold');
            if ($summary['abs_value'] > $threshold && ! $finance) {
                throw $this->rule('decision', 'VISA_FINANCIER', ['threshold' => number_format($threshold, 2, '.', ' ')]);
            }

            // Dégel avant les ajustements : le trigger refuse toute sortie d'un entrepôt gelé.
            DB::table('warehouses')->where('id', $inventory->warehouse_id)->update(['is_frozen' => false]);
            $lines = DB::table('inventory_lines as il')->join('stock_lots as l', 'l.id', '=', 'il.lot_id')
                ->where('il.inventory_id', $id)->orderBy('il.id')
                ->get(['il.*', 'l.product_id', 'l.status as lot_status', 'l.expiry_date']);
            foreach ($lines as $line) {
                $delta = StockService::milli($line->qty_counted) - StockService::milli($line->qty_theoretical);
                if ($delta === 0) {
                    continue;
                }
                $unavailable = $line->lot_status !== 'LIBERE' || ($line->expiry_date !== null && $line->expiry_date < now()->toDateString());
                $type = $delta > 0 ? 'AJUSTEMENT_POSITIF' : ($unavailable ? 'PERTE' : 'AJUSTEMENT_NEGATIF');
                DB::table('stock_movements')->insert([
                    'organization_id' => $inventory->organization_id, 'warehouse_id' => $inventory->warehouse_id,
                    'product_id' => $line->product_id, 'lot_id' => $line->lot_id, 'movement_type' => $type,
                    'direction' => $delta > 0 ? 1 : -1, 'quantity' => StockService::fromMilli(abs($delta)),
                    'unit_cost' => $line->unit_cost, 'source_type' => 'INVENTORY_LINE', 'source_id' => $line->id,
                    'reason' => mb_substr("{$inventory->number} : {$line->variance_reason}", 0, 1000), 'performed_by' => $userId,
                ]);
            }
            DB::table('inventories')->where('id', $id)->update([
                'status' => 'VALIDE', 'validated_by' => $userId, 'closed_at' => now(), 'status_reason' => $this->text($comment),
            ]);
        });
    }

    public function cancel(int $userId, int $id, string $reason): void
    {
        DB::transaction(function () use ($userId, $id, $reason) {
            $inventory = $this->lock($userId, $id, 'inventory.manage');
            if (! in_array($inventory->status, self::OPEN, true)) {
                throw $this->invalidState('closed');
            }
            DB::table('inventories')->where('id', $id)->update(['status' => 'ANNULE', 'closed_at' => now(), 'status_reason' => trim($reason)]);
            DB::table('warehouses')->where('id', $inventory->warehouse_id)->update(['is_frozen' => false]);
        });
    }

    /**
     * Écarts valorisés au coût moyen de l'ouverture (US-703).
     *
     * @return array{lines:int, counted:int, with_variance:int, value:float, abs_value:float}
     */
    public function summary(int $id): array
    {
        $row = DB::selectOne(<<<'SQL'
            SELECT COUNT(*) AS lines, COUNT(qty_counted) AS counted,
                   COUNT(*) FILTER (WHERE qty_counted IS NOT NULL AND qty_counted <> qty_theoretical) AS with_variance,
                   COALESCE(SUM((qty_counted - qty_theoretical) * COALESCE(unit_cost, 0)), 0) AS value,
                   COALESCE(SUM(ABS(qty_counted - qty_theoretical) * COALESCE(unit_cost, 0)), 0) AS abs_value
              FROM inventory_lines WHERE inventory_id = ?
            SQL, [$id]);

        return [
            'lines' => (int) $row->lines, 'counted' => (int) $row->counted, 'with_variance' => (int) $row->with_variance,
            'value' => round((float) $row->value, 2), 'abs_value' => round((float) $row->abs_value, 2),
        ];
    }

    /** @return list<int> produits en stock comptés le moins récemment */
    private function rotatingSelection(int $warehouseId): array
    {
        return array_map(fn ($r) => (int) $r->product_id, DB::select(<<<'SQL'
            SELECT b.product_id, MAX(i.closed_at) AS last_count
              FROM stock_balances b
              LEFT JOIN stock_lots l ON l.product_id = b.product_id
              LEFT JOIN inventory_lines il ON il.lot_id = l.id
              LEFT JOIN inventories i ON i.id = il.inventory_id AND i.status = 'VALIDE' AND i.warehouse_id = b.warehouse_id
             WHERE b.warehouse_id = ? AND b.qty_physical > 0
             GROUP BY b.product_id
             ORDER BY last_count NULLS FIRST, b.product_id
             LIMIT ?
            SQL, [$warehouseId, self::ROTATING_SIZE]));
    }

    private function lock(int $userId, int $id, string $capability): object
    {
        $inventory = DB::table('inventories')->where('id', $id)->lockForUpdate()->first();
        if ($inventory === null || ! in_array((int) $inventory->warehouse_id, $this->access->warehouseIds($userId, 'stock.read'), true)) {
            throw new ApiProblem('INTROUVABLE', 404);
        }
        $this->access->authorizeWarehouse($userId, (int) $inventory->warehouse_id, $capability);

        return $inventory;
    }

    private function text(mixed $value): ?string
    {
        $value = trim((string) ($value ?? ''));

        return $value === '' ? null : $value;
    }

    /** @param  array<string, string>  $params */
    public function rule(string $field, string $code, array $params = []): ApiProblem
    {
        return new ApiProblem('REGLE_METIER', 422, [], [[
            'field' => $field, 'code' => $code, 'message' => __("stock.inventory.rules.{$code}", $params),
        ]]);
    }

    public function invalidState(string $key): ApiProblem
    {
        return new ApiProblem('ETAT_INVALIDE', 409, [], [[
            'field' => 'status', 'code' => 'ETAT_INVALIDE', 'message' => __("stock.inventory.state.{$key}"),
        ]]);
    }
}
