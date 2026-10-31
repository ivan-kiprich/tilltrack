<?php

declare(strict_types=1);

namespace App\Actions\Auth;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

final readonly class RedirectToHome
{
    public function __construct(private ResolveHomeUrl $resolveHomeUrl) {}

    /**
     * Redirect the user to their role home, optionally honoring the intended URL.
     */
    public function __invoke(Request $request, ?User $user, bool $useIntended = true): RedirectResponse|Response|SymfonyResponse
    {
        $home = ($this->resolveHomeUrl)($user);

        $target = $useIntended
            ? (string) $request->session()->pull('url.intended', $home)
            : $home;

        if ($request->header('X-Inertia') !== null && $this->isNonInertiaArea($target)) {
            return Inertia::location($target);
        }

        return redirect($target);
    }

    private function isNonInertiaArea(string $target): bool
    {
        $path = trim((string) parse_url($target, PHP_URL_PATH), '/');

        return $path === 'admin' || str_starts_with($path, 'admin/');
    }
}
