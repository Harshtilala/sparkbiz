<?php

namespace Tests\Feature;

use App\Models\Email;
use App\Models\GmailAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class GmailSyncTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'mailmind.google.client_id' => 'test-client-id',
            'mailmind.google.client_secret' => 'test-client-secret',
            'mailmind.google.redirect_uri' => 'http://localhost:8000/gmail/callback',
            'mailmind.ai.provider' => 'gemini',
            'mailmind.ai.gemini.api_key' => 'test-gemini-key',
            'mailmind.ai.max_emails_per_sync' => 2,
        ]);
    }

    public function test_connect_redirects_to_google_with_offline_access_and_state(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('gmail.connect'));

        $response->assertRedirect();
        $location = (string) $response->headers->get('Location');

        $this->assertStringContainsString('accounts.google.com/o/oauth2/v2/auth', $location);
        $this->assertStringContainsString('access_type=offline', $location);
        $this->assertStringContainsString('prompt=consent', $location);
        $this->assertStringContainsString('gmail.modify', $location);
        $this->assertNotEmpty(session('gmail_oauth_state'));
    }

    public function test_callback_rejects_invalid_state_and_stores_encrypted_tokens_on_valid_state(): void
    {
        $user = User::factory()->create();

        // Invalid state
        $this->actingAs($user)
            ->withSession(['gmail_oauth_state' => 'expected-state'])
            ->get(route('gmail.callback', ['code' => 'auth-code', 'state' => 'wrong-state']))
            ->assertRedirect(route('emails.index'))
            ->assertSessionHas('error');

        $this->assertDatabaseCount('gmail_accounts', 0);

        // Valid state
        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response([
                'access_token' => 'secret-access-token',
                'refresh_token' => 'secret-refresh-token',
                'expires_in' => 3600,
            ]),
            'https://gmail.googleapis.com/gmail/v1/users/me/profile' => Http::response([
                'emailAddress' => 'user@gmail.com',
            ]),
        ]);

        $this->actingAs($user)
            ->withSession(['gmail_oauth_state' => 'valid-state'])
            ->get(route('gmail.callback', ['code' => 'auth-code', 'state' => 'valid-state']))
            ->assertRedirect(route('emails.index'))
            ->assertSessionHas('status');

        $account = GmailAccount::query()->where('user_id', $user->id)->firstOrFail();
        $this->assertSame('user@gmail.com', $account->google_email);
        $this->assertSame('secret-access-token', $account->access_token);
        $this->assertSame('secret-refresh-token', $account->refresh_token);

        // Confirm raw DB values are encrypted (not stored in plaintext).
        $rawRow = DB::table('gmail_accounts')->where('id', $account->id)->first();
        $this->assertNotSame('secret-access-token', $rawRow->access_token);
        $this->assertNotSame('secret-refresh-token', $rawRow->refresh_token);
    }

    public function test_sync_prevents_duplicates_maps_categories_and_caps_ai_to_newest_mails(): void
    {
        $user = User::factory()->create();
        GmailAccount::factory()->for($user)->create([
            'access_token' => 'valid-token',
            'token_expires_at' => now()->addHour(),
        ]);

        $aiCalls = 0;

        Http::fake(function (Request $request) use (&$aiCalls) {
            if (str_contains($request->url(), '/messages?')) {
                return Http::response([
                    'messages' => [
                        ['id' => 'm1'],
                        ['id' => 'm2'],
                        ['id' => 'm3'],
                    ],
                    'nextPageToken' => 'page-token-2',
                ]);
            }

            if (str_contains($request->url(), '/messages/m1')) {
                return Http::response($this->makeGmailMessage('m1', 't1', 'Boss <boss@co.com>', 'Urgent invoice', 'Pay today', '<p>Pay <b>today</b></p>', ['INBOX'], now()->subHour()));
            }

            if (str_contains($request->url(), '/messages/m2')) {
                return Http::response($this->makeGmailMessage('m2', 't2', 'Store <news@shop.com>', 'Big sale', '50% off', '<p>50% off</p>', ['CATEGORY_PROMOTIONS'], now()->subHours(2)));
            }

            if (str_contains($request->url(), '/messages/m3')) {
                return Http::response($this->makeGmailMessage('m3', 't3', 'Scammer <bad@spam.com>', 'Free prize', 'Click now', '<p>Click now</p>', ['SPAM'], now()->subHours(5)));
            }

            if (str_contains($request->url(), 'generativelanguage.googleapis.com')) {
                $aiCalls++;

                $m1Id = Email::query()->where('gmail_message_id', 'm1')->value('id');
                $m2Id = Email::query()->where('gmail_message_id', 'm2')->value('id');

                return Http::response([
                    'steps' => [
                        [
                            'type' => 'model_output',
                            'content' => [
                                ['type' => 'text', 'text' => json_encode([
                                    ['id' => $m1Id, 'summary' => 'Short AI summary.', 'score' => 82],
                                    ['id' => $m2Id, 'summary' => 'Promo email summary.', 'score' => 28],
                                ])],
                            ],
                        ],
                    ],
                ]);
            }

            return Http::response([], 404);
        });

        // First sync: 3 new emails, only 2 newest sent in ONE single AI batch call, has_more_mails = true.
        $this->actingAs($user)
            ->post(route('gmail.sync'), ['range' => '3'])
            ->assertRedirect();

        $this->assertDatabaseCount('emails', 3);
        $this->assertSame(1, $aiCalls);
        $this->assertTrue($user->gmailAccount->fresh()->has_more_mails);

        $m1 = Email::query()->where('gmail_message_id', 'm1')->firstOrFail();
        $this->assertSame('primary', $m1->category);
        $this->assertSame('high', $m1->priority);
        $this->assertSame(82, $m1->ai_score);
        $this->assertSame('done', $m1->ai_status);
        $this->assertSame('Pay today', $m1->body_text);
        $this->assertSame('<p>Pay <b>today</b></p>', $m1->body_html);

        $m2 = Email::query()->where('gmail_message_id', 'm2')->firstOrFail();
        $this->assertSame('promotions', $m2->category);
        $this->assertSame('low', $m2->priority);
        $this->assertSame('done', $m2->ai_status);

        $m3 = Email::query()->where('gmail_message_id', 'm3')->firstOrFail();
        $this->assertSame('spam', $m3->category);
        $this->assertSame('skipped', $m3->ai_status);

        // Repeat sync: zero duplicates, zero extra AI calls.
        $this->actingAs($user)
            ->post(route('gmail.sync'), ['range' => '3'])
            ->assertRedirect();

        $this->assertDatabaseCount('emails', 3);
        $this->assertSame(1, $aiCalls);
    }

    public function test_sync_retries_gmail_403_rate_limit_messages_instead_of_dropping_them(): void
    {
        $user = User::factory()->create();
        GmailAccount::factory()->for($user)->create();

        $m1Attempts = 0;

        Http::fake(function (Request $request) use (&$m1Attempts) {
            if (str_contains($request->url(), '/messages?')) {
                return Http::response([
                    'messages' => [['id' => 'm1']],
                ]);
            }

            if (str_contains($request->url(), '/messages/m1')) {
                $m1Attempts++;
                if ($m1Attempts === 1) {
                    return Http::response(['error' => 'rateLimitExceeded'], 403);
                }

                return Http::response($this->makeGmailMessage('m1', 't1', 'Boss <b@co.com>', 'Recovered', 'Body text', '<p>Body</p>', ['INBOX'], now()));
            }

            if (str_contains($request->url(), 'generativelanguage.googleapis.com')) {
                return Http::response([], 429);
            }

            return Http::response([], 404);
        });

        $this->actingAs($user)
            ->post(route('gmail.sync'), ['range' => '1'])
            ->assertRedirect()
            ->assertSessionHas('status');

        $this->assertSame(2, $m1Attempts);
        $this->assertDatabaseHas('emails', ['gmail_message_id' => 'm1', 'subject' => 'Recovered']);
    }

    public function test_ai_rate_limit_never_breaks_sync(): void
    {
        $user = User::factory()->create();
        GmailAccount::factory()->for($user)->create();

        Http::fake([
            'https://gmail.googleapis.com/gmail/v1/users/me/messages?*' => Http::response([
                'messages' => [['id' => 'm1'], ['id' => 'm2']],
            ]),
            'https://gmail.googleapis.com/gmail/v1/users/me/messages/m1*' => Http::response(
                $this->makeGmailMessage('m1', 't1', 'Alice <a@example.com>', 'Hello 1', 'Preview text one', '<p>One</p>', ['INBOX'], now())
            ),
            'https://gmail.googleapis.com/gmail/v1/users/me/messages/m2*' => Http::response(
                $this->makeGmailMessage('m2', 't2', 'Bob <b@example.com>', 'Hello 2', 'Preview text two', '<p>Two</p>', ['INBOX'], now()->subMinute())
            ),
            'https://generativelanguage.googleapis.com/*' => Http::response(['error' => 'rate limited'], 429),
        ]);

        $this->actingAs($user)
            ->post(route('gmail.sync'), ['range' => '1'])
            ->assertRedirect()
            ->assertSessionHas('status');

        $this->assertDatabaseCount('emails', 2);
        $this->assertSame('fallback', Email::query()->where('gmail_message_id', 'm1')->value('ai_status'));
        $this->assertSame('fallback', Email::query()->where('gmail_message_id', 'm2')->value('ai_status'));
    }

    public function test_expired_refresh_token_marks_account_and_shows_reconnect_gmail(): void
    {
        $user = User::factory()->create();
        GmailAccount::factory()->for($user)->create([
            'access_token' => 'expired',
            'refresh_token' => 'revoked-refresh',
            'token_expires_at' => now()->subHour(),
        ]);

        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response(['error' => 'invalid_grant'], 400),
        ]);

        $this->actingAs($user)
            ->post(route('gmail.sync'), ['range' => '1'])
            ->assertRedirect(route('emails.index'))
            ->assertSessionHas('reconnect_required', true);

        $this->assertTrue($user->gmailAccount->fresh()->needs_reconnect);

        $this->actingAs($user)
            ->get(route('emails.index'))
            ->assertOk()
            ->assertSee('Reconnect Gmail');
    }

    /**
     * Build a fake Gmail REST API messages.get payload.
     *
     * @param  array<int, string>  $labels
     * @return array<string, mixed>
     */
    private function makeGmailMessage(
        string $id,
        string $threadId,
        string $from,
        string $subject,
        string $text,
        string $html,
        array $labels,
        mixed $date,
    ): array {
        $encode = static fn (string $raw): string => rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');

        return [
            'id' => $id,
            'threadId' => $threadId,
            'labelIds' => $labels,
            'internalDate' => (string) ($date->getTimestamp() * 1000),
            'snippet' => $text,
            'payload' => [
                'mimeType' => 'multipart/alternative',
                'headers' => [
                    ['name' => 'From', 'value' => $from],
                    ['name' => 'Subject', 'value' => $subject],
                ],
                'parts' => [
                    ['mimeType' => 'text/plain', 'body' => ['data' => $encode($text)]],
                    ['mimeType' => 'text/html', 'body' => ['data' => $encode($html)]],
                ],
            ],
        ];
    }
}
