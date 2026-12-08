<?php

namespace App\Services\Vsdc;

use App\Models\Company;
use App\Models\Product;
use App\Models\ZraItem;
use Illuminate\Support\Facades\DB;

/**
 * Gives every item a company reports to ZRA one item code (itemCd) that it keeps.
 *
 * A catalogue product is identified by its product id; a free-text line by its
 * normalised name and classification code, so typing the same thing again on a
 * later invoice reuses its code. Codes follow ZRA's layout:
 *   ZM + item type (1 raw, 2 finished, 3 service) + packaging unit + quantity unit + 7-digit number,
 * e.g. ZM2NTBA0000012. The number counts up per company and is never reused.
 */
class ZraItemRegistry
{
    public const COUNTRY = 'ZM';

    // Units for items whose product does not name ZRA units (and for typed-in lines): unit, per piece.
    public const PKG_UNIT = 'NT';
    public const QTY_UNIT = 'BA';

    /**
     * The ZRA item for a document line, created on first use.
     *
     * @param  string  $itemType  'goods' or 'service', as on the line
     * @param  string  $vatCatCd  the line's ZRA VAT category (A, B, C1…D)
     * @param  float  $price  the line's unit price, registered as the item's default price on creation
     */
    public function resolve(Company $company, ?int $productId, string $itemType, string $name, string $clsCd, string $vatCatCd, float $price): ZraItem
    {
        $product = $productId ? Product::withTrashed()->where('company_id', $company->id)->find($productId) : null;
        $name = $product?->name ?: $name;
        $units = [
            'pkg_unit_cd' => $product?->zra_pkg_unit_cd ?: self::PKG_UNIT,
            'qty_unit_cd' => $product?->zra_qty_unit_cd ?: self::QTY_UNIT,
        ];
        $key = $product ? null : $this->matchKey($name, $clsCd);

        $existing = $this->find($company, $product?->id, $key);
        if ($existing) {
            return $this->refresh($existing, $name, $clsCd, $vatCatCd, $units);
        }

        return DB::transaction(function () use ($company, $product, $key, $itemType, $name, $clsCd, $vatCatCd, $price, $units) {
            // Serialise numbering for the company; another request may have created the item meanwhile.
            Company::whereKey($company->id)->lockForUpdate()->first();

            if ($existing = $this->find($company, $product?->id, $key)) {
                return $this->refresh($existing, $name, $clsCd, $vatCatCd, $units);
            }

            $tyCd = $itemType === 'goods' ? '2' : '3';

            return ZraItem::create([
                'company_id'  => $company->id,
                'product_id'  => $product?->id,
                'match_key'   => $key,
                'item_cd'     => self::COUNTRY.$tyCd.$units['pkg_unit_cd'].$units['qty_unit_cd'].str_pad((string) $this->nextNumber($company), 7, '0', STR_PAD_LEFT),
                'item_nm'     => mb_substr($name, 0, 200),
                'item_cls_cd' => $clsCd,
                'item_ty_cd'  => $tyCd,
                'pkg_unit_cd' => $units['pkg_unit_cd'],
                'qty_unit_cd' => $units['qty_unit_cd'],
                'vat_cat_cd'  => $vatCatCd,
                'dft_prc'     => round($price, 2),
            ]);
        });
    }

    private function find(Company $company, ?int $productId, ?string $key): ?ZraItem
    {
        return ZraItem::where('company_id', $company->id)
            ->when($productId, fn ($q) => $q->where('product_id', $productId), fn ($q) => $q->where('match_key', $key))
            ->first();
    }

    /**
     * Keep the code, but follow a renamed, reclassified or re-taxed item. ZRA has
     * to be told about the change, so the item counts as unregistered again.
     * A typed-in item is found by its name, so only a product can be renamed; a
     * price change alone is not reported (the price is on every sale line anyway).
     */
    private function refresh(ZraItem $item, string $name, string $clsCd, string $vatCatCd, array $units): ZraItem
    {
        $name = $item->product_id ? mb_substr($name, 0, 200) : $item->item_nm;
        // A typed-in line has no units of its own: it keeps those it was registered with.
        $units = $item->product_id ? $units : $item->only('pkg_unit_cd', 'qty_unit_cd');

        $changes = array_diff_assoc(
            ['item_nm' => $name, 'item_cls_cd' => $clsCd, 'vat_cat_cd' => $vatCatCd] + $units,
            $item->only('item_nm', 'item_cls_cd', 'vat_cat_cd', 'pkg_unit_cd', 'qty_unit_cd'),
        );

        // The code keeps the units it was made with; ZRA is told the new ones.
        if ($changes !== []) {
            $item->update($changes + ['registered_at' => null]);
        }

        return $item;
    }

    private function nextNumber(Company $company): int
    {
        $max = ZraItem::where('company_id', $company->id)->pluck('item_cd')
            ->map(fn (string $cd) => (int) substr($cd, -7))
            ->max();

        return ((int) $max) + 1;
    }

    private function matchKey(string $name, string $clsCd): string
    {
        $normalised = mb_strtolower(preg_replace('/\s+/u', ' ', trim($name)));

        return sha1($normalised.'|'.$clsCd);
    }
}
