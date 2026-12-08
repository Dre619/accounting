<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\CreditNote;
use App\Models\GoodsCode;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\ServiceCode;
use App\Models\TaxRate;
use App\Models\User;
use App\Models\ZraCode;
use App\Models\ZraItem;
use App\Models\ZraItemClass;
use App\Services\CompanyProvisioningService;
use App\Services\InvoiceService;
use App\Services\PaymentService;
use App\Services\Vsdc\ZraReceiptQr;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * What a sale tells ZRA beyond its lines: how it was paid, its currency, discounts,
 * VAT categories (exports included), units; the QR code on the receipt; and picking
 * classifications from ZRA's list.
 */
class ZraSaleDetailsTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;
    private User $user;
    private Contact $customer;
    private ServiceCode $code;
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\AccountingSeeder::class);
        Http::preventStrayRequests();
        $this->withoutVite();

        $this->user = User::factory()->create();
        $this->company = Company::create([
            'user_id' => $this->user->id, 'name' => 'Details Co', 'currency' => 'ZMW',
            'invoice_prefix' => 'INV', 'invoice_sequence' => 1,
            'trial_ends_at' => now()->addDays(14),
            'tpin' => '1002003004', 'vsdc_mode' => 'bridge', 'vsdc_bhf_id' => '000',
        ]);
        $this->user->forceFill(['current_company_id' => $this->company->id])->save();
        app(CompanyProvisioningService::class)->provision($this->company);
        $this->token = $this->company->issueVsdcBridgeToken();
        $this->company->update(['vsdc_initialized' => true, 'vsdc_sdc_id' => 'SDC001', 'vsdc_mrc_no' => 'MRC001']);

        $this->customer = $this->company->contacts()->create(['name' => 'Buyer', 'type' => 'customer']);
        $this->code = ServiceCode::create(['name' => 'Consulting', 'hs_code' => '81111800']);
        $this->actingAs($this->user);
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    private function rate(string $code): TaxRate
    {
        return TaxRate::where('company_id', $this->company->id)->where('code', $code)->firstOrFail();
    }

    private function accountId(string $code): int
    {
        return (int) Account::where('company_id', $this->company->id)->where('code', $code)->value('id');
    }

    /** @param  list<array<string, mixed>>  $lines */
    private function invoice(array $lines, array $extra = []): Invoice
    {
        $invoices = app(InvoiceService::class);
        $invoice = $invoices->store($this->company, $extra + [
            'contact_id' => $this->customer->id,
            'issue_date' => now()->toDateString(),
            'due_date'   => now()->addDays(14)->toDateString(),
            'items'      => array_map(fn ($l) => $l + [
                'account_id' => $this->accountId('4100'), 'item_type' => 'service', 'cls_code_id' => $this->code->id,
            ], $lines),
        ]);
        $invoices->send($invoice);

        return $invoice->fresh();
    }

    private function simple(string $rate = 'VAT16'): Invoice
    {
        return $this->invoice([['description' => 'Consulting', 'quantity' => 2, 'unit_price' => 500, 'tax_rate_id' => $this->rate($rate)->id]]);
    }

    private function pay(Invoice $invoice, float $amount, string $method): void
    {
        app(PaymentService::class)->record($this->company, [
            'contact_id' => $this->customer->id, 'type' => 'receipt', 'payment_date' => now()->toDateString(),
            'amount' => $amount, 'method' => $method, 'deposit_account_id' => $this->accountId('1100'),
            'allocations' => [['type' => 'invoice', 'id' => $invoice->id, 'amount' => $amount]],
        ]);
    }

    /** Submit the invoice and return the saveSales payload the bridge is handed. */
    private function submitted(Invoice $invoice): array
    {
        $this->post("/invoices/{$invoice->id}/zra-submit")->assertSessionHas('success');

        return $this->salePayload();
    }

    private function salePayload(): array
    {
        $jobs = $this->withHeader('Authorization', 'Bearer '.$this->token)
            ->postJson('/api/vsdc-bridge/poll', ['agent_version' => '1.0.0', 'hostname' => 'PC', 'vsdc_reachable' => true])
            ->assertOk()->json('jobs');

        $sales = array_values(array_filter($jobs, fn ($j) => $j['endpoint'] === '/trnsSales/saveSales'));
        $this->assertCount(1, $sales);

        return $sales[0]['payload'];
    }

    private function countries(): void
    {
        ZraCode::insert([
            ['cd_cls' => '05', 'cd_cls_nm' => 'Country', 'cd' => 'KE', 'cd_nm' => 'Kenya', 'use_yn' => true, 'created_at' => now(), 'updated_at' => now()],
            ['cd_cls' => '05', 'cd_cls_nm' => 'Country', 'cd' => 'ZM', 'cd_nm' => 'Zambia', 'use_yn' => true, 'created_at' => now(), 'updated_at' => now()],
        ]);
        // As fetching the code lists does
        app(\App\Services\Vsdc\ZraCodeBook::class)->flush();
    }

    // ── Payment type ────────────────────────────────────────────────────────

    public function test_an_unpaid_invoice_is_a_credit_sale(): void
    {
        $this->assertSame('02', $this->submitted($this->simple())['pmtTyCd']);
    }

    public function test_a_part_paid_invoice_is_cash_credit(): void
    {
        $invoice = $this->simple();
        $this->pay($invoice, 500, 'cash');

        $this->assertSame('03', $this->submitted($invoice->fresh())['pmtTyCd']);
    }

    public function test_a_paid_invoice_takes_its_payment_method(): void
    {
        $cash = $this->simple();
        $this->pay($cash, 1160, 'cash');
        $this->assertSame('01', $this->submitted($cash->fresh())['pmtTyCd']);

        $momo = $this->simple();
        $this->pay($momo, 1160, 'airtel_money');
        $this->assertSame('06', $this->submitted($momo->fresh())['pmtTyCd']);

        $mixed = $this->simple();
        $this->pay($mixed, 160, 'cash');
        $this->pay($mixed->fresh(), 1000, 'bank_transfer');
        $this->assertSame('07', $this->submitted($mixed->fresh())['pmtTyCd']);
    }

    public function test_a_credit_note_is_reported_with_its_invoices_payment_type(): void
    {
        $invoice = $this->simple();
        $invoice->update(['zra_submitted_at' => now(), 'zra_rcpt_no' => 15, 'zra_invc_no' => 1]);

        $this->post("/invoices/{$invoice->id}/credit-notes", [
            'issue_date' => now()->toDateString(), 'reason_code' => '01',
            'items' => [['invoice_item_id' => $invoice->items()->first()->id, 'quantity' => 1]],
        ])->assertSessionHasNoErrors();
        $this->post('/credit-notes/'.CreditNote::sole()->id.'/zra-submit')->assertSessionHas('success');

        $this->assertSame('02', $this->salePayload()['pmtTyCd']);
    }

    // ── Currency and discounts ──────────────────────────────────────────────

    public function test_the_sale_states_its_currency(): void
    {
        $payload = $this->submitted($this->simple());

        $this->assertSame('ZMW', $payload['currencyTyCd']);
        $this->assertEquals(1, $payload['exchangeRt']);
        $this->assertNull($payload['destnCountryCd']);
        $this->assertNull($payload['lpoNumber']);
    }

    public function test_the_supply_amount_is_before_discount(): void
    {
        $invoice = $this->invoice([[
            'description' => 'Consulting', 'quantity' => 2, 'unit_price' => 500, 'discount_percent' => 10,
            'tax_rate_id' => $this->rate('VAT16')->id,
        ]]);

        $line = $this->submitted($invoice)['itemList'][0];
        $this->assertEquals(1000, $line['splyAmt']);
        $this->assertEquals(10, $line['dcRt']);
        $this->assertEquals(100, $line['dcAmt']);
        $this->assertEquals(900, $line['taxblAmt']);
        $this->assertEquals(144, $line['taxAmt']);
        $this->assertEquals(1044, $line['totAmt']);
    }

    public function test_a_discount_on_the_whole_invoice_is_refused(): void
    {
        $invoice = $this->invoice(
            [['description' => 'Consulting', 'quantity' => 1, 'unit_price' => 1000, 'tax_rate_id' => $this->rate('VAT16')->id]],
            ['discount_amount' => 50],
        );

        $this->post("/invoices/{$invoice->id}/zra-submit")
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'discount on the whole invoice'));
    }

    // ── VAT categories ──────────────────────────────────────────────────────

    public function test_each_vat_rate_is_reported_under_its_category(): void
    {
        $this->countries();
        $this->customer->update(['country' => 'Kenya']);

        $invoice = $this->invoice([
            ['description' => 'Standard', 'quantity' => 1, 'unit_price' => 100, 'tax_rate_id' => $this->rate('VAT16')->id],
            ['description' => 'Zero', 'quantity' => 1, 'unit_price' => 200, 'tax_rate_id' => $this->rate('VAT0')->id],
            ['description' => 'Export', 'quantity' => 1, 'unit_price' => 300, 'tax_rate_id' => $this->rate('VAT0X')->id],
            ['description' => 'Exempt', 'quantity' => 1, 'unit_price' => 400, 'tax_rate_id' => $this->rate('VATEX')->id],
            ['description' => 'No rate', 'quantity' => 1, 'unit_price' => 50],
        ]);

        $payload = $this->submitted($invoice);

        $this->assertSame(['A', 'C3', 'C1', 'D', 'D'], array_column($payload['itemList'], 'vatCatCd'));
        $this->assertEquals(100, $payload['taxblAmtA']);
        $this->assertEquals(16, $payload['taxAmtA']);
        $this->assertEquals(200, $payload['taxblAmtC3']);
        $this->assertEquals(300, $payload['taxblAmtC1']);
        $this->assertEquals(450, $payload['taxblAmtD']);
        $this->assertSame('KE', $payload['destnCountryCd']);
    }

    public function test_an_export_needs_a_destination_outside_zambia(): void
    {
        $export = fn () => $this->invoice([['description' => 'Export', 'quantity' => 1, 'unit_price' => 300, 'tax_rate_id' => $this->rate('VAT0X')->id]]);

        // Country codes not fetched yet
        $this->customer->update(['country' => 'Kenya']);
        $this->post("/invoices/{$export()->id}/zra-submit")->assertSessionHas('error', fn ($m) => str_contains($m, 'destination country'));

        // Customer in Zambia
        $this->countries();
        $this->customer->update(['country' => 'Zambia']);
        $this->post("/invoices/{$export()->id}/zra-submit")->assertSessionHas('error', fn ($m) => str_contains($m, 'destination country'));

        // A two-letter code works as well as a name
        $this->customer->update(['country' => 'ke']);
        $this->assertSame('KE', $this->submitted($export())['destnCountryCd']);
    }

    public function test_new_companies_get_the_export_and_exempt_rates(): void
    {
        $this->assertSame('C1', $this->rate('VAT0X')->zraVatCategory());
        $this->assertSame('D', $this->rate('VATEX')->zraVatCategory());
        $this->assertSame('A', $this->rate('VAT16')->zraVatCategory());
        $this->assertSame('C3', $this->rate('VAT0')->zraVatCategory());
    }

    // ── Units ───────────────────────────────────────────────────────────────

    public function test_a_products_zra_units_are_used_and_a_change_is_registered_again(): void
    {
        $product = Product::create([
            'company_id' => $this->company->id, 'name' => 'Cement', 'type' => 'non_inventory',
            'item_type' => 'service', 'sales_price' => 100, 'zra_qty_unit_cd' => 'KG', 'zra_pkg_unit_cd' => 'BG',
        ]);

        $invoice = $this->invoice([['description' => 'Cement', 'product_id' => $product->id, 'quantity' => 5, 'unit_price' => 100]]);
        $line = $this->submitted($invoice)['itemList'][0];

        $this->assertSame('ZM3BGKG0000001', $line['itemCd']);
        $this->assertSame('BG', $line['pkgUnitCd']);
        $this->assertSame('KG', $line['qtyUnitCd']);

        ZraItem::query()->update(['registered_at' => now()]);
        $product->update(['zra_qty_unit_cd' => 'TNE']);

        $again = $this->invoice([['description' => 'Cement', 'product_id' => $product->id, 'quantity' => 1, 'unit_price' => 100]]);
        $line = $this->submitted($again)['itemList'][0];

        $this->assertSame('ZM3BGKG0000001', $line['itemCd'], 'the code never changes');
        $this->assertSame('TNE', $line['qtyUnitCd']);
        $this->assertNull(ZraItem::sole()->registered_at, 'ZRA is told about the new unit');
    }

    public function test_the_product_form_offers_and_checks_zras_units(): void
    {
        ZraCode::insert([
            ['cd_cls' => '10', 'cd_cls_nm' => 'Quantity Unit', 'cd' => 'KG', 'cd_nm' => 'Kilogram', 'use_yn' => true, 'created_at' => now(), 'updated_at' => now()],
            ['cd_cls' => '17', 'cd_cls_nm' => 'Packing Unit', 'cd' => 'BG', 'cd_nm' => 'Bag', 'use_yn' => true, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $this->get('/products/create')->assertOk()->assertInertia(fn ($page) => $page
            ->where('zraQtyUnits.0.code', 'KG')
            ->where('zraPkgUnits.0.name', 'Bag'));

        $base = ['name' => 'Cement', 'type' => 'non_inventory', 'item_type' => 'goods', 'sales_price' => 10, 'is_active' => true];
        $this->post('/products', $base + ['zra_qty_unit_cd' => 'XX'])->assertSessionHasErrors('zra_qty_unit_cd');
        $this->post('/products', $base + ['zra_qty_unit_cd' => 'KG', 'zra_pkg_unit_cd' => 'BG'])->assertSessionHasNoErrors();
        $this->assertSame('KG', Product::sole()->zra_qty_unit_cd);
    }

    // ── QR code ─────────────────────────────────────────────────────────────

    public function test_an_accepted_receipt_carries_a_qr_code(): void
    {
        $invoice = $this->simple();
        $qr = app(ZraReceiptQr::class);
        $this->assertNull($qr->url($invoice));

        $invoice->update(['zra_submitted_at' => now(), 'zra_rcpt_no' => 15, 'zra_rcpt_sign' => 'ABCD1234']);
        $invoice->refresh();

        $this->assertSame(config('services.zra.receipt_url').'1002003004000ABCD1234', $qr->url($invoice));
        $this->assertStringStartsWith('data:image/png;base64,', $qr->dataUri($invoice));

        // The VSDC's own link wins when it gave one.
        $invoice->update(['zra_qr_url' => 'https://zra.example/receipt/42']);
        $this->assertSame('https://zra.example/receipt/42', $qr->url($invoice->fresh()));

        $this->get("/invoices/{$invoice->id}")->assertInertia(fn ($page) => $page->where('zraQr', fn ($v) => str_starts_with((string) $v, 'data:image/png')));
        $this->get("/invoices/{$invoice->id}/print")->assertOk();
    }

    public function test_the_qr_link_from_the_vsdc_answer_is_stored(): void
    {
        $invoice = $this->simple();
        $this->post("/invoices/{$invoice->id}/zra-submit");
        $jobs = $this->withHeader('Authorization', 'Bearer '.$this->token)
            ->postJson('/api/vsdc-bridge/poll', ['agent_version' => '1.0.0', 'hostname' => 'PC', 'vsdc_reachable' => true])->json('jobs');
        $sale = collect($jobs)->firstWhere('endpoint', '/trnsSales/saveSales');

        $this->withHeader('Authorization', 'Bearer '.$this->token)
            ->postJson("/api/vsdc-bridge/jobs/{$sale['id']}/result", ['http_status' => 200, 'body' => json_encode([
                'resultCd' => '000', 'resultMsg' => 'OK',
                'data' => ['rcptNo' => 15, 'rcptSign' => 'SIG', 'intrlData' => 'I', 'sdcId' => 'SDC001', 'mrcNo' => 'MRC001', 'qrCodeUrl' => 'https://zra.example/q/15'],
            ])])->assertOk();

        $this->assertSame('https://zra.example/q/15', $invoice->fresh()->zra_qr_url);
    }

    // ── Classification picker ───────────────────────────────────────────────

    public function test_zras_item_classes_can_be_searched_and_picked(): void
    {
        ZraItemClass::insert([
            ['item_cls_cd' => '43211500', 'item_cls_nm' => 'Computers', 'item_cls_lvl' => 4, 'use_yn' => true, 'mjr_tg_yn' => false, 'created_at' => now(), 'updated_at' => now()],
            ['item_cls_cd' => '43210000', 'item_cls_nm' => 'Computer Equipment', 'item_cls_lvl' => 3, 'use_yn' => true, 'mjr_tg_yn' => false, 'created_at' => now(), 'updated_at' => now()],
            ['item_cls_cd' => '43219999', 'item_cls_nm' => 'Computer retired', 'item_cls_lvl' => 4, 'use_yn' => false, 'mjr_tg_yn' => false, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $this->getJson('/zra/item-classes?q=c')->assertOk()->assertExactJson([]);
        $this->getJson('/zra/item-classes?q=comput')->assertOk()->assertExactJson([
            ['code' => '43211500', 'name' => 'Computers'],
            ['code' => '43210000', 'name' => 'Computer Equipment'],
        ]);
        $this->getJson('/zra/item-classes?q=432115')->assertJsonCount(1)->assertJsonPath('0.code', '43211500');

        $picked = $this->postJson('/zra/item-classes/select', ['code' => '43211500', 'type' => 'goods'])->assertOk()->json();
        $this->assertSame('Computers', $picked['name']);
        $this->assertSame(43211500, (int) GoodsCode::find($picked['id'])->hs_code);

        // Picking it again reuses the same code
        $this->postJson('/zra/item-classes/select', ['code' => '43211500', 'type' => 'goods'])->assertJsonPath('id', $picked['id']);
        $this->assertSame(1, GoodsCode::where('hs_code', 43211500)->count());

        $this->postJson('/zra/item-classes/select', ['code' => '43219999', 'type' => 'goods'])->assertUnprocessable();
        $this->postJson('/zra/item-classes/select', ['code' => '11111111', 'type' => 'service'])->assertUnprocessable();
    }

    public function test_forms_search_zras_list_only_once_it_is_fetched(): void
    {
        $this->get('/invoices/create')->assertInertia(fn ($page) => $page->where('zraClassSearch', false));

        ZraItemClass::create(['item_cls_cd' => '43211500', 'item_cls_nm' => 'Computers']);

        $this->get('/invoices/create')->assertInertia(fn ($page) => $page->where('zraClassSearch', true));
        $this->get('/products/create')->assertInertia(fn ($page) => $page->where('zraClassSearch', true));
    }

    // ── As in ZRA's VSDC API documentation v1.0.2 ───────────────────────────

    public function test_sales_and_refunds_share_one_running_invoice_number_kept_for_resubmissions(): void
    {
        $this->company->update(['vsdc_last_sale_invc_no' => 40]);

        $first = $this->simple();
        $this->assertSame(41, $this->submitted($first)['invcNo']);
        $this->assertSame(41, (int) $first->fresh()->zra_invc_no);

        $second = $this->simple();
        $payload = $this->submitted($second);
        $this->assertSame(42, $payload['invcNo']);
        $this->assertSame(0, $payload['orgInvcNo']);
        $this->assertSame($second->invoice_number, $payload['cisInvcNo']);

        // A document sent again (after the VSDC turned it down) keeps its number.
        $second->vsdcRequest->update(['status' => \App\Models\VsdcRequest::STATUS_FAILED]);
        $this->assertSame(42, $this->submitted($second->fresh())['invcNo']);
        $this->assertSame(42, (int) $this->company->fresh()->vsdc_last_sale_invc_no);

        // A credit note takes the next number and points at its sale's.
        $first->update(['zra_submitted_at' => now(), 'zra_rcpt_no' => 9]);
        $this->post("/invoices/{$first->id}/credit-notes", [
            'issue_date' => now()->toDateString(), 'reason_code' => '09',
            'items' => [['invoice_item_id' => $first->items()->first()->id, 'quantity' => 1]],
        ])->assertSessionHasNoErrors();
        $this->post('/credit-notes/'.CreditNote::sole()->id.'/zra-submit')->assertSessionHas('success');

        $refund = $this->salePayload();
        $this->assertSame('R', $refund['rcptTyCd']);
        $this->assertSame(43, $refund['invcNo']);
        $this->assertSame(41, $refund['orgInvcNo']);
        $this->assertSame('09', $refund['rfdRsnCd']);
    }

    public function test_a_credit_note_needs_its_invoices_vsdc_number(): void
    {
        $invoice = $this->simple();
        $invoice->update(['zra_submitted_at' => now(), 'zra_rcpt_no' => 9]);
        $this->post("/invoices/{$invoice->id}/credit-notes", [
            'issue_date' => now()->toDateString(), 'reason_code' => '01',
            'items' => [['invoice_item_id' => $invoice->items()->first()->id, 'quantity' => 1]],
        ])->assertSessionHasNoErrors();

        $this->post('/credit-notes/'.CreditNote::sole()->id.'/zra-submit')
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'no VSDC invoice number'));
    }

    public function test_initialising_the_device_carries_on_from_the_vsdcs_last_numbers(): void
    {
        $this->company->update(['vsdc_mode' => 'direct', 'vsdc_url' => 'http://vsdc.test:8080', 'vsdc_last_pchs_invc_no' => 90]);
        Http::fake(['vsdc.test:8080/initializer/selectInitInfo' => Http::response(['resultCd' => '000', 'data' => ['info' => [
            'sdcId' => 'SDC9', 'mrcNo' => 'MRC9', 'lastSaleInvcNo' => 120, 'lastPchsInvcNo' => 7,
        ]]])]);

        app(\App\Services\ZraVsdcService::class)->initialize($this->company);

        $company = $this->company->fresh();
        $this->assertSame('SDC9', $company->vsdc_sdc_id);
        $this->assertSame('MRC9', $company->vsdc_mrc_no);
        $this->assertSame(120, (int) $company->vsdc_last_sale_invc_no);
        $this->assertSame(90, (int) $company->vsdc_last_pchs_invc_no, 'never goes back');
    }

    public function test_the_buyers_purchase_code_is_sent(): void
    {
        $invoice = $this->invoice(
            [['description' => 'Consulting', 'quantity' => 1, 'unit_price' => 100, 'tax_rate_id' => $this->rate('VAT16')->id]],
            ['zra_purchase_code' => '123456'],
        );

        $this->assertSame('123456', $this->submitted($invoice)['prcOrdCd']);
        $this->assertNull($this->submitted($this->simple())['prcOrdCd']);
    }

    public function test_lines_carry_both_spellings_of_the_tax_fields(): void
    {
        $line = $this->submitted($this->simple())['itemList'][0];

        $this->assertSame('A', $line['vatCatCd']);
        $this->assertSame('A', $line['taxTyCd']);
        $this->assertEquals(160, $line['vatAmt']);
        $this->assertEquals(160, $line['taxAmt']);
        $this->assertArrayHasKey('exciseCatCd', $line);
    }

    public function test_purchases_go_to_save_purchases_with_their_own_running_number(): void
    {
        $supplier = $this->company->contacts()->create(['name' => 'Supplier', 'type' => 'supplier', 'tpin' => '2000000001']);
        $bill = app(\App\Services\BillService::class)->store($this->company, [
            'contact_id' => $supplier->id, 'bill_number' => 'B-77',
            'issue_date' => now()->toDateString(), 'due_date' => now()->addDays(30)->toDateString(),
            'items' => [[
                'description' => 'Paper', 'quantity' => 2, 'unit_price' => 50, 'account_id' => $this->accountId('5100') ?: $this->accountId('4100'),
                'tax_rate_id' => $this->rate('VAT16')->id, 'item_type' => 'service', 'cls_code_id' => $this->code->id,
            ]],
        ]);

        app(\App\Services\ZraVsdcService::class)->submitPurchase($bill);

        $jobs = $this->withHeader('Authorization', 'Bearer '.$this->token)
            ->postJson('/api/vsdc-bridge/poll', ['agent_version' => '1.0.0', 'hostname' => 'PC', 'vsdc_reachable' => true])->json('jobs');
        $job = collect($jobs)->firstWhere('endpoint', '/trnsPurchase/savePurchases');
        $this->assertNotNull($job);

        $payload = $job['payload'];
        $this->assertSame(1, $payload['invcNo']);
        $this->assertSame('2000000001', $payload['spplrTin']);
        $this->assertNull($payload['spplrInvcNo'], 'B-77 is not a number');
        $this->assertStringStartsWith('Bill B-77', $payload['remark']);
        $this->assertSame(1, (int) $this->company->fresh()->vsdc_last_pchs_invc_no);
        $this->assertSame(0, (int) $this->company->fresh()->vsdc_last_sale_invc_no);
    }

    public function test_refund_reasons_are_zras_documented_list_until_fetched(): void
    {
        $reasons = CreditNote::reasons();

        $this->assertCount(13, $reasons);
        $this->assertSame('Missing quantity', $reasons['01']);
        $this->assertSame('Other reason', $reasons['13']);
    }
}
