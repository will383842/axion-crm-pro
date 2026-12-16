<?php

use App\Crm\Collecte\OppositionParCanal;
use App\Envoi\Conformite\RegistreOppositionManuel;
use App\Support\ListeSuppression;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
 * V2-47 / V2-11 — opposition par canal (e-mail, SMS, appel) contrôlée à l'ingestion d'un commercial collecté.
 * Une opposition ne supprime rien. Adresses et numéros fictifs.
 */
uses(TestCase::class, RefreshDatabase::class);

function opcEspace(): array
{
    $ws = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $ws, 'name' => 'Opc', 'slug' => 'opc-' . substr($ws, 0, 8), 'created_at' => now(), 'updated_at' => now()]);
    $site = (string) Str::uuid();
    DB::table('collecte_sites')->insert(['id' => $site, 'workspace_id' => $ws, 'domaine' => 's-' . substr($site, 0, 8) . '.exemple.test']);

    return [$ws, $site];
}

function opcCommercial(string $ws, string $site, array $plus = []): string
{
    $id = (string) Str::uuid();
    DB::table('commerciaux_collectes')->insert($plus + ['id' => $id, 'workspace_id' => $ws, 'site_id' => $site, 'url' => 'https://exemple.test/a/' . Str::lower(Str::random(8)), 'moteur' => 'http']);

    return $id;
}

function opcCanaux(string $id): string
{
    return (string) DB::table('commerciaux_collectes')->where('id', $id)->value('canaux_disponibles');
}

test('sans aucune opposition rien n\'est refusé', function () {
    [$ws] = opcEspace();
    expect((new OppositionParCanal)->canauxOpposes($ws, 'a@societe.exemple.test', '+33612345690'))->toBe([]);
});

test('un numéro au registre telephone ferme appel ET sms, jamais l\'e-mail', function () {
    [$ws] = opcEspace();
    $o = new OppositionParCanal;
    $o->inscrireTelephone($ws, '+33612345691', 'opposition au démarchage téléphonique', 'test');
    expect($o->canauxOpposes($ws, 'a@societe.exemple.test', '+33612345691'))->toBe(['appel', 'sms'])
        ->and($o->canauxOpposes($ws, 'a@societe.exemple.test', '+33612345692'))->toBe([]);
    $ligne = DB::table('envoi_oppositions_registre')->where('workspace_id', $ws)->where('portee', 'telephone')->first();
    expect($ligne->valeur)->toBeNull()->and($ligne->valeur_chiffree)->not->toContain('+3361234569');
    // idempotent
    $o->inscrireTelephone($ws, '+33612345691', 'encore', 'test');
    expect(DB::table('envoi_oppositions_registre')->where('workspace_id', $ws)->where('portee', 'telephone')->count())->toBe(1);
});

test('un numéro mal formé est refusé avec un message français', function () {
    [$ws] = opcEspace();
    expect(fn () => (new OppositionParCanal)->inscrireTelephone($ws, '06 12 34', 'm', 'test'))->toThrow(InvalidArgumentException::class, 'Numéro');
});

test('une adresse ou un domaine au registre ferme le canal e-mail seulement', function () {
    [$ws] = opcEspace();
    $o = new OppositionParCanal;
    (new RegistreOppositionManuel)->inscrire($ws, 'adresse', 'b@societe.exemple.test', 'opposition', 'test');
    (new RegistreOppositionManuel)->inscrire($ws, 'domaine', 'ferme.exemple.test', 'opposition', 'test');
    expect($o->canauxOpposes($ws, 'b@societe.exemple.test', '+33612345693'))->toBe(['email'])
        ->and($o->canauxOpposes($ws, 'x@ferme.exemple.test', null))->toBe(['email'])
        ->and($o->canauxOpposes($ws, 'c@societe.exemple.test', null))->toBe([]);
});

test('une adresse déjà en liste de suppression est opposée', function () {
    [$ws] = opcEspace();
    ListeSuppression::inscrire('d@societe.exemple.test', ListeSuppression::MANUEL, 'test');
    expect((new OppositionParCanal)->canauxOpposes($ws, 'd@societe.exemple.test', null))->toBe(['email']);
});

