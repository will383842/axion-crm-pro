<?php

namespace Tests\Feature\Envoi\Routes;

use Illuminate\Support\Facades\DB;

uses(BaseRoutesEnvoi::class)->group('envoi');

/** Le domaine de l'expéditeur de l'application ne devient jamais un domaine d'envoi : ses alertes seraient refusées. Domaines fictifs. */
test('POST /envoi/domaines face au domaine de l’expéditeur de l’application', function (string $expediteur, string $saisie, bool $refuse) {
    config(['mail.from.address' => $expediteur]);
    $compte = $this->compte($this->espace(true), 'owner');
    foreach (['prospection', 'lettre', 'reseau'] as $flux) {
        $r = $this->actingAs($compte)->postJson('/api/v1/envoi/domaines', ['nom' => $saisie, 'flux' => $flux]);
        if ($refuse) {
            $r->assertStatus(422)->assertJsonPath('error', 'validation');
            expect($r->json('message'))->toContain('expéditeur de l’application')->not->toContain($saisie);
        } else {
            $r->assertSuccessful();
        }
    }
    expect(DB::table('envoi_domaines')->count())->toBe($refuse ? 0 : 1);
})->with([
    'le domaine lui-même' => ['crm@appli-fictive.fr', 'appli-fictive.fr', true],
    'casse et point final' => ['CRM@Appli-Fictive.fr', 'APPLI-fictive.FR.', true],
    'un sous-domaine' => ['crm@appli-fictive.fr', 'news.appli-fictive.fr', true],
    'un parent' => ['crm@mail.app.appli-fictive.fr', 'appli-fictive.fr', true],
    'un domaine frère' => ['crm@app.appli-fictive.fr', 'news.appli-fictive.fr', true],
    'un domaine frère sous un suffixe à deux libellés' => ['crm@app.appli-fictive.co.uk', 'news.appli-fictive.co.uk', true],
    'même suffixe à deux libellés, autre organisation' => ['crm@appli-fictive.co.uk', 'prospect-fictif.co.uk', false],
    'accents, écrits ou en punycode' => ['crm@bücher-fictif.fr', 'xn--bcher-fictif-dlb.fr', true],
    'nom qui finit pareil sans être un sous-domaine' => ['crm@appli-fictive.fr', 'mon-appli-fictive.fr', false],
    'autre domaine' => ['crm@appli-fictive.fr', 'prospect-fictif.fr', false],
    'expéditeur vide : rien à comparer' => ['', 'prospect-fictif.fr', false],
]);
