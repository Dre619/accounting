<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A test run: an invoice or bill passed to a bridge in Log only mode before the device is
 * initialised, so the person can see what would be sent. It is never sent to ZRA.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vsdc_requests', function (Blueprint $table) {
            $table->boolean('dry_run')->default(false)->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('vsdc_requests', function (Blueprint $table) {
            $table->dropColumn('dry_run');
        });
    }
};
