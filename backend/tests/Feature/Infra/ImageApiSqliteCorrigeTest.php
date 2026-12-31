<?php

declare(strict_types=1);

it('Dockerfile.laravel exige la version corrigée de sqlite-libs dans la base commune', function () {
    $dockerfile = (string) file_get_contents(dirname(__DIR__, 4) . '/Dockerfile.laravel');
    $base = explode('AS php-base', $dockerfile)[1] ?? '';
    $base = explode('AS dev', $base)[0];

    expect($base)->toContain("apk add --no-cache 'sqlite-libs>=3.54.1-r2'");
});
