<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ZRA stock reporting and the VSDC lookups (ZRA VSDC API v1.0.2, sections 3.3, 3.4, 3.8).
 *
 * Stock: each document that moves stock (invoice, bill, credit note, adjustment) is
 * reported as one stock in/out document (stock/saveStockItems) with a running
 * number per branch (sarNo), then each product's quantity left (stockMaster/saveStockMaster).
 * A product is reported from the moment it can be (it has a ZRA classification): its
 * first report is the stock it holds then, and its earlier movements count as covered.
 *
 * Lookups: a contact's TPIN checked with ZRA, the company's branches, the items ZRA
 * holds for the branch, and stock movements other taxpayers sent to it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('zra_stock_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('sar_no');
            $table->unsignedBigInteger('org_sar_no');
            $table->string('sar_ty_cd', 5);
            $table->date('ocrn_dt');
            $table->nullableMorphs('sourceable');
            $table->string('remark', 400)->nullable();
            // A product's first report: [{product_id, qty, price}] as held then. Others list their movements.
            $table->json('opening_lines')->nullable();
            $table->timestamp('reported_at')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'sar_no']);
        });

        Schema::table('stock_movements', function (Blueprint $table) {
            $table->foreignId('zra_stock_report_id')->nullable()->constrained('zra_stock_reports')->nullOnDelete();
        });

        Schema::table('products', function (Blueprint $table) {
            // When ZRA was first told this product's stock; null = not reported yet.
            $table->timestamp('zra_stock_since')->nullable();
            // The product's last stock movement when it was first reported: later ones are reported one by one.
            $table->unsignedBigInteger('zra_stock_after_movement_id')->nullable();
        });

        Schema::table('companies', function (Blueprint $table) {
            $table->unsignedBigInteger('vsdc_last_sar_no')->default(0);
            $table->timestamp('zra_branches_synced_at')->nullable();
            $table->timestamp('zra_items_synced_at')->nullable();
            $table->timestamp('zra_stock_moves_synced_at')->nullable();
        });

        Schema::table('contacts', function (Blueprint $table) {
            $table->string('zra_taxpayer_name', 100)->nullable();
            // A = active, D = deregistered (ZRA code list 4.2); NF = ZRA has no such TPIN.
            $table->string('zra_taxpayer_status', 5)->nullable();
            $table->timestamp('zra_checked_at')->nullable();
        });

        Schema::table('zra_items', function (Blueprint $table) {
            // Last seen in ZRA's own list of the branch's items (items/selectItems).
            $table->timestamp('zra_confirmed_at')->nullable();
        });

        Schema::create('zra_branches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('bhf_id', 3);
            $table->string('bhf_nm', 60)->nullable();
            $table->string('bhf_stts_cd', 5)->nullable();
            $table->boolean('hq')->default(false);
            $table->string('location', 400)->nullable();
            $table->string('mgr_nm', 60)->nullable();
            $table->string('mgr_tel_no', 20)->nullable();
            $table->string('mgr_email', 100)->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'bhf_id']);
        });

        Schema::create('zra_received_stock', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('cust_tpin', 10)->nullable();
            $table->string('cust_bhf_id', 3)->nullable();
            $table->unsignedBigInteger('sar_no');
            $table->date('ocrn_dt')->nullable();
            $table->unsignedInteger('tot_item_cnt')->default(0);
            $table->decimal('tot_taxbl_amt', 18, 2)->default(0);
            $table->decimal('tot_tax_amt', 18, 2)->default(0);
            $table->decimal('tot_amt', 18, 2)->default(0);
            $table->string('remark', 400)->nullable();
            $table->json('items')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'cust_tpin', 'cust_bhf_id', 'sar_no'], 'zra_received_stock_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('zra_received_stock');
        Schema::dropIfExists('zra_branches');
        Schema::table('zra_items', fn (Blueprint $table) => $table->dropColumn('zra_confirmed_at'));
        Schema::table('contacts', fn (Blueprint $table) => $table->dropColumn(['zra_taxpayer_name', 'zra_taxpayer_status', 'zra_checked_at']));
        Schema::table('companies', fn (Blueprint $table) => $table->dropColumn([
            'vsdc_last_sar_no', 'zra_branches_synced_at', 'zra_items_synced_at', 'zra_stock_moves_synced_at',
        ]));
        Schema::table('products', fn (Blueprint $table) => $table->dropColumn(['zra_stock_since', 'zra_stock_after_movement_id']));
        Schema::table('stock_movements', fn (Blueprint $table) => $table->dropConstrainedForeignId('zra_stock_report_id'));
        Schema::dropIfExists('zra_stock_reports');
    }
};
