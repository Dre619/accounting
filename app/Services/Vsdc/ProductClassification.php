<?php

namespace App\Services\Vsdc;

use App\Models\Product;

/**
 * Keeps a product's ZRA classification and its document lines in step, so the code is
 * chosen once per product rather than on every invoice or bill:
 *  - a line for a product, saved without a code, takes the product's code and item type
 *    (and its VAT rate when the line names none);
 *  - a code chosen on a line for a product that has none becomes the product's.
 */
class ProductClassification
{
    /**
     * @param  array<string, mixed>  $line  a line as submitted
     * @return array<string, mixed>  the line, completed from its product
     */
    public static function fill(int $companyId, array $line): array
    {
        $product = self::product($companyId, $line);
        if (! $product) {
            return $line;
        }

        if (empty($line['cls_code_id']) && $product->cls_code_id) {
            $line['cls_code_id'] = $product->cls_code_id;
            $line['item_type'] = $product->item_type ?: ($line['item_type'] ?? 'goods');
        }

        // Only when the line says nothing about VAT: an explicit "no VAT" stays.
        if (! array_key_exists('tax_rate_id', $line) && $product->tax_rate_id) {
            $line['tax_rate_id'] = $product->tax_rate_id;
        }

        return $line;
    }

    /** Give the line's product the line's code, when the product has none yet. */
    public static function learn(int $companyId, array $line): void
    {
        if (empty($line['cls_code_id'])) {
            return;
        }

        $product = self::product($companyId, $line);
        if ($product && ! $product->cls_code_id) {
            $product->forceFill([
                'cls_code_id' => $line['cls_code_id'],
                'item_type'   => $line['item_type'] ?? $product->item_type,
            ])->save();
        }
    }

    private static function product(int $companyId, array $line): ?Product
    {
        return empty($line['product_id'])
            ? null
            : Product::where('company_id', $companyId)->find($line['product_id']);
    }
}
