<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CreditNoteItem extends Model
{
    protected $fillable = [
        'credit_note_id', 'invoice_item_id', 'account_id', 'product_id', 'tax_rate_id',
        'description', 'quantity', 'unit_price', 'discount_percent', 'subtotal', 'tax_amount', 'total',
        'item_type', 'cls_code_id', 'sort_order',
    ];

    protected $casts = [
        'quantity'         => 'decimal:3',
        'unit_price'       => 'decimal:2',
        'discount_percent' => 'decimal:2',
        'subtotal'         => 'decimal:2',
        'tax_amount'       => 'decimal:2',
        'total'            => 'decimal:2',
    ];

    public function creditNote(): BelongsTo
    {
        return $this->belongsTo(CreditNote::class);
    }

    public function invoiceItem(): BelongsTo
    {
        return $this->belongsTo(InvoiceItem::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function taxRate(): BelongsTo
    {
        return $this->belongsTo(TaxRate::class);
    }

    public function goodsCode(): BelongsTo
    {
        return $this->belongsTo(GoodsCode::class, 'cls_code_id');
    }

    public function serviceCode(): BelongsTo
    {
        return $this->belongsTo(ServiceCode::class, 'cls_code_id');
    }

    /** The ZRA classification code for this line, or null if none selected. */
    public function itemClsCd(): ?string
    {
        $code = $this->item_type === 'goods' ? $this->goodsCode : $this->serviceCode;

        return $code ? (string) $code->hs_code : null;
    }
}
