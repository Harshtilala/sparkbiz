<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Admin Emails
    |--------------------------------------------------------------------------
    | Comma-separated list of emails from .env (ADMIN_EMAILS).
    | Users who register or log in with these emails are automatically
    | granted admin access and approved immediately.
    */
    'admin_emails' => array_values(array_filter(array_map(
        static fn (string $email): string => strtolower(trim($email)),
        explode(',', (string) env('ADMIN_EMAILS', ''))
    ))),

    /*
    |--------------------------------------------------------------------------
    | Default Password for Seeded Admin Accounts (local testing only)
    |--------------------------------------------------------------------------
    */
    'admin_seed_password' => env('ADMIN_SEED_PASSWORD', 'Admin@12345'),

    /*
    |--------------------------------------------------------------------------
    | Gmail Sync Limits
    |--------------------------------------------------------------------------
    */
    'sync_max_mails' => (int) env('SYNC_MAX_MAILS', 200),
    'bulk_delete_max' => 200,

    /*
    |--------------------------------------------------------------------------
    | Google OAuth 2.0 Settings
    |--------------------------------------------------------------------------
    | We request only gmail.modify so the app can read messages and move
    | selected messages to Trash without full permanent-delete access.
    */
    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID', ''),
        'client_secret' => env('GOOGLE_CLIENT_SECRET', ''),
        'redirect_uri' => env('GOOGLE_REDIRECT_URI', env('APP_URL', 'http://localhost:8000').'/gmail/callback'),
        'scope' => 'https://www.googleapis.com/auth/gmail.modify',
    ],

    /*
    |--------------------------------------------------------------------------
    | AI Summary & Priority Settings
    |--------------------------------------------------------------------------
    | Supported providers: "gemini" (default) or "groq".
    */
    'ai' => [
        'provider' => strtolower((string) env('AI_PROVIDER', 'gemini')),
        'max_emails_per_sync' => (int) env('AI_MAX_EMAILS_PER_SYNC', 15),
        'max_body_chars' => (int) env('AI_MAX_BODY_CHARS', 2000),
        'timeout_seconds' => (int) env('AI_TIMEOUT_SECONDS', 20),

        'gemini' => [
            'api_key' => env('GEMINI_API_KEY', ''),
            'model' => env('GEMINI_MODEL', 'gemini-3.5-flash-lite'),
        ],

        'groq' => [
            'api_key' => env('GROQ_API_KEY', ''),
            'model' => env('GROQ_MODEL', 'llama-3.3-70b-versatile'),
        ],
    ],
];
