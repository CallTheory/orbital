<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\Fortify\PasswordValidationRules;
use App\Models\User;
use App\Notifications\WelcomeNotification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\View\View;

/**
 * Landing page for the welcome email's "Set your password" link.
 * The route is signed; this checks the link hasn't already been used.
 */
class WelcomeController extends Controller
{
    use PasswordValidationRules;

    public function show(Request $request, User $user, string $hash): View
    {
        $this->ensureUnused($user, $hash);

        return view('welcome.set-password', [
            'user' => $user,
            'action' => $request->fullUrl(),
        ]);
    }

    public function store(Request $request, User $user, string $hash): RedirectResponse
    {
        $this->ensureUnused($user, $hash);

        $request->validate(['password' => $this->passwordRules()]);

        $user->forceFill([
            'password' => Hash::make((string) $request->input('password')),
            'email_verified_at' => $user->email_verified_at ?? now(),
        ])->save();

        if (Auth::check() && Auth::id() !== $user->getKey()) {
            Auth::logout();
        }
        Auth::login($user);
        $request->session()->regenerate();

        return redirect()->route('home');
    }

    private function ensureUnused(User $user, string $hash): void
    {
        abort_unless(
            hash_equals(WelcomeNotification::passwordFingerprint($user), $hash),
            410,
            'This link has already been used. Sign in with your password, or use "Forgot your password?".',
        );
    }
}
