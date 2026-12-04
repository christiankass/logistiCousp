<?php

namespace App\Modules\Reporting\Services;

use App\Modules\Core\Exceptions\ApiProblem;
use App\Modules\Core\Support\ScopeAccess;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Indicateurs du tableau de bord (docs/05-algorithmes §5.7).
 *
 * Le périmètre est celui des organisations où l'utilisateur détient
 * report.read et où le module BI est actif, puis réduit par les filtres
 * (province, site, entrepôt, direction, catégorie). Les vues de stock
 * appartiennent au propriétaire et échappent à la RLS : chaque requête
 * filtre donc explicitement les organisations et entrepôts du périmètre.
 *
 * Indicateurs instantanés (état actuel) : disponibilité, rupture, valeur
 * proche de la péremption, disponibilité du parc, taux de maintenance.
 * Indicateurs de période (from, to inclus) : satisfaction, délai,
 * FEFO, consommation, coût logistique.
 *
 * Respect FEFO : une sortie (demande, urgence, transfert) d'un produit
 * périssable est une déviation si, au moment de la sortie, un autre lot du
 * même produit dans le même entrepôt, non périmé, libéré et de péremption
 * plus proche avait un solde positif (reconstitué à partir des mouvements).
 * Approximation assumée : les réservations faites pour d'autres demandes ne
 * sont pas déduites, ce qui peut compter comme déviation une sortie justifiée.
 *
 * @phpstan-type Scope array{orgs: list<int>, warehouses: list<int>, sites: list<int>, categories: list<int>|null, department: int|null, from: CarbonImmutable, to: CarbonImmutable}
 */
class IndicatorService
{
    public const MODULE = 'BI';

    public function __construct(private readonly ScopeAccess $access) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return Scope
     */
    public function scope(int $userId, string $capability, array $filters): array
    {
        $orgs = $this->access->orgIds($userId, $capability, self::MODULE);
        if (isset($filters['organization_id'])) {
            $orgs = array_values(array_intersect($orgs, [(int) $filters['organization_id']]));
        }
        if ($orgs === [] && ! isset($filters['organization_id'])) {
            throw ApiProblem::forbidden();
        }

        $sites = DB::table('sites')->whereIn('organization_id', $orgs);
        if (isset($filters['province_id'])) {
            $sites->where('province_id', (int) $filters['province_id']);
        }
        if (isset($filters['site_id'])) {
            $sites->where('id', (int) $filters['site_id']);
        }
        $siteIds = $sites->pluck('id')->map(fn ($v) => (int) $v)->all();

        $warehouses = DB::table('warehouses')->whereIn('organization_id', $orgs)->whereIn('site_id', $siteIds);
        if (isset($filters['warehouse_id'])) {
            $warehouses->where('id', (int) $filters['warehouse_id']);
        }

        $categories = null;
        if (isset($filters['category_id'])) {
            $categories = array_map(fn ($r) => (int) $r->id, DB::select(<<<'SQL'
                WITH RECURSIVE c AS (SELECT id FROM categories WHERE id = ? UNION SELECT k.id FROM categories k JOIN c ON k.parent_id = c.id)
                SELECT id FROM c
                SQL, [(int) $filters['category_id']]));
        }

        $to = isset($filters['to']) ? CarbonImmutable::parse((string) $filters['to']) : CarbonImmutable::today();
        $from = isset($filters['from']) ? CarbonImmutable::parse((string) $filters['from']) : $to->subDays(89);

        return [
            'orgs' => $orgs,
            'sites' => $siteIds,
            'warehouses' => $warehouses->pluck('id')->map(fn ($v) => (int) $v)->all(),
            'categories' => $categories,
            'department' => isset($filters['department_id']) ? (int) $filters['department_id'] : null,
            'from' => $from->startOfDay(),
            'to' => $to->startOfDay(),
        ];
    }

