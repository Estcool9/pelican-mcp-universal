<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mcp_bridge_grants', function (Blueprint $table) {
            // The user's own acceptance of the Minecraft EULA, off until they give it.
            $table->boolean('accept_eula')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('mcp_bridge_grants', function (Blueprint $table) {
            $table->dropColumn('accept_eula');
        });
    }
};
