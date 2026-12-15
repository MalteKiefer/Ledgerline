<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('backup_runs', function (Blueprint $table): void {
            $table->index(['backup_job_id', 'status', 'batch_id'], 'backup_runs_job_status_batch_idx');
            $table->index(['backup_job_id', 'started_at'], 'backup_runs_job_started_idx');
        });
    }

    public function down(): void
    {
        Schema::table('backup_runs', function (Blueprint $table): void {
            $table->dropIndex('backup_runs_job_status_batch_idx');
            $table->dropIndex('backup_runs_job_started_idx');
        });
    }
};
