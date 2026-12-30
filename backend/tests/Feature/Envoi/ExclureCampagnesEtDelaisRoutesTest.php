<?php

use App\Support\ListeSuppression;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\Envoi\Routes\BaseRoutesEnvoi;
use Tests\Support\ContratOpenApiEnvoi;
use Tests\Support\EntreprisesOrdinaires;

/*
 * « Exclure aussi ceux qui ont reçu » (étape 1 de l'assistant) et réglage à l'écran des deux délais. Données fictives. Aucun envoi.
 */
uses(BaseRoutesEnvoi::class)->group('envoi');

test('étape 1 : les campagnes exclues sont enregistrées et relues ; une campagne inconnue ou d\'un autre espace est refusée', function () {
    $ws = $this->espace(true);
    $autre = $this->espace(true);
    $owner = $this->compte($ws, 'owner');
    $creer = fn (string $espace): string => tap((string) Str::uuid(), fn (string $id) => DB::table('envoi_campagnes')->insert([
        'id' => $id, 'workspace_id' => $espace, 'nom' => 'Passée ' . Str::random(6), 'cible' => json_encode(['type' => 'liste', 'reference' => '0', 'libelle' => 'x']), 'saisie' => '{}', 'nb_etapes' => 1, 'cree_par' => 'test',
    ]));
    [$ici, $ailleurs] = [$creer($ws->id), $creer($autre->id)];
    $id = $this->actingAs($owner)->postJson('/api/v1/envoi/brouillons', ['nom' => 'Neuve'])->assertCreated()->json('id');
    $put = fn (mixed $v, int $version) => $this->actingAs($owner)->putJson("/api/v1/envoi/brouillons/{$id}/etapes/1", ['exclure_campagnes' => $v], ['If-Match' => (string) $version]);

    foreach ([[$ailleurs], [(string) Str::uuid()], ['pas-un-numero'], $ici, array_fill(0, 21, $ici)] as $refusee) {
        $put($refusee, 1)->assertStatus(422);
    }
    $r = $put([$ici, $ici], 1)->assertOk();
    expect($r->json('contenu.exclure_campagnes'))->toBe([$ici])
        ->and(ContratOpenApiEnvoi::ecarts('creation.yaml', 'Brouillon', $r->json()))->toBe([])
        ->and(json_decode((string) DB::table('envoi_campagnes')->where('id', $id)->value('saisie'), true)['exclure_campagnes'])->toBe([$ici]);
    expect($put([], (int) $r->json('version'))->assertOk()->json('contenu'))->not->toHaveKey('exclure_campagnes');
});

test('délais : réglables de 0 à 365 jours par le responsable de l\'espace, appliqués tels quels, inscrits au journal', function () {
    $ws = $this->espace(true);
    $owner = $this->compte($ws, 'owner');
    $put = fn (array $corps, $qui = null) => $this->actingAs($qui ?? $owner)->putJson('/api/v1/envoi/reglages/delais', $corps);
    // Un ancien délai relevé à 120 jours ne doit plus l'emporter sur le choix fait ici.
    DB::table('envoi_reglages')->insert(['workspace_id' => $ws->id, 'cle' => 'regles.delai_recontact_jours', 'valeur' => '120', 'auteur' => 'banc']);

    foreach ([['delai_entreprise_jours' => -1, 'delai_personne_jours' => 1], ['delai_entreprise_jours' => 1, 'delai_personne_jours' => 366], ['delai_entreprise_jours' => '30', 'delai_personne_jours' => 1], ['delai_entreprise_jours' => 30]] as $faux) {
        $put($faux)->assertStatus(422);
    }
    $r = $put(['delai_entreprise_jours' => 0, 'delai_personne_jours' => 30])->assertOk();
    expect([$r->json('delai_entreprise_jours'), $r->json('delai_recontact_jours')])->toBe([0, 30])
        ->and(ContratOpenApiEnvoi::ecarts('conformite.yaml', 'Regles', $r->json()))->toBe([])
        ->and($this->actingAs($owner)->getJson('/api/v1/envoi/reglages/regles')->json('delai_recontact_jours'))->toBe(30);
    $trace = DB::table('business_events')->where('action', 'envoi.regles.delais')->get();
    expect($trace)->toHaveCount(1)->and($trace[0]->actor_user_id)->toBe((string) $owner->id)
        ->and(json_decode((string) $trace[0]->context, true))->toEqual(['avant' => ['entreprise' => 90, 'personne' => 120], 'apres' => ['entreprise' => 0, 'personne' => 30]]);

    $put(['delai_entreprise_jours' => 1, 'delai_personne_jours' => 1], $this->compte($ws, 'operator'))->assertStatus(403);
});

