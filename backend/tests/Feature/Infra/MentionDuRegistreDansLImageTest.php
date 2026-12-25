<?php

use Tests\TestCase;

/*
 * `PassageRecetteJob` refuse tout passage réel si la mention au registre des traitements est absente. Or l'image de production ne
 * contient que `backend/`, et `.dockerignore` écarte `docs` : sans exception, chaque collecte y serait refusée (« registre_absent »).
 */
uses(TestCase::class);

const MRI_MENTION = 'docs/crm/registre-traitements-collecte.md';

test('la mention au registre exigée par la collecte est copiée dans l\'image de production, là où le job la cherche', function () {
    $prod = explode('AS prod', (string) file_get_contents(base_path('../Dockerfile.laravel')))[1] ?? '';

    // Dans l'image, `base_path('../')` vaut `/var/www/` (WORKDIR /var/www/html).
    expect($prod)->toMatch('#^COPY ' . preg_quote(MRI_MENTION, '#') . ' /var/www/' . preg_quote(MRI_MENTION, '#') . '$#m')
        ->and((string) file_get_contents(app_path('Jobs/PassageRecetteJob.php')))->toContain("base_path('../" . MRI_MENTION . "')");
});

test('.dockerignore laisse passer la mention : l\'exception vient après les exclusions qui la couvrent', function () {
    $lignes = array_map(trim(...), (array) file(base_path('../.dockerignore')));
    $exception = array_search('!' . MRI_MENTION, $lignes, true);

    expect($exception)->toBeInt()
        ->and($exception)->toBeGreaterThan(array_search('docs', $lignes, true))
        ->and($exception)->toBeGreaterThan(array_search('**/*.md', $lignes, true));
});

test('.dockerignore écarte le dossier hors base : ni témoin ni refus d\'une machine dans une image', function () {
    expect(array_map(trim(...), (array) file(base_path('../.dockerignore'))))->toContain('backend/storage/app/envoi-hors-base');
});
