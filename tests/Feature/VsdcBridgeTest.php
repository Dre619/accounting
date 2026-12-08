<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\ServiceCode;
use App\Models\User;
use App\Models\VsdcRequest;
use App\Services\CompanyProvisioningService;
use App\Services\InvoiceService;
use App\Services\Vsdc\VsdcBridgeQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The VSDC bridge: invoices queued on the server, leased by the company's bridge
 * agent over /api/vsdc-bridge, and completed from the VSDC's raw answer.
 */
class VsdcBridgeTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;
    private User $user;
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\AccountingSeeder::class);
        Http::preventStrayRequests(); // bridge mode must never call the VSDC from the server

        $this->user = User::factory()->create();
        $this->company = $this->makeCompany($this->user, 'Bridge Co');
        $this->token = $this->company->issueVsdcBridgeToken();
        $this->actingAs($this->user);
    }

    private function makeCompany(User $user, string $name): Company
    {
        $company = Company::create([
            'user_id' => $user->id, 'name' => $name, 'currency' => 'ZMW',
            'invoice_prefix' => 'INV', 'invoice_sequence' => 1,
            'trial_ends_at' => now()->addDays(14),
            'tpin' => '1002003004', 'vsdc_mode' => 'bridge', 'vsdc_bhf_id' => '000',
            'vsdc_dvc_srl_no' => 'SN-1',
        ]);
        $user->forceFill(['current_company_id' => $company->id])->save();
        app(CompanyProvisioningService::class)->provision($company);

        return $company;
    }

    private function initialized(): void
    {
        $this->company->update(['vsdc_initialized' => true, 'vsdc_sdc_id' => 'SDC001', 'vsdc_mrc_no' => 'MRC001']);
    }

    private function sentInvoice(): Invoice
    {
        $code = ServiceCode::create(['name' => 'Consulting', 'hs_code' => '81111800']);
        $account = Account::where('company_id', $this->company->id)->where('code', '4100')->firstOrFail();
        $contact = $this->company->contacts()->create(['name' => 'Buyer', 'type' => 'customer']);

        $invoices = app(InvoiceService::class);
        $invoice = $invoices->store($this->company, [
            'contact_id' => $contact->id,
            'issue_date' => now()->toDateString(),
            'due_date'   => now()->addDays(14)->toDateString(),
            'items'      => [[
                'description' => 'Work', 'account_id' => $account->id, 'quantity' => 1, 'unit_price' => 1000,
                'item_type' => 'service', 'cls_code_id' => $code->id,
            ]],
        ]);
        $invoices->send($invoice);

        // ZRA already knows the item, so submitting queues just the sale. (Item registration: ZraItemRegistrationTest.)
        app(\App\Services\Vsdc\ZraItemRegistry::class)
            ->resolve($this->company, null, 'service', 'Work', '81111800', 'D', 1000)
            ->update(['registered_at' => now()]);

        return $invoice->fresh();
    }

    private function agent(?string $token = null): static
    {
        return $this->withHeader('Authorization', 'Bearer '.($token ?? $this->token));
    }

    private function poll(array $body = []): array
    {
        return $this->agent()->postJson('/api/vsdc-bridge/poll', $body + ['agent_version' => '1.0.0', 'hostname' => 'SHOP-PC', 'vsdc_reachable' => true])
            ->assertOk()
            ->json();
    }

    private function report(int $jobId, array $body): \Illuminate\Testing\TestResponse
    {
        return $this->agent()->postJson("/api/vsdc-bridge/jobs/{$jobId}/result", $body);
    }

    private function vsdcAccepts(array $data = []): array
    {
        return ['http_status' => 200, 'body' => json_encode([
            'resultCd' => '000', 'resultMsg' => 'It is succeeded',
            'data' => $data + ['rcptNo' => 15, 'intrlData' => 'INTRL', 'rcptSign' => 'SIGN', 'sdcId' => 'SDC001', 'mrcNo' => 'MRC001'],
        ])];
    }

    // ── Authentication ──────────────────────────────────────────────────────

    public function test_agent_needs_a_valid_token_for_a_bridge_mode_company(): void
    {
        $this->agent('cvb_wrong')->getJson('/api/vsdc-bridge/hello')->assertUnauthorized();
        $this->withHeaders(['Authorization' => ''])->getJson('/api/vsdc-bridge/hello')->assertUnauthorized();

        $this->agent()->getJson('/api/vsdc-bridge/hello')
            ->assertOk()
            ->assertJson(['company' => 'Bridge Co', 'tpin' => '1002003004', 'branch_id' => '000']);

        $this->company->update(['vsdc_mode' => 'direct']);
        $this->agent()->getJson('/api/vsdc-bridge/hello')->assertForbidden();
    }

    public function test_reissuing_the_token_revokes_the_old_one_and_only_its_hash_is_stored(): void
    {
        $old = $this->token;
        $new = $this->company->issueVsdcBridgeToken();

        $this->assertNotSame($old, $new);
        $this->assertSame(hash('sha256', $new), $this->company->fresh()->vsdc_bridge_token_hash);
        $this->assertArrayNotHasKey('vsdc_bridge_token_hash', $this->company->fresh()->toArray());
        $this->agent($old)->getJson('/api/vsdc-bridge/hello')->assertUnauthorized();
        $this->agent($new)->getJson('/api/vsdc-bridge/hello')->assertOk();
    }

    // ── Initialization ──────────────────────────────────────────────────────

    public function test_device_initialization_is_relayed_through_the_bridge(): void
    {
        app(\App\Services\ZraVsdcService::class)->initialize($this->company);

        $jobs = $this->poll()['jobs'];
        $this->assertCount(1, $jobs);
        $this->assertSame('/initializer/selectInitInfo', $jobs[0]['endpoint']);
        $this->assertSame(['tpin' => '1002003004', 'bhfId' => '000', 'dvcSrlNo' => 'SN-1'], $jobs[0]['payload']);

        $this->report($jobs[0]['id'], ['http_status' => 200, 'body' => json_encode([
            'resultCd' => '000', 'data' => ['sdcId' => 'SDC9', 'mrcNo' => 'MRC9'],
        ])])->assertOk()->assertJson(['status' => 'succeeded']);

        $company = $this->company->fresh();
        $this->assertTrue($company->vsdc_initialized);
        $this->assertSame('SDC9', $company->vsdc_sdc_id);
        $this->assertSame('MRC9', $company->vsdc_mrc_no);
        $this->assertTrue($company->isVsdcReady());
    }

    // ── Sales ───────────────────────────────────────────────────────────────

    public function test_submitting_an_invoice_queues_it_and_the_vsdc_answer_is_recorded(): void
    {
        $this->initialized();
        $invoice = $this->sentInvoice();

        $this->post("/invoices/{$invoice->id}/zra-submit")->assertSessionHas('success');

        $this->assertNull($invoice->fresh()->zra_submitted_at);
        $this->assertSame(VsdcRequest::STATUS_QUEUED, $invoice->vsdcRequest->status);

        $poll = $this->poll();
        $this->assertCount(1, $poll['jobs']);
        $job = $poll['jobs'][0];
        $this->assertSame('/trnsSales/saveSales', $job['endpoint']);
        $this->assertSame($invoice->invoice_number, $job['payload']['cisInvcNo']);
        $this->assertSame(1, $job['attempt']);

        // Heartbeat recorded
        $company = $this->company->fresh();
        $this->assertTrue($company->vsdcBridgeOnline());
        $this->assertSame('1.0.0', $company->vsdc_bridge_version);
        $this->assertSame('SHOP-PC', $company->vsdc_bridge_host);
        $this->assertSame('online', $company->vsdc_status);

        // Leased: not handed out twice
        $this->assertCount(0, $this->poll()['jobs']);

        $this->report($job['id'], $this->vsdcAccepts())->assertOk()->assertJson(['status' => 'succeeded']);

        $invoice->refresh();
        $this->assertNotNull($invoice->zra_submitted_at);
        $this->assertSame(15, (int) $invoice->zra_rcpt_no);
        $this->assertSame('SIGN', $invoice->zra_rcpt_sign);
        $this->assertSame('SDC001', $invoice->zra_sdc_id);

        // A repeated delivery of the same result is acknowledged and ignored
        $this->report($job['id'], $this->vsdcAccepts(['rcptNo' => 99]))->assertOk()->assertJson(['status' => 'succeeded']);
        $this->assertSame(15, (int) $invoice->fresh()->zra_rcpt_no);
    }

    public function test_an_invoice_cannot_be_queued_twice_while_waiting(): void
    {
        $this->initialized();
        $invoice = $this->sentInvoice();

        $this->post("/invoices/{$invoice->id}/zra-submit");
        $this->post("/invoices/{$invoice->id}/zra-submit")->assertStatus(422);

        $this->assertSame(1, VsdcRequest::count());
    }

    public function test_submitting_before_initialization_is_refused(): void
    {
        $invoice = $this->sentInvoice();

        $this->post("/invoices/{$invoice->id}/zra-submit")->assertSessionHas('error');

        $this->assertSame(0, VsdcRequest::count());
    }

    public function test_vsdc_unreachable_is_retried_later_with_backoff(): void
    {
        $this->initialized();
        $invoice = $this->sentInvoice();
        $this->post("/invoices/{$invoice->id}/zra-submit");

        $job = $this->poll(['vsdc_reachable' => false])['jobs'][0];
        $this->assertSame('offline', $this->company->fresh()->vsdc_status);

        $this->report($job['id'], ['http_status' => null, 'error' => 'VSDC not reachable: connection refused'])
            ->assertOk()->assertJson(['status' => 'queued']);

        $request = VsdcRequest::find($job['id']);
        $this->assertTrue($request->next_attempt_at->isFuture());
        $this->assertStringContainsString('connection refused', $request->error);

        // Not due yet
        $this->assertCount(0, $this->poll()['jobs']);

        // Due again later, as attempt 2
        $this->travel(2)->minutes();
        $jobs = $this->poll()['jobs'];
        $this->assertCount(1, $jobs);
        $this->assertSame(2, $jobs[0]['attempt']);
    }

    public function test_a_vsdc_server_error_is_retried_but_a_rejection_fails_at_once(): void
    {
        $this->initialized();
        $invoice = $this->sentInvoice();
        $this->post("/invoices/{$invoice->id}/zra-submit");

        $job = $this->poll()['jobs'][0];
        $this->report($job['id'], ['http_status' => 503, 'body' => 'busy'])->assertJson(['status' => 'queued']);

        $this->travel(2)->minutes();
        $job = $this->poll()['jobs'][0];
        $this->report($job['id'], ['http_status' => 200, 'body' => json_encode(['resultCd' => '910', 'resultMsg' => 'Invalid item code'])])
            ->assertJson(['status' => 'failed']);

        $request = VsdcRequest::find($job['id']);
        $this->assertSame('VSDC returned error [910]: Invalid item code', $request->error);
        $this->assertNull($invoice->fresh()->zra_submitted_at);

        // Resubmitting replaces the failed request with a fresh one at the back of the queue,
        // so anything queued for the invoice just now (its item registrations) goes first.
        $this->post("/invoices/{$invoice->id}/zra-submit")->assertSessionHas('success');
        $this->assertNull(VsdcRequest::find($request->id));
        $fresh = $invoice->vsdcRequest()->first();
        $this->assertGreaterThan($request->id, $fresh->id);
        $this->assertSame(VsdcRequest::STATUS_QUEUED, $fresh->status);
        $this->assertSame(0, $fresh->attempts);
        $this->assertSame(1, VsdcRequest::count());
    }

    public function test_a_lease_that_expires_without_a_result_is_handed_out_again(): void
    {
        $this->initialized();
        $invoice = $this->sentInvoice();
        $this->post("/invoices/{$invoice->id}/zra-submit");

        $first = $this->poll()['jobs'][0];
        $this->travel(VsdcBridgeQueue::LEASE_SECONDS + 1)->seconds();

        $again = $this->poll()['jobs'];
        $this->assertCount(1, $again);
        $this->assertSame($first['id'], $again[0]['id']);
        $this->assertSame(2, $again[0]['attempt']);
    }

    public function test_requests_stop_after_max_attempts(): void
    {
        $this->initialized();
        $invoice = $this->sentInvoice();
        $this->post("/invoices/{$invoice->id}/zra-submit");

        for ($i = 1; $i <= VsdcRequest::MAX_ATTEMPTS; $i++) {
            $this->travel(3)->hours();
            $job = $this->poll()['jobs'][0];
            $this->assertSame($i, $job['attempt']);
            $this->report($job['id'], ['error' => 'timeout']);
        }

        $request = $invoice->vsdcRequest()->first();
        $this->assertSame(VsdcRequest::STATUS_FAILED, $request->status);
        $this->assertStringStartsWith('Gave up after 8 attempts', $request->error);

        $this->travel(3)->hours();
        $this->assertCount(0, $this->poll()['jobs']);

        // Admin "Retry failed" puts it back
        $this->assertSame(1, app(VsdcBridgeQueue::class)->retryFailed($this->company));
        $this->assertCount(1, $this->poll()['jobs']);
    }

    public function test_an_agent_only_sees_and_answers_its_own_companys_requests(): void
    {
        $this->initialized();
        $invoice = $this->sentInvoice();
        $this->post("/invoices/{$invoice->id}/zra-submit");
        $jobId = $invoice->vsdcRequest->id;

        $other = $this->makeCompany(User::factory()->create(), 'Other Co');
        $otherToken = $other->issueVsdcBridgeToken();

        $this->agent($otherToken)->postJson('/api/vsdc-bridge/poll', [])->assertOk()->assertJson(['jobs' => []]);
        $this->agent($otherToken)->postJson("/api/vsdc-bridge/jobs/{$jobId}/result", $this->vsdcAccepts())->assertNotFound();

        $this->assertNull($invoice->fresh()->zra_submitted_at);
    }

    // ── Direct mode is unchanged ────────────────────────────────────────────

    public function test_direct_mode_still_calls_the_vsdc_from_the_server(): void
    {
        $this->company->update(['vsdc_mode' => 'direct', 'vsdc_url' => 'http://vsdc.test:8080']);
        Http::fake(['vsdc.test:8080/initializer/selectInitInfo' => Http::response(['resultCd' => '000', 'data' => ['sdcId' => 'D1', 'mrcNo' => 'M1']])]);

        $data = app(\App\Services\ZraVsdcService::class)->initialize($this->company);

        $this->assertSame('D1', $data['sdcId']);
        $this->assertSame('D1', $this->company->fresh()->vsdc_sdc_id);
        $this->assertSame(0, VsdcRequest::count());
    }

    // ── Admin ───────────────────────────────────────────────────────────────

    public function test_admin_can_switch_to_bridge_mode_and_issue_a_token_shown_once(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $company = $this->makeCompany(User::factory()->create(), 'Admin Co');
        $company->update(['vsdc_mode' => 'direct', 'vsdc_url' => 'http://old:8080']);

        $this->actingAs($admin)
            ->put("/admin/companies/{$company->id}/vsdc", ['vsdc_mode' => 'bridge', 'vsdc_bhf_id' => '000'])
            ->assertSessionHasNoErrors();
        $this->assertTrue($company->fresh()->usesVsdcBridge());

        $this->post("/admin/companies/{$company->id}/vsdc/bridge-token")->assertSessionHas('vsdc_bridge_token');
        $token = session('vsdc_bridge_token');
        $this->assertStringStartsWith('cvb_', $token);
        $this->assertSame($company->id, Company::findByVsdcBridgeToken($token)->id);

        // Direct mode still needs a URL
        $this->put("/admin/companies/{$company->id}/vsdc", ['vsdc_mode' => 'direct', 'vsdc_url' => '', 'vsdc_bhf_id' => '000'])
            ->assertSessionHasErrors('vsdc_url');
    }

    // ── Easy setup: pairing with a one-time code ────────────────────────────

    public function test_a_setup_code_is_exchanged_once_for_a_working_token(): void
    {
        $code = $this->company->issueVsdcBridgeSetupCode();
        $this->assertMatchesRegularExpression('/^[A-HJ-NP-Z2-9]{4}-[A-HJ-NP-Z2-9]{4}$/', $code);

        // Dashes, spaces and case don't matter
        $typed = strtolower(str_replace('-', ' ', $code));
        $response = $this->postJson('/api/vsdc-bridge/pair', ['code' => $typed, 'hostname' => 'SHOP-PC'])
            ->assertOk()
            ->assertJson(['company' => 'Bridge Co', 'tpin' => '1002003004', 'branch_id' => '000']);

        $token = $response->json('token');
        $this->agent($token)->getJson('/api/vsdc-bridge/hello')->assertOk();
        $this->agent()->getJson('/api/vsdc-bridge/hello')->assertUnauthorized(); // earlier token revoked
        $this->assertSame('SHOP-PC', $this->company->fresh()->vsdc_bridge_host);

        // Single use
        $this->postJson('/api/vsdc-bridge/pair', ['code' => $code])->assertStatus(422);
    }

    public function test_expired_wrong_or_non_bridge_setup_codes_are_refused(): void
    {
        $this->postJson('/api/vsdc-bridge/pair', ['code' => 'AAAA-BBBB'])->assertStatus(422);

        $code = $this->company->issueVsdcBridgeSetupCode();
        $this->travel(Company::VSDC_SETUP_CODE_DAYS + 1)->days();
        $this->postJson('/api/vsdc-bridge/pair', ['code' => $code])
            ->assertStatus(422)
            ->assertJsonPath('message', 'This setup code is wrong or has expired. Ask your CloudOne administrator for a new one.');

        $this->travelBack();
        $code = $this->company->issueVsdcBridgeSetupCode();
        $this->company->update(['vsdc_mode' => 'direct']);
        $this->postJson('/api/vsdc-bridge/pair', ['code' => $code])->assertForbidden();
    }

    public function test_admin_downloads_an_installer_carrying_the_server_address_and_a_fresh_setup_code(): void
    {
        $binary = tempnam(sys_get_temp_dir(), 'bridge');
        file_put_contents($binary, 'MZ-fake-agent-binary');
        config(['services.vsdc_bridge.binary' => $binary, 'app.url' => 'https://books.example.com']);

        $admin = User::factory()->create(['is_admin' => true]);
        $content = $this->actingAs($admin)
            ->get("/admin/companies/{$this->company->id}/vsdc/installer")
            ->assertOk()
            ->assertDownload('CloudOne-VSDC-Bridge-Setup.exe')
            ->streamedContent();
        unlink($binary);

        // [binary][json][uint32 LE length]["CVBSETUP"] — the layout bridge/setupdata.go reads
        $this->assertStringStartsWith('MZ-fake-agent-binary', $content);
        $this->assertStringEndsWith('CVBSETUP', $content);
        $length = unpack('V', substr($content, -12, 4))[1];
        $setup = json_decode(substr($content, -12 - $length, $length), true);

        $this->assertSame('https://books.example.com', $setup['server_url']);
        $this->assertSame('Bridge Co', $setup['company']);
        $this->assertSame($this->company->id, Company::findByVsdcBridgeSetupCode($setup['code'])?->id);
    }

    public function test_a_relative_binary_path_is_taken_from_the_app_folder(): void
    {
        $installer = app(\App\Services\Vsdc\VsdcBridgeInstaller::class);

        config(['services.vsdc_bridge.binary' => 'storage/app/private/vsdc-bridge/cloudone-vsdc-bridge.exe']);
        $this->assertSame(base_path('storage/app/private/vsdc-bridge/cloudone-vsdc-bridge.exe'), $installer->binaryPath());

        config(['services.vsdc_bridge.binary' => '/home/user/agent.exe']);
        $this->assertSame('/home/user/agent.exe', $installer->binaryPath());

        config(['services.vsdc_bridge.binary' => 'D:\\agents\\agent.exe']);
        $this->assertSame('D:\\agents\\agent.exe', $installer->binaryPath());
    }

    // ── Log-only mode ───────────────────────────────────────────────────────

    public function test_log_only_results_are_recorded_and_can_be_resent_after_switching_mode(): void
    {
        $this->initialized();
        $invoice = $this->sentInvoice();
        $this->post("/invoices/{$invoice->id}/zra-submit");

        $job = $this->poll(['mode' => 'log'])['jobs'][0];
        $this->assertSame('log', $this->company->fresh()->vsdc_bridge_mode);

        $this->report($job['id'], ['logged' => true, 'duration_ms' => 2])->assertOk()->assertJson(['status' => 'logged']);

        $request = $invoice->vsdcRequest()->first();
        $this->assertSame(VsdcRequest::STATUS_LOGGED, $request->status);
        $this->assertFalse($request->isActive());
        $this->assertNull($invoice->fresh()->zra_submitted_at);
        $this->assertSame(1, app(VsdcBridgeQueue::class)->stats($this->company)['logged']);

        // Not handed out again by itself
        $this->assertCount(0, $this->poll(['mode' => 'log'])['jobs']);

        // After switching the bridge to sandbox, the admin resends what was only logged
        $this->assertSame(1, app(VsdcBridgeQueue::class)->resendLogged($this->company));
        $job = $this->poll(['mode' => 'sandbox'])['jobs'][0];
        $this->report($job['id'], $this->vsdcAccepts())->assertJson(['status' => 'succeeded']);
        $this->assertNotNull($invoice->fresh()->zra_submitted_at);
    }

    public function test_a_logged_invoice_can_be_resubmitted_by_the_user(): void
    {
        $this->initialized();
        $invoice = $this->sentInvoice();
        $this->post("/invoices/{$invoice->id}/zra-submit");
        $this->report($this->poll()['jobs'][0]['id'], ['logged' => true]);

        $this->post("/invoices/{$invoice->id}/zra-submit")->assertSessionHas('success');

        $this->assertSame(VsdcRequest::STATUS_QUEUED, $invoice->vsdcRequest()->first()->status);
        $this->assertSame(1, VsdcRequest::count());
    }

    // ── Company side: the ZRA Smart Invoice page ────────────────────────────

    private function member(string $role): User
    {
        $member = User::factory()->create(['current_company_id' => $this->company->id]);
        $this->company->members()->attach($member->id, ['role' => $role, 'joined_at' => now(), 'is_active' => true]);

        return $member;
    }

    public function test_the_company_page_shows_the_bridge_and_who_can_manage_it(): void
    {
        $this->get('/zra')->assertOk()->assertInertia(fn ($page) => $page
            ->component('zra/Index')
            ->where('canManage', true)
            ->where('company.vsdc_mode', 'bridge')
            ->where('bridge.has_token', true)
            ->missing('bridge.token_hint')
            ->missing('company.vsdc_bridge_token_hash'));

        $this->actingAs($this->member('member'))->get('/zra')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('canManage', false));

        $this->company->update(['vsdc_mode' => 'direct']);
        $this->actingAs($this->user->fresh())->get('/zra')
            ->assertInertia(fn ($page) => $page->where('bridge', null));
    }

    public function test_an_owner_or_admin_downloads_the_installer_and_gets_setup_codes(): void
    {
        $binary = tempnam(sys_get_temp_dir(), 'bridge');
        file_put_contents($binary, 'MZ-fake-agent-binary');
        config(['services.vsdc_bridge.binary' => $binary]);

        $content = $this->actingAs($this->member('admin'))
            ->get('/zra/bridge/installer')
            ->assertOk()
            ->assertDownload('CloudOne-VSDC-Bridge-Setup.exe')
            ->streamedContent();
        unlink($binary);

        $length = unpack('V', substr($content, -12, 4))[1];
        $setup = json_decode(substr($content, -12 - $length, $length), true);
        $this->assertSame($this->company->id, Company::findByVsdcBridgeSetupCode($setup['code'])?->id);

        $this->actingAs($this->user)->post('/zra/bridge/setup-code')
            ->assertSessionHas('vsdc_bridge_setup_code', fn ($code) => Company::findByVsdcBridgeSetupCode($code)?->is($this->company));
    }

    public function test_members_and_viewers_cannot_change_zra_settings_or_the_bridge(): void
    {
        foreach (['member', 'viewer'] as $role) {
            $this->actingAs($this->member($role));

            $this->get('/zra/bridge/installer')->assertForbidden();
            $this->post('/zra/bridge/setup-code')->assertForbidden();
            $this->post('/zra/bridge/retry')->assertForbidden();
            $this->post('/zra/bridge/resend-logged')->assertForbidden();
            $this->post('/settings/vsdc/initialize')->assertForbidden();
            $this->put('/zra', ['vsdc_bhf_id' => '001'])->assertForbidden();
        }

        $this->assertSame('000', $this->company->fresh()->vsdc_bhf_id);
        $this->assertSame(0, VsdcRequest::count());
    }

    public function test_the_company_cannot_download_an_installer_when_not_on_the_bridge(): void
    {
        $binary = tempnam(sys_get_temp_dir(), 'bridge');
        file_put_contents($binary, 'MZ');
        config(['services.vsdc_bridge.binary' => $binary]);
        $this->company->update(['vsdc_mode' => 'direct']);

        $this->get('/zra/bridge/installer')->assertStatus(422);
        $this->post('/zra/bridge/setup-code')->assertStatus(422);
        unlink($binary);
    }

    public function test_the_company_saves_device_details_but_not_the_connection_mode(): void
    {
        $this->initialized();

        // Bridge: the address is set on the bridge, and the mode can't be switched here.
        $this->put('/zra', [
            'vsdc_bhf_id' => '001', 'vsdc_dvc_srl_no' => 'SN-2',
            'vsdc_url' => 'http://10.0.0.1:8080', 'vsdc_mode' => 'direct',
        ])->assertSessionHasNoErrors();

        $company = $this->company->fresh();
        $this->assertSame('bridge', $company->vsdc_mode);
        $this->assertNull($company->vsdc_url);
        $this->assertSame('001', $company->vsdc_bhf_id);
        $this->assertSame('SN-2', $company->vsdc_dvc_srl_no);
        $this->assertFalse($company->vsdc_initialized, 'a new branch must be initialized again');

        // Direct: the address is required.
        $company->update(['vsdc_mode' => 'direct']);
        $this->actingAs($this->user->fresh());
        $this->put('/zra', ['vsdc_bhf_id' => '001'])->assertSessionHasErrors('vsdc_url');
        $this->put('/zra', ['vsdc_bhf_id' => '001', 'vsdc_url' => 'http://vsdc.example.com'])->assertSessionHasNoErrors();
        $this->assertSame('http://vsdc.example.com', $company->fresh()->vsdc_url);
    }

    public function test_the_company_resends_logged_requests(): void
    {
        $this->initialized();
        $this->post("/invoices/{$this->sentInvoice()->id}/zra-submit");
        $job = $this->poll()['jobs'][0];
        $this->report($job['id'], ['logged' => true])->assertOk();

        $this->post('/zra/bridge/resend-logged')->assertSessionHas('success');

        $this->assertSame(VsdcRequest::STATUS_QUEUED, VsdcRequest::find($job['id'])->status);
    }
}
