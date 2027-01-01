<?php

namespace Tests\Feature\Envoi;

use App\Envoi\Campagnes\DepotModeles;
use App\Envoi\Creation\AssistantCreation;
use App\Envoi\Liens\LectureLiens;
use App\Envoi\Message\VariablesMessage;
use App\Envoi\Reglages\DepotReglages;
use App\Envoi\Sequence\Sequenceur;
use App\Models\Workspace;
use App\ProspectionLinkedIn\TextePret;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\Feature\Envoi\Routes\BaseRoutesEnvoi;
use Tests\Support\BancCampagne;
use Tests\Support\ContratOpenApiEnvoi;

/**
 * Recette U1 : une seule syntaxe de champ, `{{nom|repli}}`, des boutons de l'écran au message reçu. Données fictives, faux serveur, aucun envoi.
 */
uses(BaseRoutesEnvoi::class)->group('envoi');

const U1 = '/api/v1/envoi';

function u1Ecran(): array
{
    return json_decode((string) file_get_contents(base_path('tests/fixtures/envoi/champs-ecran.json')), true, 512, JSON_THROW_ON_ERROR);
}

function u1Texte(string $brut): string
{
    return quoted_printable_decode(explode("\r\n\r\n", $brut, 2)[1]);
}

beforeEach(function () {
    config([
        'envoi.cle_empreinte' => 'cle-de-test-u1', 'envoi.cle_desinscription' => str_repeat('k', 40), 'envoi.desinscription_hote' => 'app',
        'envoi.desinscription_hotes' => ['app' => 'https://app.example.test', 'api' => 'https://api.example.test'], 'envoi.plafond_jour' => 20,
    ]);
    $this->banc = BancCampagne::espace();
    $this->proprio = $this->compte(Workspace::findOrFail($this->banc->ws), 'owner');
    $this->actingAs($this->proprio);
});

afterEach(fn () => Carbon::setTestNow());

test('bout en bout : le message écrit avec les boutons de l’écran arrive rempli, et l’aperçu montrait le même texte', function () {
    $ecran = u1Ecran()['message'];
    $saisie = ['nom' => $ecran['titre_message']] + $ecran;
    $id = $this->postJson(U1 . '/messages', $saisie)->assertCreated()->assertJsonPath('a_corriger', [])->json('id');
    $this->postJson(U1 . "/messages/{$id}/versions/1/valider")->assertOk()->assertJsonPath('statut', 'valide');

    $modele = $this->banc->campagne(2, 1);
    DB::table('envoi_inscriptions')->where('workspace_id', $this->banc->ws)->update(['statut' => 'arretee', 'motif_arret' => 'essai']);
    $sans = DB::table('contacts')->where('workspace_id', $this->banc->ws)->max('id');
    DB::table('contacts')->where('id', $sans)->update(['first_name' => null]);
    $campagne = $this->banc->campagneSurMemeCible($modele, textes: [$id]);
    $this->banc->lancer($campagne);

    expect($this->banc->tic(BancCampagne::jour('10:00')))->toBe([Sequenceur::ENVOYE => 2])->and($this->banc->injectes)->toHaveCount(2);
    foreach ($this->banc->injectes as $m) {
        $contact = DB::table('contacts')->where('email', $m->destinataire)->first(['id', 'first_name']);
        $apercu = $this->postJson(U1 . '/messages/apercu', ['objet' => $ecran['objet'], 'corps' => $ecran['corps'], 'destinataire_exemple_id' => (string) $contact->id])->assertOk()->json();
        $recu = str_replace("\r\n", "\n", u1Texte($m->corps));
        expect($recu)->toContain($contact->first_name === null ? 'Bonjour Madame, Monsieur,' : 'Bonjour Prenom,')
            ->toContain('Societe banc')->toContain('Equipe Banc')->not->toMatch('/[{}]/')
            ->toContain($apercu['corps'] . "\n\n-- \n");
        // Le pied montré est celui qui part : mentions, bloc d'information, puis la désinscription (le lien est propre à chaque personne).
        [$mentions, $lien] = explode('Se désinscrire : ', (string) $apercu['pied']);
        expect($recu)->toContain($apercu['corps'] . "\n\n-- \n" . $mentions . 'Se désinscrire : https://')->and($lien)->toContain('lien propre à chaque personne');
    }
});

test('le serveur donne à l’écran la liste des champs que l’envoi connaît, et le texte proposé d’office s’enregistre', function () {
    $r = $this->getJson(U1 . '/creation/contexte')->assertOk()->json();
    $attendu = array_map(static fn (array $c): array => ['nom' => $c['champ'], 'libelle' => $c['libelle'], 'insertion' => $c['insertion']], u1Ecran()['champs']);
    expect($r['champs'])->toBe($attendu)->and($r['corps_propose'])->toBe(u1Ecran()['corps_propose'])
        ->and(array_column($r['champs'], 'nom'))->toBe(VariablesMessage::noms())
        ->and(ContratOpenApiEnvoi::ecarts('creation.yaml', 'ChampFusion', $r['champs'][0]))->toBe([]);
    $this->postJson(U1 . '/messages', ['nom' => 'Proposé', 'objet' => 'Objet', 'corps' => $r['corps_propose']])->assertCreated();
});

