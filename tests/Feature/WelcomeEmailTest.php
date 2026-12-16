<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\UsersResource\Pages\CreateUser;
use App\Models\User;
use App\Notifications\WelcomeNotification;
use Database\Seeders\PermissionCatalogSeeder;
use Database\Seeders\SuperAdminRoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\Concerns\CreatesOrbitalUsers;
use Tests\TestCase;

class WelcomeEmailTest extends TestCase
{
    use CreatesOrbitalUsers;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionCatalogSeeder::class);
        $this->seed(SuperAdminRoleSeeder::class);
    }

    public function test_new_staff_get_a_welcome_email_by_default(): void
    {
        Notification::fake();
        $this->actingAs($this->makeUserWithTeamlessRole('super_admin'));

        Livewire::test(CreateUser::class)
            ->assertFormSet(['send_welcome_email' => true])
            ->fillForm([
                'name' => 'Riley',
                'email' => 'riley@example.test',
                'role' => 'operator',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $user = User::where('email', 'riley@example.test')->firstOrFail();
        Notification::assertSentTo($user, WelcomeNotification::class);
    }

    public function test_unticking_the_box_sends_nothing(): void
    {
        Notification::fake();
        $this->actingAs($this->makeUserWithTeamlessRole('super_admin'));

        Livewire::test(CreateUser::class)
            ->fillForm([
                'name' => 'Riley',
                'email' => 'riley@example.test',
                'role' => 'operator',
                'send_welcome_email' => false,
                'password' => 'a-Long-test-password-1',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $user = User::where('email', 'riley@example.test')->firstOrFail();
        Notification::assertNothingSentTo($user);
        $this->assertTrue(Hash::check('a-Long-test-password-1', $user->password));
    }

    public function test_welcome_email_has_no_password_and_a_signed_link(): void
    {
        config(['app.name' => 'Apollo Answers']);
        $user = User::factory()->create(['name' => 'Riley', 'email' => 'riley@example.test']);

        $mail = (new WelcomeNotification('Pat'))->toMail($user);

        $this->assertSame('Welcome to Apollo Answers', $mail->subject);
        $this->assertStringContainsString('/welcome/'.$user->id.'/', $mail->actionUrl);
        $this->assertStringContainsString('signature=', $mail->actionUrl);
        $this->assertStringContainsString('Pat created a Apollo Answers account', implode(' ', $mail->introLines));
    }

    public function test_link_sets_the_password_signs_in_and_then_stops_working(): void
    {
        $user = User::factory()->create(['password' => Hash::make('random-unknown')]);
        $url = WelcomeNotification::urlFor($user);

        $this->get($url)->assertOk()->assertSee('Choose a password');

        $this->post($url, [
            'password' => 'Correct-Horse-Battery-9',
            'password_confirmation' => 'Correct-Horse-Battery-9',
        ])->assertRedirect(route('home'));

        $this->assertAuthenticatedAs($user);
        $this->assertTrue(Hash::check('Correct-Horse-Battery-9', $user->fresh()->password));

        auth()->logout();
        $this->get($url)->assertStatus(410);
    }

    public function test_tampered_link_is_rejected(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $url = WelcomeNotification::urlFor($user);

        // Someone else's account, same signature: refused.
        $this->get(str_replace('/welcome/'.$user->id.'/', '/welcome/'.$other->id.'/', $url))
            ->assertForbidden();
    }
}
