<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mcp_bridge_clients', function (Blueprint $table) {
            $table->id();
            $table->string('client_id', 64)->unique();
            $table->string('name', 100);
            $table->json('redirect_uris');
            $table->timestamps();
        });

        // One row per connected app. Only SHA-256 hashes of its tokens are kept.
        Schema::create('mcp_bridge_grants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained('mcp_bridge_clients')->cascadeOnDelete();
            $table->unsignedInteger('user_id')->index();
            $table->json('servers');
            $table->json('actions');
            $table->string('access_hash', 64)->unique();
            $table->timestamp('access_expires_at');
            $table->string('refresh_hash', 64)->unique();
            $table->string('previous_refresh_hash', 64)->nullable()->index();
            $table->timestamp('expires_at');
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mcp_bridge_grants');
        Schema::dropIfExists('mcp_bridge_clients');
    }
};