    /**
     * @param  Scope  $s
     * @return array<string, mixed>
     */
    public function summary(array $s): array
    {
        $stock = $this->stockCounts($s);
        $expiring = $this->expiring($s);
        $requests = $this->requests($s);
        $fefo = $this->fefo($s);
        $fleet = $this->fleet($s);
        $assets = $this->assets($s);
        $targets = (array) config('sigls.bi.targets');

        $rate = fn (float|int $num, float|int $den) => $den > 0 ? round($num / $den, 4) : null;

        return [
            'period' => ['from' => $s['from']->toDateString(), 'to' => $s['to']->toDateString()],
            'indicators' => [
                ['code' => 'stock_availability', 'kind' => 'rate', 'value' => $rate($stock['available'], $stock['total']), 'target' => $targets['stock_availability'] ?? null,
                    'better' => 'higher', 'snapshot' => true, 'numerator' => $stock['available'], 'denominator' => $stock['total']],
                ['code' => 'stockout', 'kind' => 'rate', 'value' => $rate($stock['out'], $stock['total']), 'target' => $targets['stockout'] ?? null,
                    'better' => 'lower', 'snapshot' => true, 'numerator' => $stock['out'], 'denominator' => $stock['total']],
                ['code' => 'expiring_value', 'kind' => 'money', 'currency' => 'USD', 'value' => $expiring['value'], 'target' => null,
                    'better' => 'lower', 'snapshot' => true, 'numerator' => $expiring['lots'], 'denominator' => null],
                ['code' => 'request_satisfaction', 'kind' => 'rate', 'value' => $rate($requests['received'], $requests['approved']), 'target' => $targets['request_satisfaction'] ?? null,
                    'better' => 'higher', 'snapshot' => false, 'numerator' => $requests['closed'], 'denominator' => null],
                ['code' => 'processing_time', 'kind' => 'days', 'value' => $requests['avg_days'], 'target' => $targets['processing_time'] ?? null,
                    'better' => 'lower', 'snapshot' => false, 'numerator' => $requests['delivered'], 'denominator' => null],
                ['code' => 'fefo_compliance', 'kind' => 'rate', 'value' => $rate($fefo['total'] - $fefo['deviations'], $fefo['total']), 'target' => $targets['fefo_compliance'] ?? null,
                    'better' => 'higher', 'snapshot' => false, 'numerator' => $fefo['total'] - $fefo['deviations'], 'denominator' => $fefo['total']],
                ['code' => 'fleet_availability', 'kind' => 'rate', 'value' => $rate($fleet['available'], $fleet['total']), 'target' => $targets['fleet_availability'] ?? null,
                    'better' => 'higher', 'snapshot' => true, 'numerator' => $fleet['available'], 'denominator' => $fleet['total']],
                ['code' => 'maintenance_rate', 'kind' => 'rate', 'value' => $rate($assets['down'], $assets['total']), 'target' => $targets['maintenance_rate'] ?? null,
                    'better' => 'lower', 'snapshot' => true, 'numerator' => $assets['down'], 'denominator' => $assets['total']],
            ],
            'consumption' => $this->consumption($s),
            'costs' => $this->costs($s),
            'warehouses' => $this->byWarehouse($s),
        ];
    }

    /**
     * Stock par entrepôt : références suivies, disponibles, en rupture, valeur.
     *
     * @param  Scope  $s
     * @return list<array<string, mixed>>
     */
    public function byWarehouse(array $s): array
    {
        $rows = DB::select(<<<SQL
            SELECT w.id, w.code, w.name, o.code AS organization_code,
                   COUNT(sp.product_id) AS total,
                   COUNT(sp.product_id) FILTER (WHERE sp.qty_available > 0) AS available,
                   COALESCE(SUM(sp.stock_value), 0) AS stock_value,
                   COALESCE((SELECT SUM(l.qty_physical * l.avg_unit_cost) FROM v_stock_by_lot l JOIN products lp ON lp.id = l.product_id
                              WHERE l.warehouse_id = w.id AND l.qty_physical > 0 AND l.expiry_date >= CURRENT_DATE AND l.expiry_date < CURRENT_DATE + 90
                                {$this->categoryClause('lp')}), 0) AS expiring_value
              FROM warehouses w
              JOIN organizations o ON o.id = w.organization_id
              LEFT JOIN (v_stock_by_product sp JOIN products p ON p.id = sp.product_id AND p.is_active {$this->categoryClause('p')})
                     ON sp.warehouse_id = w.id
             WHERE w.id = ANY(?::bigint[])
             GROUP BY w.id, w.code, w.name, o.code
             ORDER BY o.code, w.code
            SQL, [...$this->categoryBindings($s), ...$this->categoryBindings($s), $this->pg($s['warehouses'])]);

        return array_map(fn ($r) => [
            'id' => (int) $r->id, 'code' => $r->code, 'name' => $r->name, 'organization_code' => $r->organization_code,
            'references' => (int) $r->total, 'available' => (int) $r->available, 'out' => (int) $r->total - (int) $r->available,
            'availability' => (int) $r->total > 0 ? round((int) $r->available / (int) $r->total, 4) : null,
            'stock_value' => round((float) $r->stock_value, 2), 'expiring_value' => round((float) $r->expiring_value, 2),
        ], $rows);
    }

