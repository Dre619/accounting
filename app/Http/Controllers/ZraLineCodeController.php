<?php

namespace App\Http\Controllers;

use App\Models\Bill;
use App\Models\Invoice;
use App\Services\Vsdc\ZraLineCodes;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use RuntimeException;

/** Sets the ZRA classification code of a line on an issued invoice or approved bill not yet on ZRA. */
class ZraLineCodeController extends Controller
{
    public function __construct(private readonly ZraLineCodes $codes) {}

    public function invoice(Request $request, Invoice $invoice, int $item): RedirectResponse
    {
        abort_unless($invoice->company_id === $request->user()->currentCompany->id, 403);

        return $this->set($request, $invoice, $invoice->items()->findOrFail($item));
    }

    public function bill(Request $request, Bill $bill, int $item): RedirectResponse
    {
        abort_unless($bill->company_id === $request->user()->currentCompany->id, 403);

        return $this->set($request, $bill, $bill->items()->findOrFail($item));
    }

    private function set(Request $request, Invoice|Bill $document, $line): RedirectResponse
    {
        $data = $request->validate([
            'item_type'   => ['required', 'in:goods,service'],
            'cls_code_id' => ['required', 'integer'],
        ]);

        try {
            $this->codes->set($document, $line, $data['item_type'], (int) $data['cls_code_id']);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', "ZRA code set for \"{$line->description}\".");
    }
}
