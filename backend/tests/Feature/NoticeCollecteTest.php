<?php

use Tests\TestCase;

uses(TestCase::class);

/** V2-12 — la notice d'information publique est joignable sans connexion et complète (art. 14). */
it('sert la notice sans connexion avec les rubriques obligatoires', function () {
    $r = $this->get('/notice-collecte');
    $r->assertOk();
    foreach (['Qui traite', 'Quelles données', 'Pourquoi', 'Combien de temps', 'Qui reçoit', 'Destinataires', '14.1.e', 'limitation', 'Vos droits', 'opposition', '3 ans après le dernier contact'] as $m) {
        $r->assertSee($m, false);
    }
    expect($r->headers->has('Set-Cookie'))->toBeFalse();
});

it('signale un projet tant que le texte n\'est pas validé', function () {
    config(['notice.valide' => false]);
    $this->get('/notice-collecte')->assertSee('en attente de validation', false);
    config(['notice.valide' => true]);
    $this->get('/notice-collecte')->assertDontSee('en attente de validation', false);
});

it('ne contient aucune adresse réelle ni identité en dur', function () {
    $vue = file_get_contents(base_path('resources/views/public/notice-collecte.blade.php'));
    expect($vue)->not->toMatch('/@[a-z0-9-]+\.(com|fr|net)/i');
});

it('est routée au backend dans les trois blocs app du Caddyfile', function () {
    $c = (string) file_get_contents((realpath(base_path('..')) ?: base_path('..')) . '/infra/caddy/Caddyfile');
    expect(substr_count($c, '/desinscription/* /notice-collecte'))->toBe(3);
});
