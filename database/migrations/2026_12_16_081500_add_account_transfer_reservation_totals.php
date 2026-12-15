<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('account_transfer_runs', function (Blueprint $table): void {
            $table->unsignedInteger('staged_objects')->nullable();
            $table->unsignedBigInteger('staged_bytes')->nullable();
            $table->json('staged_modules')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('account_transfer_runs', function (Blueprint $table): void {
            $table->dropColumn(['staged_objects', 'staged_bytes', 'staged_modules']);
        });
    }
};
