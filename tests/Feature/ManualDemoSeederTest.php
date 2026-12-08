<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Invoice;
use App\Models\User;
use Database\Seeders\ManualDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The fictional company the user manual's screenshots are taken from builds, and its pages open. */
class ManualDemoSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_demo_company_builds_and_its_pages_open(): void
    {
        $this->seed(\Database\Seeders\AccountingSeeder::class);
        $this->seed(ManualDemoSeeder::class);
        $this->withoutVite();

        $company = Company::where('name', 'Kafue Office Supplies Ltd')->sole();
        $this->assertTrue($company->isVsdcReady());
        $this->assertSame(5, $company->invoices()->count());
        $this->assertGreaterThan(0, $company->zraStockReports()->count());

        $this->actingAs(User::where('email', ManualDemoSeeder::EMAIL)->sole());
        $draft = Invoice::where('company_id', $company->id)->where('status', 'draft')->sole();
        $paid = Invoice::where('company_id', $company->id)->whereNotNull('zra_submitted_at')->first();

        foreach (['/dashboard', '/zra', '/zra/incoming', '/products', '/products/create', '/invoices', "/invoices/{$draft->id}",
            "/invoices/{$paid->id}", "/invoices/{$draft->id}/edit", '/bills', '/contacts', '/credit-notes/'.\App\Models\CreditNote::where('company_id', $company->id)->value('id')] as $url) {
            $this->get($url)->assertOk();
        }

        // Run twice: the second time does nothing
        $this->seed(ManualDemoSeeder::class);
        $this->assertSame(1, Company::where('name', 'Kafue Office Supplies Ltd')->count());
    }
}
