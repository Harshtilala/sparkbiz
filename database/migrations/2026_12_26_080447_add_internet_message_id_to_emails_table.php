<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Store the original RFC Message-ID header so replies set accurate
     * In-Reply-To and References headers in the same Gmail thread.
     */
    public function up(): void
    {
        Schema::table('emails', function (Blueprint $table): void {
            $table->string('internet_message_id', 500)->nullable()->after('gmail_thread_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('emails', function (Blueprint $table): void {
            $table->dropColumn('internet_message_id');
        });
    }
};
