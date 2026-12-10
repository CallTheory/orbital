<?php

declare(strict_types=1);

namespace App\Filament\Resources\UsersResource\Pages;

use App\Filament\Resources\UsersResource;
use App\Models\User;
use App\Notifications\WelcomeNotification;
use App\Services\Telephony\PlatformExtensionAllocator;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Str;

class CreateUser extends CreateRecord
{
    protected static string $resource = UsersResource::class;

    protected function handleRecordCreation(array $data): User
    {
        $roleName = $this->form->getRawState()['role'] ?? 'operator';
        UsersResource::authorizeRoleAssignment($roleName);

        $user = User::create([
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => $data['password'] ?? Str::random(32),
            'email_verified_at' => now(),
        ]);

        UsersResource::assignPlatformRole($user, $roleName);

        // Allocate a softphone extension for this staff member.
        app(PlatformExtensionAllocator::class)->ensureWebrtcExtensionFor($user);

        return $user;
    }

    /**
     * Send the welcome email when the box was left ticked. No password
     * goes in it: the person sets their own from a one-time link.
     */
    protected function afterCreate(): void
    {
        if (! ($this->form->getRawState()['send_welcome_email'] ?? false)) {
            return;
        }

        /** @var User $user */
        $user = $this->record;
        $user->notify(new WelcomeNotification(auth()->user()?->name));

        Notification::make()
            ->title("Welcome email sent to {$user->email}")
            ->success()
            ->send();
    }
}
