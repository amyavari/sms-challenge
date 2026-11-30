<?php

declare(strict_types=1);

arch()->preset()->php();
arch()->preset()->security();
arch()->preset()->laravel();

arch("Pest's classes are not imported in the src")
    ->expect('App')
    ->not->toUse('Pest\Support');
