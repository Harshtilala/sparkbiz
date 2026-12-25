<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

#[Fillable(['name', 'email', 'password', 'is_admin', 'is_approved', 'approved_at'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_admin' => 'boolean',
            'is_approved' => 'boolean',
            'approved_at' => 'datetime',
        ];
    }

    /**
     * Each user can connect one Gmail account.
     *
     * @return HasOne<GmailAccount, $this>
     */
    public function gmailAccount(): HasOne
    {
        return $this->hasOne(GmailAccount::class);
    }

    /**
     * All emails synced for this user.
     *
     * @return HasMany<Email, $this>
     */
    public function emails(): HasMany
    {
        return $this->hasMany(Email::class);
    }

    /**
     * Check whether this user's email is listed in ADMIN_EMAILS in .env.
     */
    public function isConfiguredAdmin(): bool
    {
        /** @var array<int, string> $adminEmails */
        $adminEmails = config('mailmind.admin_emails', []);

        return in_array(strtolower($this->email), $adminEmails, true);
    }

    /**
     * Make sure users listed in ADMIN_EMAILS are always marked admin and approved.
     */
    public function syncAdminStatusFromConfig(): void
    {
        if ($this->isConfiguredAdmin() && (! $this->is_admin || ! $this->is_approved)) {
            $this->forceFill([
                'is_admin' => true,
                'is_approved' => true,
                'approved_at' => $this->approved_at ?? now(),
            ])->save();
        }
    }
}
