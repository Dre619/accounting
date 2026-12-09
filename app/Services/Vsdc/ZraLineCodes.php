<?php

namespace App\Services\Vsdc;

use App\Models\Bill;
use App\Models\GoodsCode;
use App\Models\Invoice;
use App\Models\ServiceCode;
use App\Models\ZraItemClass;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

/**
 * Lets an issued invoice or approved bill that has not reached ZRA get the classification
 * codes its lines lack. Those documents can no longer be edited, and a code changes no amount,
 * so this is the one thing on their lines that may still be set.
 */
class ZraLineCodes
{
    /**
     * What the document page needs to offer it, or null when nothing is missing.
     *
     * @return array{lines: list<array{id: int, description: string, item_type: string}>, goodsCodes: mixed, serviceCodes: mixed, zraSearch: bool}|null
     */
    public function panel(Invoice|Bill $document): ?array
    {
        if (! $this->open($document)) {
            return null;
        }

        $lines = $document->items()->whereNull('cls_code_id')->orderBy('id')->get(['id', 'description', 'item_type']);
        if ($lines->isEmpty()) {
            return null;
        }

        return [
            'lines'        => $lines->map(fn ($l) => ['id' => $l->id, 'description' => $l->description, 'item_type' => $l->item_type ?: 'service'])->all(),
            'goodsCodes'   => GoodsCode::orderBy('name')->get(['id', 'name', 'hs_code']),
            'serviceCodes' => ServiceCode::orderBy('name')->get(['id', 'name', 'hs_code']),
            'zraSearch'    => ZraItemClass::query()->exists(),
        ];
    }

    /**
     * Give one line its code; the line's product learns it too when it has none.
     *
     * @throws RuntimeException when the document can no longer take it
     */
    public function set(Invoice|Bill $document, Model $line, string $itemType, int $codeId): void
    {
        if (! $this->open($document)) {
            throw new RuntimeException('This document is already with ZRA, or is not yet issued: its lines cannot be changed here.');
        }

        $exists = $itemType === 'goods' ? GoodsCode::whereKey($codeId)->exists() : ServiceCode::whereKey($codeId)->exists();
        if (! $exists) {
            throw new RuntimeException('Choose a ZRA classification code from the list.');
        }

        $line->forceFill(['item_type' => $itemType, 'cls_code_id' => $codeId])->save();
        ProductClassification::learn($document->company_id, [
            'product_id' => $line->product_id, 'item_type' => $itemType, 'cls_code_id' => $codeId,
        ]);
    }

    /** Issued (or approved), not yet on ZRA, and not on its way there. */
    private function open(Invoice|Bill $document): bool
    {
        $company = $document->company;

        return $document->status !== 'draft'
            && $document->status !== 'void'
            && ! $document->zra_submitted_at
            && ! $document->vsdcRequest?->isActive()
            && $company->hasFeature('zra_vsdc')
            && $company->usesZraCodes();
    }
}
