<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            // Bank transfer details printed on invoices.
            $table->string('bank_name', 100)->nullable()->after('invoice_sequence');
            $table->string('bank_account_name', 150)->nullable()->after('bank_name');
            $table->string('bank_account_number', 50)->nullable()->after('bank_account_name');
            $table->string('bank_branch', 100)->nullable()->after('bank_account_number');
            $table->string('bank_branch_code', 20)->nullable()->after('bank_branch');
            $table->string('bank_swift_code', 11)->nullable()->after('bank_branch_code');

            // Mobile money details printed on invoices.
            $table->string('mobile_money_provider', 50)->nullable()->after('bank_swift_code');
            $table->string('mobile_money_number', 20)->nullable()->after('mobile_money_provider');
            $table->string('mobile_money_name', 150)->nullable()->after('mobile_money_number');

            // Free-text instructions shown under the payment details.
            $table->text('payment_instructions')->nullable()->after('mobile_money_name');
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn([
                'bank_name', 'bank_account_name', 'bank_account_number',
                'bank_branch', 'bank_branch_code', 'bank_swift_code',
                'mobile_money_provider', 'mobile_money_number', 'mobile_money_name',
                'payment_instructions',
            ]);
        });
    }
};