test('délais : sans trace possible au journal, rien n\'est changé et l\'échec est dit', function () {
    $ws = $this->espace(true);
    $owner = $this->compte($ws, 'owner');
    DB::statement("ALTER TABLE business_events ADD CONSTRAINT zz_panne CHECK (action <> 'envoi.regles.delais') NOT VALID");

    $this->actingAs($owner)->putJson('/api/v1/envoi/reglages/delais', ['delai_entreprise_jours' => 5, 'delai_personne_jours' => 5])->assertStatus(503);

    expect(DB::table('envoi_reglages')->where('workspace_id', $ws->id)->where('valeur', '5')->count())->toBe(0);
});

test('« voir 20 exemples » : retenus et écartés par motif, calculés à la demande, adresses masquées sans le droit, rien d\'enregistré', function () {
    $ws = $this->espace(true);
    $owner = $this->compte($ws, 'owner');
    $liste = (int) DB::table('listes_manuelles')->insertGetId(['workspace_id' => $ws->id, 'nom' => 'Liste fictive']);
    $fiche = function (string $nom, array $contact = []) use ($ws, $liste): void {
        $e = (int) DB::table('companies')->insertGetId(EntreprisesOrdinaires::fiche($ws->id, ['workspace_id' => $ws->id, 'denomination' => $nom, 'discovery_source' => 'insee']));
        DB::table('contacts')->insert($contact + ['workspace_id' => $ws->id, 'company_id' => $e, 'first_name' => 'Alix', 'last_name' => 'Fictif', 'email' => 'alix.' . $e . '@societe.example.test', 'email_status' => 'valid']);
        DB::table('listes_manuelles_membres')->insert(['workspace_id' => $ws->id, 'liste_id' => $liste, 'company_id' => $e, 'origine' => 'coche']);
    };
    foreach (range(1, 22) as $n) {
        $fiche('Retenue ' . $n);
    }
    $fiche('Sans adresse', ['email' => null]);
    $fiche('Opposée', ['email' => 'zz.opposee@societe.example.test']);
    ListeSuppression::inscrire('zz.opposee@societe.example.test', 'complaint', 'test');
    $cible = ['type' => 'liste', 'reference' => (string) $liste];
    $b = $this->actingAs($owner)->postJson('/api/v1/envoi/brouillons', ['nom' => 'Neuve'])->assertCreated()->json('id');
    $this->actingAs($owner)->putJson("/api/v1/envoi/brouillons/{$b}/etapes/1", ['cible' => $cible], ['If-Match' => '1'])->assertOk();
    $lire = fn (string $motif) => $this->actingAs($owner)->postJson("/api/v1/envoi/brouillons/{$b}/cible/exemples", $cible + ['motif' => $motif]);
    $avant = DB::table('envoi_inscriptions')->count();

    $retenus = $lire('retenus')->assertOk();
    expect($retenus->json('data'))->toHaveCount(20)->and($retenus->json('data.0'))->toHaveKeys(['entreprise', 'personne', 'adresse'])
        ->and($retenus->json('data.0.personne'))->toBe('Alix Fictif')->and($retenus->json('data.0.adresse'))->toStartWith('alix.');
    expect(array_column($lire('sans_contact')->assertOk()->json('data'), 'entreprise'))->toBe(['Sans adresse']);
    // Une personne opposée : la fiche est nommée, jamais son adresse, même pour qui a le droit aux coordonnées.
    expect($lire('opposition')->assertOk()->json('data'))->toHaveCount(1)->and($lire('opposition')->json('data.0.entreprise'))->toBe('Opposée')
        ->and($lire('opposition')->json('data.0.adresse'))->toBeNull();
    expect($lire('presse')->assertOk()->json('data'))->toBe([]);
    // Un autre espace ne lit rien de ce brouillon.
    $ailleurs = $this->compte($this->espace(true), 'owner');
    $this->actingAs($ailleurs)->postJson("/api/v1/envoi/brouillons/{$b}/cible/exemples", $cible + ['motif' => 'retenus'])->assertNotFound();
    $lire('n\'importe quoi')->assertStatus(422);
    expect(DB::table('envoi_inscriptions')->count())->toBe($avant);

    // Sans le droit aux coordonnées : l'adresse est masquée.
    setPermissionsTeamId($ws->id);
    DB::table('role_has_permissions')->whereIn('permission_id', DB::table('permissions')->where('name', 'contacts.view_pii')->pluck('id'))->delete();
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    expect($lire('retenus')->assertOk()->json('data.0.adresse'))->toStartWith('a***@');
});
