<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

final class EnsureUserIsActive
{
    /**
     * End the session of a deactivated user.
     *
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $guard = Auth::guard();
        $user = $guard->user();

        if ($user === null || $user->is_active === true) {
            return $next($request);
        }

        $guard->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Your account is inactive.'], 401);
        }

        return redirect()
            ->route('login')
            ->setStatusCode($request->isMethodSafe() ? 302 : 303)
            ->with('status', 'Your session has ended. Please sign in again.');
    }
}
