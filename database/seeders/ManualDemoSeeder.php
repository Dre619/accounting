<?php

namespace Database\Seeders;

use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\GoodsCode;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\ServiceCode;
use App\Models\User;
use App\Models\VsdcRequest;
use App\Models\ZraBranch;
use App\Models\ZraImportItem;
use App\Models\ZraItem;
use App\Models\ZraPurchase;
use App\Models\ZraStockReport;
use App\Services\BillService;
use App\Services\CompanyProvisioningService;
use App\Services\CreditNoteService;
use App\Services\InvoiceService;
use App\Services\PaymentService;
use App\Services\StockService;
use App\Services\Vsdc\ZraItemRegistry;
use App\Services\Vsdc\ZraStockReporter;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;

/**
 * A fictional company for the screenshots in the user manual: a Lusaka office supplies
 * business on ZRA Smart Invoice, with customers, suppliers, stock, invoices on ZRA, a
 * credit note, a bill, and purchases and imports waiting for an answer.
 *
 * Every name, TPIN and number here is made up. For a local database only:
 *   php artisan db:seed --class=ManualDemoSeeder
 * Sign in as demo@cloudone.test with the password below.
 */
class ManualDemoSeeder extends Seeder
{
    public const EMAIL = 'demo@cloudone.test';
    public const PASSWORD = 'Demo-e7a9be0453da';

