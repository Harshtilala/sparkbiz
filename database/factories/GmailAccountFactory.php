<?php

namespace Database\Factories;

use App\Models\GmailAccount;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<GmailAccount>
 */
class GmailAccountFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'google_email' => fake()->unique()->safeEmail(),
            'access_token' => 'access-'.Str::random(24),
            'refresh_token' => 'refresh-'.Str::random(24),
            'token_expires_at' => now()->addHour(),
            'needs_reconnect' => false,
            'last_synced_at' => now()->subMinutes(10),
            'last_sync_range' => '1',
            'last_next_page_token' => null,
            'has_more_mails' => false,
            'last_sync_count' => 12,
        ];
    }

    /**
     * Mark the Gmail account as needing reconnection.
     */
    public function needsReconnect(): static
    {
        return $this->state(fn (array $attributes): array => [
            'access_token' => null,
            'needs_reconnect' => true,
            'token_expires_at' => now()->subHour(),
        ]);
    }
}
