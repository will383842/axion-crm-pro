<?php

namespace Tests\Feature\Envoi;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\Envoi\Routes\BaseRoutesEnvoi;
use Tests\Support\OriginesJeu;

/**
 * V2-36e — un brouillon adressé au réseau (apporteurs, tout le monde) garde son public, ses critères et son texte. Il ne porte
 * AUCUNE cible de prospection : il reste un brouillon, rien ne peut partir aux contacts du CRM.
 */
uses(BaseRoutesEnvoi::class)->group('envoi');

beforeEach(function () {
    $this->ws = $this->espace(true);
    $this->owner = $this->compte($this->ws, 'owner');
    DB::table('companies')->insert(['workspace_id' => $this->ws->id, 'siren' => '600000002', 'denomination' => 'Société fictive', 'email_generic' => 'propre@apr.example.test']);
});

/** @param array<string, mixed> $corps */
function aprEtape(array $corps, ?string $id = null)
{
    $test = test();
    if ($id === null) {
        $r = $test->actingAs($test->owner)->postJson('/api/v1/envoi/brouillons', ['nom' => 'Réseau'])->assertCreated();
        $id = $r->json('id');
    }
    $version = $test->actingAs($test->owner)->getJson("/api/v1/envoi/brouillons/{$id}")->assertOk()->json('version');

    return $test->actingAs($test->owner)->putJson("/api/v1/envoi/brouillons/{$id}/etapes/1", $corps, ['If-Match' => (string) $version]);
}

test('public « apporteurs » : gardé dans le brouillon, sans cible de prospection, non validable ici', function (string $public) {
    Queue::fake();
    $reseau = ['public' => $public, 'criteres' => ['etat_contrat' => ['actif']], 'periode' => null, 'texte' => 'Des nouvelles.'];
    $id = aprEtape(['cible' => ['type' => 'tous', 'reference' => 'tous']])->assertOk()->json('id');
    $r = aprEtape(['reseau' => $reseau], $id)->assertOk();

    expect($r->json('contenu.reseau'))->toBe($reseau)
        ->and($r->json('contenu.cible'))->toBeNull()
        ->and($r->json('statut'))->toBe('brouillon');
    // La colonne ne désigne plus personne : « tous les contacts » choisi avant ne doit pas survivre.
    $cible = json_decode((string) DB::table('envoi_campagnes')->where('id', $id)->value('cible'), true);
    expect($cible['type'])->toBe('liste')->and($cible['reference'])->toBe('0');

    $controle = collect($this->actingAs($this->owner)->getJson("/api/v1/envoi/brouillons/{$id}/controles")->assertOk()->json('controles'))->firstWhere('code', 'cible_non_vide');
    expect($controle['etat'])->toBe('bloquant')->and($controle['detail'])->toContain('réseau');
    $this->actingAs($this->owner)->postJson("/api/v1/envoi/brouillons/{$id}/validation/code")->assertStatus(422);
    expect(DB::table('envoi_inscriptions')->count())->toBe(0);
    Queue::assertNothingPushed();
})->with(['apporteurs', 'tout_le_monde']);

test('revenir aux contacts retire le public réseau', function () {
    $id = aprEtape(['reseau' => ['public' => 'apporteurs', 'criteres' => [], 'periode' => null, 'texte' => '']])->assertOk()->json('id');
    $r = aprEtape(['cible' => ['type' => 'tous', 'reference' => 'tous']], $id)->assertOk();

    expect($r->json('contenu.reseau'))->toBeNull()->and($r->json('contenu.cible.type'))->toBe('tous');
});

