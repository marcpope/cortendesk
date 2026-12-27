<?php

namespace App\Http\Middleware;

use App\Support\LivewireRequest;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Hold an account on the default password at the form that changes it.
 *
 * Same shape as RequireTwoFactor, and it runs first, with two differences. The
 * form is a plain POST, so Livewire round-trips are refused as well: a call to
 * any component would otherwise work without ever leaving this screen. And an
 * SSO session is not exempt, since the password it would leave in place still
 * signs in.
 */
class RequirePasswordChange
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user()?->needsNewPassword() || $this->isAllowed($request)) {
            return $next($request);
        }

        abort_if($request->expectsJson() || LivewireRequest::isComponentUpdate($request), 403);

        return redirect()->route('password.change');
    }

    private function isAllowed(Request $request): bool
    {
        // The client's SSO pages do not use the console session's account.
        return $request->routeIs('password.change', 'password.change.save', 'logout', 'locale', 'login.oidc.client-*');
    }
}