test('enregistrer, contrôler, voir : un champ mal écrit est refusé et le message dit quoi écrire', function (string $objet, string $corps, string $aide) {
    $saisie = ['nom' => 'Essai', 'objet' => $objet, 'corps' => $corps, 'bloc_information' => true];
    $r = $this->postJson(U1 . '/messages', $saisie)->assertStatus(422)->json();
    expect(implode(' ', $r['details']['contenu']))->toContain($aide)->and(DB::table('envoi_modeles')->where('workspace_id', $this->banc->ws)->count())->toBe(0);
    $c = collect($this->postJson(U1 . '/messages/controler', $saisie)->assertOk()->json('controles'))->firstWhere('code', 'valeurs_repli');
    expect($c['etat'])->toBe('bloquant')->and($c['detail'])->toContain($aide);
    $this->postJson(U1 . '/messages/apercu', $saisie)->assertStatus(422);
})->with([
    'corps' => ['Objet', 'Bonjour {prénom},', 'Écrivez {{prenom|Madame, Monsieur}} à la place.'],
    'objet' => ['Pour {entreprise | vous}', 'Corps', 'Écrivez {{organisation|votre entreprise}} à la place.'],
    'inconnu' => ['Objet', 'Bonjour {{prénom|vous}}', 'Écrivez {{prenom|Madame, Monsieur}} à la place.'],
    'majuscule' => ['Objet', 'Bonjour {{Prenom|vous}}', 'Écrivez {{prenom|Madame, Monsieur}} à la place.'],
    'accolade perdue' => ['Objet', 'Bonjour {{prenom|vous} et {{nom|vous}}', 'Écrivez {{prenom|Madame, Monsieur}} à la place.'],
    'trois accolades' => ['Objet', 'Bonjour {{{prenom|vous}}}', 'Retirez les accolades'],
    'deux barres' => ['Objet', 'Bonjour {{prenom|nom|vous}}', 'Écrivez {{prenom|Madame, Monsieur}} à la place.'],
    'pleine chasse' => ['Objet', 'Bonjour ｛prenom｝', 'Écrivez {{prenom|Madame, Monsieur}} à la place.'],
    'rendez-vous' => ['Objet', 'Voir {lien_rdv}', 'écrivez l’adresse du rendez-vous en entier'],
    'sans repli' => ['Objet', 'Bonjour {{prenom}}', 'sans valeur de repli'],
]);

test('texte enregistré avant la règle : signalé, ni validé ni programmé, jamais réécrit', function () {
    $modele = $this->banc->campagne(1, 1);
    $c = DB::table('envoi_campagnes')->where('id', $modele)->first();
    $id = json_decode($c->saisie, true)['contenu']['sequence'][0]['message_id'];
    DB::table('envoi_modele_versions')->insert(['workspace_id' => $this->banc->ws, 'modele_id' => $id, 'numero' => 2, 'objet' => 'Pour {entreprise}', 'corps' => 'Bonjour {prénom}', 'auteur' => 'avant']);

    $lu = $this->getJson(U1 . "/messages/{$id}")->assertOk()->json();
    expect($lu['a_corriger'])->toHaveCount(2)->and($lu['versions'][1]['corps'])->toBe('Bonjour {prénom}')->and(ContratOpenApiEnvoi::ecarts('creation.yaml', 'MessageTypeEtat', $lu))->toBe([]);
    $this->postJson(U1 . "/messages/{$id}/versions/2/valider")->assertStatus(422);
    $this->postJson(U1 . '/creation/champs', ['cible' => ['type' => 'liste', 'reference' => '1'], 'sequence' => [['etape' => 1, 'message_id' => $id, 'objet_b' => 'B {ville}']]])
        ->assertOk()->assertJsonCount(3, 'a_corriger');

    // Déjà validé avant la règle : l'assistant bloque à l'étape « Vérification ».
    app(DepotModeles::class)->changerStatut($this->banc->ws, $id, 'brouillon');
    app(DepotModeles::class)->changerStatut($this->banc->ws, $id, 'a_relire');
    app(DepotModeles::class)->changerStatut($this->banc->ws, $id, 'valide', 2);
    $controles = app(AssistantCreation::class)->controles($this->banc->ws, $c);
    $champs = collect($controles['controles'])->firstWhere('code', 'champs_a_corriger');
    expect($champs['etat'])->toBe('bloquant')->and($champs['detail'])->toContain('{{prenom|Madame, Monsieur}}')->and(ContratOpenApiEnvoi::ecarts('creation.yaml', 'Controle', $champs))->toBe([])
        ->and(DB::table('envoi_modele_versions')->where('modele_id', $id)->where('numero', 2)->value('corps'))->toBe('Bonjour {prénom}');
});

