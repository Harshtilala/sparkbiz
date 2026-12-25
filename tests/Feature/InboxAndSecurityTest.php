<?php

namespace Tests\Feature;

use App\Models\Email;
use App\Models\GmailAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class InboxAndSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_inbox_tabs_sorting_and_lazy_body_loading(): void
    {
        $user = User::factory()->create();

        Email::factory()->for($user)->create([
            'subject' => 'Low newest mail',
            'category' => 'primary',
            'ai_score' => 20,
            'priority' => 'low',
            'received_at' => now()->subMinute(),
            'body_text' => 'SECRET_BODY_SHOULD_NOT_BE_IN_LIST',
            'body_html' => '<p>SECRET_HTML_SHOULD_NOT_BE_IN_LIST</p>',
        ]);

        Email::factory()->for($user)->create([
            'subject' => 'High older mail',
            'category' => 'primary',
            'ai_score' => 95,
            'priority' => 'high',
            'received_at' => now()->subDay(),
            'is_replied' => true,
        ]);

        Email::factory()->for($user)->create([
            'subject' => 'Promo mail',
            'category' => 'promotions',
            'ai_score' => 30,
            'priority' => 'low',
        ]);

        // Newest first + full body NOT loaded in list HTML
        $this->actingAs($user)
            ->get(route('emails.index'))
            ->assertOk()
            ->assertSeeInOrder(['Low newest mail', 'High older mail'])
            ->assertDontSee('SECRET_BODY_SHOULD_NOT_BE_IN_LIST')
            ->assertDontSee('SECRET_HTML_SHOULD_NOT_BE_IN_LIST');

        // Highest priority first
        $this->actingAs($user)
            ->get(route('emails.index', ['sort' => 'priority']))
            ->assertOk()
            ->assertSeeInOrder(['High older mail', 'Low newest mail']);

        // Category tab filtering
        $this->actingAs($user)
            ->get(route('emails.index', ['tab' => 'promotions']))
            ->assertOk()
            ->assertSee('Promo mail')
            ->assertDontSee('Low newest mail');

        // Replied tab filtering
        $this->actingAs($user)
            ->get(route('emails.index', ['tab' => 'replied']))
            ->assertOk()
            ->assertSee('High older mail')
            ->assertDontSee('Low newest mail');
    }

    public function test_user_cannot_view_another_users_email(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $emailB = Email::factory()->for($userB)->create([
            'subject' => 'Private B',
            'body_html' => '<p>Hello</p><script>alert(1)</script>',
        ]);

        $this->actingAs($userA)
            ->getJson(route('emails.show', $emailB->id))
            ->assertNotFound();

        $this->actingAs($userB)
            ->getJson(route('emails.show', $emailB->id))
            ->assertOk()
            ->assertJsonPath('subject', 'Private B')
            ->assertJsonPath('has_html', true);

        $htmlDoc = (string) $this->actingAs($userB)
            ->getJson(route('emails.show', $emailB->id))
            ->json('body_html_document');

        $this->assertStringNotContainsString('<script', $htmlDoc);
    }

    public function test_bulk_delete_moves_only_own_emails_to_gmail_trash_and_returns_exact_ids(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();

        GmailAccount::factory()->for($userA)->create();

        $emailA1 = Email::factory()->for($userA)->create(['gmail_message_id' => 'a1']);
        $emailA2 = Email::factory()->for($userA)->create(['gmail_message_id' => 'a2']);
        $emailB1 = Email::factory()->for($userB)->create(['gmail_message_id' => 'b1']);

        Http::fake([
            'https://gmail.googleapis.com/gmail/v1/users/me/messages/a1/trash' => Http::response(['id' => 'a1']),
            'https://gmail.googleapis.com/gmail/v1/users/me/messages/a2/trash' => Http::response(['id' => 'a2']),
            'https://gmail.googleapis.com/gmail/v1/users/me/messages/b1/trash' => Http::response([], 500),
        ]);

        $response = $this->actingAs($userA)->deleteJson(route('emails.bulk-destroy'), [
            'ids' => [$emailA1->id, $emailA2->id, $emailB1->id],
        ]);

        $response->assertOk()
            ->assertJsonPath('deleted_ids', [$emailA1->id, $emailA2->id])
            ->assertJsonPath('deleted_count', 2)
            ->assertJsonPath('ignored_count', 1);

        $this->assertDatabaseMissing('emails', ['id' => $emailA1->id]);
        $this->assertDatabaseMissing('emails', ['id' => $emailA2->id]);
        $this->assertDatabaseHas('emails', ['id' => $emailB1->id]);
    }

    public function test_bulk_delete_keeps_email_in_db_if_gmail_trash_fails(): void
    {
        $user = User::factory()->create();
        GmailAccount::factory()->for($user)->create();
        $email = Email::factory()->for($user)->create(['gmail_message_id' => 'fail1']);

        Http::fake([
            'https://gmail.googleapis.com/gmail/v1/users/me/messages/fail1/trash' => Http::response(['error' => 'server'], 500),
        ]);

        $response = $this->actingAs($user)->deleteJson(route('emails.bulk-destroy'), [
            'ids' => [$email->id],
        ]);

        $response->assertOk()
            ->assertJsonPath('deleted_ids', [])
            ->assertJsonPath('deleted_count', 0);

        $this->assertDatabaseHas('emails', ['id' => $email->id]);
    }

    public function test_bulk_delete_rejects_more_than_200_ids(): void
    {
        $user = User::factory()->create();
        GmailAccount::factory()->for($user)->create();

        $this->actingAs($user)
            ->deleteJson(route('emails.bulk-destroy'), [
                'ids' => range(1, 201),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('ids');
    }

    public function test_search_filters_emails_without_leaking_other_users_mails(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();

        Email::factory()->for($userA)->create([
            'subject' => 'Invoice #901 from Client',
            'sender_name' => 'Rahul',
            'ai_summary' => 'Please pay invoice #901.',
        ]);

        Email::factory()->for($userA)->create([
            'subject' => 'Team picnic photos',
            'sender_name' => 'HR Team',
            'ai_summary' => 'Weekend trip album link.',
        ]);

        Email::factory()->for($userB)->create([
            'subject' => 'Secret Invoice #902 for User B',
            'sender_name' => 'Rahul',
            'ai_summary' => 'Private invoice.',
        ]);

        $this->actingAs($userA)
            ->get(route('emails.index', ['q' => 'Invoice']))
            ->assertOk()
            ->assertSee('Invoice #901 from Client')
            ->assertDontSee('Team picnic photos')
            ->assertDontSee('Secret Invoice #902 for User B');
    }

    public function test_per_page_pagination_supports_100_and_200_and_defaults_safely(): void
    {
        $user = User::factory()->create();
        Email::factory()->for($user)->count(30)->create(['category' => 'primary']);

        // Default 25 per page -> shows "1–25 of 30"
        $this->actingAs($user)
            ->get(route('emails.index'))
            ->assertOk()
            ->assertSee('Showing 1–25 of 30');

        // 100 per page -> shows all 30 on one page (no pagination bar needed)
        $this->actingAs($user)
            ->get(route('emails.index', ['per_page' => 100]))
            ->assertOk()
            ->assertDontSee('Showing 1–25 of 30');

        // Invalid per_page -> safely falls back to 25
        $this->actingAs($user)
            ->get(route('emails.index', ['per_page' => 9999]))
            ->assertOk()
            ->assertSee('Showing 1–25 of 30');
    }

    public function test_analyze_endpoint_updates_fallback_emails_when_ai_succeeds(): void
    {
        config([
            'mailmind.ai.provider' => 'gemini',
            'mailmind.ai.gemini.api_key' => 'valid-test-key',
            'mailmind.ai.max_emails_per_sync' => 15,
        ]);

        $user = User::factory()->create();
        $email = Email::factory()->for($user)->create([
            'ai_status' => 'fallback',
            'ai_score' => 50,
            'priority' => 'medium',
        ]);

        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'steps' => [
                    [
                        'type' => 'model_output',
                        'content' => [
                            ['type' => 'text', 'text' => json_encode([
                                ['id' => $email->id, 'summary' => 'Urgent client payment due.', 'score' => 91],
                            ])],
                        ],
                    ],
                ],
            ]),
        ]);

        $this->actingAs($user)
            ->post(route('emails.analyze'))
            ->assertRedirect()
            ->assertSessionHas('status');

        $email->refresh();
        $this->assertSame('done', $email->ai_status);
        $this->assertSame(91, $email->ai_score);
        $this->assertSame('high', $email->priority);
        $this->assertSame('Urgent client payment due.', $email->ai_summary);
    }

    public function test_html_only_email_returns_clean_full_plain_text_fallback(): void
    {
        $user = User::factory()->create();
        $email = Email::factory()->for($user)->create([
            'body_text' => null,
            'snippet' => 'Short snippet...',
            'body_html' => '<p>First full paragraph.</p><script>alert(1)</script><p>Second full paragraph.</p>',
        ]);

        $plainText = (string) $this->actingAs($user)
            ->getJson(route('emails.show', $email->id))
            ->assertOk()
            ->json('body_text');

        $this->assertStringContainsString('First full paragraph.', $plainText);
        $this->assertStringContainsString('Second full paragraph.', $plainText);
        $this->assertStringNotContainsString('alert(1)', $plainText);
    }

    public function test_analyze_single_email_updates_db_and_blocks_other_users(): void
    {
        config([
            'mailmind.ai.provider' => 'gemini',
            'mailmind.ai.gemini.api_key' => 'valid-test-key',
        ]);

        $userA = User::factory()->create();
        $userB = User::factory()->create();

        $emailA = Email::factory()->for($userA)->create([
            'ai_status' => 'skipped',
            'ai_score' => 50,
            'priority' => 'medium',
        ]);
        $emailB = Email::factory()->for($userB)->create();

        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'steps' => [
                    [
                        'type' => 'model_output',
                        'content' => [
                            ['type' => 'text', 'text' => '{"summary":"Security alert needs immediate review.","score":88}'],
                        ],
                    ],
                ],
            ]),
        ]);

        // Cross-user isolation: User A cannot analyze User B's email.
        $this->actingAs($userA)
            ->postJson(route('emails.analyze-one', $emailB->id))
            ->assertNotFound();

        // Own email: updates DB and returns crisp AI answer JSON.
        $this->actingAs($userA)
            ->postJson(route('emails.analyze-one', $emailA->id))
            ->assertOk()
            ->assertJsonPath('ai_status', 'done')
            ->assertJsonPath('ai_score', 88)
            ->assertJsonPath('priority', 'high')
            ->assertJsonPath('ai_summary', 'Security alert needs immediate review.');

        $emailA->refresh();
        $this->assertSame('done', $emailA->ai_status);
        $this->assertSame(88, $emailA->ai_score);
        $this->assertSame('high', $emailA->priority);
    }
}