    /**
     * État du stock à une date (US-1003), reconstitué à partir des mouvements.
     *
     * @param  Scope  $s
     * @return list<array<string, mixed>>
     */
    public function stockAt(array $s, CarbonImmutable $date, string $locale): array
    {
        $rows = DB::select(<<<SQL
            SELECT o.code AS organization_code, w.code AS warehouse_code, p.code AS product_code,
                   COALESCE(p.name->>?, p.name->>'fr') AS product_name, p.unit_code, l.lot_number, l.expiry_date,
                   SUM(m.direction * m.quantity) AS quantity
              FROM stock_movements m
              JOIN warehouses w ON w.id = m.warehouse_id
              JOIN organizations o ON o.id = w.organization_id
              JOIN products p ON p.id = m.product_id {$this->categoryClause('p')}
              JOIN stock_lots l ON l.id = m.lot_id
             WHERE m.warehouse_id = ANY(?::bigint[]) AND m.occurred_at < ?
             GROUP BY o.code, w.code, p.code, p.name, p.unit_code, l.lot_number, l.expiry_date
            HAVING SUM(m.direction * m.quantity) <> 0
             ORDER BY o.code, w.code, p.code, l.expiry_date NULLS LAST, l.lot_number
            SQL, [$locale, ...$this->categoryBindings($s), $this->pg($s['warehouses']), $date->addDay()->startOfDay()]);

        return array_map(fn ($r) => [
            'organization_code' => $r->organization_code, 'warehouse_code' => $r->warehouse_code, 'product_code' => $r->product_code,
            'product_name' => $r->product_name, 'unit_code' => $r->unit_code, 'lot_number' => $r->lot_number,
            'expiry_date' => $r->expiry_date, 'quantity' => (float) $r->quantity,
        ], $rows);
    }

    /**
     * @param  Scope  $s
     * @return array{total: int, available: int, out: int}
     */
    private function stockCounts(array $s): array
    {
        $r = DB::selectOne(<<<SQL
            SELECT COUNT(*) AS total, COUNT(*) FILTER (WHERE sp.qty_available > 0) AS available
              FROM v_stock_by_product sp JOIN products p ON p.id = sp.product_id AND p.is_active {$this->categoryClause('p')}
             WHERE sp.warehouse_id = ANY(?::bigint[])
            SQL, [...$this->categoryBindings($s), $this->pg($s['warehouses'])]);

        return ['total' => (int) $r->total, 'available' => (int) $r->available, 'out' => (int) $r->total - (int) $r->available];
    }

    /**
     * @param  Scope  $s
     * @return array{value: float, lots: int}
     */
    private function expiring(array $s): array
    {
        $r = DB::selectOne(<<<SQL
            SELECT COALESCE(SUM(l.qty_physical * l.avg_unit_cost), 0) AS value, COUNT(*) AS lots
              FROM v_stock_by_lot l JOIN products p ON p.id = l.product_id {$this->categoryClause('p')}
             WHERE l.warehouse_id = ANY(?::bigint[]) AND l.qty_physical > 0
               AND l.expiry_date >= CURRENT_DATE AND l.expiry_date < CURRENT_DATE + 90
            SQL, [...$this->categoryBindings($s), $this->pg($s['warehouses'])]);

        return ['value' => round((float) $r->value, 2), 'lots' => (int) $r->lots];
    }

