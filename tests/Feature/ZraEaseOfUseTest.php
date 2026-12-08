<?php

namespace Tests\Feature;

use App\Jobs\SubmitZraSaleJob;
use App\Models\Account;
use App\Models\Bill;
use App\Models\Company;
use App\Models\Contact;
use App\Models\GoodsCode;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\ServiceCode;
use App\Models\User;
use App\Models\VsdcRequest;
use App\Models\ZraItemClass;
use App\Services\BillService;
use App\Services\CompanyProvisioningService;
use App\Services\InvoiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Classification codes suggested from an item's name, lines that take their product's code
 * (and teach it one), and documents sent to ZRA as they are issued or approved.
 */
class ZraEaseOfUseTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;
    private User $user;
    private Contact $customer;
    private Contact $supplier;
    private GoodsCode $cement;
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\AccountingSeeder::class);
        Http::preventStrayRequests();
        $this->withoutVite();

        $this->user = User::factory()->create();
        $this->company = Company::create([
            'user_id' => $this->user->id, 'name' => 'Easy Co', 'currency' => 'ZMW',
            'invoice_prefix' => 'INV', 'invoice_sequence' => 1,
            'trial_ends_at' => now()->addDays(14),
            'tpin' => '1002003004', 'vsdc_mode' => 'bridge', 'vsdc_bhf_id' => '000',
        ]);
        $this->user->forceFill(['current_company_id' => $this->company->id])->save();
        app(CompanyProvisioningService::class)->provision($this->company);
        $this->token = $this->company->issueVsdcBridgeToken();
        $this->company->update(['vsdc_initialized' => true, 'vsdc_sdc_id' => 'SDC001', 'vsdc_mrc_no' => 'MRC001']);

        $this->customer = $this->company->contacts()->create(['name' => 'Buyer Ltd', 'type' => 'customer', 'tpin' => '2000000002']);
        $this->supplier = $this->company->contacts()->create(['name' => 'Seller Ltd', 'type' => 'supplier', 'tpin' => '3000000003']);
        $this->cement = GoodsCode::create(['name' => 'Portland cement', 'hs_code' => '30111601']);
        $this->actingAs($this->user);
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    private function account(string $code): int
    {
        return (int) Account::where('company_id', $this->company->id)->where('code', $code)->value('id');
    }

    private function product(string $name = 'Cement 50kg bag', ?int $code = null): Product
    {
        return Product::create([
            'company_id' => $this->company->id, 'name' => $name, 'type' => 'service', 'item_type' => 'goods',
            'sales_price' => 100, 'cls_code_id' => $code,
            'tax_rate_id' => $this->company->taxRates()->where('code', 'VAT16')->value('id'),
        ]);
    }

    private function draftInvoice(array $line): Invoice
    {
        return app(InvoiceService::class)->store($this->company, [
            'contact_id' => $this->customer->id,
            'issue_date' => now()->toDateString(),
            'due_date'   => now()->addDays(14)->toDateString(),
            'items'      => [$line + ['description' => 'Cement', 'quantity' => 2, 'unit_price' => 100, 'account_id' => $this->account('4100')]],
        ]);
    }

    /** @return list<array<string, mixed>> */
    private function poll(): array
    {
        return $this->withHeader('Authorization', 'Bearer '.$this->token)
            ->postJson('/api/vsdc-bridge/poll', ['agent_version' => '1.0.0', 'hostname' => 'PC', 'vsdc_reachable' => true])
            ->assertOk()->json('jobs');
    }

    // ── Suggestions ─────────────────────────────────────────────────────────

    public function test_codes_are_suggested_from_the_items_name(): void
    {
        ZraItemClass::insert([
            ['item_cls_cd' => '30111601', 'item_cls_nm' => 'Cement', 'item_cls_lvl' => 4, 'use_yn' => true, 'mjr_tg_yn' => false, 'created_at' => now(), 'updated_at' => now()],
            ['item_cls_cd' => '30111600', 'item_cls_nm' => 'Cement and lime', 'item_cls_lvl' => 3, 'use_yn' => true, 'mjr_tg_yn' => false, 'created_at' => now(), 'updated_at' => now()],
            ['item_cls_cd' => '50467100', 'item_cls_nm' => 'Canned beans', 'item_cls_lvl' => 4, 'use_yn' => true, 'mjr_tg_yn' => false, 'created_at' => now(), 'updated_at' => now()],
            ['item_cls_cd' => '99999999', 'item_cls_nm' => 'Retired cement code', 'item_cls_lvl' => 4, 'use_yn' => false, 'mjr_tg_yn' => false, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $this->getJson('/item-classes/suggest?type=goods&name='.urlencode('Cement 50kg bags'))
            ->assertOk()
            ->assertJsonPath('zra.0.code', '30111601')
            ->assertJsonPath('zra.1.code', '30111600')
            ->assertJsonCount(2, 'zra')
            ->assertJsonCount(0, 'used');

        // Once a product carries a code, items named alike are offered it first
        $this->product('Cement 25kg', $this->cement->id);
        $this->getJson('/item-classes/suggest?type=goods&name='.urlencode('Cement 50kg'))
            ->assertJsonPath('used.0.id', $this->cement->id)
            ->assertJsonPath('used.0.product', 'Cement 25kg')
            ->assertJsonMissing(['code' => '30111601']);

        // Nothing to go on
        $this->getJson('/item-classes/suggest?type=goods&name='.urlencode('50 kg'))->assertExactJson(['used' => [], 'zra' => [], 'local' => []]);
    }

    public function test_before_zras_list_is_fetched_the_codes_known_here_are_suggested(): void
    {
        ServiceCode::create(['name' => 'Consulting services', 'hs_code' => '80101500']);

        $this->getJson('/item-classes/suggest?type=service&name='.urlencode('IT consulting'))
            ->assertJsonPath('local.0.hs_code', 80101500)
            ->assertJsonCount(0, 'zra');
    }

    // ── Lines and products ──────────────────────────────────────────────────

    public function test_a_line_takes_its_products_code_and_vat(): void
    {
        $product = $this->product(code: $this->cement->id);

        $line = $this->draftInvoice(['product_id' => $product->id, 'item_type' => 'service'])->items()->sole();

        $this->assertSame($this->cement->id, $line->cls_code_id);
        $this->assertSame('goods', $line->item_type);
        $this->assertSame($product->tax_rate_id, $line->tax_rate_id);

        // A line that says "no VAT" keeps it
        $line = $this->draftInvoice(['product_id' => $product->id, 'tax_rate_id' => null])->items()->sole();
        $this->assertNull($line->tax_rate_id);
    }

    public function test_a_code_chosen_on_a_line_becomes_the_products(): void
    {
        $product = $this->product();

        $this->draftInvoice(['product_id' => $product->id, 'item_type' => 'goods', 'cls_code_id' => $this->cement->id]);
        $this->assertSame($this->cement->id, $product->fresh()->cls_code_id);

        // A product's own code is not overwritten from a line
        $other = GoodsCode::create(['name' => 'Lime', 'hs_code' => '30111602']);
        $this->draftInvoice(['product_id' => $product->id, 'item_type' => 'goods', 'cls_code_id' => $other->id]);
        $this->assertSame($this->cement->id, $product->fresh()->cls_code_id);
    }

    // ── Sending automatically ───────────────────────────────────────────────

    public function test_an_issued_invoice_goes_to_zra_without_a_separate_step(): void
    {
        $invoice = $this->draftInvoice(['item_type' => 'goods', 'cls_code_id' => $this->cement->id]);

        $this->post("/invoices/{$invoice->id}/send")
            ->assertSessionHas('success', "Invoice {$invoice->invoice_number} marked as sent. The VSDC bridge will send it to ZRA.");

        $this->assertContains('/trnsSales/saveSales', array_column($this->poll(), 'endpoint'));
    }

    public function test_an_invoice_zra_cannot_take_is_still_issued_with_the_reason(): void
    {
        $invoice = $this->draftInvoice(['item_type' => 'goods']);

        $this->post("/invoices/{$invoice->id}/send")->assertSessionHas('warning', fn ($m) => str_contains($m, 'marked as sent. It was not sent to ZRA: Item "Cement" is missing a ZRA classification code'));

        $this->assertSame('sent', $invoice->fresh()->status);
        $this->assertSame([], $this->poll());
    }

    public function test_an_approved_bill_goes_to_zra(): void
    {
        $bill = app(BillService::class)->store($this->company, [
            'contact_id' => $this->supplier->id, 'bill_number' => '77',
            'issue_date' => now()->toDateString(), 'due_date' => now()->addDays(30)->toDateString(),
            'items'      => [['description' => 'Cement', 'quantity' => 5, 'unit_price' => 90, 'account_id' => $this->account('5000') ?: null,
                'item_type' => 'goods', 'cls_code_id' => $this->cement->id]],
        ]);

        $this->post("/bills/{$bill->id}/approve")->assertSessionHas('success', 'Bill approved and posted to accounts. The VSDC bridge will send it to ZRA.');

        $this->assertContains('/trnsPurchase/savePurchases', array_column($this->poll(), 'endpoint'));
    }

    public function test_switched_to_manual_nothing_is_sent_on_issue(): void
    {
        $this->post('/zra/auto-submit', ['on' => false])->assertSessionHas('success');
        $this->assertFalse($this->company->fresh()->zra_auto_submit);

        $invoice = $this->draftInvoice(['item_type' => 'goods', 'cls_code_id' => $this->cement->id]);
        $this->post("/invoices/{$invoice->id}/send")->assertSessionHas('success', "Invoice {$invoice->invoice_number} marked as sent.");

        $this->assertSame(0, VsdcRequest::count());
    }

    public function test_in_direct_mode_the_invoice_is_queued_for_sending(): void
    {
        Queue::fake();
        $this->company->update(['vsdc_mode' => 'direct', 'vsdc_url' => 'http://vsdc.test:8080']);

        $invoice = $this->draftInvoice(['item_type' => 'goods', 'cls_code_id' => $this->cement->id]);
        $this->post("/invoices/{$invoice->id}/send")->assertSessionHas('success', fn ($m) => str_ends_with($m, 'It is being sent to ZRA.'));

        Queue::assertPushed(SubmitZraSaleJob::class, fn ($job) => $job->invoice->is($invoice));
    }

    public function test_a_company_not_on_smart_invoice_is_not_sent(): void
    {
        $this->company->update(['vsdc_initialized' => false]);

        $invoice = $this->draftInvoice(['item_type' => 'goods']);
        $this->post("/invoices/{$invoice->id}/send")->assertSessionHas('success', "Invoice {$invoice->invoice_number} marked as sent.");
        $this->assertSame(0, VsdcRequest::count());
    }
    // ── Issue and record payment ────────────────────────────────────────────

    private function bank(): int
    {
        return (int) $this->company->accounts()->bankAccounts()->orderBy('code')->value('id');
    }

    /** @return array<string, mixed> the saveSales body the bridge is handed */
    private function issueAndPay(Invoice $invoice, array $payment): array
    {
        $this->post("/invoices/{$invoice->id}/issue-and-pay", $payment + [
            'payment_date' => now()->toDateString(), 'deposit_account_id' => $this->bank(),
        ])->assertSessionHasNoErrors();

        return collect($this->poll())->firstWhere('endpoint', '/trnsSales/saveSales')['payload'];
    }

    public function test_a_cash_sale_issued_with_its_payment_reaches_zra_as_cash(): void
    {
        $invoice = $this->draftInvoice(['item_type' => 'goods', 'cls_code_id' => $this->cement->id]);

        $this->get("/invoices/{$invoice->id}")->assertInertia(fn ($page) => $page->where('bankAccounts.0.id', $this->bank()));

        $sale = $this->issueAndPay($invoice, ['amount' => 200, 'method' => 'cash']);

        $this->assertSame('01', $sale['pmtTyCd']);
        $invoice->refresh();
        $this->assertSame('paid', $invoice->status);
        $this->assertEquals(200, $invoice->amount_paid);
        $this->assertSame(1, $invoice->paymentAllocations()->count());
    }

    public function test_mobile_money_and_part_payment_are_reported_as_such(): void
    {
        $momo = $this->draftInvoice(['item_type' => 'goods', 'cls_code_id' => $this->cement->id]);
        $this->assertSame('06', $this->issueAndPay($momo, ['amount' => 200, 'method' => 'airtel_money', 'reference' => 'AM123'])['pmtTyCd']);

        $part = $this->draftInvoice(['item_type' => 'goods', 'cls_code_id' => $this->cement->id]);
        $this->assertSame('03', $this->issueAndPay($part, ['amount' => 50, 'method' => 'cash'])['pmtTyCd']);
        $this->assertSame('partial', $part->fresh()->status);
    }

    public function test_issue_and_pay_is_checked(): void
    {
        $invoice = $this->draftInvoice(['item_type' => 'goods', 'cls_code_id' => $this->cement->id]);

        $this->post("/invoices/{$invoice->id}/issue-and-pay", [
            'amount' => 999, 'method' => 'cash', 'payment_date' => now()->toDateString(), 'deposit_account_id' => $this->bank(),
        ])->assertSessionHasErrors('amount');

        $this->post("/invoices/{$invoice->id}/issue-and-pay", [
            'amount' => 200, 'method' => 'cash', 'payment_date' => now()->toDateString(), 'deposit_account_id' => $this->account('4100'),
        ])->assertSessionHasErrors('deposit_account_id');

        $this->assertSame('draft', $invoice->fresh()->status, 'nothing issued');

        app(InvoiceService::class)->send($invoice);
        $this->post("/invoices/{$invoice->id}/issue-and-pay", [
            'amount' => 200, 'method' => 'cash', 'payment_date' => now()->toDateString(), 'deposit_account_id' => $this->bank(),
        ])->assertStatus(422);
    }
}
