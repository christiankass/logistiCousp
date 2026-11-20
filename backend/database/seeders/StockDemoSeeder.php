<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Catalogue et stock de démonstration (développement uniquement) : quelques
 * catégories et produits bilingues, et un stock initial dans l'entrepôt
 * central INSP de Kinshasa. Ne crée rien en double : le stock initial n'est
 * posé que si l'entrepôt n'a encore aucun mouvement.
 */
class StockDemoSeeder extends Seeder
{
    public function run(int $userId, int $organizationId): void
    {
        $categories = [
            'EPI' => ['EPI', 'Équipements de protection individuelle', 'Personal protective equipment'],
            'MED' => ['MEDICAMENT', 'Médicaments', 'Medicines'],
            'CONS' => ['CONSOMMABLE', 'Consommables médicaux', 'Medical consumables'],
        ];
        $categoryIds = [];
        foreach ($categories as $code => [$kind, $fr, $en]) {
            DB::table('categories')->insertOrIgnore(['code' => $code, 'kind' => $kind, 'name' => json_encode(['fr' => $fr, 'en' => $en])]);
            $categoryIds[$code] = (int) DB::table('categories')->where('code', $code)->value('id');
        }

        // code => [catégorie, unité, fr, en, périssable, prix, lots [numéro, péremption (mois), quantité]]
        $products = [
            'EPI-GANT-NIT-M' => ['EPI', 'BTE', 'Gants nitrile taille M (boîte de 100)', 'Nitrile gloves size M (box of 100)', false, 6.5, [['SANS-LOT', null, 240]]],
            'EPI-MASQ-FFP2' => ['EPI', 'BTE', 'Masques FFP2 (boîte de 20)', 'FFP2 masks (box of 20)', false, 12.0, [['SANS-LOT', null, 85]]],
            'MED-PARA-500' => ['MED', 'BTE', 'Paracétamol 500 mg comprimés (boîte de 100)', 'Paracetamol 500 mg tablets (box of 100)', true, 3.2, [['PARA-2401', 4, 60], ['PARA-2407', 14, 150]]],
            'MED-SRO' => ['MED', 'PAQ', 'Sels de réhydratation orale', 'Oral rehydration salts', true, 0.4, [['SRO-2310', 20, 500]]],
            'CONS-SOL-HA' => ['CONS', 'FL', 'Solution hydroalcoolique 500 ml', 'Alcohol-based hand rub 500 ml', true, 2.8, [['SHA-2405', 9, 120]]],
            'CONS-SER-5ML' => ['CONS', 'PCE', 'Seringue 5 ml stérile', 'Sterile 5 ml syringe', false, 0.08, []],
        ];

        $warehouseId = DB::table('warehouses')->where(['organization_id' => $organizationId, 'code' => 'WH-KIN'])->value('id');
        $seedStock = $warehouseId !== null && ! DB::table('stock_movements')->where('warehouse_id', $warehouseId)->exists();

        foreach ($products as $code => [$category, $unit, $fr, $en, $perishable, $price, $lots]) {
            DB::table('products')->insertOrIgnore([
                'code' => $code, 'name' => json_encode(['fr' => $fr, 'en' => $en]),
                'category_id' => $categoryIds[$category], 'unit_code' => $unit,
                'is_perishable' => $perishable, 'is_lot_tracked' => $perishable,
                'reference_price' => $price,
            ]);
            if (! $seedStock) {
                continue;
            }
            $productId = (int) DB::table('products')->where('code', $code)->value('id');
            foreach ($lots as [$number, $months, $qty]) {
                DB::table('stock_lots')->insertOrIgnore([
                    'product_id' => $productId, 'lot_number' => $number,
                    'expiry_date' => $months === null ? null : now()->addMonths($months)->toDateString(),
                    'unit_cost' => $price,
                ]);
                DB::table('stock_movements')->insert([
                    'organization_id' => $organizationId, 'warehouse_id' => $warehouseId, 'product_id' => $productId,
                    'lot_id' => DB::table('stock_lots')->where(['product_id' => $productId, 'lot_number' => $number])->value('id'),
                    'movement_type' => 'STOCK_INITIAL', 'direction' => 1, 'quantity' => $qty, 'unit_cost' => $price,
                    'reason' => 'Démonstration / Demo', 'performed_by' => $userId,
                ]);
            }
        }

        if ($warehouseId !== null) {
            $gloves = DB::table('products')->where('code', 'EPI-GANT-NIT-M')->value('id');
            DB::table('stock_thresholds')->insertOrIgnore(['warehouse_id' => $warehouseId, 'product_id' => $gloves, 'min_qty' => 50]);
            $masks = DB::table('products')->where('code', 'EPI-MASQ-FFP2')->value('id');
            DB::table('stock_thresholds')->insertOrIgnore(['warehouse_id' => $warehouseId, 'product_id' => $masks, 'min_qty' => 100]);
        }
    }
}
