<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->timestamp('purge_started_at')->nullable();
        });

        Schema::create('shared_vault_ownership_offers', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('vault_id')->unique()->constrained('shared_vaults')->cascadeOnDelete();
            $table->foreignId('source_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('target_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedBigInteger('version');
            $table->char('target_key_hash', 64);
            $table->timestamp('expires_at')->index();
            $table->timestamp('accepted_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shared_vault_ownership_offers');
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('purge_started_at');
        });
    }
};
