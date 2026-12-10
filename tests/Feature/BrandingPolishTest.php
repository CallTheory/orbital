<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Mail\ClientInvitationMail;
use App\Mail\VoicemailReceived;
use App\Models\ClientInvitation;
use App\Models\Team;
use App\Models\User;
use App\Models\Voicemail;
use App\Notifications\PasswordResetMail;
use App\Providers\RuntimeConfigOverrideProvider;
use Filament\Forms\Components\TextInput;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Emails, 2FA and password fields carry the platform's own name, not
 * Laravel's defaults.
 */
class BrandingPolishTest extends TestCase
{
    use RefreshDatabase;

    private function applyBrandName(): void
    {
        $provider = new RuntimeConfigOverrideProvider($this->app);
        (fn () => $this->applyBrandName())->call($provider);
    }

    public function test_app_name_follows_the_platform_name(): void
    {
        config(['orbital.platform_name' => 'Apollo Answers', 'app.name' => 'Laravel', 'mail.from.name' => 'Laravel']);

        $this->applyBrandName();

        $this->assertSame('Apollo Answers', config('app.name'));
        $this->assertSame('Apollo Answers', config('mail.from.name'));
    }

    public function test_a_chosen_mail_from_name_is_kept(): void
    {
        config(['orbital.platform_name' => 'Apollo Answers', 'mail.from.name' => 'Apollo Support']);

        $this->applyBrandName();

        $this->assertSame('Apollo Support', config('mail.from.name'));
    }

    public function test_two_factor_label_is_the_site_hostname(): void
    {
        config(['app.url' => 'https://orbital.apolloanswers.com', 'app.name' => 'Laravel']);

        $this->assertSame('orbital.apolloanswers.com', User::twoFactorIssuer());

        $user = User::factory()->create([
            'two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'),
        ]);

        $url = $user->twoFactorQrCodeUrl();

        $this->assertStringContainsString('issuer=orbital.apolloanswers.com', $url);
        $this->assertStringNotContainsString('Laravel', $url);
    }

    public function test_password_reset_email_is_branded(): void
    {
        config(['app.name' => 'Apollo Answers', 'orbital.platform_name' => 'Apollo Answers', 'orbital.platform_company' => 'Apollo Answering Service']);
        $user = User::factory()->create(['name' => 'Dana']);

        $mail = PasswordResetMail::build($user, 'token-123');
        $html = (string) $mail->render();

        $this->assertSame('Reset your Apollo Answers password', $mail->subject);
        $this->assertStringContainsString('token-123', $mail->actionUrl);
        $this->assertStringContainsString('Apollo Answering Service', $html);
        $this->assertStringNotContainsString('laravel.com', $html);
        $this->assertStringNotContainsString('Laravel', $html);
    }

    public function test_renamed_site_does_not_send_the_orbital_logo(): void
    {
        config(['app.name' => 'Apollo Answers', 'orbital.platform_name' => 'Apollo Answers']);
        $user = User::factory()->create();

        $html = (string) PasswordResetMail::build($user, 't')->render();

        $this->assertStringNotContainsString('orbital-logo', $html);
        $this->assertStringContainsString('Apollo Answers', $html);
    }

    public function test_client_invitation_uses_the_branded_layout(): void
    {
        config(['app.name' => 'Apollo Answers', 'orbital.platform_name' => 'Apollo Answers']);
        $team = Team::factory()->create(['name' => 'Smith Dental']);
        $invitation = ClientInvitation::create([
            'team_id' => $team->id,
            'email' => 'front@smithdental.test',
            'role' => 'member',
        ] + ClientInvitation::freshTokenAttributes());

        $html = (new ClientInvitationMail($invitation))->render();

        $this->assertStringContainsString('on Apollo Answers', $html);
        $this->assertStringContainsString('Accept invitation', $html);
        $this->assertStringNotContainsString('on Orbital', $html);
    }

    public function test_voicemail_email_uses_the_branded_layout(): void
    {
        config(['app.name' => 'Apollo Answers', 'orbital.platform_name' => 'Apollo Answers']);
        $team = Team::factory()->create(['name' => 'Smith Dental']);
        $voicemail = Voicemail::create([
            'team_id' => $team->id,
            'mailbox' => '1001',
            'caller_id_num' => '+15551234567',
            'caller_id_name' => 'Pat | Lee',
            'duration_seconds' => 42,
            'transcript' => "Please call me back.\nThanks <b>!</b>",
            'transcription_status' => 'ok',
            'transcription_provider' => 'openai',
        ]);

        $html = (new VoicemailReceived($voicemail))->render();

        $this->assertStringContainsString('New voicemail for Smith Dental', $html);
        $this->assertStringContainsString('Pat / Lee (+15551234567)', $html);
        $this->assertStringContainsString('received by Apollo Answers', $html);
        $this->assertStringContainsString('&lt;b&gt;', $html);
    }

    public function test_secret_fields_tell_password_managers_to_stay_out(): void
    {
        $field = TextInput::make('api_key')->password()->notALogin();

        $this->assertSame('new-password', $field->getAutocomplete());
        $attributes = $field->getExtraInputAttributes();
        $this->assertSame('true', $attributes['data-1p-ignore']);
        $this->assertSame('true', $attributes['data-lpignore']);
        $this->assertSame('true', $attributes['data-bwignore']);
    }
}
