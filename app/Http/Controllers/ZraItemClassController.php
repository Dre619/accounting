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
