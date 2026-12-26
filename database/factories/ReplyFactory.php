<?php

namespace Database\Factories;

use App\Models\Email;
use App\Models\Reply;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Reply>
 */
class ReplyFactory extends Factory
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
            'email_id' => Email::factory(),
            'to_email' => fake()->safeEmail(),
            'subject' => 'Re: '.fake()->sentence(4),
            'body' => fake()->paragraph(),
            'gmail_message_id' => 'sent_'.Str::random(14),
            'gmail_thread_id' => 'thr_'.Str::random(12),
            'sent_at' => now(),
        ];
    }
}
