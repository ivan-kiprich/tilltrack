<?php

declare(strict_types=1);

namespace App\Http\Responses;

use App\Actions\Auth\RedirectToHome;
use App\Models\User;
use Illuminate\Http\Request;
use Laravel\Fortify\Contracts\LoginResponse as LoginResponseContract;
use Symfony\Component\HttpFoundation\Response;

final readonly class LoginResponse implements LoginResponseContract
{
    public function __construct(private RedirectToHome $redirectToHome) {}

    /**
     * @param  Request  $request
     */
    public function toResponse($request): Response
    {
        if ($request->wantsJson()) {
            return response()->json(['two_factor' => false]);
        }

        $user = $request->user();

        return ($this->redirectToHome)($request, $user instanceof User ? $user : null);
    }
}
