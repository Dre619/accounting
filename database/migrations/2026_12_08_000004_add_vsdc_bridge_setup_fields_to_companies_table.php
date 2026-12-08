<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->string('vsdc_bridge_mode', 10)->nullable()->after('vsdc_bridge_host')
                ->comment('Mode the agent last reported: log | sandbox | live');
            $table->string('vsdc_bridge_setup_code_hash', 64)->nullable()->index()->after('vsdc_bridge_mode')
                ->comment('SHA-256 of the one-time code the setup wizard exchanges for a token');
            $table->timestamp('vsdc_bridge_setup_expires_at')->nullable()->after('vsdc_bridge_setup_code_hash');
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropIndex(['vsdc_bridge_setup_code_hash']);
            $table->dropColumn(['vsdc_bridge_mode', 'vsdc_bridge_setup_code_hash', 'vsdc_bridge_setup_expires_at']);
        });
    }
};