    /**
     * @param  Scope  $s
     * @return array{approved: float, received: float, closed: int, avg_days: float|null, delivered: int}
     */
    private function requests(array $s): array
    {
        [$filter, $bindings] = $this->requestFilter($s);
        $sat = DB::selectOne(<<<SQL
            SELECT COALESCE(SUM(i.qty_approved), 0) AS approved, COALESCE(SUM(i.qty_received), 0) AS received, COUNT(DISTINCT r.id) AS closed
              FROM logistics_requests r JOIN request_items i ON i.request_id = r.id AND i.qty_approved > 0
              JOIN products p ON p.id = i.product_id
             WHERE r.status = 'CLOTUREE' AND r.closed_at >= ? AND r.closed_at < ? {$filter}
            SQL, [$s['from'], $s['to']->addDay(), ...$bindings]);

        [$headFilter, $headBindings] = $this->requestFilter($s, false);
        $time = DB::selectOne(<<<SQL
            SELECT AVG(EXTRACT(EPOCH FROM d.delivered_at - r.submitted_at)) / 86400 AS days, COUNT(*) AS n
              FROM logistics_requests r
              JOIN LATERAL (SELECT MIN(h.changed_at) AS delivered_at FROM request_status_history h
                             WHERE h.request_id = r.id AND h.to_status IN ('LIVREE', 'PARTIELLEMENT_SERVIE')) d ON d.delivered_at IS NOT NULL
             WHERE d.delivered_at >= ? AND d.delivered_at < ?
               AND (?::bigint[] IS NULL OR EXISTS (SELECT 1 FROM request_items i JOIN products p ON p.id = i.product_id
                                                    WHERE i.request_id = r.id AND p.category_id = ANY(?::bigint[])))
               {$headFilter}
            SQL, [$s['from'], $s['to']->addDay(), ...$this->categoryBindings($s), ...$headBindings]);

        return [
            'approved' => (float) $sat->approved, 'received' => (float) $sat->received, 'closed' => (int) $sat->closed,
            'avg_days' => $time->days === null ? null : round((float) $time->days, 1), 'delivered' => (int) $time->n,
        ];
    }

    /**
     * Filtre commun des demandes : organisations, site destinataire,
     * direction, entrepôt source et catégorie (sur la ligne, alias i et p).
     *
     * @param  Scope  $s
     * @return array{0: string, 1: list<mixed>}
     */
    private function requestFilter(array $s, bool $withLines = true): array
    {
        $sql = ' AND r.organization_id = ANY(?::bigint[]) AND r.destination_site_id = ANY(?::bigint[])';
        $bindings = [$this->pg($s['orgs']), $this->pg($s['sites'])];
        if ($s['department'] !== null) {
            $sql .= ' AND r.department_id = ?';
            $bindings[] = $s['department'];
        }
        if ($withLines) {
            $sql .= ' AND (i.source_warehouse_id IS NULL OR i.source_warehouse_id = ANY(?::bigint[]))';
            $bindings[] = $this->pg($s['warehouses']);
            if ($s['categories'] !== null) {
                $sql .= ' AND p.category_id = ANY(?::bigint[])';
                $bindings[] = $this->pg($s['categories']);
            }
        }

        return [$sql, $bindings];
    }

