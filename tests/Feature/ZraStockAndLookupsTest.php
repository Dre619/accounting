<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\CreditNote;
use App\Models\GoodsCode;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\User;
use App\Models\VsdcRequest;
use App\Models\ZraBranch;
use App\Models\ZraItem;
use App\Models\ZraReceivedStock;
use App\Models\ZraStockReport;
use App\Services\CompanyProvisioningService;
use App\Services\InvoiceService;
use App\Services\StockService;
use App\Services\ZraVsdcService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Stock reported to ZRA (stock/saveStockItems, stockMaster/saveStockMaster) and the
 * VSDC lookups: a TPIN check, branches, registered items and stock reported to the branch.
 */
class ZraStockAndLookupsTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;
    private User $user;
    private Contact $customer;
    private GoodsCode $code;
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\AccountingSeeder::class);
        Http::preventStrayRequests();
        $this->withoutVite();

        $this->user = User::factory()->create();
        $this->company = Company::create([
            'user_id' => $this->user->id, 'name' => 'Stock Co', 'currency' => 'ZMW',
            'invoice_prefix' => 'INV', 'invoice_sequence' => 1,
            'trial_ends_at' => now()->addDays(14),
            'tpin' => '1002003004', 'vsdc_mode' => 'bridge', 'vsdc_bhf_id' => '000',
        ]);
        $this->user->forceFill(['current_company_id' => $this->company->id])->save();
        app(CompanyProvisioningService::class)->provision($this->company);
        $this->token = $this->company->issueVsdcBridgeToken();
        $this->company->update(['vsdc_initialized' => true, 'vsdc_sdc_id' => 'SDC001', 'vsdc_mrc_no' => 'MRC001']);

        $this->customer = $this->company->contacts()->create(['name' => 'Buyer Ltd', 'type' => 'customer', 'tpin' => '2000000002']);
        $this->code = GoodsCode::create(['name' => 'Cement', 'hs_code' => '30111601']);
        $this->actingAs($this->user);
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    private function product(int $opening = 10, bool $classified = true): Product
    {
        $product = Product::create([
            'company_id' => $this->company->id, 'name' => 'Cement 50kg', 'type' => 'inventory',
            'item_type' => 'goods', 'sales_price' => 100, 'cls_code_id' => $classified ? $this->code->id : null,
            'tax_rate_id' => $this->company->taxRates()->where('code', 'VAT16')->value('id'),
        ]);
        app(StockService::class)->openingStock($product, $opening, 40);

        return $product;
    }

    private function sell(Product $product, int $qty): Invoice
    {
        $invoices = app(InvoiceService::class);
        $invoice = $invoices->store($this->company, [
            'contact_id' => $this->customer->id,
            'issue_date' => now()->toDateString(),
            'due_date'   => now()->addDays(14)->toDateString(),
            'items'      => [[
                'description' => $product->name, 'product_id' => $product->id, 'quantity' => $qty, 'unit_price' => 100,
                'account_id'  => (int) Account::where('company_id', $this->company->id)->where('code', '4100')->value('id'),
                'item_type'   => 'goods', 'cls_code_id' => $this->code->id,
            ]],
        ]);
        $invoices->send($invoice);

        return $invoice->fresh();
    }

    private function report(): int
    {
        return app(ZraVsdcService::class)->reportStock($this->company);
    }

    /** @return list<array<string, mixed>> the jobs the agent is handed */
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

    /** @return list<array<string, mixed>> the jobs handed to the agent, each answered OK */
    private function relay(): array
    {
        $jobs = $this->poll();
        foreach ($jobs as $job) {
            $this->answer($job);
        }

        return $jobs;
    }

    /** @return list<array<string, mixed>> */
    private function jobs(string $endpoint, array $jobs): array
    {
        return array_values(array_filter($jobs, fn ($j) => $j['endpoint'] === $endpoint));
    }

    // ── Stock ───────────────────────────────────────────────────────────────

    public function test_a_products_first_report_is_the_stock_it_holds(): void
    {
        $product = $this->product(10);
        $this->product(5, classified: false);

        $this->assertSame(1, $this->report());
        $jobs = $this->poll();

        $this->assertSame(['/items/saveItems', '/stock/saveStockItems', '/stockMaster/saveStockMaster'], array_column($jobs, 'endpoint'));

        $io = $jobs[1]['payload'];
        $this->assertSame(1, $io['sarNo']);
        $this->assertSame(1, $io['orgSarNo']);
        $this->assertSame('06', $io['sarTyCd'], 'adjustment in');
        $this->assertSame('M', $io['regTyCd']);
        $this->assertCount(1, $io['itemList'], 'the unclassified product is left out');
        $line = $io['itemList'][0];
        $this->assertSame(ZraItem::sole()->item_cd, $line['itemCd']);
        $this->assertEquals(10, $line['qty']);
        $this->assertEquals(40, $line['prc']);
        $this->assertEquals(400, $line['taxblAmt']);
        $this->assertSame('A', $line['taxTyCd']);
        $this->assertEquals(64, $line['taxAmt']);
        $this->assertEquals(400, $io['totTaxblAmt']);

        $this->assertEquals(10, $jobs[2]['payload']['rsdQty']);
        $this->assertSame($line['itemCd'], $jobs[2]['payload']['itemCd']);
        $this->assertNotNull($product->fresh()->zra_stock_since);
    }

    public function test_sales_credit_notes_purchases_and_adjustments_are_reported_as_they_happen(): void
    {
        $product = $this->product(10);
        $this->report();
        $this->relay();

        // Sale
        $invoice = $this->sell($product, 3);
        $this->assertSame(1, $this->report());
        $sale = $this->jobs('/stock/saveStockItems', $jobs = $this->relay())[0]['payload'];
        $this->assertSame(2, $sale['sarNo']);
        $this->assertSame('11', $sale['sarTyCd']);
        $this->assertSame('2000000002', $sale['custTpin']);
        $this->assertSame("Invoice {$invoice->invoice_number}", $sale['remark']);
        $this->assertEquals(3, $sale['itemList'][0]['qty']);
        $this->assertEquals(7, $this->jobs('/stockMaster/saveStockMaster', $jobs)[0]['payload']['rsdQty']);

        // Credit note returning one: points at the sale's stock document
        $this->post("/invoices/{$invoice->id}/credit-notes", [
            'issue_date' => now()->toDateString(), 'reason_code' => '03',
            'items' => [['invoice_item_id' => $invoice->items()->first()->id, 'quantity' => 1]],
        ])->assertSessionHasNoErrors();
        $this->report();
        $return = $this->jobs('/stock/saveStockItems', $jobs = $this->relay())[0]['payload'];
        $this->assertSame('03', $return['sarTyCd']);
        $this->assertSame(3, $return['sarNo']);
        $this->assertSame(2, $return['orgSarNo']);
        $this->assertSame('Credit note '.CreditNote::sole()->credit_note_number, $return['remark']);
        $this->assertEquals(8, $this->jobs('/stockMaster/saveStockMaster', $jobs)[0]['payload']['rsdQty']);

        // Stock take finds two missing
        app(StockService::class)->adjustStock($product->fresh(), 6, ['description' => 'Stock take']);
        $this->report();
        $adjust = $this->jobs('/stock/saveStockItems', $this->relay())[0]['payload'];
        $this->assertSame('16', $adjust['sarTyCd']);
        $this->assertEquals(2, $adjust['itemList'][0]['qty']);
        $this->assertSame('Stock take', $adjust['remark']);

        // Bought in
        app(StockService::class)->receiveStock($product->fresh(), 20, 38);
        $this->report();
        $this->assertSame('02', $this->jobs('/stock/saveStockItems', $this->relay())[0]['payload']['sarTyCd']);

        $this->assertSame(5, (int) $this->company->fresh()->vsdc_last_sar_no);
        $this->assertSame(0, $this->report(), 'nothing left to report');
    }

    public function test_movements_before_a_product_is_first_reported_are_covered_by_that_report(): void
    {
        $product = $this->product(10, classified: false);
        app(StockService::class)->adjustStock($product->fresh(), 6, ['description' => 'Stock take']);

        $this->assertSame(0, $this->report(), 'no classification, nothing reported');

        $product->update(['cls_code_id' => $this->code->id]);
        $this->assertSame(1, $this->report());

        $io = $this->jobs('/stock/saveStockItems', $this->poll());
        $this->assertCount(1, $io);
        $this->assertSame('06', $io[0]['payload']['sarTyCd']);
        $this->assertEquals(6, $io[0]['payload']['itemList'][0]['qty'], 'what it holds now, not its history');
    }

    public function test_the_vsdcs_answer_marks_the_report_sent(): void
    {
        $this->product(10);
        $this->report();
        $jobs = $this->poll();
        foreach ($jobs as $job) {
            $this->answer($job);
        }

        $this->assertNotNull(ZraStockReport::sole()->reported_at);
        $this->assertSame(0, $this->report());

        $this->get('/zra')->assertOk()->assertInertia(fn ($page) => $page
            ->where('stock.reported', 1)
            ->where('stock.products', 1)
            ->where('stock.recent.0.status', 'reported'));
    }

    public function test_a_quantity_held_back_while_the_previous_one_was_delivering_is_sent_afterwards(): void
    {
        $product = $this->product(10);
        $this->report();
        $first = $this->poll(); // delivering, not answered yet

        $this->sell($product, 3);
        $this->report();
        $this->assertSame(['/stock/saveStockItems'], array_column($this->poll(), 'endpoint'), 'the quantity waits');

        foreach ($first as $job) {
            $this->answer($job);
        }
        $this->assertSame(0, $this->report());
        [$master] = $this->poll();
        $this->assertSame('/stockMaster/saveStockMaster', $master['endpoint']);
        $this->assertEquals(7, $master['payload']['rsdQty']);

        $this->answer($master);
        $this->report();
        $this->assertSame([], $this->poll(), 'up to date: nothing resent');
    }

    public function test_direct_mode_reports_stock_straight_away(): void
    {
        $this->company->update(['vsdc_mode' => 'direct', 'vsdc_url' => 'http://vsdc.test:8080']);
        $ok = Http::response(['resultCd' => '000', 'resultMsg' => 'OK', 'data' => null]);
        Http::fake([
            'vsdc.test:8080/items/saveItems'              => $ok,
            'vsdc.test:8080/stock/saveStockItems'         => $ok,
            'vsdc.test:8080/stockMaster/saveStockMaster'  => $ok,
        ]);

        $this->product(10);
        $this->post('/zra/stock/report')->assertSessionHas('success', '1 stock document(s) reported to ZRA.');

        $this->assertNotNull(ZraStockReport::sole()->reported_at);
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/stockMaster/saveStockMaster') && $r['rsdQty'] == 10);
    }

    public function test_the_scheduled_command_reports_for_companies_using_smart_invoice(): void
    {
        $this->product(10);

        $this->artisan('zra:report-stock')->assertSuccessful();

        $this->assertSame(1, ZraStockReport::count());
        $this->assertSame(1, VsdcRequest::where('kind', VsdcRequest::KIND_STOCK_IO)->count());
    }

    // ── Lookups ─────────────────────────────────────────────────────────────

    public function test_a_contacts_tpin_is_checked_with_zra(): void
    {
        $this->post("/contacts/{$this->customer->id}/zra-check")->assertSessionHas('success');
        [$job] = $this->poll();
        $this->assertSame('/customers/selectCustomer', $job['endpoint']);
        $this->assertSame('2000000002', $job['payload']['custmTin']);

        $this->get("/contacts/{$this->customer->id}")->assertInertia(fn ($page) => $page->where('zraCheck.waiting', true));

        $this->answer($job, ['resultCd' => '000', 'data' => ['custList' => [
            ['tpin' => '2000000002', 'taxprNm' => 'BUYER LIMITED', 'taxprSttsCd' => 'A'],
        ]]]);

        $contact = $this->customer->fresh();
        $this->assertSame('BUYER LIMITED', $contact->zra_taxpayer_name);
        $this->assertSame('A', $contact->zra_taxpayer_status);
        $this->assertNotNull($contact->zra_checked_at);
    }

    public function test_an_unknown_tpin_is_recorded_as_not_found(): void
    {
        $this->company->update(['vsdc_mode' => 'direct', 'vsdc_url' => 'http://vsdc.test:8080']);
        Http::fake(['vsdc.test:8080/customers/selectCustomer' => Http::response(['resultCd' => '001', 'resultMsg' => 'There is no search result'])]);

        $this->post("/contacts/{$this->customer->id}/zra-check")
            ->assertSessionHas('success', 'ZRA has no taxpayer with TPIN 2000000002.');
        $this->assertSame('NF', $this->customer->fresh()->zra_taxpayer_status);

        $noTpin = $this->company->contacts()->create(['name' => 'Walk-in', 'type' => 'customer']);
        $this->post("/contacts/{$noTpin->id}/zra-check")->assertSessionHas('error', 'Walk-in has no TPIN to check with ZRA.');
    }

    public function test_branches_items_and_stock_reported_to_the_branch_are_fetched(): void
    {
        $this->company->update(['vsdc_mode' => 'direct', 'vsdc_url' => 'http://vsdc.test:8080']);
        $item = ZraItem::create([
            'company_id' => $this->company->id, 'match_key' => 'x', 'item_cd' => 'ZM2NTBA0000001', 'item_nm' => 'Cement',
            'item_cls_cd' => '30111601', 'item_ty_cd' => '2', 'pkg_unit_cd' => 'NT', 'qty_unit_cd' => 'BA', 'registered_at' => now(),
        ]);

        Http::fake([
            'vsdc.test:8080/branches/selectBranches' => Http::response(['resultCd' => '000', 'data' => ['bhfList' => [
                ['bhfId' => '000', 'bhfNm' => 'Headquarter', 'bhfSttsCd' => '01', 'prvncNm' => 'Lusaka', 'dstrtNm' => 'Lusaka', 'hqYn' => 'Y', 'mgrNm' => 'Mary'],
                ['bhfId' => '001', 'bhfNm' => 'Kitwe', 'bhfSttsCd' => '01', 'hqYn' => 'N'],
            ]]]),
            'vsdc.test:8080/items/selectItems' => Http::response(['resultCd' => '000', 'data' => ['itemList' => [
                ['itemCd' => 'ZM2NTBA0000001'], ['itemCd' => 'ZM2NTBA0000099'],
            ]]]),
            'vsdc.test:8080/stock/selectStockItems' => Http::response(['resultCd' => '000', 'data' => ['stockList' => [
                ['custTpin' => '3000000003', 'custBhfId' => '000', 'sarNo' => 6, 'ocrnDt' => '20261201', 'totItemCnt' => 1, 'totTaxblAmt' => 1000, 'totTaxAmt' => 160, 'totAmt' => 1160, 'itemList' => [['itemCd' => 'ZM2NTBA0000777', 'qty' => 10]]],
            ]]]),
        ]);

        $this->post('/zra/branch-data/sync')
            ->assertSessionHas('success', 'Fetched from ZRA: 2 branch(es), 2 item(s), 1 stock movement(s).');

        $this->assertSame(['000', '001'], ZraBranch::orderBy('bhf_id')->pluck('bhf_id')->all());
        $this->assertTrue(ZraBranch::where('bhf_id', '000')->sole()->hq);
        $this->assertNotNull($item->fresh()->zra_confirmed_at);
        $received = ZraReceivedStock::sole();
        $this->assertSame('3000000003', $received->cust_tpin);
        $this->assertSame('2026-12-01', $received->ocrn_dt->toDateString());

        $this->get('/zra')->assertInertia(fn ($page) => $page
            ->where('branchData.branches.0.bhf_nm', 'Headquarter')
            ->where('branchData.items.confirmed', 1)
            ->where('branchData.received.0.sar_no', 6));

        // Next time only changes since are asked for
        $this->post('/zra/branch-data/sync');
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/branches/selectBranches') && $r['lastReqDt'] !== '20000101000000');
    }

    public function test_in_bridge_mode_the_lookups_are_queued_and_nothing_found_is_fine(): void
    {
        $this->post('/zra/branch-data/sync')->assertSessionHas('success');
        $jobs = $this->poll();
        $this->assertSame(['/branches/selectBranches', '/items/selectItems', '/stock/selectStockItems'], array_column($jobs, 'endpoint'));
        $this->assertSame('20000101000000', $jobs[0]['payload']['lastReqDt']);

        foreach ($jobs as $job) {
            $this->answer($job, ['resultCd' => '001', 'resultMsg' => 'There is no search result']);
        }

        $this->assertSame(0, VsdcRequest::where('status', VsdcRequest::STATUS_FAILED)->count());
        $this->assertNotNull($this->company->fresh()->zra_branches_synced_at);
    }
}
