<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Company;
use App\Models\CreditNote;
use App\Models\Invoice;
use App\Models\ServiceCode;
use App\Models\TaxRate;
use App\Models\User;
use App\Models\VsdcRequest;
use App\Models\ZraCode;
use App\Models\ZraItem;
use App\Models\ZraItemClass;
use App\Services\CompanyProvisioningService;
use App\Services\InvoiceService;
use App\Services\ZraVsdcService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

/**
 * Items are registered with ZRA (items/saveItems) before the documents that use them,
 * and ZRA's code lists are fetched from the VSDC and used to check documents.
 */
class ZraItemRegistrationTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;
    private User $user;
    private string $token;
    private ServiceCode $code;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\AccountingSeeder::class);
        Http::preventStrayRequests();
        $this->withoutVite();

        $this->user = User::factory()->create();
        $this->company = Company::create([
            'user_id' => $this->user->id, 'name' => 'Items Co', 'currency' => 'ZMW',
            'invoice_prefix' => 'INV', 'invoice_sequence' => 1,
            'trial_ends_at' => now()->addDays(14),
            'tpin' => '1002003004', 'vsdc_mode' => 'bridge', 'vsdc_bhf_id' => '000',
        ]);
        $this->user->forceFill(['current_company_id' => $this->company->id])->save();
        app(CompanyProvisioningService::class)->provision($this->company);
        $this->token = $this->company->issueVsdcBridgeToken();
        $this->company->update(['vsdc_initialized' => true, 'vsdc_sdc_id' => 'SDC001', 'vsdc_mrc_no' => 'MRC001']);

        $this->code = ServiceCode::create(['name' => 'Consulting', 'hs_code' => '81111800']);
        $this->actingAs($this->user);
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    private function invoice(string $description = 'Consulting', bool $vat = true, ?ServiceCode $code = null): Invoice
    {
        $invoices = app(InvoiceService::class);
        $contact = $this->company->contacts()->firstOrCreate(['name' => 'Buyer', 'type' => 'customer']);
        $invoice = $invoices->store($this->company, [
            'contact_id' => $contact->id,
            'issue_date' => now()->toDateString(),
            'due_date'   => now()->addDays(14)->toDateString(),
            'items'      => [[
                'description' => $description, 'quantity' => 2, 'unit_price' => 500,
                'account_id'  => Account::where('company_id', $this->company->id)->where('code', '4100')->value('id'),
                'tax_rate_id' => $vat ? TaxRate::where('company_id', $this->company->id)->where('rate', 16)->value('id') : null,
                'item_type'   => 'service', 'cls_code_id' => ($code ?? $this->code)->id,
            ]],
        ]);
        $invoices->send($invoice);

        return $invoice->fresh();
    }

    private function poll(): array
    {
        return $this->withHeader('Authorization', 'Bearer '.$this->token)
            ->postJson('/api/vsdc-bridge/poll', ['agent_version' => '1.0.0', 'hostname' => 'PC', 'vsdc_reachable' => true])
            ->assertOk()->json('jobs');
    }

    private function report(int $jobId, array $answer, int $status = 200): void
    {
        $this->withHeader('Authorization', 'Bearer '.$this->token)
            ->postJson("/api/vsdc-bridge/jobs/{$jobId}/result", ['http_status' => $status, 'body' => json_encode($answer)])
            ->assertOk();
    }

    private function accepted(array $data = []): array
    {
        return ['resultCd' => '000', 'resultMsg' => 'It is succeeded', 'data' => $data];
    }

    private function receipt(int $no = 15): array
    {
        return $this->accepted(['rcptNo' => $no, 'intrlData' => 'I', 'rcptSign' => 'S', 'sdcId' => 'SDC001', 'mrcNo' => 'MRC001']);
    }

    private function codeLists(): array
    {
        return [
            'codes' => $this->accepted(['clsList' => [
                ['cdCls' => '32', 'cdClsNm' => 'Refund Reason', 'dtlList' => [
                    ['cd' => '01', 'cdNm' => 'Goods returned', 'srtOrd' => 1, 'useYn' => 'Y'],
                    ['cd' => '02', 'cdNm' => 'Price error', 'srtOrd' => 2, 'useYn' => 'Y'],
                    ['cd' => '03', 'cdNm' => 'Withdrawn reason', 'srtOrd' => 3, 'useYn' => 'N'],
                ]],
                ['cdCls' => '10', 'cdClsNm' => 'Quantity Unit', 'dtlList' => [
                    ['cd' => 'U', 'cdNm' => 'Pieces', 'useYn' => 'Y'],
                ]],
            ]]),
            'classes' => $this->accepted(['itemClsList' => [
                ['itemClsCd' => '81111800', 'itemClsNm' => 'Computer services', 'itemClsLvl' => 4, 'vatCatCd' => 'A', 'useYn' => 'Y'],
                ['itemClsCd' => '43211500', 'itemClsNm' => 'Computers', 'itemClsLvl' => 4, 'vatCatCd' => 'A', 'useYn' => 'Y'],
                ['itemClsCd' => '99999999', 'itemClsNm' => 'Retired', 'itemClsLvl' => 4, 'useYn' => 'N'],
            ]]),
        ];
    }

    // ── Item registration (bridge) ──────────────────────────────────────────

    public function test_a_new_item_is_registered_ahead_of_the_sale_and_only_once(): void
    {
        $first = $this->invoice();
        $this->post("/invoices/{$first->id}/zra-submit")->assertSessionHas('success');

        [$item, $sale] = $this->poll();
        $this->assertSame('/items/saveItems', $item['endpoint']);
        $this->assertSame('/trnsSales/saveSales', $sale['endpoint']);
        $this->assertLessThan($sale['id'], $item['id']);

        $payload = $item['payload'];
        $this->assertSame('ZM3NTBA0000001', $payload['itemCd']);
        $this->assertSame($sale['payload']['itemList'][0]['itemCd'], $payload['itemCd']);
        $this->assertSame('81111800', $payload['itemClsCd']);
        $this->assertSame('3', $payload['itemTyCd']);
        $this->assertSame('A', $payload['vatCatCd']);
        $this->assertSame('Consulting', $payload['itemNm']);
        $this->assertEquals(500, $payload['dftPrc']);
        $this->assertSame('ZM', $payload['orgnNatCd']);
        $this->assertSame('Y', $payload['useYn']);

        $this->report($item['id'], $this->accepted());
        $this->report($sale['id'], $this->receipt());
        $this->assertNotNull(ZraItem::sole()->registered_at);
        $this->assertNotNull($first->fresh()->zra_submitted_at);

        // The next invoice for the same item goes straight to the sale.
        $second = $this->invoice('consulting');
        $this->post("/invoices/{$second->id}/zra-submit");
        $jobs = $this->poll();
        $this->assertCount(1, $jobs);
        $this->assertSame('/trnsSales/saveSales', $jobs[0]['endpoint']);
    }

    public function test_an_item_whose_tax_category_changes_is_registered_again(): void
    {
        $first = $this->invoice(vat: true);
        $this->post("/invoices/{$first->id}/zra-submit");
        [$item] = $this->poll();
        $this->report($item['id'], $this->accepted());

        $second = $this->invoice(vat: false);
        $this->post("/invoices/{$second->id}/zra-submit");
        [$again, $sale] = $this->poll();

        $this->assertSame('/items/saveItems', $again['endpoint']);
        $this->assertSame('D', $again['payload']['vatCatCd']);
        $this->assertSame($item['payload']['itemCd'], $again['payload']['itemCd']);
        $this->assertSame('/trnsSales/saveSales', $sale['endpoint']);
    }

    public function test_after_a_refused_item_the_resubmitted_invoice_still_follows_its_item(): void
    {
        $invoice = $this->invoice();
        $this->post("/invoices/{$invoice->id}/zra-submit");
        [$item, $sale] = $this->poll();

        $this->report($item['id'], ['resultCd' => '899', 'resultMsg' => 'Invalid item class']);
        $this->report($sale['id'], ['resultCd' => '910', 'resultMsg' => 'Unknown item code']);
        $this->assertNull(ZraItem::sole()->registered_at);

        $this->post("/invoices/{$invoice->id}/zra-submit")->assertSessionHas('success');

        $jobs = $this->poll();
        $this->assertSame(['/items/saveItems', '/trnsSales/saveSales'], array_column($jobs, 'endpoint'));
        $this->assertSame(2, VsdcRequest::count());
    }

    public function test_credit_notes_register_their_items_too(): void
    {
        $invoice = $this->invoice();
        $invoice->update(['zra_submitted_at' => now(), 'zra_rcpt_no' => 15, 'zra_invc_no' => 1]);

        $this->post("/invoices/{$invoice->id}/credit-notes", [
            'issue_date' => now()->toDateString(), 'reason_code' => '06',
            'items' => [['invoice_item_id' => $invoice->items->first()->id, 'quantity' => 1]],
        ])->assertSessionHasNoErrors();
        $this->post('/credit-notes/'.CreditNote::sole()->id.'/zra-submit')->assertSessionHas('success');

        $this->assertSame(['/items/saveItems', '/trnsSales/saveSales'], array_column($this->poll(), 'endpoint'));
    }

    // ── Item registration (direct) ──────────────────────────────────────────

    public function test_direct_mode_registers_the_item_then_sends_the_sale(): void
    {
        $this->company->update(['vsdc_mode' => 'direct', 'vsdc_url' => 'http://vsdc.test:8080']);
        Http::fake([
            'vsdc.test:8080/items/saveItems'      => Http::response($this->accepted()),
            'vsdc.test:8080/trnsSales/saveSales' => Http::response($this->receipt()),
        ]);

        app(ZraVsdcService::class)->submitSale($this->invoice()->load('company'));

        $calls = Http::recorded()->map(fn ($pair) => parse_url($pair[0]->url(), PHP_URL_PATH))->all();
        $this->assertSame(['/items/saveItems', '/trnsSales/saveSales'], $calls);
        $this->assertNotNull(ZraItem::sole()->registered_at);
    }

    public function test_direct_mode_does_not_send_the_sale_when_zra_refuses_the_item(): void
    {
        $this->company->update(['vsdc_mode' => 'direct', 'vsdc_url' => 'http://vsdc.test:8080']);
        Http::fake(['vsdc.test:8080/items/saveItems' => Http::response(['resultCd' => '899', 'resultMsg' => 'Invalid item class'])]);
        $invoice = $this->invoice();

        try {
            app(ZraVsdcService::class)->submitSale($invoice->load('company'));
            $this->fail('The refusal should surface.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Invalid item class', $e->getMessage());
        }

        Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), 'saveSales'));
        $this->assertNull($invoice->fresh()->zra_submitted_at);
        $this->assertNull(ZraItem::sole()->registered_at);
    }

    // ── Code lists ──────────────────────────────────────────────────────────

    public function test_code_lists_are_fetched_through_the_bridge_and_stored(): void
    {
        $this->post('/zra/codes/sync')->assertSessionHas('success');

        [$codes, $classes] = $this->poll();
        $this->assertSame('/code/selectCodes', $codes['endpoint']);
        $this->assertSame('/itemClass/selectItemsClass', $classes['endpoint']);
        $this->assertSame('20000101000000', $codes['payload']['lastReqDt']);
        $this->assertSame('1002003004', $codes['payload']['tpin']);

        $this->travelTo(now()->setDate(2026, 12, 9)->setTime(10, 30, 0));
        $this->report($codes['id'], $this->codeLists()['codes']);
        $this->report($classes['id'], $this->codeLists()['classes']);

        $this->assertSame(4, ZraCode::count());
        $this->assertSame('Refund Reason', ZraCode::where('cd', '01')->value('cd_cls_nm'));
        $this->assertFalse(ZraCode::where('cd_cls', '32')->where('cd', '03')->value('use_yn'));
        $this->assertSame(3, ZraItemClass::count());
        $this->assertSame('A', ZraItemClass::where('item_cls_cd', '81111800')->value('vat_cat_cd'));

        // The next refresh asks only for changes since then; "no search result" is fine.
        $this->post('/zra/codes/sync')->assertSessionHas('success');
        [$codes, $classes] = $this->poll();
        $this->assertSame('20261209103000', $codes['payload']['lastReqDt']);
        $this->report($codes['id'], ['resultCd' => '001', 'resultMsg' => 'There is no search result']);
        $this->assertSame(VsdcRequest::STATUS_SUCCEEDED, VsdcRequest::find($codes['id'])->status);
        $this->assertSame(4, ZraCode::count());
    }

    public function test_code_lists_are_fetched_directly_in_direct_mode(): void
    {
        $this->company->update(['vsdc_mode' => 'direct', 'vsdc_url' => 'http://vsdc.test:8080']);
        Http::fake([
            'vsdc.test:8080/code/selectCodes'           => Http::response($this->codeLists()['codes']),
            'vsdc.test:8080/itemClass/selectItemsClass' => Http::response($this->codeLists()['classes']),
        ]);

        $this->post('/zra/codes/sync')->assertSessionHas('success');

        $this->assertSame(4, ZraCode::count());
        $this->assertSame(3, ZraItemClass::count());
        $this->assertNotNull($this->company->fresh()->zra_item_classes_synced_at);
    }

    public function test_only_owners_and_admins_can_refresh_code_lists(): void
    {
        $viewer = User::factory()->create(['current_company_id' => $this->company->id]);
        $this->company->members()->attach($viewer->id, ['role' => 'viewer', 'joined_at' => now(), 'is_active' => true]);

        $this->actingAs($viewer)->post('/zra/codes/sync')->assertForbidden();
        $this->assertSame(0, VsdcRequest::count());
    }

    public function test_once_fetched_a_classification_zra_does_not_list_is_refused_before_sending(): void
    {
        ZraItemClass::create(['item_cls_cd' => '43211500', 'item_cls_nm' => 'Computers']);
        ZraItemClass::create(['item_cls_cd' => '81111800', 'item_cls_nm' => 'Retired', 'use_yn' => false]);

        $invoice = $this->invoice();
        $this->post("/invoices/{$invoice->id}/zra-submit")
            ->assertSessionHas('error', fn ($msg) => str_contains($msg, '81111800') && str_contains($msg, "not on ZRA's list"));
        $this->assertSame(0, VsdcRequest::count());

        $listed = ServiceCode::create(['name' => 'Computers', 'hs_code' => '43211500']);
        $ok = $this->invoice('Laptop service', code: $listed);
        $this->post("/invoices/{$ok->id}/zra-submit")->assertSessionHas('success');
    }

    public function test_credit_note_reasons_come_from_zras_codes_once_fetched(): void
    {
        $this->post('/zra/codes/sync');
        [$codes] = $this->poll();
        $this->report($codes['id'], $this->codeLists()['codes']);

        $this->assertSame(['01' => 'Goods returned', '02' => 'Price error'], CreditNote::reasons());

        $invoice = $this->invoice();
        $line = [['invoice_item_id' => $invoice->items->first()->id, 'quantity' => 1]];

        $this->get("/invoices/{$invoice->id}/credit-notes/create")
            ->assertInertia(fn ($page) => $page->where('reasonsFromZra', true)->has('reasons', 2)->where('reasons.0.label', 'Goods returned'));

        // A built-in code ZRA does not list is refused; ZRA's own is taken.
        $this->post("/invoices/{$invoice->id}/credit-notes", ['issue_date' => now()->toDateString(), 'reason_code' => '13', 'items' => $line])
            ->assertSessionHasErrors('reason_code');
        $this->post("/invoices/{$invoice->id}/credit-notes", ['issue_date' => now()->toDateString(), 'reason_code' => '02', 'items' => $line])
            ->assertSessionHasNoErrors();
        $this->assertSame('Price error', CreditNote::sole()->reason_label);
    }

    public function test_the_zra_page_shows_the_code_lists(): void
    {
        ZraItemClass::create(['item_cls_cd' => '43211500', 'item_cls_nm' => 'Computers']);

        $this->get('/zra')->assertOk()->assertInertia(fn ($page) => $page
            ->where('codeLists.item_classes', 1)
            ->where('codeLists.codes', 0)
            ->where('codeLists.waiting', false));

        $this->post('/zra/codes/sync');
        $this->get('/zra')->assertInertia(fn ($page) => $page->where('codeLists.waiting', true));
    }
}
