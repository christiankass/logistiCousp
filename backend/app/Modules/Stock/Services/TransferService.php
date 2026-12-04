<?php

namespace App\Modules\Stock\Services;

use App\Modules\Core\Exceptions\ApiProblem;
use App\Modules\Core\Support\Access;
use App\Modules\Core\Support\Notifier;
use Illuminate\Support\Facades\DB;

/**
 * Transferts entre entrepôts, y compris entre l'INSP et le COUSP
 * (US-601 à US-604, RG-16).
 *
 * BROUILLON → A_VALIDER → VALIDE → EXPEDIE → RECU | RECU_AVEC_ECART, ou ANNULE.
 * - Les lots sont choisis en FEFO à la création (ou imposés) ; la
 *   disponibilité est revérifiée à l'expédition.
 * - Validation par un responsable de l'entrepôt source autre que le
 *   créateur (RG-02).
 * - Expédition : TRANSFERT_SORTIE au coût moyen du lot, gardé sur la ligne.
 * - Réception : TRANSFERT_ENTREE de la quantité reçue au même coût ; tout
 *   écart exige un motif et reste tracé comme perte en transit.
 */
class TransferService
{
    public const STATUSES = ['BROUILLON', 'A_VALIDER', 'VALIDE', 'EXPEDIE', 'RECU', 'RECU_AVEC_ECART', 'ANNULE'];

    public const CANCELLABLE = ['BROUILLON', 'A_VALIDER', 'VALIDE'];

    public function __construct(
        private readonly Access $access,
        private readonly StockService $stock,
        private readonly Notifier $notifier,
    ) {}

    /**
     * @param  array{source_warehouse_id:int, dest_warehouse_id:int, notes?:string|null, submit?:bool, lines:list<array{product_id:int, quantity:float|int|string, lot_id?:int|null}>}  $input
     */
    public function create(int $userId, array $input): int
    {
        $source = (int) $input['source_warehouse_id'];
        $this->access->authorizeWarehouse($userId, $source, 'transfer.create');

        return $this->stock->guard(function () use ($userId, $input, $source) {
            $warehouse = $this->stock->lockWarehouse($source);
            $dest = DB::table('v_transfer_warehouses')->where('id', (int) $input['dest_warehouse_id'])->first();
            if ($dest === null || (int) $dest->id === $source) {
                throw $this->rule('dest_warehouse_id', 'DESTINATION_INVALIDE');
            }

            $planned = [];
            foreach ($input['lines'] as $i => $line) {
                $product = $this->stock->product((int) $line['product_id'], "lines.{$i}.product_id");
                $wanted = StockService::milli($line['quantity']);
                $candidates = DB::select('SELECT * FROM fefo_candidates(?, ?)', [$product->id, $source]);
                if (! empty($line['lot_id'])) {
                    $candidates = array_values(array_filter($candidates, fn ($c) => (int) $c->lot_id === (int) $line['lot_id']));
                }
                $available = array_sum(array_map(fn ($c) => StockService::milli($c->qty_available), $candidates));
                if ($available < $wanted) {
                    throw $this->rule("lines.{$i}.quantity", 'STOCK_INSUFFISANT', [
                        'product' => $product->code, 'available' => rtrim(rtrim(StockService::fromMilli($available), '0'), '.'),
                    ]);
                }
                foreach ($candidates as $c) {
                    if ($wanted <= 0) {
                        break;
                    }
                    $take = min(StockService::milli($c->qty_available), $wanted);
                    $planned[(int) $c->lot_id] = ($planned[(int) $c->lot_id] ?? 0) + $take;
                    $wanted -= $take;
                }
            }

            $id = (int) DB::table('transfers')->insertGetId([
                'organization_id' => $warehouse->organization_id,
                'number' => DB::selectOne('SELECT sigls.next_document_number(?, ?) AS n', [$warehouse->organization_id, 'TRF'])->n,
                'source_warehouse_id' => $source, 'dest_warehouse_id' => $dest->id, 'dest_organization_id' => $dest->organization_id,
                'status' => empty($input['submit']) ? 'BROUILLON' : 'A_VALIDER', 'created_by' => $userId,
                'notes' => $this->text($input['notes'] ?? null),
            ]);
            foreach ($planned as $lot => $milli) {
                DB::table('transfer_lines')->insert(['transfer_id' => $id, 'lot_id' => $lot, 'qty_shipped' => StockService::fromMilli($milli)]);
            }
            if (! empty($input['submit'])) {
                $this->notifyValidators($id);
            }

            return $id;
        });
    }

    public function submit(int $userId, int $id): void
    {
        DB::transaction(function () use ($userId, $id) {
            $transfer = $this->lock($userId, $id);
            if ($transfer->status !== 'BROUILLON') {
                throw $this->invalidState('not_draft');
            }
            if ((int) $transfer->created_by !== $userId) {
                $this->access->authorizeWarehouse($userId, (int) $transfer->source_warehouse_id, 'transfer.create');
            }
            DB::table('transfers')->where('id', $id)->update(['status' => 'A_VALIDER']);
            $this->notifyValidators($id);
        });
    }