// R1-H : le brouillon garde l'objet ; un brouillon d'avant l'objet se lit et se complète.
test('ancien_brouillon_sans_objet_lisible : relu tel quel, puis complété par un objet', function () {
    $ancien = ['public' => 'apporteurs', 'criteres' => ['etat_contrat' => ['actif']], 'periode' => null, 'texte' => 'Des nouvelles.'];
    $id = aprEtape(['reseau' => $ancien])->assertOk()->json('id');
    expect($this->actingAs($this->owner)->getJson("/api/v1/envoi/brouillons/{$id}")->assertOk()->json('contenu.reseau'))->toBe($ancien);

    aprEtape(['reseau' => $ancien + ['objet' => 'Le réseau en mars']], $id)->assertOk();
    expect($this->actingAs($this->owner)->getJson("/api/v1/envoi/brouillons/{$id}")->assertOk()->json('contenu.reseau.objet'))->toBe('Le réseau en mars');
});

test('public réseau mal formé ou critère inconnu : 422', function (mixed $reseau) {
    aprEtape(['reseau' => $reseau])->assertStatus(422);
})->with([
    'texte libre' => ['apporteurs'],
    'public inconnu' => [['public' => 'contacts', 'criteres' => [], 'periode' => null, 'texte' => '']],
    'usage de l’espace' => [['public' => 'apporteurs', 'criteres' => ['derniere_connexion' => ['min' => 1]], 'periode' => null, 'texte' => '']],
    'clé en trop' => [['public' => 'apporteurs', 'criteres' => [], 'periode' => null, 'texte' => '', 'flux' => 'prospection']],
    'objet trop long' => [['public' => 'apporteurs', 'criteres' => [], 'periode' => null, 'texte' => '', 'objet' => str_repeat('a', 301)]],
]);

/*
 * Relecture du 23/12 — règle générale : la cible validée est toujours exactement celle affichée.
 * « Affichée » = `contenu.cible` rendu à l'écran ; « validée » = les colonnes `cible` et `filtre_origine*`, seules lues à l'envoi.
 */

/** Boîte active : sans elle, la validation serait refusée pour une autre raison que la cible. */
function aprBoitePrete(string $id): void
{
    $boite = (string) Str::uuid();
    DB::table('envoi_boites')->insert(['id' => $boite, 'workspace_id' => test()->ws->id, 'adresse' => 'boite@exemple.test', 'hote' => 'smtp.exemple.test', 'port' => 587, 'identifiants_chiffres' => 'x', 'limite_jour' => 20]);
    $test = test()->actingAs(test()->owner);
    $version = $test->getJson("/api/v1/envoi/brouillons/{$id}")->json('version');
    $test->putJson("/api/v1/envoi/brouillons/{$id}/etapes/3", ['boites' => [$boite], 'plafond_jour' => 10], ['If-Match' => (string) $version])->assertOk();
}

/**
 * Ce que l'écran a envoyé, ce que le serveur rend et les colonnes disent la même chose ; aucune cible = « liste 0 », sans filtre, et
 * validation refusée.
 *
 * @param  array<string, mixed>|null  $choisie
 */
function aprAfficheeEgaleValidee(string $id, ?array $choisie): void
{
    $affichee = test()->actingAs(test()->owner)->getJson("/api/v1/envoi/brouillons/{$id}")->assertOk()->json('contenu.cible');
    expect([$affichee['type'] ?? null, $affichee['origine'] ?? null])->toBe([$choisie['type'] ?? null, $choisie['origine'] ?? null]);
    $c = DB::table('envoi_campagnes')->where('id', $id)->first();
    $colonne = json_decode((string) $c->cible, true);
    $filtre = $c->filtre_origine === null ? null : json_decode((string) $c->filtre_origine, true);
    if ($affichee === null) {
        expect([$colonne['type'], $colonne['reference'], $filtre, $c->filtre_origine_contenu])->toBe(['liste', '0', null, null]);
        test()->postJson("/api/v1/envoi/brouillons/{$id}/validation/code")->assertStatus(422)->assertJsonPath('error', 'controles_bloquants');
        expect(DB::table('envoi_campagnes')->where('id', $id)->value('statut'))->toBe('brouillon');
    } else {
        expect([$colonne['type'], $colonne['reference'], $filtre])->toBe([$affichee['type'], $affichee['reference'], $affichee['origine']]);
    }
}

