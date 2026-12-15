<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('calendar_reminders', function (Blueprint $table): void {
            $table->boolean('push_pending')->default(false);
            $table->index(['push_pending', 'delivered_at'], 'calendar_reminders_pending_push_idx');
        });
    }

    public function down(): void
    {
        Schema::table('calendar_reminders', function (Blueprint $table): void {
            $table->dropIndex('calendar_reminders_pending_push_idx');
            $table->dropColumn('push_pending');
        });
    }
};
