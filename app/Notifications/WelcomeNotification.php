<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\URL;

/**
 * "Your account is ready — set your password." Sent when an admin
 * creates a staff account with "Send welcome email" ticked, or later
 * from the user's page.
 *
 * No password ever goes in the email. The link is signed, lasts
 * LINK_DAYS, and dies as soon as a password is set (it carries a
 * fingerprint of the current password hash).
 */
class WelcomeNotification extends Notification
{
    use Queueable;

    public const LINK_DAYS = 7;

    public function __construct(
        public readonly ?string $invitedByName = null,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        /** @var User $notifiable */
        $brand = (string) config('app.name');
        $who = filled($this->invitedByName) ? $this->invitedByName : 'Your administrator';

        return (new MailMessage)
            ->subject("Welcome to {$brand}")
            ->greeting(filled($notifiable->name) ? "Hello {$notifiable->name}," : 'Hello,')
            ->line("{$who} created a {$brand} account for you.")
            ->line("Your sign-in email is **{$notifiable->email}**. Choose a password to finish setting it up.")
            ->action('Set your password', self::urlFor($notifiable))
            ->line('This link works once and expires in '.self::LINK_DAYS.' days. If it runs out, ask your administrator to send a new one.');
    }

    public static function urlFor(User $user): string
    {
        return URL::temporarySignedRoute(
            'welcome.show',
            now()->addDays(self::LINK_DAYS),
            ['user' => $user->getKey(), 'hash' => self::passwordFingerprint($user)],
        );
    }

    /**
     * Changes whenever the password does, so a used link stops working.
     */
    public static function passwordFingerprint(User $user): string
    {
        return substr(hash_hmac('sha256', (string) $user->getAuthPassword(), (string) config('app.key')), 0, 20);
    }
}
