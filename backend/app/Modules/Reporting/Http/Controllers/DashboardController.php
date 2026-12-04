<?php

namespace App\Modules\Reporting\Http\Controllers;

use App\Modules\Core\Exceptions\ApiProblem;
use App\Modules\Core\Support\ScopeAccess;
use App\Modules\Reporting\Services\IndicatorService;
use App\Modules\Reporting\Services\SpreadsheetWriter;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Tableau de bord (§5.7) et exports CSV / XLSX (ENF-I2).
 *
 * Écart assumé avec docs/06-api : les exports sont produits de manière
 * synchrone (jeux de données bornés au périmètre de l'utilisateur), sans
 * 202 ni URL de suivi. Chaque export est tracé dans le journal d'audit
 * (action EXPORT).
 *
 * @phpstan-import-type Scope from IndicatorService
 */
class DashboardController
{
    public const REPORTS = ['indicators', 'warehouses', 'stock-at-date'];

    public function __construct(private readonly IndicatorService $indicators, private readonly SpreadsheetWriter $writer) {}

    /** GET /dashboard/summary?from=&to=&organization_id=&province_id=&site_id=&warehouse_id=&department_id=&category_id= */
    public function summary(Request $request): JsonResponse
    {
        $scope = $this->indicators->scope($this->user($request), 'report.read', $this->filters($request));

        return response()->json(['data' => $this->indicators->summary($scope), 'can' => ['export' => $this->canExport($request)]]);
    }

    /** GET /dashboard/options : listes des filtres, limitées au périmètre. */
    public function options(Request $request): JsonResponse
    {
        $scope = $this->indicators->scope($this->user($request), 'report.read', []);
        $orgs = $scope['orgs'];
        $locale = app()->getLocale();

        return response()->json(['data' => [
            'organizations' => DB::table('organizations')->whereIn('id', $orgs)->orderBy('code')->get(['id', 'code', 'name']),
            'provinces' => DB::table('provinces')->whereIn('id', DB::table('sites')->whereIn('organization_id', $orgs)->select('province_id'))->orderBy('name')->get(['id', 'code', 'name']),
            'sites' => DB::table('sites')->whereIn('organization_id', $orgs)->where('is_active', true)->orderBy('code')->get(['id', 'code', 'name', 'organization_id', 'province_id']),
            'warehouses' => DB::table('warehouses')->whereIn('organization_id', $orgs)->where('is_active', true)->orderBy('code')->get(['id', 'code', 'name', 'organization_id', 'site_id']),
            'departments' => DB::table('departments')->whereIn('organization_id', $orgs)->where('is_active', true)->orderBy('code')->get(['id', 'code', 'name', 'organization_id']),
            'categories' => DB::table('categories')->orderBy('code')->get(['id', 'code', 'parent_id', DB::raw("COALESCE(name->>'{$locale}', name->>'fr') AS name")]),
            'reports' => self::REPORTS,
        ]]);
    }

    /** GET /reports/{code}?format=csv|xlsx&date= + filtres du tableau de bord */
    public function report(Request $request, string $code): Response
    {
        $data = $request->validate([
            'format' => ['required', Rule::in(['csv', 'xlsx'])],
            'date' => ['nullable', 'date', 'before_or_equal:today'],
        ]);
        if (! in_array($code, self::REPORTS, true)) {
            throw new ApiProblem('INTROUVABLE', 404);
        }
        $filters = $this->filters($request);
        $scope = $this->indicators->scope($this->user($request), 'report.export', $filters);
        $locale = app()->getLocale();
        $date = CarbonImmutable::parse((string) ($data['date'] ?? 'today'));

        [$headers, $rows] = match ($code) {
            'indicators' => $this->indicatorRows($scope),
            'warehouses' => $this->warehouseRows($scope),
            'stock-at-date' => $this->stockRows($scope, $date, $locale),
        };

        $suffix = $code === 'stock-at-date' ? $date->toDateString() : $scope['from']->toDateString().'_'.$scope['to']->toDateString();
        $name = __('reporting.reports.'.str_replace('-', '_', $code)).'_'.$suffix;
        $file = preg_replace('/[^A-Za-z0-9_.-]+/', '-', iconv('UTF-8', 'ASCII//TRANSLIT', $name) ?: $code).'.'.$data['format'];

        DB::table('audit_logs')->insert([
            'organization_id' => count($scope['orgs']) === 1 ? $scope['orgs'][0] : null,
            'user_id' => $this->user($request), 'action' => 'EXPORT', 'entity' => 'reports', 'entity_id' => null,
            'new_values' => json_encode(['report' => $code, 'format' => $data['format'], 'rows' => count($rows), 'filters' => $filters + ($code === 'stock-at-date' ? ['date' => $date->toDateString()] : [])]),
            'ip_address' => $request->ip(), 'request_id' => $request->attributes->get('request_id'),
        ]);

        $body = $data['format'] === 'csv'
            ? $this->writer->csv($headers, $rows, $locale)
            : $this->writer->xlsx(__('reporting.reports.'.str_replace('-', '_', $code)), $headers, $rows);

        return response($body, 200, [
            'Content-Type' => $data['format'] === 'csv' ? 'text/csv; charset=UTF-8' : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="'.$file.'"',
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * @param  Scope  $scope
     * @return array{0: list<string>, 1: list<list<string|int|float|null>>}
     */
    private function indicatorRows(array $scope): array
    {
        $summary = $this->indicators->summary($scope);
        $rows = [];
        foreach ($summary['indicators'] as $i) {
            $rows[] = [
                __('reporting.indicators.'.$i['code']), $i['value'] === null ? null : (float) $i['value'],
                __('reporting.kinds.'.$i['kind'].(isset($i['currency']) ? '_'.$i['currency'] : '')),
                $i['target'] === null ? null : (float) $i['target'], __($i['snapshot'] ? 'reporting.snapshot' : 'reporting.period', $summary['period']),
            ];
        }
        foreach ($summary['consumption'] as $c) {
            $rows[] = [__('reporting.indicators.consumption', ['type' => __('reporting.vehicle_types.'.$c['vehicle_type'])]), $c['l_per_100km'], __('reporting.kinds.l_per_100km'), null, __('reporting.period', $summary['period'])];
        }
        foreach ($summary['costs'] as $c) {
            $rows[] = [__('reporting.costs.'.$c['component']), $c['amount'], $c['currency'], null, __('reporting.period', $summary['period'])];
        }

        return [[__('reporting.columns.indicator'), __('reporting.columns.value'), __('reporting.columns.unit'), __('reporting.columns.target'), __('reporting.columns.basis')], $rows];
    }

    /**
     * @param  Scope  $scope
     * @return array{0: list<string>, 1: list<list<string|int|float|null>>}
     */
    private function warehouseRows(array $scope): array
    {
        $rows = array_map(fn ($w) => [
            $w['organization_code'], $w['code'], $w['name'], $w['references'], $w['available'], $w['out'],
            $w['availability'] === null ? null : (float) $w['availability'], (float) $w['stock_value'], (float) $w['expiring_value'],
        ], $this->indicators->byWarehouse($scope));

        return [array_map(fn ($k) => __('reporting.columns.'.$k), ['organization', 'warehouse', 'name', 'references', 'available', 'out', 'availability', 'stock_value', 'expiring_value']), $rows];
    }

    /**
     * @param  Scope  $scope
     * @return array{0: list<string>, 1: list<list<string|int|float|null>>}
     */
    private function stockRows(array $scope, CarbonImmutable $date, string $locale): array
    {
        $rows = array_map(fn ($r) => [
            $r['organization_code'], $r['warehouse_code'], $r['product_code'], $r['product_name'], $r['unit_code'], $r['lot_number'], $r['expiry_date'], $r['quantity'],
        ], $this->indicators->stockAt($scope, $date, $locale));

        return [array_map(fn ($k) => __('reporting.columns.'.$k), ['organization', 'warehouse', 'product_code', 'product', 'unit', 'lot', 'expiry', 'quantity']), $rows];
    }

    /** @return array<string, mixed> */
    private function filters(Request $request): array
    {
        return array_filter($request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'organization_id' => ['nullable', 'integer'],
            'province_id' => ['nullable', 'integer'],
            'site_id' => ['nullable', 'integer'],
            'warehouse_id' => ['nullable', 'integer'],
            'department_id' => ['nullable', 'integer'],
            'category_id' => ['nullable', 'integer'],
        ]), fn ($v) => $v !== null);
    }

    private function canExport(Request $request): bool
    {
        return app(ScopeAccess::class)->orgIds($this->user($request), 'report.export', IndicatorService::MODULE) !== [];
    }

    private function user(Request $request): int
    {
        return (int) $request->user()?->getAuthIdentifier();
    }
}
