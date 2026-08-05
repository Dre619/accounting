<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\User;
use App\Services\CompanyProvisioningService;
use App\Services\InvoiceService;
use App\Services\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PaymentReceiptTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\AccountingSeeder::class);

        $this->user = User::factory()->create();
        $this->company = Company::create([
            'user_id' => $this->user->id, 'name' => 'Receipt Co', 'currency' => 'ZMW',
            'invoice_prefix' => 'INV', 'invoice_sequence' => 1,
        ]);
        $this->user->forceFill(['current_company_id' => $this->company->id])->save();

        app(CompanyProvisioningService::class)->provision($this->company);
        $this->actingAs($this->user);
    }

    private function account(string $code): Account
    {
        return Account::where('company_id', $this->company->id)->where('code', $code)->firstOrFail();
    }

    private function customer(): Contact
    {
        return $this->company->contacts()->create(['name' => 'Buyer', 'type' => 'customer']);
    }

    public function test_receipt_pdf_renders_for_an_allocated_payment(): void
    {
        $customer = $this->customer();
        $invoices = app(InvoiceService::class);
        $invoice = $invoices->store($this->company, [
            'contact_id' => $customer->id,
            'issue_date' => now()->toDateString(),
            'due_date'   => now()->addDays(14)->toDateString(),
            'items'      => [[
                'description' => 'Work', 'account_id' => $this->account('4000')->id,
                'quantity' => 1, 'unit_price' => 4500,
            ]],
        ]);
        $invoices->send($invoice);

        $payment = app(PaymentService::class)->record($this->company, [
            'contact_id'         => $customer->id,
            'type'               => 'receipt',
            'payment_date'       => now()->toDateString(),
            'amount'             => 4500,
            'method'             => 'bank_transfer',
            'deposit_account_id' => $this->account('1100')->id,
            'allocations'        => [['type' => 'invoice', 'id' => $invoice->id, 'amount' => 4500]],
        ]);

        $response = $this->get("/payments/{$payment->id}/print");

        $response->assertOk();
        $this->assertEquals('application/pdf', $response->headers->get('content-type'));
        $this->assertStringStartsWith('%PDF', $response->getContent());
    }

    public function test_voucher_pdf_renders_for_a_supplier_payment(): void
    {
        $supplier = $this->company->contacts()->create(['name' => 'Vendor', 'type' => 'supplier']);

        $payment = app(PaymentService::class)->record($this->company, [
            'contact_id'         => $supplier->id,
            'type'               => 'payment',
            'payment_date'       => now()->toDateString(),
            'amount'             => 1200,
            'method'             => 'cash',
            'deposit_account_id' => $this->account('1000')->id,
        ]);

        $response = $this->get("/payments/{$payment->id}/print");

        $response->assertOk();
        $this->assertStringStartsWith('%PDF', $response->getContent());
    }

    public function test_another_companys_payment_cannot_be_printed(): void
    {
        $other = Company::create(['user_id' => $this->user->id, 'name' => 'Other', 'currency' => 'ZMW']);
        app(CompanyProvisioningService::class)->provision($other);
        $otherCash = Account::where('company_id', $other->id)->where('code', '1000')->value('id');

        $foreign = $other->payments()->create([
            'type' => 'receipt', 'payment_number' => 'REC-0001', 'payment_date' => now()->toDateString(),
            'amount' => 100, 'method' => 'cash', 'deposit_account_id' => $otherCash,
        ]);

        $this->get("/payments/{$foreign->id}/print")->assertStatus(403);
    }
}
