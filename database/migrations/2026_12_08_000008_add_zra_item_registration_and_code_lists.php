<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * - What an item is registered with ZRA under (tax category, default price).
 * - ZRA's code lists, fetched from a VSDC: standard codes (/code/selectCodes)
 *   and item classifications (/itemClass/selectItemsClass). They are the same for
 *   every taxpayer, so they are stored once and refreshed through any company's VSDC.
 * - When each company last fetched them, so the next fetch asks only for changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('zra_items', function (Blueprint $table) {
            $table->string('vat_cat_cd', 5)->nullable()->after('qty_unit_cd');
            $table->decimal('dft_prc', 15, 2)->nullable()->after('vat_cat_cd');
        });

        Schema::create('zra_codes', function (Blueprint $table) {
            $table->id();
            $table->string('cd_cls', 10);
            $table->string('cd_cls_nm')->nullable();
            $table->string('cd', 20);
            $table->string('cd_nm');
            $table->string('cd_desc')->nullable();
            $table->string('user_dfn_cd1')->nullable();
            $table->unsignedInteger('srt_ord')->nullable();
            $table->boolean('use_yn')->default(true);
            $table->timestamps();

            $table->unique(['cd_cls', 'cd']);
        });

        Schema::create('zra_item_classes', function (Blueprint $table) {
            $table->id();
            $table->string('item_cls_cd', 20)->unique();
            $table->string('item_cls_nm');
            $table->unsignedTinyInteger('item_cls_lvl')->nullable();
            $table->string('vat_cat_cd', 5)->nullable();
            $table->boolean('mjr_tg_yn')->default(false);
            $table->boolean('use_yn')->default(true);
            $table->timestamps();

            $table->index('item_cls_nm');
        });

        Schema::table('companies', function (Blueprint $table) {
            $table->timestamp('zra_codes_synced_at')->nullable();
            $table->timestamp('zra_item_classes_synced_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn(['zra_codes_synced_at', 'zra_item_classes_synced_at']);
        });
        Schema::dropIfExists('zra_item_classes');
        Schema::dropIfExists('zra_codes');
        Schema::table('zra_items', function (Blueprint $table) {
            $table->dropColumn(['vat_cat_cd', 'dft_prc']);
        });
    }
};
