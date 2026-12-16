<?php

use App\Crm\Campagnes\Segments;
use App\Crm\Collecte\OppositionParCanal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/*
 * V2-49 — segments de contacts : critère « canal disponible », canal SMS préparé (aucun envoi, aucun compte SMS),
 * jamais un opposé dans un segment de contact. Données fictives.
 */
uses(TestCase::class, RefreshDatabase::class);

beforeEach(fn () => config()->set('crm.provenance_tiers.cle_empreinte_telephone', str_repeat('k', 32)));

function sgcEspace(): array
{
    $ws = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $ws, 'name' => 'Sgc', 'slug' => 'sgc-' . substr($ws, 0, 8), 'created_at' => now(), 'updated_at' => now()]);
    $site = (string) Str::uuid();
    DB::table('collecte_sites')->insert(['id' => $site, 'workspace_id' => $ws, 'domaine' => 's-' . substr($site, 0, 8) . '.exemple.test']);

    return [$ws, $site];
}

function sgcFiche(string $ws, string $site, array $plus = []): string
{
    $id = (string) Str::uuid();
    DB::table('commerciaux_collectes')->insert($plus + ['id' => $id, 'workspace_id' => $ws, 'site_id' => $site, 'url' => 'https://exemple.test/a/' . Str::lower(Str::random(8)), 'moteur' => 'http']);

    return $id;
}

test('critère « canal disponible » : email, sms et appel sont admis', function () {
    foreach (['email', 'sms', 'appel'] as $canal) {
        expect(Segments::canalCritere($canal))->toBe($canal);
    }
});

test('critère hors liste : refusé en 422', function (mixed $valeur) {
    try {
        Segments::canalCritere($valeur);
        $this->fail('un canal hors liste doit être refusé');
    } catch (ValidationException $e) {
        expect($e->status)->toBe(422)->and($e->errors())->toHaveKey('canal');
    }
})->with(['fax', '', 'EMAIL', null, [['email']], 'whatsapp']);

test('sms est préparé pour plus tard : accepté comme critère, jamais comme action d\'envoi', function () {
    expect(Segments::canalPrepare('sms'))->toBeTrue()
        ->and(Segments::canalPrepare('email'))->toBeFalse()
        ->and(Segments::canalPrepare('appel'))->toBeFalse();
    // aucune action d'envoi n'existe dans ce fichier
    $source = (string) file_get_contents(base_path('app/Crm/Campagnes/Segments.php'));
    expect($source)->not->toMatch('/function\s+(envoyer|envoi|expedier)/i');
});

test('segment de contact : une fiche opposée ou effacée est refusée, quel que soit le canal', function () {
    [$ws, $site] = sgcEspace();
    $ok = sgcFiche($ws, $site, ['telephone' => '+33612345601']);
    $opposee = sgcFiche($ws, $site, ['telephone' => '+33612345602', 'oppose_le' => now()]);

    expect(Segments::contactsEligibles($ws, 'appel', [$ok, $opposee]))->toBe([$ok]);
    expect(fn () => Segments::refuserSiOpposes($ws, 'appel', [$ok, $opposee]))->toThrow(ValidationException::class);
});

test('segment de contact : un canal opposé sur la fiche exclut cette fiche pour ce canal seulement', function () {
    [$ws, $site] = sgcEspace();
    $id = sgcFiche($ws, $site, ['telephone' => '+33612345603']);
    (new OppositionParCanal)->enregistrer($ws, $id, 'sms', 'demande_personne');

    expect(Segments::contactsEligibles($ws, 'sms', [$id]))->toBe([])
        ->and(Segments::contactsEligibles($ws, 'appel', [$id]))->toBe([$id]);
});

test('canaux_disponibles périmé : une opposition arrivée ailleurs (registre) exclut quand même', function () {
    [$ws, $site] = sgcEspace();
    $id = sgcFiche($ws, $site, ['telephone' => '+33612345604']);
    expect((string) DB::table('commerciaux_collectes')->where('id', $id)->value('canaux_disponibles'))->toContain('sms');

    // le numéro est opposé au registre APRÈS le calcul de la liste dérivée : la fiche n'a pas bougé
    (new OppositionParCanal)->inscrireTelephone($ws, '+33612345604', 'opposition', 'test');

    expect(Segments::contactsEligibles($ws, 'sms', [$id]))->toBe([])
        ->and(Segments::contactsEligibles($ws, 'appel', [$id]))->toBe([]);
});

test('canal non disponible sur la fiche : exclue du segment (pas de téléphone, pas d\'appel)', function () {
    [$ws, $site] = sgcEspace();
    $sansTel = sgcFiche($ws, $site);

    expect(Segments::contactsEligibles($ws, 'appel', [$sansTel]))->toBe([]);
});

test('fiche d\'un autre espace ou inconnue : jamais dans le segment', function () {
    [$ws, $site] = sgcEspace();
    [$autre, $siteAutre] = sgcEspace();
    $etrangere = sgcFiche($autre, $siteAutre, ['telephone' => '+33612345605']);

    expect(Segments::contactsEligibles($ws, 'appel', [$etrangere, (string) Str::uuid()]))->toBe([]);
});

test('refuserSiOpposes laisse passer un segment propre et ne supprime rien', function () {
    [$ws, $site] = sgcEspace();
    $id = sgcFiche($ws, $site, ['telephone' => '+33612345606']);
    $avant = DB::table('commerciaux_collectes')->count();

    Segments::refuserSiOpposes($ws, 'sms', [$id]);

    expect(DB::table('commerciaux_collectes')->count())->toBe($avant);
});
