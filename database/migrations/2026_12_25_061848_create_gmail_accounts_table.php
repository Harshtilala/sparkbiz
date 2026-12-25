<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Store each user's Gmail OAuth connection and sync progress.
     * Access and refresh tokens are encrypted by the GmailAccount model.
     */
    public function up(): void
    {
        Schema::create('gmail_accounts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('google_email')->nullable();
            $table->text('access_token')->nullable();
            $table->text('refresh_token')->nullable();
            $table->timestamp('token_expires_at')->nullable();
            $table->boolean('needs_reconnect')->default(false);
            $table->timestamp('last_synced_at')->nullable();
            $table->string('last_sync_range', 20)->nullable();
            $table->text('last_next_page_token')->nullable();
            $table->boolean('has_more_mails')->default(false);
            $table->unsignedInteger('last_sync_count')->default(0);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('gmail_accounts');
    }
};
