<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_transfer_runs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->timestamp('expires_at')->index();
            $table->timestamp('completed_at')->nullable();
            $table->unsignedSmallInteger('store_count')->default(0);
            $table->unsignedSmallInteger('mail_count')->default(0);
        });

        Schema::create('account_transfer_objects', function (Blueprint $table): void {
            $table->uuid('blob')->primary();
            $table->foreignUuid('run_id')->constrained('account_transfer_runs')->cascadeOnDelete();
            $table->string('module', 20);
            $table->unsignedBigInteger('size');
            $table->boolean('ready')->default(false);
            $table->index(['run_id', 'module']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_transfer_objects');
        Schema::dropIfExists('account_transfer_runs');
    }
};