    /**
     * @param  Scope  $s
     * @return array{total: int, deviations: int}
     */
    private function fefo(array $s): array
    {
        $r = DB::selectOne(<<<SQL
            SELECT COUNT(*) AS total,
                   COUNT(*) FILTER (WHERE EXISTS (
                     SELECT 1 FROM stock_lots l2
                      WHERE l2.product_id = m.product_id AND l2.id <> m.lot_id AND l2.status = 'LIBERE'
                        AND l2.expiry_date IS NOT NULL AND l2.expiry_date < l.expiry_date AND l2.expiry_date >= m.occurred_at::date
                        AND (SELECT COALESCE(SUM(m2.direction * m2.quantity), 0) FROM stock_movements m2
                              WHERE m2.warehouse_id = m.warehouse_id AND m2.lot_id = l2.id AND m2.occurred_at < m.occurred_at) > 0
                   )) AS deviations
              FROM stock_movements m
              JOIN stock_lots l ON l.id = m.lot_id AND l.expiry_date IS NOT NULL
              JOIN products p ON p.id = m.product_id AND p.is_perishable {$this->categoryClause('p')}
             WHERE m.movement_type IN ('SORTIE_DEMANDE', 'SORTIE_URGENCE', 'TRANSFERT_SORTIE')
               AND m.warehouse_id = ANY(?::bigint[]) AND m.occurred_at >= ? AND m.occurred_at < ?
               AND NOT EXISTS (SELECT 1 FROM stock_movements a WHERE a.reversal_of_id = m.id)
            SQL, [...$this->categoryBindings($s), $this->pg($s['warehouses']), $s['from'], $s['to']->addDay()]);

        return ['total' => (int) $r->total, 'deviations' => (int) $r->deviations];
    }

    /**
     * @param  Scope  $s
     * @return array{total: int, available: int}
     */
    private function fleet(array $s): array
    {
        $r = DB::selectOne(<<<'SQL'
            SELECT COUNT(*) FILTER (WHERE status <> 'REFORME') AS total, COUNT(*) FILTER (WHERE status IN ('DISPONIBLE', 'EN_MISSION')) AS available
              FROM vehicles WHERE organization_id = ANY(?::bigint[]) AND home_site_id = ANY(?::bigint[])
            SQL, [$this->pg($s['orgs']), $this->pg($s['sites'])]);

        return ['total' => (int) $r->total, 'available' => (int) $r->available];
    }

    /**
     * @param  Scope  $s
     * @return array{total: int, down: int}
     */
    private function assets(array $s): array
    {
        $category = $s['categories'] === null ? '' : ' AND category_id = ANY(?::bigint[])';
        $r = DB::selectOne(<<<SQL
            SELECT COUNT(*) FILTER (WHERE status <> 'REFORME') AS total, COUNT(*) FILTER (WHERE status IN ('EN_PANNE', 'EN_REPARATION')) AS down
              FROM assets WHERE organization_id = ANY(?::bigint[]) AND site_id = ANY(?::bigint[]) {$category}
            SQL, [$this->pg($s['orgs']), $this->pg($s['sites']), ...($s['categories'] === null ? [] : [$this->pg($s['categories'])])]);

        return ['total' => (int) $r->total, 'down' => (int) $r->down];
    }

    /**
     * Consommation en L/100 km par type de véhicule : litres des pleins de la
     * période, hors premier plein de chaque véhicule, sur la distance entre
     * le premier et le dernier relevé du compteur.
     *
     * @param  Scope  $s
     * @return list<array{vehicle_type: string, vehicles: int, liters: float, km: int, l_per_100km: float|null}>
     */
    private function consumption(array $s): array
    {
        $rows = DB::select(<<<'SQL'
            WITH f AS (
              SELECT v.id, v.vehicle_type, f.liters, f.odometer_km,
                     ROW_NUMBER() OVER (PARTITION BY v.id ORDER BY f.odometer_km, f.occurred_at) AS rn
                FROM fuel_records f JOIN vehicles v ON v.id = f.vehicle_id
               WHERE v.organization_id = ANY(?::bigint[]) AND v.home_site_id = ANY(?::bigint[])
                 AND f.occurred_at >= ? AND f.occurred_at < ?
            ), per AS (
              SELECT id, vehicle_type, SUM(liters) FILTER (WHERE rn > 1) AS liters, MAX(odometer_km) - MIN(odometer_km) AS km
                FROM f GROUP BY id, vehicle_type HAVING COUNT(*) > 1 AND MAX(odometer_km) > MIN(odometer_km)
            )
            SELECT vehicle_type, COUNT(*) AS vehicles, SUM(liters) AS liters, SUM(km) AS km FROM per GROUP BY vehicle_type ORDER BY vehicle_type
            SQL, [$this->pg($s['orgs']), $this->pg($s['sites']), $s['from'], $s['to']->addDay()]);

        return array_map(fn ($r) => [
            'vehicle_type' => $r->vehicle_type, 'vehicles' => (int) $r->vehicles, 'liters' => round((float) $r->liters, 2), 'km' => (int) $r->km,
            'l_per_100km' => (int) $r->km > 0 ? round((float) $r->liters / (int) $r->km * 100, 1) : null,
        ], $rows);
    }

