<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->string('vsdc_mode', 10)->default('direct')->after('vsdc_url')
                ->comment('direct: the server calls the VSDC | bridge: an agent on the client network relays requests');
            $table->string('vsdc_bridge_token_hash', 64)->nullable()->unique()->after('vsdc_last_seen_at')
                ->comment('SHA-256 of the bridge agent token; the token itself is shown once and never stored');
            $table->string('vsdc_bridge_token_hint', 8)->nullable()->after('vsdc_bridge_token_hash');
            $table->timestamp('vsdc_bridge_seen_at')->nullable()->after('vsdc_bridge_token_hint');
            $table->string('vsdc_bridge_version', 30)->nullable()->after('vsdc_bridge_seen_at');
            $table->string('vsdc_bridge_host', 100)->nullable()->after('vsdc_bridge_version');
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropUnique(['vsdc_bridge_token_hash']);
            $table->dropColumn([
                'vsdc_mode', 'vsdc_bridge_token_hash', 'vsdc_bridge_token_hint',
                'vsdc_bridge_seen_at', 'vsdc_bridge_version', 'vsdc_bridge_host',
            ]);
        });
    }
};
