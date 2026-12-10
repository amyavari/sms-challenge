<?php

declare(strict_types=1);

use App\Contracts\Dto;
use App\Contracts\Dtoable;

arch()->preset()->php();
arch()->preset()->security();
arch()->preset()->laravel();

arch("Pest's classes are not imported in the src")
    ->expect('App')
    ->not->toUse('Pest\Support');

arch('Form requests implement Dtoable')
    ->expect('App\Http\Requests')
    ->toImplement(Dtoable::class);

arch('DTOs implement Dto')
    ->expect('App\Dtos')
    ->toImplement(Dto::class);
