<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

abstract class Controller
{
    protected function resolveUser(Request $request): User
    {
        $user = User::query()->find($request->header('X-User-Id'));

        abort_if(! $user, Response::HTTP_UNAUTHORIZED);

        return $user;
    }
}
