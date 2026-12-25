<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthAndAdminApprovalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['mailmind.admin_emails' => ['sparkbiz@gmail.com', 'harshtilala010@gmail.com']]);
    }

    public function test_new_regular_user_is_pending_and_blocked_from_inbox(): void
    {
        $response = $this->post('/register', [
            'name' => 'Regular User',
            'email' => 'regular@example.com',
            'password' => 'Secret123!',
            'password_confirmation' => 'Secret123!',
        ]);

        $response->assertRedirect(route('pending-approval'));

        $user = User::query()->where('email', 'regular@example.com')->firstOrFail();
        $this->assertFalse($user->is_admin);
        $this->assertFalse($user->is_approved);

        $this->get(route('emails.index'))->assertRedirect(route('pending-approval'));
        $this->get(route('gmail.connect'))->assertRedirect(route('pending-approval'));
        $this->get(route('admin.users.index'))->assertRedirect(route('pending-approval'));
        $this->get(route('pending-approval'))
            ->assertOk()
            ->assertSee('Pending approval');
    }

    public function test_configured_admin_emails_are_auto_approved_on_register(): void
    {
        foreach (['sparkbiz@gmail.com', 'harshtilala010@gmail.com'] as $adminEmail) {
            $response = $this->post('/register', [
                'name' => 'Admin User',
                'email' => $adminEmail,
                'password' => 'Secret123!',
                'password_confirmation' => 'Secret123!',
            ]);

            $response->assertRedirect(route('emails.index'));

            $admin = User::query()->where('email', $adminEmail)->firstOrFail();
            $this->assertTrue($admin->is_admin);
            $this->assertTrue($admin->is_approved);

            $this->post('/logout');
        }
    }

    public function test_regular_approved_user_cannot_access_admin_page(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('admin.users.index'))
            ->assertForbidden();
    }

    public function test_admin_can_approve_and_revoke_regular_users_but_not_env_admins(): void
    {
        $admin = User::factory()->admin()->create(['email' => 'sparkbiz@gmail.com']);
        $otherAdmin = User::factory()->admin()->create(['email' => 'harshtilala010@gmail.com']);
        $pending = User::factory()->pending()->create(['email' => 'waiting@example.com']);

        $this->actingAs($admin)
            ->get(route('admin.users.index'))
            ->assertOk()
            ->assertSee('waiting@example.com');

        // Approve pending user
        $this->actingAs($admin)
            ->post(route('admin.users.approve', $pending))
            ->assertRedirect();

        $this->assertTrue($pending->fresh()->is_approved);

        $this->actingAs($pending->fresh())
            ->get(route('emails.index'))
            ->assertOk();

        // Revoke regular user
        $this->actingAs($admin)
            ->post(route('admin.users.revoke', $pending))
            ->assertRedirect();

        $this->assertFalse($pending->fresh()->is_approved);

        // Cannot revoke self
        $this->actingAs($admin)
            ->post(route('admin.users.revoke', $admin))
            ->assertSessionHas('error');
        $this->assertTrue($admin->fresh()->is_approved);

        // Cannot revoke another .env admin
        $this->actingAs($admin)
            ->post(route('admin.users.revoke', $otherAdmin))
            ->assertSessionHas('error');
        $this->assertTrue($otherAdmin->fresh()->is_approved);
    }

    public function test_invalid_login_shows_error(): void
    {
        User::factory()->create(['email' => 'alice@example.com']);

        $this->from(route('login'))
            ->post('/login', [
                'email' => 'alice@example.com',
                'password' => 'wrong-password',
            ])
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('email');

        $this->assertGuest();
    }
}
