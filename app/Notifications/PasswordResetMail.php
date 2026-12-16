<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;

/**
 * Wording for the password reset email, in the platform's name instead
 * of Laravel's stock "Reset Password Notification". Registered with
 * ResetPassword::toMailUsing() so the broker, token and expiry are
 * still Laravel's own.
 */
final class PasswordResetMail
{
    public static function build(object $notifiable, string $token): MailMessage
    {
        $brand = (string) config('app.name');
        $email = $notifiable->getEmailForPasswordReset();
        $broker = (string) config('auth.defaults.passwords');
        $minutes = (int) config("auth.passwords.{$broker}.expire", 60);

        $url = url(route('password.reset', [
            'token' => $token,
            'email' => $email,
        ], false));

        return (new MailMessage)
            ->subject("Reset your {$brand} password")
            ->greeting('Hello'.(filled($notifiable->name ?? null) ? " {$notifiable->name}," : ','))
            ->line("We received a request to reset the password for your {$brand} account ({$email}).")
            ->action('Reset password', $url)
            ->line("This link expires in {$minutes} minutes.")
            ->line("If you didn't ask for this, you can ignore this email. Your password won't change.");
    }
}
