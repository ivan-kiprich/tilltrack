<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\Auth\RedirectToHome;
use App\Models\User;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class DashboardRedirectController
{
    public function __construct(private RedirectToHome $redirectToHome) {}

    public function __invoke(Request $request): Response
    {
        $user = $request->user();

        return ($this->redirectToHome)($request, $user instanceof User ? $user : null, useIntended: false);
    }
}
