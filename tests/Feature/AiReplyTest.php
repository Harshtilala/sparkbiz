<?php

namespace Tests\Feature;

use App\Models\Email;
use App\Models\GmailAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AiReplyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'mailmind.ai.provider' => 'gemini',
            'mailmind.ai.gemini.api_key' => 'valid-test-key',
            'mailmind.ai.gemini.model' => 'gemini-3.5-flash-lite',
        ]);
    }

    public function test_user_can_generate_new_reply_and_improve_draft_with_ai(): void
    {
        $user = User::factory()->create();
        $email = Email::factory()->for($user)->create([
            'sender_email' => 'client@acme.test',
            'subject' => 'Meeting tomorrow',
            'body_text' => 'Can we meet at 3 PM tomorrow?',
        ]);

        Http::fakeSequence('https://generativelanguage.googleapis.com/*')
            ->push([
                'steps' => [
                    [
                        'type' => 'model_output',
                        'content' => [['type' => 'text', 'text' => 'Hi, 3 PM tomorrow works well for me. Talk soon!']],
                    ],
                ],
            ])
            ->push([
                'steps' => [
                    [
                        'type' => 'model_output',
                        'content' => [['type' => 'text', 'text' => 'Hello, yes 3 PM tomorrow works nicely for me. Best regards.']],
                    ],
                ],
            ]);

        // Auto-generate when draft is empty
        $this->actingAs($user)
            ->postJson(route('emails.reply-draft', $email->id), ['draft' => ''])
            ->assertOk()
            ->assertJsonPath('error', false)
            ->assertJsonPath('reply', 'Hi, 3 PM tomorrow works well for me. Talk soon!');

        // Improve user's rough draft
        $this->actingAs($user)
            ->postJson(route('emails.reply-draft', $email->id), ['draft' => 'yes ok 3pm'])
            ->assertOk()
            ->assertJsonPath('error', false)
            ->assertJsonPath('reply', 'Hello, yes 3 PM tomorrow works nicely for me. Best regards.');
    }

    public function test_send_reply_uses_same_gmail_thread_headers_saves_reply_and_marks_replied(): void
    {
        $user = User::factory()->create();
        GmailAccount::factory()->for($user)->create([
            'google_email' => 'me@gmail.com',
        ]);

        $email = Email::factory()->for($user)->create([
            'gmail_message_id' => 'orig_msg_1',
            'gmail_thread_id' => 'thread_xyz',
            'internet_message_id' => '<orig-header-1@mail.gmail.com>',
            'sender_email' => 'boss@company.test',
            'subject' => 'Project Update',
            'is_replied' => false,
        ]);

        $capturedPayload = null;

        Http::fake(function (Request $request) use (&$capturedPayload) {
            if (str_contains($request->url(), '/messages/send')) {
                $capturedPayload = $request->data();

                return Http::response([
                    'id' => 'sent_msg_99',
                    'threadId' => 'thread_xyz',
                ]);
            }

            return Http::response([], 404);
        });

        $this->actingAs($user)
            ->postJson(route('emails.reply-send', $email->id), [
                'body' => 'Thanks, I will send the report by 5 PM.',
            ])
            ->assertOk()
            ->assertJsonPath('is_replied', true)
            ->assertJsonPath('reply.to_email', 'boss@company.test');

        $this->assertNotNull($capturedPayload);
        $this->assertSame('thread_xyz', $capturedPayload['threadId']);

        // Decode the raw base64url MIME message and verify In-Reply-To / References headers.
        $rawBase64 = strtr($capturedPayload['raw'], '-_', '+/');
        $decodedRaw = (string) base64_decode($rawBase64, true);

        $this->assertStringContainsString('To: boss@company.test', $decodedRaw);
        $this->assertStringContainsString('Subject: Re: Project Update', $decodedRaw);
        $this->assertStringContainsString('In-Reply-To: <orig-header-1@mail.gmail.com>', $decodedRaw);
        $this->assertStringContainsString('References: <orig-header-1@mail.gmail.com>', $decodedRaw);

        $this->assertTrue($email->fresh()->is_replied);
        $this->assertDatabaseHas('replies', [
            'user_id' => $user->id,
            'email_id' => $email->id,
            'to_email' => 'boss@company.test',
            'gmail_message_id' => 'sent_msg_99',
            'gmail_thread_id' => 'thread_xyz',
        ]);

        // Show endpoint returns sent reply history
        $this->actingAs($user)
            ->getJson(route('emails.show', $email->id))
            ->assertOk()
            ->assertJsonPath('is_replied', true)
            ->assertJsonCount(1, 'replies');
    }

    public function test_user_cannot_draft_or_send_reply_to_another_users_email(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        GmailAccount::factory()->for($userA)->create();

        $emailB = Email::factory()->for($userB)->create();

        $this->actingAs($userA)
            ->postJson(route('emails.reply-draft', $emailB->id), ['draft' => 'Hi'])
            ->assertNotFound();

        $this->actingAs($userA)
            ->postJson(route('emails.reply-send', $emailB->id), ['body' => 'Hack reply'])
            ->assertNotFound();

        $this->assertDatabaseCount('replies', 0);
    }

    public function test_send_reply_does_not_save_or_mark_replied_if_gmail_token_expired(): void
    {
        $user = User::factory()->create();
        GmailAccount::factory()->for($user)->create();
        $email = Email::factory()->for($user)->create(['is_replied' => false]);

        Http::fake([
            'https://gmail.googleapis.com/gmail/v1/users/me/messages/send' => Http::response([], 401),
        ]);

        $this->actingAs($user)
            ->postJson(route('emails.reply-send', $email->id), ['body' => 'Hello'])
            ->assertStatus(401)
            ->assertJsonPath('reconnect_required', true);

        $this->assertFalse($email->fresh()->is_replied);
        $this->assertDatabaseCount('replies', 0);
    }
}
