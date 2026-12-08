<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sales other taxpayers reported to ZRA with this company as the buyer
 * (trnsPurchase/selectTrnsPurchaseSales), and goods ZRA customs cleared for it
 * (imports/selectImportItems). Each waits for the company to accept or reject it:
 * a purchase by recording it as a bill (or rejecting it) through trnsPurchase/savePurchases,
 * an import through imports/updateImportItems.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('zra_purchases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('spplr_tin', 10)->nullable();
            $table->string('spplr_nm', 60)->nullable();
            $table->string('spplr_bhf_id', 3)->nullable();
            $table->unsignedBigInteger('spplr_invc_no');
            $table->string('rcpt_ty_cd', 5)->nullable();
            $table->string('pmt_ty_cd', 5)->nullable();
            $table->date('sales_dt')->nullable();
            $table->timestamp('cfm_dt')->nullable();
            $table->decimal('tot_taxbl_amt', 18, 2)->default(0);
            $table->decimal('tot_tax_amt', 18, 2)->default(0);
            $table->decimal('tot_amt', 18, 2)->default(0);
            $table->string('remark', 400)->nullable();
            $table->json('items')->nullable();
            // pending → accepted (recorded as a bill and confirmed to ZRA) | rejected
            $table->string('status', 10)->default('pending');
            $table->foreignId('bill_id')->nullable()->constrained()->nullOnDelete();
            // The VSDC purchase number used when rejecting it (accepting uses the bill's).
            $table->unsignedBigInteger('zra_invc_no')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'spplr_tin', 'spplr_bhf_id', 'spplr_invc_no'], 'zra_purchases_unique');
        });

        Schema::create('zra_import_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('task_cd', 50);
            $table->string('dcl_de', 8)->nullable();
            $table->unsignedInteger('item_seq');
            $table->string('dcl_no', 50)->nullable();
            $table->string('hs_cd', 17)->nullable();
            $table->string('item_nm', 500)->nullable();
            $table->string('orgn_nat_cd', 5)->nullable();
            $table->string('expt_nat_cd', 5)->nullable();
            $table->decimal('pkg', 13, 2)->default(0);
            $table->string('pkg_unit_cd', 5)->nullable();
            $table->decimal('qty', 13, 2)->default(0);
            $table->string('qty_unit_cd', 5)->nullable();
            $table->decimal('tot_wt', 13, 2)->nullable();
            $table->decimal('net_wt', 13, 2)->nullable();
            $table->string('spplr_nm', 500)->nullable();
            $table->string('agnt_nm', 500)->nullable();
            $table->decimal('invc_fcur_amt', 18, 2)->default(0);
            $table->string('invc_fcur_cd', 5)->nullable();
            $table->decimal('invc_fcur_excrt', 18, 4)->nullable();
            // ZRA code list 4.18: 1 unsent, 2 waiting, 3 approved, 4 cancelled
            $table->string('status', 5)->default('2');
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->string('remark', 400)->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'task_cd', 'dcl_de', 'item_seq'], 'zra_import_items_unique');
        });

        Schema::table('bills', function (Blueprint $table) {
            $table->foreignId('zra_purchase_id')->nullable()->constrained('zra_purchases')->nullOnDelete();
        });

        Schema::table('companies', function (Blueprint $table) {
            $table->timestamp('zra_purchases_synced_at')->nullable();
            $table->timestamp('zra_imports_synced_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('companies', fn (Blueprint $table) => $table->dropColumn(['zra_purchases_synced_at', 'zra_imports_synced_at']));
        Schema::table('bills', fn (Blueprint $table) => $table->dropConstrainedForeignId('zra_purchase_id'));
        Schema::dropIfExists('zra_import_items');
        Schema::dropIfExists('zra_purchases');
    }
};
