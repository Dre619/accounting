<?php

namespace Tests\Feature;

use App\Models\Bill;
use App\Models\Company;
use App\Models\GoodsCode;
use App\Models\Product;
use App\Models\User;
use App\Models\VsdcRequest;
use App\Models\ZraImportItem;
use App\Models\ZraItem;
use App\Models\ZraPurchase;
use App\Services\BillService;
use App\Services\CompanyProvisioningService;
use App\Services\ZraVsdcService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Purchases other taxpayers reported to ZRA with the company as the buyer
 * (trnsPurchase/selectTrnsPurchaseSales) and imported items (imports/selectImportItems),
 * each accepted or rejected (trnsPurchase/savePurchases, imports/updateImportItems).
 */
class ZraPurchasesAndImportsTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;
    private User $user;
    private string $token;

    private const SALE = [
        'spplrTin' => '3000000003', 'spplrNm' => 'Cement Suppliers Ltd', 'spplrBhfId' => '000', 'spplrInvcNo' => 482,
        'rcptTyCd' => 'S', 'pmtTyCd' => '02', 'cfmDt' => '2026-12-01 10:15:00', 'salesDt' => '20261201',
        'totItemCnt' => 1, 'totTaxblAmt' => 1000, 'totTaxAmt' => 160, 'totAmt' => 1160, 'remark' => null,
        'itemList' => [[
            'itemSeq' => 1, 'itemCd' => 'ZM2NTBA0000042', 'itemClsCd' => '30111601', 'itemNm' => 'Cement 50kg', 'bcd' => null,
            'pkgUnitCd' => 'NT', 'pkg' => 10, 'qtyUnitCd' => 'BA', 'qty' => 10, 'prc' => 100, 'splyAmt' => 1000,
            'dcRt' => 0, 'dcAmt' => 0, 'taxTyCd' => 'A', 'taxblAmt' => 1000, 'taxAmt' => 160, 'totAmt' => 1160,
        ]],
    ];

    private const IMPORT = [
        'taskCd' => '2239078', 'dclDe' => '20261130', 'itemSeq' => 1, 'dclNo' => 'C3460-2026-LUN', 'hsCd' => '20055900000',
        'itemNm' => 'BAKED BEANS', 'imptItemsttsCd' => '2', 'orgnNatCd' => 'ZA', 'exptNatCd' => 'ZA', 'pkg' => 100,
        'pkgUnitCd' => 'CT', 'qty' => 2400, 'qtyUnitCd' => 'U', 'totWt' => 1200.5, 'netWt' => 1100, 'spplrNm' => 'Cape Foods',
        'agntNm' => 'Agent Ltd', 'invcFcurAmt' => 5000, 'invcFcurCd' => 'USD', 'invcFcurExcrt' => 26.5,
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\AccountingSeeder::class);
        Http::preventStrayRequests();
        $this->withoutVite();

        $this->user = User::factory()->create();
        $this->company = Company::create([
            'user_id' => $this->user->id, 'name' => 'Buyer Co', 'currency' => 'ZMW',
            'invoice_prefix' => 'INV', 'invoice_sequence' => 1,
            'trial_ends_at' => now()->addDays(14),
            'tpin' => '1002003004', 'vsdc_mode' => 'bridge', 'vsdc_bhf_id' => '000',
        ]);
        $this->user->forceFill(['current_company_id' => $this->company->id])->save();
        app(CompanyProvisioningService::class)->provision($this->company);
        $this->token = $this->company->issueVsdcBridgeToken();
        $this->company->update(['vsdc_initialized' => true, 'vsdc_sdc_id' => 'SDC001', 'vsdc_mrc_no' => 'MRC001']);
        $this->actingAs($this->user);
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    private function direct(): void
    {
        $this->company->update(['vsdc_mode' => 'direct', 'vsdc_url' => 'http://vsdc.test:8080']);
    }

    private function fetched(array $sales = [self::SALE], array $imports = [self::IMPORT]): void
    {
        $this->direct();
        Http::fake([
            'vsdc.test:8080/trnsPurchase/selectTrnsPurchaseSales' => Http::response(['resultCd' => '000', 'data' => ['saleList' => $sales]]),
            'vsdc.test:8080/imports/selectImportItems'           => Http::response(['resultCd' => '000', 'data' => ['itemList' => $imports]]),
        ]);
        app(ZraVsdcService::class)->syncIncoming($this->company);
        $this->company->update(['vsdc_mode' => 'bridge']);
    }

    /** @return list<array<string, mixed>> */
    private function poll(): array
    {
        return $this->withHeader('Authorization', 'Bearer '.$this->token)
            ->postJson('/api/vsdc-bridge/poll', ['agent_version' => '1.0.0', 'hostname' => 'PC', 'vsdc_reachable' => true])
            ->assertOk()->json('jobs');
    }

    private function answer(array $job, array $body = ['resultCd' => '000', 'resultMsg' => 'OK', 'data' => null]): void
    {
        $this->withHeader('Authorization', 'Bearer '.$this->token)
            ->postJson("/api/vsdc-bridge/jobs/{$job['id']}/result", ['http_status' => 200, 'body' => json_encode($body)])
            ->assertOk();
    }

    private function product(bool $classified = true): Product
    {
        return Product::create([
            'company_id' => $this->company->id, 'name' => 'Baked beans 400g', 'type' => 'inventory', 'item_type' => 'goods',
            'sales_price' => 25, 'cls_code_id' => $classified ? GoodsCode::create(['name' => 'Beans', 'hs_code' => '50467100'])->id : null,
        ]);
    }

    // ── Fetching ────────────────────────────────────────────────────────────

    public function test_purchases_and_imports_are_fetched_from_zra(): void
    {
        $this->direct();
        Http::fake([
            'vsdc.test:8080/trnsPurchase/selectTrnsPurchaseSales' => Http::response(['resultCd' => '000', 'data' => ['saleList' => [self::SALE]]]),
            'vsdc.test:8080/imports/selectImportItems'           => Http::response(['resultCd' => '000', 'data' => ['itemList' => [self::IMPORT]]]),
        ]);

        $this->post('/zra/incoming/sync')->assertSessionHas('success', 'Fetched from ZRA: 1 purchase(s), 1 imported item(s).');

        $purchase = ZraPurchase::sole();
        $this->assertSame('3000000003', $purchase->spplr_tin);
        $this->assertSame(482, (int) $purchase->spplr_invc_no);
        $this->assertSame('2026-12-01', $purchase->sales_dt->toDateString());
        $this->assertEquals(1160, $purchase->tot_amt);
        $this->assertSame(ZraPurchase::PENDING, $purchase->status);

        $import = ZraImportItem::sole();
        $this->assertSame('2239078', $import->task_cd);
        $this->assertSame(ZraImportItem::WAITING, $import->status);
        $this->assertEquals(2400, $import->qty);

        $this->get('/zra')->assertInertia(fn ($page) => $page->where('incoming.purchases', 1)->where('incoming.imports', 1));
        $this->get('/zra/incoming')->assertOk()->assertInertia(fn ($page) => $page
            ->component('zra/Incoming')
            ->where('purchases.0.invoice_no', 482)
            ->where('imports.0.status', 'Waiting'));

        // Fetched again: the same records, and only changes since are asked for
        $this->post('/zra/incoming/sync');
        $this->assertSame(1, ZraPurchase::count());
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/imports/selectImportItems') && $r['lastReqDt'] !== '20000101000000');
    }

    public function test_in_bridge_mode_the_fetch_is_queued_and_nothing_found_is_fine(): void
    {
        $this->post('/zra/incoming/sync')->assertSessionHas('success');
        $jobs = $this->poll();
        $this->assertSame(['/trnsPurchase/selectTrnsPurchaseSales', '/imports/selectImportItems'], array_column($jobs, 'endpoint'));

        foreach ($jobs as $job) {
            $this->answer($job, ['resultCd' => '001', 'resultMsg' => 'There is no search result']);
        }

        $this->assertSame(0, VsdcRequest::where('status', VsdcRequest::STATUS_FAILED)->count());
        $this->assertNotNull($this->company->fresh()->zra_purchases_synced_at);
    }

    // ── Purchases ───────────────────────────────────────────────────────────

    public function test_a_purchase_recorded_as_a_bill_and_submitted_is_accepted(): void
    {
        $this->fetched();
        $purchase = ZraPurchase::sole();

        $this->post("/zra/purchases/{$purchase->id}/bill")->assertRedirect();

        $bill = Bill::sole();
        $this->assertSame('draft', $bill->status);
        $this->assertSame('482', $bill->bill_number);
        $this->assertSame($purchase->id, $bill->zra_purchase_id);
        $this->assertSame('3000000003', $bill->contact->tpin);
        $this->assertSame('Cement Suppliers Ltd', $bill->contact->name);
        $line = $bill->items()->sole();
        $this->assertEquals(10, $line->quantity);
        $this->assertEquals(100, $line->unit_price);
        $this->assertSame('A', $line->taxRate->zraVatCategory());
        $this->assertEquals(1160, $bill->total);
        $this->assertSame('30111601', (string) $line->goodsCode->hs_code);

        // Twice is refused
        $this->post("/zra/purchases/{$purchase->id}/bill")->assertStatus(422);

        app(BillService::class)->approve($bill);
        app(ZraVsdcService::class)->submitPurchase($bill->fresh());
        $jobs = $this->poll();
        $sent = collect($jobs)->firstWhere('endpoint', '/trnsPurchase/savePurchases')['payload'];
        $this->assertSame('000', $sent['spplrBhfId']);
        $this->assertSame(482, $sent['spplrInvcNo']);
        $this->assertSame('Cement Suppliers Ltd', $sent['spplrNm']);
        $this->assertSame('02', $sent['pchsSttsCd']);

        foreach ($jobs as $job) {
            $this->answer($job);
        }
        $this->assertSame(ZraPurchase::ACCEPTED, $purchase->fresh()->status);
        $this->get('/zra/incoming')->assertInertia(fn ($page) => $page->where('purchases.0.status', 'accepted')->where('purchases.0.bill.id', $bill->id));
    }

    public function test_a_purchase_can_be_rejected(): void
    {
        $this->fetched();
        $purchase = ZraPurchase::sole();

        $this->post("/zra/purchases/{$purchase->id}/reject", ['reason' => 'Not ordered by us'])->assertSessionHas('success');
        [$job] = $this->poll();

        $this->assertSame('/trnsPurchase/savePurchases', $job['endpoint']);
        $p = $job['payload'];
        $this->assertSame('04', $p['pchsSttsCd']);
        $this->assertSame(1, $p['invcNo']);
        $this->assertSame(482, $p['spplrInvcNo']);
        $this->assertSame('3000000003', $p['spplrTin']);
        $this->assertSame('Not ordered by us', $p['remark']);
        $this->assertSame('ZM2NTBA0000042', $p['itemList'][0]['itemCd']);
        $this->assertEquals(1000, $p['taxblAmtA']);
        $this->assertEquals(160, $p['taxAmtA']);

        $this->answer($job);
        $this->assertSame(ZraPurchase::REJECTED, $purchase->fresh()->status);
        $this->post("/zra/purchases/{$purchase->id}/reject")->assertSessionHas('error', 'This purchase has already been dealt with.');
        $this->post("/zra/purchases/{$purchase->id}/bill")->assertStatus(422);
    }

    // ── Imports ─────────────────────────────────────────────────────────────

    public function test_an_import_is_accepted_into_a_product(): void
    {
        $this->fetched([]);
        $import = ZraImportItem::sole();

        $this->post("/zra/imports/{$import->id}/decide", ['accept' => true, 'product_id' => $this->product(classified: false)->id])
            ->assertSessionHas('error', 'Baked beans 400g has no ZRA classification code. Give it one, then accept the import.');
        $this->assertSame([], $this->poll());

        $product = $this->product();
        $this->post("/zra/imports/{$import->id}/decide", ['accept' => true, 'product_id' => $product->id])->assertSessionHas('success');

        $jobs = $this->poll();
        $this->assertSame(['/items/saveItems', '/imports/updateImportItems'], array_column($jobs, 'endpoint'));
        $p = $jobs[1]['payload'];
        $this->assertSame('3', $p['imptItemSttsCd']);
        $this->assertSame('2239078', $p['taskCd']);
        $this->assertSame('20261130', $p['dclDe']);
        $this->assertSame(1, $p['itemSeq']);
        $this->assertSame('50467100', $p['itemClsCd']);
        $this->assertSame(ZraItem::where('product_id', $product->id)->sole()->item_cd, $p['itemCd']);

        foreach ($jobs as $job) {
            $this->answer($job);
        }
        $import->refresh();
        $this->assertSame(ZraImportItem::APPROVED, $import->status);
        $this->assertSame($product->id, $import->product_id);

        // A later fetch does not undo the answer
        $this->fetched([], [self::IMPORT]);
        $this->assertSame(ZraImportItem::APPROVED, $import->fresh()->status);
    }

    public function test_an_import_can_be_rejected(): void
    {
        $this->fetched([]);
        $import = ZraImportItem::sole();
        Http::fake(['vsdc.test:8080/imports/updateImportItems' => Http::response(['resultCd' => '000', 'data' => null])]);
        $this->direct();

        $this->post("/zra/imports/{$import->id}/decide", ['accept' => false, 'remark' => 'Not our consignment'])
            ->assertSessionHas('success', 'ZRA was told you rejected this import.');

        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/imports/updateImportItems')
            && $r['imptItemSttsCd'] === '4' && $r['remark'] === 'Not our consignment' && $r['itemClsCd'] === '2005590000');
        $this->assertSame(ZraImportItem::CANCELLED, $import->fresh()->status);
        $this->post("/zra/imports/{$import->id}/decide", ['accept' => false])->assertSessionHas('error', 'This import has already been dealt with.');
    }
}
