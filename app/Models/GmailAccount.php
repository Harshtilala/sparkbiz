<?php

namespace App\Models;

use Database\Factories\GmailAccountFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'user_id',
    'google_email',
    'access_token',
    'refresh_token',
    'token_expires_at',
    'needs_reconnect',
    'last_synced_at',
    'last_sync_range',
    'last_next_page_token',
    'has_more_mails',
    'last_sync_count',
])]
#[Hidden(['access_token', 'refresh_token', 'last_next_page_token'])]
class GmailAccount extends Model
{
    /** @use HasFactory<GmailAccountFactory> */
    use HasFactory;

    /**
     * Tokens are encrypted at rest using Laravel's APP_KEY (AES-256).
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'access_token' => 'encrypted',
            'refresh_token' => 'encrypted',
            'token_expires_at' => 'datetime',
            'needs_reconnect' => 'boolean',
            'last_synced_at' => 'datetime',
            'has_more_mails' => 'boolean',
            'last_sync_count' => 'integer',
        ];
    }

    /**
     * The user who owns this Gmail connection.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Check if the access token is missing or expires within 60 seconds.
     */
    public function isAccessTokenExpired(): bool
    {
        if (! $this->access_token || ! $this->token_expires_at) {
            return true;
        }

        return $this->token_expires_at->isPast() || $this->token_expires_at->subMinute()->isPast();
    }
}
