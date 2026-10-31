<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Filament\Http\Middleware\Authenticate;
use Illuminate\Http\Request;

final class AuthenticateAdminPanel extends Authenticate
{
    /**
     * Send guests to the application login page (the panel has no login of its own).
     *
     * @param  Request  $request
     */
    protected function redirectTo($request): string
    {
        return route('login');
    }
}
