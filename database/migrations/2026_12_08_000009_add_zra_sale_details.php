<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What a sale needs to be reported to ZRA correctly:
 * - each VAT rate's ZRA category (A standard, C1 exports, C3 zero-rated, D exempt…),
 *   so a 0% export and a 0% zero-rated supply are no longer reported the same way;
 *   two rates are added for every company: zero-rated exports (C1) and exempt (D);
 * - a product's ZRA quantity and packing units;
 * - the QR code URL the VSDC returns with a receipt, when it does.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tax_rates', function (Blueprint $table) {
            $table->string('zra_vat_cat', 5)->nullable()->after('rate')
                ->comment('ZRA VAT category: A, B, C1, C2, C3, D, E, RVAT, TOT');
        });

        DB::table('tax_rates')->where('type', 'vat')->where('rate', 16)->update(['zra_vat_cat' => 'A']);
        DB::table('tax_rates')->where('type', 'vat')->where('rate', 0)->update(['zra_vat_cat' => 'C3']);

        $now = now();
        foreach (DB::table('companies')->pluck('id') as $companyId) {
            foreach ([
                ['code' => 'VAT0X', 'name' => 'Zero-Rated Exports (0%)', 'zra_vat_cat' => 'C1'],
                ['code' => 'VATEX', 'name' => 'Exempt (0%)', 'zra_vat_cat' => 'D'],
            ] as $rate) {
                $exists = DB::table('tax_rates')->where('company_id', $companyId)->where('code', $rate['code'])->exists();
                if (! $exists) {
                    DB::table('tax_rates')->insert($rate + [
                        'company_id' => $companyId, 'type' => 'vat', 'rate' => 0,
                        'is_compound' => false, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
                    ]);
                }
            }
        }

        Schema::table('products', function (Blueprint $table) {
            $table->string('zra_qty_unit_cd', 5)->nullable()->after('unit_of_measure');
            $table->string('zra_pkg_unit_cd', 5)->nullable()->after('zra_qty_unit_cd');
        });

        foreach (['invoices', 'credit_notes'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->string('zra_qr_url', 500)->nullable()->after('zra_mrc_no');
            });
        }
    }

    public function down(): void
    {
        foreach (['invoices', 'credit_notes'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn('zra_qr_url'));
        }
        Schema::table('products', fn (Blueprint $table) => $table->dropColumn(['zra_qty_unit_cd', 'zra_pkg_unit_cd']));
        DB::table('tax_rates')->whereIn('code', ['VAT0X', 'VATEX'])->delete();
        Schema::table('tax_rates', fn (Blueprint $table) => $table->dropColumn('zra_vat_cat'));
    }
};