test('relance d’une campagne déjà lancée avec un champ mal écrit : le premier message part, la relance jamais, et l’écran de la campagne le dit', function () {
    $id = $this->banc->campagne(1, 2);
    // La version figée ne se modifie jamais : le déclencheur est contourné ici, le temps de fabriquer une campagne lancée AVANT la règle.
    DB::statement('SET LOCAL session_replication_role = replica');
    DB::table('envoi_inscriptions')->where('workspace_id', $this->banc->ws)->update(['version_figee' => DB::raw("jsonb_set(version_figee::jsonb, '{etapes,1,corps}', '\"Bonjour {prénom}\"')")]);
    DB::statement('SET LOCAL session_replication_role = origin');
    $this->banc->lancer($id);
    expect($this->banc->tic(BancCampagne::jour('10:00')))->toBe([Sequenceur::ENVOYE => 1])
        ->and($this->banc->tic(BancCampagne::jour('10:00', 3)))->toBe([Sequenceur::REPORTE => 1])
        ->and($this->banc->injectes)->toHaveCount(1);
    $retenu = app(LectureLiens::class)->pour($this->banc->ws, $id)['retenus'][0];
    expect($retenu['etape'])->toBe(2)->and($retenu['motifs'])->toBe([['code' => 'champ_a_corriger', 'hote' => null]])->and($retenu['autorisable'])->toBeFalse();
});

test('identité de l’expéditeur : une accolade est refusée à l’enregistrement', function (string $champ) {
    $corps = ['raison_sociale' => 'ZZ', 'forme' => 'SAS', 'adresse_postale' => '1 rue Fictive', 'signature' => 'Claire', 'lien_desinscription' => true, 'lien_rendez_vous' => null, 'bloc_information' => 'Article 14'];
    $this->putJson(U1 . '/reglages/identite', [$champ => 'Bonjour {prénom}'] + $corps)->assertStatus(422);
    $this->putJson(U1 . '/reglages/identite', $corps)->assertOk();
})->with(['raison_sociale', 'forme', 'adresse_postale', 'signature', 'bloc_information']);

test('message LinkedIn : même syntaxe, repli compris ; une accolade seule est refusée', function () {
    expect(TextePret::composer('Bonjour {{prenom|vous}}', [], false, 'invitation'))->toBe('Bonjour vous')
        ->and(TextePret::composer('Bonjour {{prenom|vous}}', ['prenom' => 'Zoé'], false, 'invitation'))->toBe('Bonjour Zoé');
    foreach (['Bonjour {prénom}', 'Bonjour {{prénom|vous}}', 'Bonjour {{prenom|vous}'] as $gabarit) {
        expect(fn () => TextePret::composer($gabarit, ['prenom' => 'Zoé'], false, 'invitation'))->toThrow(InvalidArgumentException::class);
    }
});

test('l’aperçu d’un message montre la dernière identité d’expéditeur saisie', function () {
    $saisie = ['objet' => 'Objet', 'corps' => 'Bonjour'];
    $this->postJson(U1 . '/messages/apercu', $saisie)->assertOk()->assertJsonPath('de', 'Banc Expediteur');
    app(DepotReglages::class)->enregistrerIdentite($this->banc->ws, [
        'raison_sociale' => 'Societe saisie', 'forme' => 'SAS', 'adresse_postale' => '1 rue de l’Exemple', 'signature' => 'Equipe', 'lien_rendez_vous' => null, 'bloc_information' => 'Information',
    ], 'essai');
    $this->postJson(U1 . '/messages/apercu', $saisie)->assertOk()->assertJsonPath('de', 'Societe saisie');
});

test('identité d’expéditeur incomplète : l’aperçu n’invente aucun pied', function () {
    app(DepotReglages::class)->enregistrerIdentite($this->banc->ws, [
        'raison_sociale' => 'Societe saisie', 'forme' => 'SAS', 'adresse_postale' => '', 'signature' => 'Equipe', 'lien_rendez_vous' => null, 'bloc_information' => '',
    ], 'essai');
    $r = $this->postJson(U1 . '/messages/apercu', ['objet' => 'Objet', 'corps' => 'Bonjour'])->assertOk()->json();
    expect($r)->toHaveKey('pied')->and($r['pied'])->toBeNull();
});

test('le pied de l’aperçu sort du code du départ, jamais d’une copie', function () {
    $src = (string) file_get_contents(base_path('app/Envoi/Creation/ServiceMessagesTypes.php'));
    expect($src)->toContain('ComposeurSequenceMessage::pied(')->toContain('ComposeurMessage::AVANT_LIEN')->toContain('SourceExpeditionDb::champsManquants(')
        ->and($src)->not->toContain('ComposeurMessage::pied(')->not->toContain('Se désinscrire : ');
});