    /** Validation par le responsable de l'entrepôt source (US-601). */
    public function validate(int $userId, int $id, string $decision, ?string $comment): void
    {
        DB::transaction(function () use ($userId, $id, $decision, $comment) {
            $transfer = $this->lock($userId, $id);
            $this->access->authorizeWarehouse($userId, (int) $transfer->source_warehouse_id, 'transfer.validate');
            if ($transfer->status !== 'A_VALIDER') {
                throw $this->invalidState('not_submitted');
            }
            if ((int) $transfer->created_by === $userId) {
                throw ApiProblem::forbidden('SEPARATION_TACHES');
            }
            if ($decision === 'REJETE') {
                if (mb_strlen(trim((string) $comment)) < 3) {
                    throw $this->rule('comment', 'MOTIF_REQUIS');
                }
                DB::table('transfers')->where('id', $id)->update(['status' => 'ANNULE', 'status_reason' => trim((string) $comment)]);

                return;
            }
            DB::table('transfers')->where('id', $id)->update(['status' => 'VALIDE', 'validated_by' => $userId]);
        });
    }

    /** Expédition (US-602) : sorties TRANSFERT_SORTIE lot par lot. */
    public function ship(int $userId, int $id): void
    {
        $this->stock->guard(function () use ($userId, $id) {
            $transfer = $this->lock($userId, $id);
            $this->access->authorizeWarehouse($userId, (int) $transfer->source_warehouse_id, 'stock.issue');
            if ($transfer->status !== 'VALIDE') {
                throw $this->invalidState('not_validated');
            }
            $warehouse = $this->stock->lockWarehouse((int) $transfer->source_warehouse_id);
            if ($warehouse->is_frozen) {
                throw new ApiProblem('ENTREPOT_GELE', 409);
            }
            $lines = DB::table('transfer_lines as tl')->join('stock_lots as l', 'l.id', '=', 'tl.lot_id')
                ->where('tl.transfer_id', $id)->orderBy('tl.id')->get(['tl.*', 'l.product_id', 'l.lot_number']);
            foreach ($lines as $i => $line) {
                $balance = DB::table('v_stock_by_lot')->where(['warehouse_id' => $transfer->source_warehouse_id, 'lot_id' => $line->lot_id])->first();
                if ($balance === null || StockService::milli($balance->qty_available) < StockService::milli($line->qty_shipped)) {
                    throw $this->rule("lines.{$i}.qty_shipped", 'LOT_INSUFFISANT', ['lot' => $line->lot_number]);
                }
                DB::table('transfer_lines')->where('id', $line->id)->update(['unit_cost' => $balance->avg_unit_cost]);
                DB::table('stock_movements')->insert([
                    'organization_id' => $transfer->organization_id, 'warehouse_id' => $transfer->source_warehouse_id,
                    'product_id' => $line->product_id, 'lot_id' => $line->lot_id, 'movement_type' => 'TRANSFERT_SORTIE', 'direction' => -1,
                    'quantity' => $line->qty_shipped, 'unit_cost' => $balance->avg_unit_cost, 'source_type' => 'TRANSFER_LINE',
                    'source_id' => $line->id, 'reason' => $transfer->number, 'performed_by' => $userId,
                ]);
            }
            DB::table('transfers')->where('id', $id)->update(['status' => 'EXPEDIE', 'shipped_at' => now(), 'shipped_by' => $userId]);

            $this->notifier->send($this->warehouseUsers((int) $transfer->dest_warehouse_id, 'stock.receive'), 'ALERTE_STOCK', 'transfer.shipped',
                ['number' => $transfer->number, 'source' => (string) DB::table('v_transfer_warehouses')->where('id', $transfer->source_warehouse_id)->value('code')],
                "/stock/transfers/{$id}");
        });
    }

