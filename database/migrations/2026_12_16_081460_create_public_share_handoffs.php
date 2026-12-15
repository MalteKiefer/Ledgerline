<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('public_share_handoffs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('public_share_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('owner_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('recipient_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedBigInteger('share_version');
            $table->timestamp('expires_at')->index();
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('completed_at')->nullable();
        });

        Schema::create('public_share_blob_bindings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('public_share_id')->constrained()->cascadeOnDelete();
            $table->string('module', 12);
            $table->uuid('ref');
            $table->uuid('blob')->unique();
            $table->unique(['public_share_id', 'ref']);
        });

        Schema::create('public_share_staged_blobs', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('handoff_id')->constrained('public_share_handoffs')->cascadeOnDelete();
            $table->string('module', 12);
            $table->uuid('ref');
            $table->uuid('blob')->unique();
            $table->uuid('source_blob');
            $table->unsignedBigInteger('size');
            $table->boolean('copied')->default(false);
            $table->unique(['handoff_id', 'ref']);
            $table->index(['handoff_id', 'copied', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('public_share_staged_blobs');
        Schema::dropIfExists('public_share_blob_bindings');
        Schema::dropIfExists('public_share_handoffs');
    }
};
