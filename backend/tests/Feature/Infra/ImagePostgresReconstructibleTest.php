<?php

/**
 * GARDE : l'image Postgres se reconstruit, et la publier ne recrée pas la base.
 *
 * Le dépôt PGDG de Debian 11 est passé sur l'archive : la construction doit le
 * viser, signature contrôlée, sur une base figée (mêmes versions). Et comme le
 * déploiement fait `docker compose pull`, une simple poussée sur main ne doit
 * pas déplacer l'étiquette que Compose consomme.
 */

use Tests\TestCase;

uses(TestCase::class);

function lireFichierImagePostgres(string $chemin): string
{
    return (string) file_get_contents(base_path('../' . $chemin));
}

it('fige l image de base par son empreinte', function () {
    expect(lireFichierImagePostgres('Dockerfile.postgres'))
        ->toMatch('/^FROM postgis\/postgis:16-3\.5@sha256:[0-9a-f]{64}$/m');
});

it('vise le depot archive, signature controlee et erreurs bloquantes', function () {
    $dockerfile = lireFichierImagePostgres('Dockerfile.postgres');

    expect($dockerfile)
        ->toContain('https://apt-archive.postgresql.org/pub/repos/apt')
        ->toContain("grep -q 'signed-by=.*apt-archive")
        ->toContain('APT::Update::Error-Mode=any');

    foreach (['trusted=yes', 'allow-unauthenticated', 'AllowInsecure'] as $contournement) {
        expect(str_contains($dockerfile, $contournement))->toBeFalse($contournement);
    }
});

it('lit les paquets de securite dans l archive Debian, avant toute installation', function () {
    $dockerfile = lireFichierImagePostgres('Dockerfile.postgres');

    // Signature contrôlée par apt ; seule la date de validité, figée dans une
    // archive, est ignorée, et pour cette seule source.
    expect($dockerfile)
        ->toContain('deb [check-valid-until=no] http://archive.debian.org/debian-security bullseye-security')
        ->toContain("grep -q '^deb .*archive\\.debian\\.org/debian-security bullseye-security'")
        ->and(substr_count($dockerfile, 'check-valid-until=no'))->toBe(1)
        ->and(str_contains($dockerfile, 'Acquire::Check-Valid-Until'))->toBeFalse()
        ->and(strpos($dockerfile, 'archive.debian.org'))->toBeLessThan((int) strpos($dockerfile, 'apt-get update -o'))
        ->and(strpos($dockerfile, 'apt-get update -o'))->toBeLessThan((int) strpos($dockerfile, 'apt-get install'));
});

it('garde les memes versions d extensions', function () {
    expect(lireFichierImagePostgres('Dockerfile.postgres'))
        ->toContain('ARG PGVECTOR_VERSION=0.8.0')
        ->toContain('ARG PG_PARTMAN_VERSION=5.1.0')
        ->toContain('postgresql-server-dev-16');
});

it('ne deplace les etiquettes consommees que sur un geste manuel', function () {
    $atelier = lireFichierImagePostgres('.github/workflows/build-postgres-image.yml');
    $geste = ",enable=\${{ github.event_name == 'workflow_dispatch' && github.ref == 'refs/heads/main' }}";

    expect($atelier)
        ->toContain('type=raw,value=16-3.5-vector-partman' . $geste)
        ->toContain('type=raw,value=latest' . $geste)
        // Sans cela, l'atelier ajoute `latest` de lui-même.
        ->toContain('latest=false');
});
