<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Create the emails table.
     * The unique (user_id, gmail_message_id) index prevents duplicate rows
     * whenever a user clicks Sync multiple times.
     */
    public function up(): void
    {
        Schema::create('emails', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('gmail_message_id');
            $table->string('gmail_thread_id')->nullable()->index();
            $table->string('sender_name')->nullable();
            $table->string('sender_email')->nullable();
            $table->string('sender_raw', 500)->nullable();
            $table->string('subject', 500)->default('(No subject)');
            $table->text('snippet')->nullable();
            $table->longText('body_text')->nullable();
            $table->longText('body_html')->nullable();
            $table->string('category', 30)->default('primary')->index();
            $table->json('label_ids')->nullable();
            $table->boolean('is_replied')->default(false)->index();
            $table->timestamp('received_at')->nullable()->index();
            $table->text('ai_summary')->nullable();
            $table->unsignedTinyInteger('ai_score')->default(50)->index();
            $table->string('priority', 20)->default('medium')->index();
            $table->string('ai_status', 20)->default('pending');
            $table->timestamps();

            $table->unique(['user_id', 'gmail_message_id']);
            $table->index(['user_id', 'received_at']);
            $table->index(['user_id', 'category', 'received_at']);
            $table->index(['user_id', 'ai_score']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('emails');
    }
};
