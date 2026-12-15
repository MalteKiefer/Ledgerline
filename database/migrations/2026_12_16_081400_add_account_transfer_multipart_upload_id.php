<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('account_transfer_objects', function (Blueprint $table): void {
            $table->string('multipart_upload_id', 1024)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('account_transfer_objects', function (Blueprint $table): void {
            $table->dropColumn('multipart_upload_id');
        });
    }
};
