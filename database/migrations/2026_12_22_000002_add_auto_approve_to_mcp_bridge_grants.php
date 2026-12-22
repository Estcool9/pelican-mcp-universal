<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mcp_bridge_grants', function (Blueprint $table) {
            // Off for every existing connection: the user turns it on, one application at a time.
            $table->boolean('auto_approve')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('mcp_bridge_grants', function (Blueprint $table) {
            $table->dropColumn('auto_approve');
        });
    }
};
