<?php

namespace App\Http\Controllers;

use App\Models\GoodsCode;
use App\Models\ServiceCode;
use App\Models\ZraItemClass;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * ZRA's item classification list (fetched from the VSDC) for the classification
 * pickers: searched by name or code, and a picked class made available as a
 * goods or service code, which is what document lines and products store.
 */
class ZraItemClassController extends Controller
{
    /** At most this many classes per search. */
    private const LIMIT = 30;

    public function search(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        if (mb_strlen($q) < 2) {
            return response()->json([]);
        }

        $like = '%'.addcslashes($q, '%_\\').'%';

        $classes = ZraItemClass::query()
            ->where('use_yn', true)
            ->where(fn ($w) => $w->where('item_cls_nm', 'like', $like)->orWhere('item_cls_cd', 'like', addcslashes($q, '%_\\').'%'))
            // Most specific classes first: those are the ones items are reported under.
            ->orderByDesc('item_cls_lvl')
            ->orderBy('item_cls_nm')
            ->limit(self::LIMIT)
            ->get(['item_cls_cd', 'item_cls_nm']);

        return response()->json($classes->map(fn (ZraItemClass $c) => ['code' => $c->item_cls_cd, 'name' => $c->item_cls_nm]));
    }

    /** Words that say nothing about what an item is. */
    private const NOISE = [
        'and', 'the', 'for', 'with', 'per', 'pcs', 'pc', 'pack', 'packs', 'box', 'boxes', 'unit', 'units', 'each', 'piece', 'pieces',
        'kg', 'kgs', 'ltr', 'litre', 'litres', 'liter', 'liters', 'ml', 'mls', 'gram', 'grams', 'size', 'small', 'medium', 'large',
        'new', 'assorted', 'various', 'other', 'item', 'items', 'product', 'products', 'service', 'services', 'supply', 'supplies',
    ];

    /**
     * Classification codes likely to fit an item, from its name: codes this company
     * already gives items with similar names, then ZRA's classes (or, before ZRA's list
     * is fetched, the codes known here) whose names share the most words with it.
     */
    public function suggest(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'type' => ['nullable', 'in:goods,service'],
        ]);
        $type = $data['type'] ?? 'goods';
        $words = self::words($data['name']);

        if ($words === []) {
            return response()->json(['used' => [], 'zra' => [], 'local' => []]);
        }

        $company = $request->user()->currentCompany;
        $model = $type === 'goods' ? GoodsCode::class : ServiceCode::class;

        // 1. What this company already uses for items named alike.
        $used = $company->products()
            ->where('item_type', $type)
            ->whereNotNull('cls_code_id')
            ->where(fn ($q) => collect($words)->each(fn ($w) => $q->orWhere('name', 'like', '%'.addcslashes($w, '%_\\').'%')))
            ->limit(50)
            ->get(['name', 'cls_code_id'])
            ->map(fn ($p) => ['product' => $p->name, 'score' => self::score($words, $p->name), 'cls_code_id' => $p->cls_code_id])
            ->sortByDesc('score')
            ->unique('cls_code_id')
            ->take(3);
        $codes = $model::whereIn('id', $used->pluck('cls_code_id'))->get(['id', 'name', 'hs_code'])->keyBy('id');
        $used = $used->filter(fn ($u) => $codes->has($u['cls_code_id']))
            ->map(fn ($u) => $codes[$u['cls_code_id']]->only('id', 'name', 'hs_code') + ['product' => $u['product']])
            ->values();

        $match = fn ($q, string $column) => $q->where(fn ($w) => collect($words)->each(
            fn ($word) => $w->orWhere($column, 'like', '%'.addcslashes($word, '%_\\').'%')
        ));

        // 2. ZRA's classes, best match first, the most specific of equal matches first.
        $zra = ZraItemClass::query()->where('use_yn', true)->tap(fn ($q) => $match($q, 'item_cls_nm'))
            ->limit(400)->get(['item_cls_cd', 'item_cls_nm', 'item_cls_lvl'])
            ->map(fn (ZraItemClass $c) => ['code' => $c->item_cls_cd, 'name' => $c->item_cls_nm, 'score' => self::score($words, $c->item_cls_nm) + (int) $c->item_cls_lvl / 100])
            ->filter(fn ($c) => $c['score'] >= 1)
            ->sortByDesc('score')
            ->reject(fn ($c) => $used->contains(fn ($u) => (string) $u['hs_code'] === $c['code']))
            ->take(6)
            ->map(fn ($c) => ['code' => $c['code'], 'name' => $c['name']])
            ->values();

        // 3. Before ZRA's list is fetched: the codes known here.
        $local = $zra->isEmpty()
            ? $model::query()->tap(fn ($q) => $match($q, 'name'))->limit(200)->get(['id', 'name', 'hs_code'])
                ->map(fn ($c) => $c->only('id', 'name', 'hs_code') + ['score' => self::score($words, $c->name)])
                ->filter(fn ($c) => $c['score'] >= 1)
                ->sortByDesc('score')
                ->reject(fn ($c) => $used->contains('id', $c['id']))
                ->take(6)
                ->map(fn ($c) => collect($c)->except('score')->all())
                ->values()
            : collect();

        return response()->json(['used' => $used, 'zra' => $zra, 'local' => $local]);
    }

    /** @return list<string> the words of a name that say what the item is */
    private static function words(string $name): array
    {
        preg_match_all('/\p{L}{3,}/u', mb_strtolower($name), $m);

        return array_values(array_unique(array_map(
            // "beans" finds "bean"; "cases" finds "case"
            fn ($w) => strlen($w) > 4 && str_ends_with($w, 's') && ! str_ends_with($w, 'ss') ? substr($w, 0, -1) : $w,
            array_diff($m[0], self::NOISE),
        )));
    }

    /** How many of the words a name contains, whole words counting more than parts of one. */
    private static function score(array $words, string $name): float
    {
        $name = mb_strtolower($name);
        $score = 0.0;
        foreach ($words as $w) {
            if (preg_match('/\b'.preg_quote($w, '/').'/u', $name)) {
                $score += 1;
            } elseif (str_contains($name, $w)) {
                $score += 0.5;
            }
        }

        return $score;
    }

    /** Make a ZRA class available as a goods or service code, returning it. */
    public function select(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:20', 'regex:/^[1-9][0-9]*$/',
                Rule::exists('zra_item_classes', 'item_cls_cd')->where('use_yn', true)],
            'type' => ['required', 'in:goods,service'],
        ]);

        $class = ZraItemClass::where('item_cls_cd', $data['code'])->firstOrFail();
        $model = $data['type'] === 'goods' ? GoodsCode::class : ServiceCode::class;

        $code = $model::firstOrCreate(
            ['hs_code' => (int) $class->item_cls_cd],
            ['name' => mb_substr($class->item_cls_nm, 0, 255), 'description' => 'ZRA item classification'],
        );

        return response()->json($code->only('id', 'name', 'hs_code'));
    }
}
