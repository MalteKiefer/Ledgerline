<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('backup_jobs', function (Blueprint $table): void {
            $table->json('mirror_checkpoints')->nullable();
        });
        Schema::table('backup_runs', function (Blueprint $table): void {
            $table->uuid('batch_id')->nullable()->index();
            $table->string('source')->nullable();
            $table->char('archive_sha256', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('backup_runs', function (Blueprint $table): void {
            $table->dropIndex(['batch_id']);
            $table->dropColumn(['batch_id', 'source', 'archive_sha256']);
        });
        Schema::table('backup_jobs', function (Blueprint $table): void {
            $table->dropColumn('mirror_checkpoints');
        });
    }
};
