<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\CreditNote;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\Product;
use App\Models\ServiceCode;
use App\Models\TaxRate;
use App\Models\User;
use App\Models\VsdcRequest;
use App\Models\ZraItem;
use App\Services\CompanyProvisioningService;
use App\Services\InvoiceService;
use App\Services\LedgerReconciliationService;
use App\Services\PaymentService;
use App\Services\StockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Credit notes against invoices, their accounting, their ZRA refund receipts,
 * the rule that ZRA-reported invoices are reversed by credit note and not voided,
 * and the permanent ZRA item codes lines are reported under.
 */
class CreditNoteTest extends TestCase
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
            'user_id' => $this->user->id, 'name' => 'Credit Co', 'currency' => 'ZMW',
            'invoice_prefix' => 'INV', 'invoice_sequence' => 1,
            'trial_ends_at' => now()->addDays(14),
            'tpin' => '1002003004', 'vsdc_mode' => 'bridge', 'vsdc_bhf_id' => '000',
        ]);
        $this->user->forceFill(['current_company_id' => $this->company->id])->save();
        app(CompanyProvisioningService::class)->provision($this->company);
        $this->token = $this->company->issueVsdcBridgeToken();
        $this->company->update(['vsdc_initialized' => true, 'vsdc_sdc_id' => 'SDC001', 'vsdc_mrc_no' => 'MRC001']);

        $this->customer = $this->company->contacts()->create(['name' => 'Buyer', 'type' => 'customer', 'tpin' => '2000000001']);
        $this->code = ServiceCode::create(['name' => 'Consulting', 'hs_code' => '81111800']);
        $this->actingAs($this->user);
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    private function accountId(string $code): int
    {
        return (int) Account::where('company_id', $this->company->id)->where('code', $code)->value('id');
    }

    private function vat(): TaxRate
    {
        return TaxRate::where('company_id', $this->company->id)->where('rate', 16)->firstOrFail();
    }

    /** @param  list<array<string, mixed>>  $lines */
    private function invoice(array $lines): Invoice
    {
        $invoices = app(InvoiceService::class);
        $invoice = $invoices->store($this->company, [
            'contact_id' => $this->customer->id,
            'issue_date' => now()->toDateString(),
            'due_date'   => now()->addDays(14)->toDateString(),
            'items'      => array_map(fn ($l) => $l + [
                'account_id' => $this->accountId('4100'), 'item_type' => 'service', 'cls_code_id' => $this->code->id,
            ], $lines),
        ]);
        $invoices->send($invoice);

        return $invoice->fresh('items');
    }

    /** Consulting 2 × 500 + 16% VAT (1,160) and Support 1 × 300 without VAT: 1,460 in all. */
    private function standardInvoice(): Invoice
    {
        return $this->invoice([
            ['description' => 'Consulting', 'quantity' => 2, 'unit_price' => 500, 'tax_rate_id' => $this->vat()->id],
            ['description' => 'Support', 'quantity' => 1, 'unit_price' => 300],
        ]);
    }

    private function credit(Invoice $invoice, array $quantities, string $reason = '06'): \Illuminate\Testing\TestResponse
    {
        $items = [];
        foreach ($invoice->items as $i => $item) {
            $items[] = ['invoice_item_id' => $item->id, 'quantity' => $quantities[$i] ?? 0];
        }

        return $this->post("/invoices/{$invoice->id}/credit-notes", [
            'issue_date' => now()->toDateString(), 'reason_code' => $reason, 'reason_note' => 'Returned', 'items' => $items,
        ]);
    }

    private function onZra(Invoice $invoice, int $rcptNo = 15): void
    {
        $invoice->update(['zra_submitted_at' => now(), 'zra_rcpt_no' => $rcptNo, 'zra_invc_no' => 7]);
    }

    /** The sales jobs the agent is handed (item registrations ahead of them are covered in ZraItemRegistrationTest). */
    private function poll(): array
    {
        return array_values(array_filter($this->pollAll(), fn (array $job) => $job['endpoint'] === '/trnsSales/saveSales'));
    }

    private function pollAll(): array
    {
        return $this->withHeader('Authorization', 'Bearer '.$this->token)
            ->postJson('/api/vsdc-bridge/poll', ['agent_version' => '1.0.0', 'hostname' => 'PC', 'vsdc_reachable' => true])
            ->assertOk()->json('jobs');
    }

    private function assertBooksReconcile(): void
    {
        $failed = app(LedgerReconciliationService::class)->check($this->company)->where('ok', false);
        $this->assertTrue($failed->isEmpty(), 'Books should reconcile: '.json_encode($failed->values()));
    }

    // ── Issuing ─────────────────────────────────────────────────────────────

    public function test_a_partial_credit_note_lowers_what_is_owed_and_reverses_revenue_and_vat(): void
    {
        $invoice = $this->standardInvoice();
        $this->assertEquals(1460, (float) $invoice->amount_due);

        $this->credit($invoice, [1, 0])->assertRedirect()->assertSessionHasNoErrors();

        $note = CreditNote::sole();
        $this->assertSame('CN-0001', $note->credit_note_number);
        $this->assertEquals(500, (float) $note->subtotal);
        $this->assertEquals(80, (float) $note->tax_amount);
        $this->assertEquals(580, (float) $note->total);
        $this->assertCount(1, $note->items);

        $invoice->refresh();
        $this->assertEquals(580, (float) $invoice->amount_credited);
        $this->assertEquals(880, (float) $invoice->amount_due);
        $this->assertSame('sent', $invoice->status);

        $entry = JournalEntry::where('source', 'credit_note')->sole();
        $this->assertEquals((float) $entry->lines->sum('debit'), (float) $entry->lines->sum('credit'));
        $this->assertEquals(580, (float) $entry->lines->where('account_id', $this->accountId('1200'))->sum('credit'));
        $this->assertEquals(80, (float) $entry->lines->where('account_id', $this->accountId('2100'))->sum('debit'));
        $this->assertEquals(500, (float) $entry->lines->where('account_id', $this->accountId('4100'))->sum('debit'));

        $this->assertBooksReconcile();
    }

    public function test_crediting_everything_left_settles_the_invoice_without_rounding_drift(): void
    {
        $invoice = $this->invoice([['description' => 'Consulting', 'quantity' => 3, 'unit_price' => 333.33, 'tax_rate_id' => $this->vat()->id]]);

        $this->credit($invoice, [1])->assertSessionHasNoErrors();
        $this->credit($invoice, [2])->assertSessionHasNoErrors();

        $invoice->refresh();
        $this->assertEquals((float) $invoice->total, (float) $invoice->amount_credited);
        $this->assertEquals(0, (float) $invoice->amount_due);
        $this->assertSame('paid', $invoice->status);
        $this->assertSame(['CN-0001', 'CN-0002'], CreditNote::orderBy('id')->pluck('credit_note_number')->all());

        $this->assertBooksReconcile();
    }

    public function test_a_line_cannot_be_credited_beyond_what_is_left_of_it(): void
    {
        $invoice = $this->standardInvoice();
        $this->credit($invoice, [2, 0])->assertSessionHasNoErrors();

        $this->credit($invoice, [1, 0])->assertSessionHasErrors('items');
        $this->assertSame(1, CreditNote::count());
    }

    public function test_a_credit_note_cannot_exceed_what_is_still_owed(): void
    {
        $invoice = $this->standardInvoice();

        app(PaymentService::class)->record($this->company, [
            'contact_id' => $this->customer->id, 'type' => 'receipt', 'payment_date' => now()->toDateString(),
            'amount' => 1000, 'method' => 'bank_transfer', 'deposit_account_id' => $this->accountId('1100'),
            'allocations' => [['type' => 'invoice', 'id' => $invoice->id, 'amount' => 1000]],
        ]);

        // 460 still owed: the 580 consulting line is too much, the 300 support line fits.
        $this->credit($invoice->fresh('items'), [1, 0])->assertSessionHasErrors('items');
        $this->credit($invoice->fresh('items'), [0, 1])->assertSessionHasNoErrors();

        $invoice->refresh();
        $this->assertEquals(160, (float) $invoice->amount_due);
        $this->assertSame('partial', $invoice->status);
        $this->assertBooksReconcile();
    }

    public function test_drafts_cannot_be_credited(): void
    {
        $invoices = app(InvoiceService::class);
        $draft = $invoices->store($this->company, [
            'contact_id' => $this->customer->id, 'issue_date' => now()->toDateString(), 'due_date' => now()->toDateString(),
            'items' => [['description' => 'X', 'quantity' => 1, 'unit_price' => 10]],
        ]);

        $this->get("/invoices/{$draft->id}/credit-notes/create")->assertStatus(422);
        $this->credit($draft->fresh('items'), [1])->assertSessionHasErrors('items');
    }

    public function test_returned_stock_comes_back_at_the_cost_it_left_at(): void
    {
        $product = Product::create([
            'company_id' => $this->company->id, 'name' => 'Widget', 'type' => 'inventory',
            'item_type' => 'goods', 'sales_price' => 100,
        ]);
        app(StockService::class)->openingStock($product, 10, 40);

        $invoice = $this->invoice([['description' => 'Widget', 'product_id' => $product->id, 'quantity' => 4, 'unit_price' => 100]]);
        $this->assertEquals(6, (float) $product->fresh()->quantity_on_hand);

        $this->credit($invoice, [3])->assertSessionHasNoErrors();

        $this->assertEquals(9, (float) $product->fresh()->quantity_on_hand);
        $entry = JournalEntry::where('source', 'credit_note')->sole();
        $this->assertEquals(120, (float) $entry->lines->where('account_id', $this->accountId('1300'))->sum('debit'));
        $this->assertEquals(120, (float) $entry->lines->where('account_id', $this->accountId('5000'))->sum('credit'));
        $this->assertBooksReconcile();
    }

    // ── Voiding ─────────────────────────────────────────────────────────────

    public function test_an_invoice_on_zra_cannot_be_voided(): void
    {
        $invoice = $this->standardInvoice();
        $this->onZra($invoice);

        $this->post("/invoices/{$invoice->id}/void")->assertStatus(422);
        $this->assertSame('sent', $invoice->fresh()->status);
    }

    public function test_an_invoice_waiting_for_the_bridge_cannot_be_voided(): void
    {
        $invoice = $this->standardInvoice();
        $this->post("/invoices/{$invoice->id}/zra-submit")->assertSessionHas('success');

        $this->post("/invoices/{$invoice->id}/void")->assertStatus(422);
        $this->assertSame('sent', $invoice->fresh()->status);
    }

    public function test_an_invoice_with_credit_notes_cannot_be_voided(): void
    {
        $invoice = $this->standardInvoice();
        $this->credit($invoice, [0, 1])->assertSessionHasNoErrors();

        $this->post("/invoices/{$invoice->id}/void")->assertStatus(422);
    }

    public function test_an_invoice_not_on_zra_can_still_be_voided(): void
    {
        $invoice = $this->standardInvoice();

        $this->post("/invoices/{$invoice->id}/void")->assertSessionHas('success');
        $this->assertSame('void', $invoice->fresh()->status);
    }

    // ── ZRA ─────────────────────────────────────────────────────────────────

    public function test_a_credit_note_is_reported_as_a_refund_receipt_against_the_invoice(): void
    {
        $invoice = $this->standardInvoice();
        $this->onZra($invoice, 15);
        $this->credit($invoice, [1, 0])->assertSessionHasNoErrors();
        $note = CreditNote::sole();

        $this->post("/credit-notes/{$note->id}/zra-submit")->assertSessionHas('success');
        $this->assertSame(VsdcRequest::STATUS_QUEUED, $note->vsdcRequest->status);
        $this->assertSame(VsdcRequest::KIND_CREDIT_NOTE, $note->vsdcRequest->kind);

        $job = $this->poll()[0];
        $this->assertSame('/trnsSales/saveSales', $job['endpoint']);
        $payload = $job['payload'];
        $this->assertSame('R', $payload['rcptTyCd']);
        $this->assertSame(7, $payload['orgInvcNo'], 'the VSDC invoice number of the sale');
        $this->assertSame(1, $payload['invcNo'], 'refunds are numbered with sales');
        $this->assertSame('CN-0001', $payload['cisInvcNo']);
        $this->assertSame('06', $payload['rfdRsnCd']);
        $this->assertNotNull($payload['rfdDt']);
        $this->assertEquals(580, $payload['totAmt']);
        $this->assertEquals(500, $payload['taxblAmtA']);
        $this->assertEquals(80, $payload['taxAmtA']);
        $this->assertCount(1, $payload['itemList']);
        $this->assertEquals(1, $payload['itemList'][0]['qty']);

        $this->withHeader('Authorization', 'Bearer '.$this->token)
            ->postJson("/api/vsdc-bridge/jobs/{$job['id']}/result", ['http_status' => 200, 'body' => json_encode([
                'resultCd' => '000', 'resultMsg' => 'It is succeeded',
                'data' => ['rcptNo' => 16, 'intrlData' => 'INTRL', 'rcptSign' => 'SIGN', 'sdcId' => 'SDC001', 'mrcNo' => 'MRC001'],
            ])])->assertOk();

        $note->refresh();
        $this->assertNotNull($note->zra_submitted_at);
        $this->assertSame(16, (int) $note->zra_rcpt_no);
        $this->assertSame('SIGN', $note->zra_rcpt_sign);

        // The invoice's own receipt is untouched.
        $this->assertSame(15, (int) $invoice->fresh()->zra_rcpt_no);
    }

    public function test_a_credit_note_waits_for_its_invoice_to_be_on_zra(): void
    {
        $invoice = $this->standardInvoice();
        $this->credit($invoice, [1, 0])->assertSessionHasNoErrors();
        $note = CreditNote::sole();

        $this->post("/credit-notes/{$note->id}/zra-submit")->assertStatus(422);
        $this->assertSame(0, VsdcRequest::count());
    }

    public function test_a_credit_note_is_reported_once(): void
    {
        $invoice = $this->standardInvoice();
        $this->onZra($invoice);
        $this->credit($invoice, [1, 0]);
        $note = CreditNote::sole();
        $note->update(['zra_submitted_at' => now(), 'zra_rcpt_no' => 16]);

        $this->post("/credit-notes/{$note->id}/zra-submit")->assertStatus(422);
    }

    public function test_the_credit_note_pages_render(): void
    {
        $invoice = $this->standardInvoice();

        $this->get("/invoices/{$invoice->id}/credit-notes/create")->assertOk()
            ->assertInertia(fn ($page) => $page->component('credit-notes/Create')->has('items', 2)->has('reasons'));

        $this->credit($invoice, [1, 0]);
        $note = CreditNote::sole();

        $this->get("/credit-notes/{$note->id}")->assertOk()
            ->assertInertia(fn ($page) => $page->component('credit-notes/Show')->where('creditNote.credit_note_number', 'CN-0001'));
        $this->get("/invoices/{$invoice->id}")->assertOk()
            ->assertInertia(fn ($page) => $page->has('creditNotes', 1));
    }

    public function test_another_company_cannot_see_or_credit_an_invoice(): void
    {
        $invoice = $this->standardInvoice();
        $this->credit($invoice, [0, 1]);
        $note = CreditNote::sole();

        $other = User::factory()->create();
        $company = Company::create([
            'user_id' => $other->id, 'name' => 'Other', 'currency' => 'ZMW',
            'invoice_prefix' => 'INV', 'invoice_sequence' => 1, 'trial_ends_at' => now()->addDays(14),
        ]);
        $other->forceFill(['current_company_id' => $company->id])->save();
        app(CompanyProvisioningService::class)->provision($company);

        $this->actingAs($other);
        $this->get("/credit-notes/{$note->id}")->assertForbidden();
        $this->get("/invoices/{$invoice->id}/credit-notes/create")->assertForbidden();
        $this->credit($invoice, [1, 0])->assertForbidden();
    }

    // ── Item codes ──────────────────────────────────────────────────────────

    public function test_the_same_item_keeps_its_zra_code_across_invoices_and_credit_notes(): void
    {
        $first = $this->standardInvoice();
        $second = $this->invoice([
            ['description' => 'Support', 'quantity' => 2, 'unit_price' => 300],
            ['description' => '  consulting ', 'quantity' => 1, 'unit_price' => 500, 'tax_rate_id' => $this->vat()->id],
        ]);

        $this->post("/invoices/{$first->id}/zra-submit");
        $this->post("/invoices/{$second->id}/zra-submit");
        [$a, $b] = $this->poll();

        $codes = fn (array $job) => array_combine(
            array_map('trim', array_column($job['payload']['itemList'], 'itemNm')),
            array_column($job['payload']['itemList'], 'itemCd'),
        );

        $this->assertSame('ZM3NTBA0000001', $codes($a)['Consulting']);
        $this->assertSame('ZM3NTBA0000002', $codes($a)['Support']);
        // Line order changed and the name was typed differently: same codes.
        $this->assertSame('ZM3NTBA0000002', $codes($b)['Support']);
        $this->assertSame('ZM3NTBA0000001', $codes($b)['consulting']);
        $this->assertSame(2, ZraItem::count());

        // The credit note reports the credited line under the invoice line's code.
        $this->onZra($first);
        $this->credit($first, [0, 1]);
        $this->post('/credit-notes/'.CreditNote::sole()->id.'/zra-submit');
        $this->assertSame('ZM3NTBA0000002', $this->poll()[0]['payload']['itemList'][0]['itemCd']);
    }

    public function test_a_catalogue_product_keeps_its_code_even_when_the_line_is_described_differently(): void
    {
        $product = Product::create([
            'company_id' => $this->company->id, 'name' => 'Annual licence', 'type' => 'service',
            'item_type' => 'service', 'sales_price' => 100,
        ]);

        $first = $this->invoice([['description' => 'Annual licence 2026', 'product_id' => $product->id, 'quantity' => 1, 'unit_price' => 100]]);
        $second = $this->invoice([['description' => 'Licence renewal', 'product_id' => $product->id, 'quantity' => 1, 'unit_price' => 100]]);
        $this->post("/invoices/{$first->id}/zra-submit");
        $this->post("/invoices/{$second->id}/zra-submit");
        [$a, $b] = $this->poll();

        $this->assertSame($a['payload']['itemList'][0]['itemCd'], $b['payload']['itemList'][0]['itemCd']);
        $this->assertSame($product->id, ZraItem::sole()->product_id);
        $this->assertSame('Annual licence', ZraItem::sole()->item_nm);
    }

    public function test_goods_and_services_are_coded_by_type_and_numbered_per_company(): void
    {
        $goods = \App\Models\GoodsCode::create(['name' => 'Computers', 'hs_code' => '43211500']);
        $invoice = $this->invoice([
            ['description' => 'Laptop', 'quantity' => 1, 'unit_price' => 100, 'item_type' => 'goods', 'cls_code_id' => $goods->id],
            ['description' => 'Setup', 'quantity' => 1, 'unit_price' => 50],
        ]);

        $this->post("/invoices/{$invoice->id}/zra-submit");
        $lines = $this->poll()[0]['payload']['itemList'];

        $this->assertSame('ZM2NTBA0000001', $lines[0]['itemCd']);
        $this->assertSame('43211500', $lines[0]['itemClsCd']);
        $this->assertSame('ZM3NTBA0000002', $lines[1]['itemCd']);
    }
}
