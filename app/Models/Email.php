<?php

namespace App\Models;

use Database\Factories\EmailFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'user_id',
    'gmail_message_id',
    'gmail_thread_id',
    'internet_message_id',
    'sender_name',
    'sender_email',
    'sender_raw',
    'subject',
    'snippet',
    'body_text',
    'body_html',
    'category',
    'label_ids',
    'is_replied',
    'received_at',
    'ai_summary',
    'ai_score',
    'priority',
    'ai_status',
])]
class Email extends Model
{
    /** @use HasFactory<EmailFactory> */
    use HasFactory;

    /**
     * Tabs shown in the inbox UI in exact display order.
     *
     * @var array<string, string>
     */
    public const TABS = [
        'all' => 'All',
        'primary' => 'Primary',
        'promotions' => 'Promotions',
        'social' => 'Social',
        'updates' => 'Updates',
        'forums' => 'Forums',
        'spam' => 'Spam',
        'replied' => 'Replied',
    ];

    /**
     * Gmail categories stored in the database.
     *
     * @var array<int, string>
     */
    public const CATEGORIES = [
        'primary',
        'promotions',
        'social',
        'updates',
        'forums',
        'spam',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'label_ids' => 'array',
            'is_replied' => 'boolean',
            'received_at' => 'datetime',
            'ai_score' => 'integer',
        ];
    }

    /**
     * The user who owns this email.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Replies sent for this email from MailMind.
     *
     * @return HasMany<Reply, $this>
     */
    public function replies(): HasMany
    {
        return $this->hasMany(Reply::class)->orderBy('sent_at')->orderBy('id');
    }

    /**
     * Convert an AI priority score (1-100) into a priority label.
     * High >= 70, Medium >= 40, else Low.
     */
    public static function priorityFromScore(int $score): string
    {
        if ($score >= 70) {
            return 'high';
        }

        if ($score >= 40) {
            return 'medium';
        }

        return 'low';
    }
}
