<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The VSDC numbers every sale, refund and purchase it receives (invcNo): one running
 * number per branch for sales and refunds, another for purchases. The VSDC reports the
 * last numbers it has seen when the device is initialised; each document keeps the
 * number it was given so that sending it again does not use up another.
 *
 * Business customers also give the seller a ZRA purchase code (prcOrdCd) for the sale.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->unsignedBigInteger('vsdc_last_sale_invc_no')->default(0);
            $table->unsignedBigInteger('vsdc_last_pchs_invc_no')->default(0);
        });

        Schema::table('invoices', function (Blueprint $table) {
            $table->unsignedBigInteger('zra_invc_no')->nullable();
            $table->string('zra_purchase_code', 10)->nullable();
        });

        Schema::table('credit_notes', function (Blueprint $table) {
            $table->unsignedBigInteger('zra_invc_no')->nullable();
        });

        Schema::table('bills', function (Blueprint $table) {
            $table->unsignedBigInteger('zra_invc_no')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('bills', fn (Blueprint $table) => $table->dropColumn('zra_invc_no'));
        Schema::table('credit_notes', fn (Blueprint $table) => $table->dropColumn('zra_invc_no'));
        Schema::table('invoices', fn (Blueprint $table) => $table->dropColumn(['zra_invc_no', 'zra_purchase_code']));
        Schema::table('companies', fn (Blueprint $table) => $table->dropColumn(['vsdc_last_sale_invc_no', 'vsdc_last_pchs_invc_no']));
    }
};