test('ingestion : les canaux opposés sont enregistrés, retirés de canaux_disponibles, rien n\'est supprimé', function () {
    [$ws, $site] = opcEspace();
    $o = new OppositionParCanal;
    $o->inscrireTelephone($ws, '+33612345694', 'm', 'test');
    $id = opcCommercial($ws, $site, ['telephone' => '+33612345694', 'email_empreinte' => hash('sha256', 'e@societe.exemple.test')]);
    expect(opcCanaux($id))->toBe('{appel,email,sms}');
    $poses = $o->appliquerALIngestion($ws, $id, 'e@societe.exemple.test', '+33612345694');
    expect($poses)->toBe(['appel', 'sms'])
        ->and(opcCanaux($id))->toBe('{email}')
        ->and(DB::table('commerciaux_collectes')->where('id', $id)->value('telephone'))->toBe('+33612345694')
        ->and(DB::table('commerciaux_collectes_oppositions_canaux')->where('commercial_id', $id)->count())->toBe(2);
    // rejeu : aucune ligne de plus
    expect($o->appliquerALIngestion($ws, $id, 'e@societe.exemple.test', '+33612345694'))->toBe(['appel', 'sms'])
        ->and(DB::table('commerciaux_collectes_oppositions_canaux')->where('commercial_id', $id)->count())->toBe(2);
});

test('une opposition déjà posée sur la fiche reste vraie même sans registre', function () {
    [$ws, $site] = opcEspace();
    $o = new OppositionParCanal;
    $id = opcCommercial($ws, $site, ['telephone' => '+33612345695']);
    $o->enregistrer($ws, $id, 'sms', 'demande_personne');
    expect($o->canauxOpposes($ws, null, '+33612345695', $id))->toBe(['sms'])
        ->and(opcCanaux($id))->toBe('{appel}');
    expect(fn () => $o->enregistrer($ws, $id, 'fax', 'x'))->toThrow(InvalidArgumentException::class);
});

test('cloisonnement : l\'opposition d\'un espace ne touche pas l\'autre', function () {
    [$wsA] = opcEspace();
    [$wsB] = opcEspace();
    (new OppositionParCanal)->inscrireTelephone($wsA, '+33612345696', 'm', 'test');
    expect((new OppositionParCanal)->canauxOpposes($wsB, null, '+33612345696'))->toBe([]);
});

test('une fiche opposée ou effacée n\'a aucun canal et reste fermée à l\'ingestion', function () {
    [$ws, $site] = opcEspace();
    $o = new OppositionParCanal;
    $oppose = opcCommercial($ws, $site, ['telephone' => '+33612345697', 'email_empreinte' => hash('sha256', 'f@societe.exemple.test')]);
    expect(opcCanaux($oppose))->toBe('{appel,email,sms}');
    DB::table('commerciaux_collectes')->where('id', $oppose)->update(['oppose_le' => now()]);
    expect(opcCanaux($oppose))->toBe('{}')
        ->and($o->canauxOpposes($ws, null, null, $oppose))->toBe(['appel', 'email', 'sms']);

    $efface = opcCommercial($ws, $site, ['telephone' => '+33612345698']);
    DB::table('commerciaux_collectes')->where('id', $efface)->update(['efface_le' => now(), 'telephone' => null]);
    expect($o->canauxOpposes($ws, null, null, $efface))->toBe(['appel', 'email', 'sms']);
    // une opposition par canal sur une fiche effacée ne casse pas la garde d'effacement
    $o->enregistrer($ws, $efface, 'sms', 'demande_personne');
    expect(DB::table('commerciaux_collectes_oppositions_canaux')->where('commercial_id', $efface)->count())->toBe(1);

    // un numéro déjà opposé (registre d'empreintes) ferme appel et sms même sur une nouvelle fiche
    expect($o->canauxOpposes($ws, null, '+33612345697'))->toBe(['appel', 'sms']);
});