    /**
     * Réception (US-603) : chaque ligne reçue, écart motivé.
     *
     * @param  list<array{line_id:int, qty_received:float|int|string, discrepancy_reason?:string|null}>  $input
     */
    public function receive(int $userId, int $id, array $input): void
    {
        $this->stock->guard(function () use ($userId, $id, $input) {
            $transfer = $this->lock($userId, $id);
            $this->access->authorizeWarehouse($userId, (int) $transfer->dest_warehouse_id, 'stock.receive');
            if ($transfer->status !== 'EXPEDIE') {
                throw $this->invalidState('not_shipped');
            }
            $lines = DB::table('transfer_lines as tl')->join('stock_lots as l', 'l.id', '=', 'tl.lot_id')
                ->where('tl.transfer_id', $id)->get(['tl.*', 'l.product_id'])->keyBy('id');
            $given = collect($input)->keyBy(fn ($l) => (int) $l['line_id']);
            if ($given->keys()->sort()->values()->all() !== $lines->keys()->map(fn ($k) => (int) $k)->sort()->values()->all()) {
                throw $this->rule('lines', 'LIGNES_INCOMPLETES');
            }
            $gap = false;
            foreach ($lines as $lineId => $line) {
                $received = StockService::milli($given[$lineId]['qty_received']);
                $reason = $this->text($given[$lineId]['discrepancy_reason'] ?? null);
                if ($received !== StockService::milli($line->qty_shipped)) {
                    $gap = true;
                    if ($reason === null || mb_strlen($reason) < 3) {
                        throw $this->rule("lines.{$lineId}.discrepancy_reason", 'MOTIF_ECART');
                    }
                }
                DB::table('transfer_lines')->where('id', $lineId)->update([
                    'qty_received' => StockService::fromMilli($received), 'discrepancy_reason' => $received === StockService::milli($line->qty_shipped) ? null : $reason,
                ]);
                if ($received > 0) {
                    DB::table('stock_movements')->insert([
                        'organization_id' => $transfer->dest_organization_id, 'warehouse_id' => $transfer->dest_warehouse_id,
                        'product_id' => $line->product_id, 'lot_id' => $line->lot_id, 'movement_type' => 'TRANSFERT_ENTREE', 'direction' => 1,
                        'quantity' => StockService::fromMilli($received), 'unit_cost' => $line->unit_cost, 'source_type' => 'TRANSFER_LINE',
                        'source_id' => $lineId, 'reason' => $transfer->number, 'performed_by' => $userId,
                    ]);
                }
            }
            DB::table('transfers')->where('id', $id)->update([
                'status' => $gap ? 'RECU_AVEC_ECART' : 'RECU', 'received_at' => now(), 'received_by' => $userId,
            ]);
            if ($gap) {
                $this->notifier->send([(int) $transfer->created_by], 'ALERTE_STOCK', 'transfer.discrepancy', ['number' => $transfer->number],
                    "/stock/transfers/{$id}", 'ATTENTION');
            }
        });
    }

    public function cancel(int $userId, int $id, string $reason): void
    {
        DB::transaction(function () use ($userId, $id, $reason) {
            $transfer = $this->lock($userId, $id);
            if (! in_array($transfer->status, self::CANCELLABLE, true)) {
                throw $this->invalidState('not_cancellable');
            }
            if ((int) $transfer->created_by !== $userId) {
                $this->access->authorizeWarehouse($userId, (int) $transfer->source_warehouse_id, 'transfer.validate');
            }
            DB::table('transfers')->where('id', $id)->update(['status' => 'ANNULE', 'status_reason' => trim($reason)]);
        });
    }

    /**
     * Utilisateurs actifs dont un rôle donnant la capacité couvre
     * l'entrepôt (organisation, site ou entrepôt), quelle que soit
     * l'organisation de l'utilisateur courant.
     *
     * @return list<int>
     */
    public function warehouseUsers(int $warehouseId, string $capability): array
    {
        $warehouse = DB::table('v_transfer_warehouses')->where('id', $warehouseId)->first();
        if ($warehouse === null) {
            return [];
        }

        return DB::table('users as u')->join('user_role_scopes as urs', 'urs.user_id', '=', 'u.id')->join('roles as r', 'r.id', '=', 'urs.role_id')
            ->where('u.status', 'ACTIF')->whereIn('r.code', $this->access->rolesFor($capability))
            ->where(fn ($w) => $w->where(fn ($o) => $o->where('urs.scope_type', 'ORGANISATION')->where('urs.scope_id', $warehouse->organization_id))
                ->orWhere(fn ($o) => $o->where('urs.scope_type', 'SITE')->where('urs.scope_id', $warehouse->site_id))
                ->orWhere(fn ($o) => $o->where('urs.scope_type', 'ENTREPOT')->where('urs.scope_id', $warehouseId)))
            ->distinct()->orderBy('u.id')->pluck('u.id')->map(fn ($v) => (int) $v)->all();
    }

    private function notifyValidators(int $id): void
    {
        $transfer = DB::table('transfers')->where('id', $id)->first();
        $users = array_values(array_filter($this->warehouseUsers((int) $transfer->source_warehouse_id, 'transfer.validate'),
            fn (int $u) => $u !== (int) $transfer->created_by));
        $this->notifier->send($users, 'VALIDATION', 'transfer.to_validate', [
            'number' => $transfer->number,
            'destination' => (string) DB::table('v_transfer_warehouses')->where('id', $transfer->dest_warehouse_id)->value('code'),
        ], "/stock/transfers/{$id}", 'ATTENTION');
    }

    /** Transfert visible si l'utilisateur lit le stock de la source ou de la destination. */
    private function lock(int $userId, int $id): object
    {
        $transfer = DB::table('transfers')->where('id', $id)->lockForUpdate()->first();
        $visible = $this->access->warehouseIds($userId, 'stock.read');
        if ($transfer === null || (! in_array((int) $transfer->source_warehouse_id, $visible, true) && ! in_array((int) $transfer->dest_warehouse_id, $visible, true))) {
            throw new ApiProblem('INTROUVABLE', 404);
        }

        return $transfer;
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
            'field' => $field, 'code' => $code, 'message' => __("stock.transfer.rules.{$code}", $params),
        ]]);
    }

    public function invalidState(string $key): ApiProblem
    {
        return new ApiProblem('ETAT_INVALIDE', 409, [], [[
            'field' => 'status', 'code' => 'ETAT_INVALIDE', 'message' => __("stock.transfer.state.{$key}"),
        ]]);
    }
}