    /**
     * Coût logistique de la période, par poste et par devise (les devises ne
     * sont pas converties) : achats reçus, carburant, maintenance validée.
     *
     * @param  Scope  $s
     * @return list<array{component: string, currency: string, amount: float}>
     */
    private function costs(array $s): array
    {
        $rows = DB::select(<<<SQL
            SELECT 'purchases' AS component, po.currency, SUM((di.quantity - di.qty_rejected) * di.unit_cost) AS amount
              FROM deliveries d JOIN delivery_items di ON di.delivery_id = d.id JOIN purchase_orders po ON po.id = d.purchase_order_id
              JOIN products p ON p.id = di.product_id {$this->categoryClause('p')}
             WHERE d.status = 'VALIDEE' AND d.origin_type = 'ACHAT' AND d.warehouse_id = ANY(?::bigint[])
               AND d.received_at >= ? AND d.received_at < ?
             GROUP BY po.currency
            UNION ALL
            SELECT 'fuel', f.currency, SUM(f.liters * f.unit_price)
              FROM fuel_records f JOIN vehicles v ON v.id = f.vehicle_id
             WHERE v.organization_id = ANY(?::bigint[]) AND v.home_site_id = ANY(?::bigint[]) AND f.unit_price IS NOT NULL
               AND f.occurred_at >= ? AND f.occurred_at < ?
             GROUP BY f.currency
            UNION ALL
            SELECT 'maintenance', t.currency, SUM(t.labor_cost + COALESCE((SELECT SUM(mp.quantity * COALESCE(mp.unit_cost, 0)) FROM maintenance_parts mp WHERE mp.ticket_id = t.id), 0))
              FROM maintenance_tickets t
              LEFT JOIN assets a ON a.id = t.asset_id LEFT JOIN vehicles v ON v.id = t.vehicle_id
             WHERE t.status = 'VALIDE' AND t.organization_id = ANY(?::bigint[]) AND COALESCE(a.site_id, v.home_site_id) = ANY(?::bigint[])
               AND t.resolved_at >= ? AND t.resolved_at < ?
             GROUP BY t.currency
            SQL, [
            ...$this->categoryBindings($s), $this->pg($s['warehouses']), $s['from'], $s['to']->addDay(),
            $this->pg($s['orgs']), $this->pg($s['sites']), $s['from'], $s['to']->addDay(),
            $this->pg($s['orgs']), $this->pg($s['sites']), $s['from'], $s['to']->addDay(),
        ]);

        return array_values(array_map(fn ($r) => ['component' => $r->component, 'currency' => $r->currency, 'amount' => round((float) $r->amount, 2)],
            array_filter($rows, fn ($r) => $r->amount !== null)));
    }

    private function categoryClause(string $alias): string
    {
        return "AND (?::bigint[] IS NULL OR {$alias}.category_id = ANY(?::bigint[]))";
    }

    /**
     * @param  Scope  $s
     * @return list<string|null>
     */
    private function categoryBindings(array $s): array
    {
        return [$this->pgOrNull($s['categories']), $this->pgOrNull($s['categories'])];
    }

    /** @param  list<int>  $ids */
    private function pg(array $ids): string
    {
        return '{'.implode(',', array_map('intval', $ids)).'}';
    }

    /** @param  list<int>|null  $ids */
    private function pgOrNull(?array $ids): ?string
    {
        return $ids === null ? null : $this->pg($ids);
    }
}
