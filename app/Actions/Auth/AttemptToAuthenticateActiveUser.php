<?php

declare(strict_types=1);

namespace App\Actions\Auth;

use Laravel\Fortify\Actions\AttemptToAuthenticate;
use Laravel\Fortify\Fortify;

/**
 * Authenticates only active users. Inactive users are excluded by the guard lookup, so the
 * failure is identical to a wrong password (same message, timing and throttle accounting).
 *
 * Note: if two-factor authentication is enabled later, the 2FA challenge login bypasses this
 * step; EnsureUserIsActive is the backstop and this pipeline must then be revisited.
 */
final class AttemptToAuthenticateActiveUser extends AttemptToAuthenticate
{
    public function handle($request, $next): mixed
    {
        $credentials = [
            Fortify::username() => $request->input(Fortify::username()),
            'password' => $request->input('password'),
            'is_active' => true,
        ];

        if (! $this->guard->attempt($credentials, $request->boolean('remember'))) {
            $this->throwFailedAuthenticationException($request);
        }

        return $next($request);
    }
}
