<?php

namespace App\Http\Controllers;

use App\Models\ConsoleAudit;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * The forced password change (RequirePasswordChange). The current password is
 * not asked for: the account got here by signing in with one everybody knows.
 */
class PasswordChangeController extends Controller
{
    public function show(Request $request): View|RedirectResponse
    {
        return $request->user()->needsNewPassword()
            ? view('auth.password-change')
            : redirect()->route('overview');
    }

    public function update(Request $request): RedirectResponse
    {
        $user = $request->user();

        // Only for an account being held here. Any other changes its password
        // under My Account, which asks for the current one.
        if (! $user->needsNewPassword()) {
            return redirect()->route('overview');
        }

        $request->validate([
            'password' => ['required', 'string', 'min:8', 'confirmed', Rule::notIn([User::DEFAULT_PASSWORD])],
        ], [
            'password.confirmed' => __('messages.new_passwords_mismatch'),
            'password.not_in' => __('messages.password_is_default'),
        ]);

        // Whoever else signed in with the default password goes. This session
        // is written again below, under a new id.
        $user->revokeAllAccess();
        $user->forceFill(['password' => $request->input('password')])->save();
        $request->session()->regenerate();

        ConsoleAudit::record('account.password', 'Changed own password', 'user', (string) $user->id);

        return redirect()->intended(route('overview'));
    }
}
