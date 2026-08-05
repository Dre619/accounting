<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\SalesOrder;
use App\Models\User;
use App\Services\CompanyProvisioningService;
use App\Services\SalesOrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InvoicedSalesOrderVisibleTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\AccountingSeeder::class);

        $user = User::factory()->create();
        $this->company = Company::create([
            'user_id' => $user->id, 'name' => 'SO Co', 'currency' => 'ZMW',
            'invoice_prefix' => 'INV', 'invoice_sequence' => 1,
        ]);
        $user->forceFill(['current_company_id' => $this->company->id])->save();

        app(CompanyProvisioningService::class)->provision($this->company);
        $this->actingAs($user);
    }

    private function invoicedOrder(): SalesOrder
    {
        $customer = $this->company->contacts()->create(['name' => 'Buyer', 'type' => 'customer']);
        $orders   = app(SalesOrderService::class);

        $order = $orders->store($this->company, [
            'contact_id' => $customer->id,
            'order_date' => now()->toDateString(),
            'items'      => [[
                'description' => 'Work',
                'account_id'  => (int) $this->company->accounts()->where('type', 'income')->value('id'),
                'quantity'    => 1, 'unit_price' => 1000,
            ]],
        ]);
        $orders->convertToInvoice($order);

        return $order->fresh();
    }

    public function test_an_invoiced_order_still_opens(): void
    {
        $order = $this->invoicedOrder();
        $this->assertEquals('invoiced', $order->status);

        $this->get("/sales-orders/{$order->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('sales-orders/Show'));
    }

    public function test_an_invoiced_order_is_listed(): void
    {
        $this->invoicedOrder();

        $this->get('/sales-orders')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('sales-orders/Index')->where('orders.total', 1));

        // ...and under its own status tab
        $this->get('/sales-orders?status=invoiced')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('orders.total', 1));
    }
}
