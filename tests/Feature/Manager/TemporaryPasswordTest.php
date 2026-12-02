<?php

namespace Tests\Feature\Manager;

use App\Enums\Role;
use App\Models\AuditEntry;
use App\Models\User;
use App\Notifications\WelcomeAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * BUG-038 / M20 — temporary password in the welcome email; forced change on first login.
 */
class TemporaryPasswordTest extends TestCase
{
    use RefreshDatabase;

    public function test_welcome_email_contains_the_temporary_password_and_login_email(): void
    {
        Notification::fake();
        $this->actingAsRole(Role::Manager);

        $response = $this->post('/manager/accounts', [
            'name' => 'Maya Khoury',
            'email' => 'maya@arcs.test',
            'role' => Role::Checkin->value,
            'airport_code' => 'CDG',
        ])->assertRedirect();

        $user = User::where('email', 'maya@arcs.test')->firstOrFail();
        $password = $response->getSession()->get('temporary_password');
        $this->assertIsString($password);

        Notification::assertSentTo($user, WelcomeAccount::class, function (WelcomeAccount $notification) use ($user, $password) {
            $html = (string) $notification->toMail($user)->render();

            $this->assertStringContainsString($password, $html);
            $this->assertStringContainsString('maya@arcs.test', $html);
            $this->assertStringContainsString(route('login'), $html);
            $this->assertStringContainsString('temporary password', strtolower($html));

            return true;
        });
    }

    public function test_creating_an_account_shows_the_temporary_password_once_and_flags_the_user(): void
    {
        Notification::fake();
        $this->actingAsRole(Role::Manager);

        $response = $this->post('/manager/accounts', [
            'name' => 'Maya Khoury',
            'email' => 'maya@arcs.test',
            'role' => Role::Checkin->value,
            'airport_code' => 'CDG',
        ])->assertRedirect();

        $user = User::where('email', 'maya@arcs.test')->firstOrFail();
        $this->assertTrue($user->must_change_password);
        $this->assertTrue(Hash::check($response->getSession()->get('temporary_password'), $user->password));

        $password = $response->getSession()->get('temporary_password');
        $this->assertIsString($password);
        $this->assertMatchesRegularExpression('/[A-Za-z]/', $password);
        $this->assertMatchesRegularExpression('/[0-9]/', $password);
        $this->assertGreaterThanOrEqual(8, strlen($password));

        $this->followRedirects($response)
            ->assertOk()
            ->assertSee($password, false);

        $this->get(route('manager.accounts.show', $user))
            ->assertOk()
            ->assertDontSee($password, false);
    }

    public function test_first_login_is_sent_to_the_change_password_page(): void
    {
        $user = $this->newStaff();

        $this->post('/login', ['email' => $user->email, 'password' => 'TempPass1'])
            ->assertRedirect(route($user->role->homeRoute()));

        $this->get(route($user->role->homeRoute()))
            ->assertRedirect(route('password.force'));

        $this->get(route('password.force'))
            ->assertOk()
            ->assertSee('Choose a new password')
            ->assertSee('name="current_password"', false);
    }

    public function test_other_pages_also_redirect_until_the_password_is_changed(): void
    {
        $user = $this->newStaff();
        $this->post('/login', ['email' => $user->email, 'password' => 'TempPass1']);

        $this->get(route('profile.edit'))->assertRedirect(route('password.force'));
        $this->get(route('checkin.home'))->assertRedirect(route('password.force'));

        $this->post('/logout')->assertRedirect('/');
        $this->assertGuest();
    }

    public function test_after_changing_the_password_the_flag_is_cleared_and_the_home_page_opens(): void
    {
        $user = $this->newStaff();
        $this->post('/login', ['email' => $user->email, 'password' => 'TempPass1']);

        $this->from(route('password.force'))
            ->put(route('password.force.update'), [
                'current_password' => 'TempPass1',
                'password' => 'NewPass99',
                'password_confirmation' => 'NewPass99',
            ])
            ->assertRedirect(route($user->role->homeRoute()))
            ->assertSessionHas('success');

        $user->refresh();
        $this->assertFalse($user->must_change_password);
        $this->assertTrue(Hash::check('NewPass99', $user->password));

        $this->get(route($user->role->homeRoute()))->assertOk();
    }

    public function test_the_temporary_password_no_longer_works_after_the_change(): void
    {
        $user = $this->newStaff();
        $this->post('/login', ['email' => $user->email, 'password' => 'TempPass1']);

        $this->put(route('password.force.update'), [
            'current_password' => 'TempPass1',
            'password' => 'NewPass99',
            'password_confirmation' => 'NewPass99',
        ])->assertRedirect();

        $this->post('/logout');

        $this->post('/login', ['email' => $user->email, 'password' => 'TempPass1'])
            ->assertSessionHasErrors('email');

        $this->post('/login', ['email' => $user->email, 'password' => 'NewPass99'])
            ->assertRedirect(route($user->role->homeRoute()));
    }

    public function test_the_plain_password_never_appears_in_the_audit_log(): void
    {
        $user = $this->newStaff();
        $this->post('/login', ['email' => $user->email, 'password' => 'TempPass1']);

        $this->put(route('password.force.update'), [
            'current_password' => 'TempPass1',
            'password' => 'NewPass99',
            'password_confirmation' => 'NewPass99',
        ])->assertRedirect();

        $entry = AuditEntry::query()->where('field', 'password')->sole();
        $this->assertSame($user->id, $entry->user_id);
        $this->assertSame('changed', $entry->new_value);
        $this->assertStringNotContainsString('TempPass1', (string) $entry->old_value);
        $this->assertStringNotContainsString('NewPass99', (string) $entry->new_value);
        $this->assertStringNotContainsString('TempPass1', (string) $entry->new_value);
    }

    public function test_manager_password_reset_emails_a_temporary_password_and_forces_change(): void
    {
        Notification::fake();
        $user = User::factory()->create([
            'email' => 'rita@arcs.test',
            'password' => 'OldPass11',
            'role' => Role::Gate,
            'must_change_password' => false,
            'last_login_at' => now(),
        ]);
        $this->actingAsRole(Role::Manager);

        $response = $this->post("/manager/accounts/{$user->id}/reset-link")
            ->assertRedirect()
            ->assertSessionHas('success');

        $user->refresh();
        $this->assertTrue($user->must_change_password);
        $temporary = $response->getSession()->get('temporary_password');
        $this->assertIsString($temporary);
        $this->assertTrue(Hash::check($temporary, $user->password));
        $this->assertFalse(Hash::check('OldPass11', $user->password));

        Notification::assertSentTo($user, WelcomeAccount::class, function (WelcomeAccount $notification) use ($user, $temporary) {
            $html = (string) $notification->toMail($user)->render();
            $this->assertStringContainsString($temporary, $html);
            $this->assertStringContainsString('rita@arcs.test', $html);

            return true;
        });
    }

    private function newStaff(): User
    {
        return User::factory()->create([
            'email' => 'maya@arcs.test',
            'password' => 'TempPass1',
            'role' => Role::Checkin,
            'airport_code' => 'CDG',
            'must_change_password' => true,
        ]);
    }
}
