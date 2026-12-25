<?php

namespace Database\Factories;

use App\Models\Email;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Email>
 */
class EmailFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $score = fake()->numberBetween(1, 100);
        $name = fake()->name();
        $email = fake()->safeEmail();

        return [
            'user_id' => User::factory(),
            'gmail_message_id' => 'msg_'.Str::random(16),
            'gmail_thread_id' => 'thr_'.Str::random(12),
            'sender_name' => $name,
            'sender_email' => $email,
            'sender_raw' => "{$name} <{$email}>",
            'subject' => fake()->sentence(5),
            'snippet' => fake()->sentence(12),
            'body_text' => fake()->paragraphs(3, true),
            'body_html' => '<p>'.fake()->paragraph().'</p>',
            'category' => fake()->randomElement(Email::CATEGORIES),
            'label_ids' => ['INBOX'],
            'is_replied' => false,
            'received_at' => fake()->dateTimeBetween('-30 days', 'now'),
            'ai_summary' => fake()->sentence(14),
            'ai_score' => $score,
            'priority' => Email::priorityFromScore($score),
            'ai_status' => 'done',
        ];
    }
}
