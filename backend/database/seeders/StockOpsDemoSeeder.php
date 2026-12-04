<?php

namespace Database\Seeders;

use App\Modules\Stock\Services\InventoryService;
use App\Modules\Stock\Services\TransferService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Inventaires et transferts de démonstration, passés par les services :
 * - un inventaire ciblé de l'entrepôt WH-KIN de l'INSP, compté par
 *   magasinier@ avec un écart motivé, à valider par logistique@ ;
 * - un transfert INSP → COUSP expédié il y a 6 jours (en retard), à
 *   réceptionner par logistique.cousp@ ;
 * - un transfert soumis, à valider par logistique@.
 */
class StockOpsDemoSeeder extends Seeder
{
    /** @param  array<string, int>  $organizations  code => id */
    public function run(array $organizations): void
    {
        $keeper = (int) DB::table('users')->where('email', 'magasinier@sigls.local')->value('id');
        $manager = (int) DB::table('users')->where('email', 'logistique@sigls.local')->value('id');
        $source = (int) DB::table('warehouses')->where(['organization_id' => $organizations['INSP'], 'code' => 'WH-KIN'])->value('id');
        $dest = (int) DB::table('warehouses')->where(['organization_id' => $organizations['COUSP'], 'code' => 'WH-KIN'])->value('id');
        if ($keeper === 0 || $manager === 0 || $source === 0 || $dest === 0 || DB::table('transfers')->exists()) {
            return;
        }
        $product = fn (string $code) => (int) DB::table('products')->where('code', $code)->value('id');

        $inventories = app(InventoryService::class);
        $inventory = $inventories->open($keeper, [
            'warehouse_id' => $source, 'inventory_type' => 'CIBLE', 'product_ids' => [$product('EPI-MASQ-FFP2'), $product('CONS-SOL-HA')],
            'notes' => 'Contrôle trimestriel des EPI / Quarterly PPE check',
        ]);
        $lines = DB::table('inventory_lines as il')->join('stock_lots as l', 'l.id', '=', 'il.lot_id')->join('products as p', 'p.id', '=', 'l.product_id')
            ->where('il.inventory_id', $inventory)->get(['il.id', 'il.qty_theoretical', 'p.code']);
        $inventories->count($keeper, $inventory, $lines->map(fn ($l) => $l->code === 'EPI-MASQ-FFP2'
            ? ['line_id' => (int) $l->id, 'qty_counted' => (float) $l->qty_theoretical - 5, 'variance_reason' => 'Carton entamé, 5 boîtes manquantes / Opened carton, 5 boxes missing']
            : ['line_id' => (int) $l->id, 'qty_counted' => (float) $l->qty_theoretical])->values()->all());
        $inventories->submit($keeper, $inventory);

        $transfers = app(TransferService::class);
        $shipped = $transfers->create($keeper, [
            'source_warehouse_id' => $source, 'dest_warehouse_id' => $dest, 'submit' => true,
            'notes' => 'Renfort pour la riposte choléra / Support for the cholera response',
            'lines' => [['product_id' => $product('MED-SRO'), 'quantity' => 100], ['product_id' => $product('EPI-GANT-NIT-M'), 'quantity' => 40]],
        ]);
        $transfers->validate($manager, $shipped, 'APPROUVE', null);
        $transfers->ship($keeper, $shipped);
        DB::table('transfers')->where('id', $shipped)->update(['shipped_at' => now()->subDays(6), 'created_at' => now()->subDays(7)]);
        DB::table('notifications')->where(['template_key' => 'transfer.to_validate', 'link' => "/stock/transfers/{$shipped}"])->update(['read_at' => now()->subDays(7)]);

        $transfers->create($keeper, [
            'source_warehouse_id' => $source, 'dest_warehouse_id' => $dest, 'submit' => true,
            'lines' => [['product_id' => $product('MED-PARA-500'), 'quantity' => 60]],
        ]);
    }
}
