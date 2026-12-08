<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\VsdcRequest;
use App\Models\ZraImportItem;
use App\Models\ZraPurchase;
use App\Services\ZraVsdcService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

/**
 * Purchases and imports ZRA holds for the company: sales other taxpayers made to it,
 * and goods customs cleared for it. Each is accepted or rejected here.
 */
class ZraIncomingController extends Controller
{
    public function __construct(private readonly ZraVsdcService $vsdc) {}

    public function index(Request $request): Response
    {
        $company = $request->user()->currentCompany;
        $waiting = fn (string $kind) => VsdcRequest::query()->where('company_id', $company->id)->where('kind', $kind)
            ->whereIn('status', [VsdcRequest::STATUS_QUEUED, VsdcRequest::STATUS_DELIVERING]);

        $sending = fn ($model) => $model->vsdcRequest && in_array($model->vsdcRequest->status, [VsdcRequest::STATUS_QUEUED, VsdcRequest::STATUS_DELIVERING], true);

        return Inertia::render('zra/Incoming', [
            'ready'     => $company->isVsdcReady(),
            'syncedAt'  => $company->zra_purchases_synced_at?->toIso8601String(),
            'fetching'  => $waiting(VsdcRequest::KIND_PURCHASE_SALES)->exists() || $waiting(VsdcRequest::KIND_IMPORTS)->exists(),
            'purchases' => $company->zraPurchases()->with(['vsdcRequest', 'bill:id,bill_number,status,zra_submitted_at,zra_purchase_id', 'bill.vsdcRequest'])
                ->orderByRaw("case status when 'pending' then 0 else 1 end")->latest('sales_dt')->limit(100)->get()
                ->map(fn (ZraPurchase $p) => [
                    'id'           => $p->id,
                    'supplier'     => $p->spplr_nm,
                    'tpin'         => $p->spplr_tin,
                    'invoice_no'   => $p->spplr_invc_no,
                    'date'         => $p->sales_dt?->toDateString(),
                    'total'        => (float) $p->tot_amt,
                    'tax'          => (float) $p->tot_tax_amt,
                    'item_count'   => count($p->items ?? []),
                    'status'       => $p->status,
                    'sending'      => $sending($p) || ($p->bill && $sending($p->bill)),
                    'error'        => $p->vsdcRequest?->status === VsdcRequest::STATUS_FAILED ? $p->vsdcRequest->error : null,
                    'bill'         => $p->bill?->only('id', 'bill_number', 'status'),
                ]),
            'imports'   => $company->zraImportItems()->with(['vsdcRequest', 'product:id,name'])
                ->orderByRaw("case when status in ('1','2') then 0 else 1 end")->latest('dcl_de')->limit(100)->get()
                ->map(fn (ZraImportItem $i) => [
                    'id'         => $i->id,
                    'declaration'=> $i->dcl_no,
                    'date'       => $i->dcl_de,
                    'item'       => $i->item_nm,
                    'hs_code'    => $i->hs_cd,
                    'qty'        => (float) $i->qty,
                    'unit'       => $i->qty_unit_cd,
                    'origin'     => $i->orgn_nat_cd,
                    'supplier'   => $i->spplr_nm,
                    'amount'     => (float) $i->invc_fcur_amt,
                    'currency'   => $i->invc_fcur_cd,
                    'open'       => $i->isOpen(),
                    'status'     => ['1' => 'Not sent', '2' => 'Waiting', '3' => 'Accepted', '4' => 'Rejected'][$i->status] ?? $i->status,
                    'product'    => $i->product?->only('id', 'name'),
                    'sending'    => $sending($i),
                    'error'      => $i->vsdcRequest?->status === VsdcRequest::STATUS_FAILED ? $i->vsdcRequest->error : null,
                ]),
            'products'  => $company->products()->active()->orderBy('name')->get(['id', 'name', 'cls_code_id']),
        ]);
    }

    public function sync(Request $request): RedirectResponse
    {
        try {
            $result = $this->vsdc->syncIncoming($request->user()->currentCompany);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', $result === null
            ? 'Queued. The VSDC bridge will fetch your purchases and imports from ZRA.'
            : "Fetched from ZRA: {$result['purchases']} purchase(s), {$result['imports']} imported item(s).");
    }

    /** Record the purchase as a draft bill to check, approve and submit to ZRA. */
    public function recordAsBill(Request $request, ZraPurchase $purchase): RedirectResponse
    {
        $this->authorise($request, $purchase->company_id);
        $bill = $this->vsdc->billFromPurchase($purchase);

        return redirect()->route('bills.edit', $bill)
            ->with('success', 'Draft bill created from the ZRA purchase. Check the accounts and products, save, approve, then submit it to ZRA to accept the purchase.');
    }

    public function rejectPurchase(Request $request, ZraPurchase $purchase): RedirectResponse
    {
        $this->authorise($request, $purchase->company_id);
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:400']]);

        try {
            $sent = $this->vsdc->rejectPurchase($purchase, $data['reason'] ?? null);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', $sent === null ? 'Queued. The VSDC bridge will tell ZRA you rejected this purchase.' : 'ZRA was told you rejected this purchase.');
    }

    public function decideImport(Request $request, ZraImportItem $import): RedirectResponse
    {
        $this->authorise($request, $import->company_id);
        $data = $request->validate([
            'accept'     => ['required', 'boolean'],
            'product_id' => ['required_if:accept,true', 'nullable', 'integer'],
            'remark'     => ['nullable', 'string', 'max:400'],
        ]);

        $product = $data['accept'] ? Product::where('company_id', $import->company_id)->findOrFail($data['product_id']) : null;

        try {
            $sent = $this->vsdc->decideImport($import, (bool) $data['accept'], $product, $data['remark'] ?? null);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        $what = $data['accept'] ? 'accepted' : 'rejected';

        return back()->with('success', $sent === null ? "Queued. The VSDC bridge will tell ZRA you {$what} this import." : "ZRA was told you {$what} this import.");
    }

    private function authorise(Request $request, int $companyId): void
    {
        abort_unless($companyId === $request->user()->currentCompany->id, 403);
    }
}