test('cible validée = cible affichée, après chaque changement de public', function (array $corps) {
    config(['envoi.cles_codes_campagne' => ['1' => 'cle-de-test-seulement-0123456789abcdef'], 'envoi.cle_codes_campagne_version' => 1]);
    OriginesJeu::allumer();
    OriginesJeu::ouvrir($this->ws->id);
    $id = aprEtape($corps[0])->assertOk()->json('id');
    aprBoitePrete($id);
    foreach (array_slice($corps, 1) as $c) {
        aprEtape($c, $id)->assertOk();
        aprAfficheeEgaleValidee($id, $c['cible'] ?? null);
    }
})->with(function () {
    $tous = ['cible' => ['type' => 'tous', 'reference' => 'tous']];
    $filtree = ['cible' => ['type' => 'tous', 'reference' => 'tous', 'origine' => ['reseaux' => ['linkedin']]]];
    $reseau = ['reseau' => ['public' => 'apporteurs', 'criteres' => [], 'periode' => null, 'texte' => '']];
    $vide = ['nom' => 'Campagne', 'reseau' => null];

    return [
        'relecteur 1 : « tous » puis « un segment » sans rien choisir' => [[$tous, $vide]],
        'relecteur 1, nom effacé : l’étape n’est pas refusée en bloc' => [[$tous, ['nom' => '', 'reseau' => null]]],
        'critère ajouté puis retiré avant l’enregistrement' => [[$tous, $vide, $vide]],
        'filtre posé, puis plus de cible' => [[$filtree, $vide]],
        'réseau, puis plus rien' => [[$tous, $reseau, $vide]],
        'relecteur 2 : filtre, réseau, puis la même cible refiltrée' => [[$filtree, $reseau, $filtree]],
        'filtre, vide, puis la cible sans filtre' => [[$filtree, $vide, $tous]],
        'cible et réseau nul ensemble : la cible gagne' => [[$reseau, $tous + $vide]],
    ];
});

test('une cible gardée dans la saisie mais absente de la colonne n’est ni affichée ni validable', function () {
    $id = aprEtape(['cible' => ['type' => 'tous', 'reference' => 'tous']])->assertOk()->json('id');
    aprBoitePrete($id);
    // Forme produite par « Dupliquer » sans garder les destinataires : la saisie est copiée, pas la colonne.
    $copie = $this->actingAs($this->owner)->postJson("/api/v1/envoi/campagnes/{$id}/dupliquer", ['nom' => 'Copie', 'garder_cible' => false, 'garder_messages' => true])->assertCreated()->json('id');

    expect($this->getJson("/api/v1/envoi/brouillons/{$copie}")->assertOk()->json('contenu.cible'))->toBeNull();
    $etats = array_column($this->getJson("/api/v1/envoi/brouillons/{$copie}/controles")->assertOk()->json('controles'), 'etat', 'code');
    expect($etats['cible_non_vide'])->toBe('bloquant');
});

test('passer au réseau efface les filtres d’origine des deux colonnes', function () {
    OriginesJeu::allumer();
    OriginesJeu::ouvrir($this->ws->id);
    $id = aprEtape(['cible' => ['type' => 'tous', 'reference' => 'tous', 'origine' => ['reseaux' => ['linkedin'], 'mots' => ['mot-a']]]])->assertOk()->json('id');
    expect(DB::table('envoi_campagnes')->where('id', $id)->value('filtre_origine_contenu'))->not->toBeNull();
    aprEtape(['reseau' => ['public' => 'apporteurs', 'criteres' => [], 'periode' => null, 'texte' => '']], $id)->assertOk();

    $c = DB::table('envoi_campagnes')->where('id', $id)->first();
    expect($c->filtre_origine)->toBeNull()->and($c->filtre_origine_contenu)->toBeNull();
});
