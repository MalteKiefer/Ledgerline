<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('transfer_history_blobs', function (Blueprint $table): void {
            $table->foreignId('store_history_id')->constrained('store_history')->cascadeOnDelete();
            $table->string('module', 32);
            $table->uuid('blob');
            $table->primary(['store_history_id', 'module', 'blob']);
            $table->index(['module', 'blob']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('transfer_history_blobs');
    }
};
