<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Encrypted key/value state (settings, caches, upstream accounts, console access).
 * Replaces the 0.2.x files under storage/app/external-node-bridge, which were lost
 * whenever the XBoard container was recreated.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('external_node_bridge_store')) {
            return;
        }
        Schema::create('external_node_bridge_store', function (Blueprint $t) {
            $t->string('name', 191)->primary();
            $t->longText('payload');
            $t->bigInteger('updated_at');
        });
    }

    public function down(): void
    {
        // Keep encrypted state on uninstall, matching the plugin's data retention policy.
    }
};
