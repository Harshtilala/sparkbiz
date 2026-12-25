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
}