    public function run(): void
    {
        if (User::where('email', self::EMAIL)->exists()) {
            $this->command?->warn('The demo user already exists: nothing done.');

            return;
        }

        $user = User::create(['name' => 'Natasha Phiri', 'email' => self::EMAIL, 'password' => Hash::make(self::PASSWORD)]);
        $user->forceFill(['email_verified_at' => now()])->save();
        Auth::setUser($user);

        $company = Company::create([
            'user_id' => $user->id, 'name' => 'Kafue Office Supplies Ltd', 'currency' => 'ZMW', 'country' => 'Zambia',
            'tpin' => '1000123456', 'email' => 'accounts@kafueoffice.test', 'phone' => '+260 211 000 123',
            'address' => 'Plot 12, Cairo Road', 'city' => 'Lusaka', 'financial_year_end' => '12-31',
            'invoice_prefix' => 'INV', 'invoice_sequence' => 1, 'trial_ends_at' => now()->addYear(),
            'vsdc_mode' => 'bridge', 'vsdc_bhf_id' => '000', 'vsdc_dvc_srl_no' => 'VSDC-DEMO-0001',
        ]);
        app(CompanyProvisioningService::class)->provision($company);
        $user->forceFill(['current_company_id' => $company->id])->save();

        $company->issueVsdcBridgeToken();
        $company->forceFill([
            'vsdc_initialized' => true, 'vsdc_sdc_id' => 'SDC0010000123', 'vsdc_mrc_no' => 'WIS01000123',
            'vsdc_status' => 'Initialized', 'vsdc_last_seen_at' => now(),
            'vsdc_bridge_seen_at' => now(), 'vsdc_bridge_version' => '1.0.0', 'vsdc_bridge_host' => 'FRONT-DESK-PC',
            'vsdc_bridge_mode' => 'sandbox',
        ])->save();

        $vat = $company->taxRates()->where('code', 'VAT16')->value('id');
        $sales = (int) Account::where('company_id', $company->id)->where('code', '4000')->value('id');
        $services = (int) Account::where('company_id', $company->id)->where('code', '4100')->value('id');
        $expense = (int) $company->accounts()->ofType('expense')->orderBy('code')->value('id');
        $bank = (int) $company->accounts()->bankAccounts()->orderBy('code')->value('id');

        // ── Contacts ───────────────────────────────────────────────────────
        $school = $company->contacts()->create(['name' => 'Chilanga Secondary School', 'type' => 'customer', 'tpin' => '1000234567',
            'email' => 'bursar@chilangasec.test', 'phone' => '+260 977 000 201', 'address' => 'Great North Road', 'city' => 'Chilanga']);
        $school->update(['zra_taxpayer_name' => 'CHILANGA SECONDARY SCHOOL', 'zra_taxpayer_status' => 'A', 'zra_checked_at' => now()->subDays(3)]);
        $lawyers = $company->contacts()->create(['name' => 'Mwila & Banda Advocates', 'type' => 'customer', 'tpin' => '1000345678',
            'email' => 'office@mwilabanda.test', 'phone' => '+260 966 000 302', 'address' => 'Addis Ababa Drive', 'city' => 'Lusaka']);
        $walkIn = $company->contacts()->create(['name' => 'Walk-in customer', 'type' => 'customer']);
        $paperCo = $company->contacts()->create(['name' => 'Copperbelt Paper Distributors', 'type' => 'supplier', 'tpin' => '1000456789',
            'email' => 'sales@cbpaper.test', 'city' => 'Kitwe']);

        // ── Products ───────────────────────────────────────────────────────
        $names = ['43211500' => 'Computers', '43212100' => 'Computer Printers', '44103100' => 'Printer and Photocopier Supplies',
            '14111500' => 'Printing and Writing Paper', '56101700' => 'Office Furniture'];
        $goods = fn (string $hs) => GoodsCode::firstOrCreate(['hs_code' => $hs], ['name' => $names[$hs]])->id;
        $product = fn (array $p) => Product::create($p + [
            'company_id' => $company->id, 'type' => 'inventory', 'item_type' => 'goods', 'tax_rate_id' => $vat, 'is_active' => true,
        ]);
        $laptop = $product(['name' => 'Laptop, 14-inch, 8 GB RAM', 'sku' => 'LAP-14-8', 'sales_price' => 9800, 'cls_code_id' => $goods('43211500')]);
        $printer = $product(['name' => 'Laser printer, mono', 'sku' => 'PRN-LSR-M', 'sales_price' => 4200, 'cls_code_id' => $goods('43212100')]);
        $toner = $product(['name' => 'Toner cartridge, black', 'sku' => 'TNR-BLK', 'sales_price' => 950, 'cls_code_id' => $goods('44103100')]);
        $paper = $product(['name' => 'A4 copy paper, 80 gsm (ream)', 'sku' => 'PAP-A4-80', 'sales_price' => 95, 'cls_code_id' => $goods('14111500')]);
        $chair = $product(['name' => 'Office chair, ergonomic', 'sku' => 'CHR-ERG', 'sales_price' => 2600, 'cls_code_id' => $goods('56101700')]);
        $support = Product::create(['company_id' => $company->id, 'name' => 'IT support (per hour)', 'sku' => 'SRV-IT-HR', 'type' => 'service',
            'item_type' => 'service', 'sales_price' => 450, 'tax_rate_id' => $vat, 'is_active' => true,
            'cls_code_id' => ServiceCode::firstOrCreate(['hs_code' => '80101500'], ['name' => 'Business and Corporate Management Consultation Services'])->id]);

        $stock = app(StockService::class);
        $date = now()->subDays(30)->toDateString();
        foreach ([[$laptop, 12, 7400], [$printer, 8, 3100], [$toner, 40, 610], [$paper, 300, 62], [$chair, 15, 1750]] as [$p, $qty, $cost]) {
            $stock->openingStock($p, $qty, $cost, $date);
        }

        // ── Sales ──────────────────────────────────────────────────────────
        $invoices = app(InvoiceService::class);
        $line = fn (Product $p, float $qty, ?float $price = null) => [
            'product_id' => $p->id, 'description' => $p->name, 'quantity' => $qty, 'unit_price' => $price ?? (float) $p->sales_price,
            'account_id' => $p->item_type === 'service' ? $services : $sales, 'tax_rate_id' => $vat, 'item_type' => $p->item_type, 'cls_code_id' => $p->cls_code_id,
        ];
        $issue = function (Contact $to, array $lines, int $daysAgo) use ($invoices, $company) {
            $invoice = $invoices->store($company, [
                'contact_id' => $to->id, 'issue_date' => now()->subDays($daysAgo)->toDateString(),
                'due_date' => now()->subDays($daysAgo)->addDays(30)->toDateString(), 'items' => $lines,
            ]);
            $invoices->send($invoice);

            return $invoice->fresh();
        };
        $onZra = function (Invoice $invoice, int $no) use ($company) {
            $company->update(['vsdc_last_sale_invc_no' => $no]);
            $invoice->update([
                'zra_invc_no' => $no, 'zra_submitted_at' => $invoice->issue_date->copy()->setTime(10, 15 + $no),
                'zra_rcpt_no' => (string) (240 + $no), 'zra_sdc_id' => 'SDC0010000123', 'zra_mrc_no' => 'WIS01000123',
                'zra_internal_data' => 'U5LR-7XKM-Q3DW-2HNA-PB6T-'.str_pad((string) $no, 4, '0', STR_PAD_LEFT),
                'zra_rcpt_sign' => 'K7RD2QX9MV3B'.str_pad((string) $no, 4, '0', STR_PAD_LEFT),
            ]);
        };

        $inv1 = $issue($school, [$line($laptop, 3), $line($printer, 1), $line($paper, 20)], 12);
        $onZra($inv1, 1);
        $inv2 = $issue($lawyers, [$line($toner, 4), $line($chair, 2), $line($support, 3)], 6);
        app(PaymentService::class)->record($company, [
            'type' => 'receipt', 'contact_id' => $lawyers->id, 'payment_date' => now()->subDays(6)->toDateString(),
            'amount' => (float) $inv2->total, 'method' => 'airtel_money', 'reference' => 'AM2611830421', 'deposit_account_id' => $bank,
            'allocations' => [['type' => 'invoice', 'id' => $inv2->id, 'amount' => (float) $inv2->total]],
        ]);
        $onZra($inv2->fresh(), 2);
        $inv3 = $issue($school, [$line($toner, 6)], 2);
        $onZra($inv3, 3);

        // Returned: one toner cartridge from the school's last invoice.
        $credit = app(CreditNoteService::class)->create($inv3->fresh(), [
            'issue_date' => now()->subDay()->toDateString(), 'reason_code' => '03', 'reason_note' => 'Damaged in transit',
            'items' => [['invoice_item_id' => $inv3->items()->first()->id, 'quantity' => 1]],
        ]);
        $company->update(['vsdc_last_sale_invc_no' => 4]);
        $credit->update([
            'zra_invc_no' => 4, 'zra_submitted_at' => now()->subDay()->setTime(11, 5), 'zra_rcpt_no' => '244',
            'zra_sdc_id' => 'SDC0010000123', 'zra_mrc_no' => 'WIS01000123',
            'zra_internal_data' => 'U5LR-7XKM-Q3DW-2HNA-PB6T-0004', 'zra_rcpt_sign' => 'K7RD2QX9MV3B0004',
        ]);

        // Draft, for "Issue and record payment"; and one ZRA refused, for the failed list.
        $invoices->store($company, [
            'contact_id' => $walkIn->id, 'issue_date' => now()->toDateString(), 'due_date' => now()->toDateString(),
            'items' => [$line($paper, 5), $line($toner, 1)],
        ]);
        $refused = $issue($lawyers, [[
            'description' => 'Delivery and set-up', 'quantity' => 1, 'unit_price' => 350, 'account_id' => $services, 'tax_rate_id' => $vat,
            'item_type' => 'service',
        ]], 0);
        VsdcRequest::forceCreate([
            'company_id' => $company->id, 'kind' => VsdcRequest::KIND_SALE, 'endpoint' => '/trnsSales/saveSales',
            'document_type' => $refused->getMorphClass(), 'document_id' => $refused->id,
            'payload' => ['cisInvcNo' => $refused->invoice_number], 'status' => VsdcRequest::STATUS_FAILED, 'attempts' => 1,
            'error' => 'VSDC returned error [910]: Request parameter error: itemClsCd is required',
            'completed_at' => now()->subMinutes(20),
        ]);

        // ── Purchases ──────────────────────────────────────────────────────
        $bills = app(BillService::class);
        $bill = $bills->store($company, [
            'contact_id' => $paperCo->id, 'bill_number' => '50217', 'issue_date' => now()->subDays(8)->toDateString(),
            'due_date' => now()->addDays(22)->toDateString(), 'items' => [[
                'product_id' => $paper->id, 'description' => $paper->name, 'quantity' => 100, 'unit_price' => 62,
                'account_id' => $expense, 'tax_rate_id' => $vat, 'item_type' => 'goods', 'cls_code_id' => $paper->cls_code_id,
            ]],
        ]);
        $bills->approve($bill);
        $company->update(['vsdc_last_pchs_invc_no' => 1]);
        $bill->update(['zra_invc_no' => 1, 'zra_submitted_at' => now()->subDays(8)->setTime(14, 40), 'zra_confirmation_no' => '1187']);

        ZraPurchase::create([
            'company_id' => $company->id, 'spplr_tin' => '1000567890', 'spplr_nm' => 'TechSource Zambia Ltd', 'spplr_bhf_id' => '000',
            'spplr_invc_no' => 3318, 'rcpt_ty_cd' => 'S', 'pmt_ty_cd' => '02', 'sales_dt' => now()->subDays(2)->toDateString(),
            'cfm_dt' => now()->subDays(2), 'tot_taxbl_amt' => 22200, 'tot_tax_amt' => 3552, 'tot_amt' => 25752,
            'items' => [[
                'itemSeq' => 1, 'itemCd' => 'ZM2NTU0000077', 'itemClsCd' => '43211500', 'itemNm' => 'Laptop, 14-inch, 8 GB RAM',
                'pkgUnitCd' => 'NT', 'pkg' => 3, 'qtyUnitCd' => 'U', 'qty' => 3, 'prc' => 7400, 'splyAmt' => 22200, 'dcRt' => 0, 'dcAmt' => 0,
                'taxTyCd' => 'A', 'taxblAmt' => 22200, 'taxAmt' => 3552, 'totAmt' => 25752,
            ]],
        ]);
        ZraImportItem::create([
            'company_id' => $company->id, 'task_cd' => '2611504', 'dcl_de' => now()->subDays(4)->format('Ymd'), 'item_seq' => 1,
            'dcl_no' => 'C2026-LUN-004417', 'hs_cd' => '48025690000', 'item_nm' => 'A4 COPY PAPER 80GSM', 'orgn_nat_cd' => 'ZA',
            'expt_nat_cd' => 'ZA', 'pkg' => 100, 'pkg_unit_cd' => 'CT', 'qty' => 500, 'qty_unit_cd' => 'U', 'tot_wt' => 1250,
            'net_wt' => 1240, 'spplr_nm' => 'Cape Paper Mills', 'agnt_nm' => 'Northbound Clearing Ltd',
            'invc_fcur_amt' => 1450, 'invc_fcur_cd' => 'USD', 'invc_fcur_excrt' => 26.8, 'status' => ZraImportItem::WAITING,
        ]);

        // ── What ZRA holds: items, branches, stock ─────────────────────────
        $registry = app(ZraItemRegistry::class);
        foreach ([$laptop, $printer, $toner, $paper, $chair, $support] as $p) {
            $p->load(['goodsCode', 'serviceCode']);
            $item = $registry->resolve($company, $p->id, $p->item_type, $p->name, (string) $p->itemClsCd(), 'A', (float) $p->sales_price);
            $item->update(['registered_at' => now()->subDays(12), 'zra_confirmed_at' => now()->subDays(1)]);
        }
        ZraBranch::create(['company_id' => $company->id, 'bhf_id' => '000', 'bhf_nm' => 'Head office', 'bhf_stts_cd' => '01', 'hq' => true,
            'location' => 'Plot 12, Cairo Road, Lusaka Central, Lusaka', 'mgr_nm' => 'Natasha Phiri']);
        ZraBranch::create(['company_id' => $company->id, 'bhf_id' => '001', 'bhf_nm' => 'Kitwe shop', 'bhf_stts_cd' => '01', 'hq' => false,
            'location' => 'Obote Avenue, Kitwe Central, Kitwe', 'mgr_nm' => 'Joseph Mulenga']);
        $company->update(['zra_branches_synced_at' => now()->subDay(), 'zra_items_synced_at' => now()->subDay(),
            'zra_stock_moves_synced_at' => now()->subDay(), 'zra_purchases_synced_at' => now()->subHours(3), 'zra_imports_synced_at' => now()->subHours(3)]);

        app(ZraStockReporter::class)->prepare($company);
        ZraStockReport::where('company_id', $company->id)->update(['reported_at' => now()->subMinutes(5)]);

        $this->command?->info("Demo company created: sign in as ".self::EMAIL.'.');
    }
}
