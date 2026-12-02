<?php

declare(strict_types=1);

namespace App\Http\Controllers\v1;

use App\Actions\CreateUserAction;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

final class UserController extends Controller
{
    public function store(CreateUserAction $createUser): JsonResponse
    {
        $user = $createUser->handle();

        return response()->json(
            data: ['user_id' => $user->getKey()],
            status: Response::HTTP_CREATED
        );
    }
}
