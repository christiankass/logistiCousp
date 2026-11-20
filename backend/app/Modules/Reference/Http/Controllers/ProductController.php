<?php

namespace App\Modules\Reference\Http\Controllers;

use App\Modules\Core\Exceptions\ApiProblem;
use App\Modules\Core\Support\Access;
use App\Modules\Core\Support\Cursor;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Catalogue produits (US-302, US-304). Le catalogue est commun à la
 * plateforme ; le stock affiché ne porte que sur les entrepôts visibles.
 */
class ProductController
{
    public function __construct(private readonly Access $access) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'category_id' => ['nullable', 'integer'],
            'active' => ['nullable', 'in:0,1,true,false'],
            'warehouse_id' => ['nullable', 'integer'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
            'cursor' => ['nullable', 'string', 'max:200'],
        ]);
        $limit = (int) ($data['limit'] ?? 50);
        $offset = Cursor::decode($data['cursor'] ?? null);
        $userId = (int) $request->user()?->getAuthIdentifier();

        $warehouses = $this->access->warehouseIds($userId, 'stock.read');
        if (isset($data['warehouse_id'])) {
            $warehouses = array_values(array_intersect($warehouses, [(int) $data['warehouse_id']]));
        }

        $query = $this->baseQuery($warehouses);

        if (($q = trim((string) ($data['q'] ?? ''))) !== '') {
            // « gan nitril » trouve « Gants nitrile » : chaque mot doit figurer
            // dans le code ou un des libellés, ou le texte est proche (trigrammes).
            $words = preg_split('/\s+/', mb_strtolower($q)) ?: [];
            $query->where(function ($w) use ($words, $q) {
                $w->where(function ($all) use ($words) {
                    foreach ($words as $word) {
                        $like = '%'.addcslashes($word, '%_\\').'%';
                        $all->whereRaw("lower(p.code || ' ' || (p.name->>'fr') || ' ' || (p.name->>'en')) LIKE ?", [$like]);
                    }
                })
                    ->orWhereRaw("word_similarity(?, p.name->>'fr') > 0.5", [$q])
                    ->orWhereRaw("word_similarity(?, p.name->>'en') > 0.5", [$q])
                    ->orWhereExists(fn ($b) => $b->from('product_barcodes as b')->whereColumn('b.product_id', 'p.id')->where('b.barcode', $q));
            });
            $query->orderByRaw("GREATEST(word_similarity(?, p.name->>'fr'), word_similarity(?, p.name->>'en')) DESC", [$q, $q]);
        }
        if (isset($data['category_id'])) {
            $query->where('p.category_id', (int) $data['category_id']);
        }
        if (isset($data['active'])) {
            $query->where('p.is_active', in_array($data['active'], ['1', 'true'], true));
        }

        $rows = $query->orderBy('p.code')->offset($offset)->limit($limit + 1)->get();
        $more = $rows->count() > $limit;
        $rows = $rows->take($limit);

        return response()->json([
            'data' => $rows->map(fn ($p) => $this->present($p, $request))->values(),
            'next_cursor' => $more ? Cursor::encode($offset + $limit) : null,
        ]);
    }

    public function show(Request $request, int $product): JsonResponse
    {
        $userId = (int) $request->user()?->getAuthIdentifier();
        $row = $this->baseQuery($this->access->warehouseIds($userId, 'stock.read'))->where('p.id', $product)->first();
        if ($row === null) {
            throw new ApiProblem('INTROUVABLE', 404);
        }
        $barcodes = DB::table('product_barcodes')->where('product_id', $product)->orderBy('barcode')
            ->get(['barcode', 'pack_qty'])
            ->map(fn ($b) => ['barcode' => $b->barcode, 'pack_qty' => (float) $b->pack_qty])->all();

        return response()->json(['data' => $this->present($row, $request, true) + ['barcodes' => $barcodes]]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->access->authorize((int) $request->user()?->getAuthIdentifier(), 'catalog.manage');
        $data = $this->validated($request, null);

        $id = DB::table('products')->insertGetId($this->columns($data));

        return $this->show($request->merge(['translations' => 'all']), (int) $id)->setStatusCode(201);
    }

    public function update(Request $request, int $product): JsonResponse
    {
        $this->access->authorize((int) $request->user()?->getAuthIdentifier(), 'catalog.manage');
        $current = DB::table('products')->where('id', $product)->first();
        if ($current === null) {
            throw new ApiProblem('INTROUVABLE', 404);
        }
        $data = $this->validated($request, $current);
        DB::table('products')->where('id', $product)->update($this->columns($data));

        return $this->show($request->merge(['translations' => 'all']), $product);
    }

    /** @param  list<int>  $warehouses */
    private function baseQuery(array $warehouses): Builder
    {
        $locale = app()->getLocale();
        $stock = DB::table('v_stock_by_product')
            ->select('product_id')
            ->selectRaw('SUM(qty_physical) AS qty_physical, SUM(qty_available) AS qty_available')
            ->whereIn('warehouse_id', $warehouses === [] ? [0] : $warehouses)
            ->groupBy('product_id');

        return DB::table('products as p')
            ->join('categories as c', 'c.id', '=', 'p.category_id')
            ->join('units as u', 'u.code', '=', 'p.unit_code')
            ->leftJoinSub($stock, 'st', 'st.product_id', '=', 'p.id')
            ->select('p.*')
            ->selectRaw('sigls.label(p.name, ?) AS label', [$locale])
            ->selectRaw('sigls.label(c.name, ?) AS category_name, c.code AS category_code', [$locale])
            ->selectRaw('sigls.label(u.name, ?) AS unit_name', [$locale])
            ->selectRaw('COALESCE(st.qty_physical, 0) AS stock_physical, COALESCE(st.qty_available, 0) AS stock_available');
    }

    /** @return array<string, mixed> */
    private function present(object $p, Request $request, bool $forceTranslations = false): array
    {
        $out = [
            'id' => (int) $p->id,
            'code' => $p->code,
            'name' => $p->label,
            'category' => ['id' => (int) $p->category_id, 'code' => $p->category_code, 'name' => $p->category_name],
            'unit' => ['code' => $p->unit_code, 'name' => $p->unit_name],
            'is_perishable' => (bool) $p->is_perishable,
            'is_lot_tracked' => (bool) $p->is_lot_tracked,
            'requires_cold_chain' => (bool) $p->requires_cold_chain,
            'requires_qc' => (bool) $p->requires_qc,
            'min_shelf_life_days' => (int) $p->min_shelf_life_days,
            'reference_price' => $p->reference_price === null ? null : (float) $p->reference_price,
            'currency' => $p->currency,
            'is_active' => (bool) $p->is_active,
            'stock' => ['physical' => (float) $p->stock_physical, 'available' => (float) $p->stock_available],
        ];
        if ($forceTranslations || $request->query('translations') === 'all' || $request->input('translations') === 'all') {
            $name = json_decode((string) $p->name, true);
            $out['name_translations'] = ['fr' => $name['fr'] ?? '', 'en' => $name['en'] ?? ''];
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?object $current): array
    {
        $partial = $current !== null;
        $req = $partial ? 'sometimes' : 'required';
        $data = $request->validate([
            'code' => [$req, 'string', 'max:50', 'regex:/^[A-Za-z0-9._\-]+$/',
                Rule::unique('products', 'code')->ignore($current->id ?? null)],
            'name_fr' => [$req, 'string', 'min:2', 'max:200'],
            'name_en' => [$req, 'string', 'min:2', 'max:200'],
            'category_id' => [$req, 'integer', Rule::exists('categories', 'id')],
            'unit_code' => [$req, 'string', Rule::exists('units', 'code')],
            'is_perishable' => ['sometimes', 'boolean'],
            'is_lot_tracked' => ['sometimes', 'boolean'],
            'requires_cold_chain' => ['sometimes', 'boolean'],
            'requires_qc' => ['sometimes', 'boolean'],
            'min_shelf_life_days' => ['sometimes', 'integer', 'min:0', 'max:3650'],
            'reference_price' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:99999999999999'],
            'currency' => ['sometimes', 'string', 'in:USD,CDF'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        if ($current !== null) {
            $name = json_decode((string) $current->name, true);
            $data += [
                'code' => $current->code, 'name_fr' => $name['fr'] ?? '', 'name_en' => $name['en'] ?? '',
                'category_id' => $current->category_id, 'unit_code' => $current->unit_code,
                'is_perishable' => (bool) $current->is_perishable, 'is_lot_tracked' => (bool) $current->is_lot_tracked,
            ];
        }
        $data['code'] = strtoupper((string) $data['code']);

        // RG-12 : un produit périssable est forcément suivi par lot.
        if (($data['is_perishable'] ?? false) && ! ($data['is_lot_tracked'] ?? false)) {
            throw new ApiProblem('REGLE_METIER', 422, [], [[
                'field' => 'is_lot_tracked', 'code' => 'RG-12', 'message' => __('stock.rules.RG-12'),
            ]]);
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function columns(array $data): array
    {
        $cols = [
            'code' => $data['code'],
            'name' => json_encode(['fr' => trim((string) $data['name_fr']), 'en' => trim((string) $data['name_en'])], JSON_UNESCAPED_UNICODE),
            'category_id' => (int) $data['category_id'],
            'unit_code' => $data['unit_code'],
        ];
        foreach (['is_perishable', 'is_lot_tracked', 'requires_cold_chain', 'requires_qc', 'min_shelf_life_days', 'reference_price', 'currency', 'is_active'] as $field) {
            if (array_key_exists($field, $data)) {
                $cols[$field] = $data[$field];
            }
        }

        return $cols;
    }
}
