<?php

/**
 * Recette V3-V4, n2 : le dossier d'accès contient les messages envoyés à la personne et ses réponses, sans rien montrer d'une autre, avec la même
 * retenue que le reste du dossier. Chaque appel passe sous `axion_app`. Données fictives (`.test`), aucun envoi.
 */

use App\Envoi\Chiffrement\CoffreClesPersonnes;
use App\Envoi\Registre\EmpreinteRegistre;
use App\Envoi\Registre\MasquageRegistre;
use App\Models\RgpdRequest;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\BancMicroCrm as Banc;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const DEE_SUJET = 'marie@echanges.test';

beforeEach(function () {
    Storage::fake('local');
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->espace = Banc::espace();
    $this->proprio = Banc::compte($this->espace);
    $this->fiche = Banc::fiche($this->espace);
    $this->marie = Banc::contact($this->espace, $this->fiche, ['first_name' => 'Marie', 'last_name' => 'Exemple', 'email' => DEE_SUJET, 'person_key' => 'cle-marie']);
});

/** Un message parti, au registre, écrit comme le fait le séquenceur. @return array{contenu: string, injection: string} */
function deeEnvoi(object $t, string $texte, ?int $contact, string $adresse = DEE_SUJET, string $origine = 'campagne', ?string $espace = null, ?int $journaliste = null): array
{
    $ws = $espace ?? $t->espace;
    static $n = 0;
    $le = now()->subDays(3)->addSeconds(++$n);

    return WorkspaceContext::run($ws, function () use ($ws, $t, $texte, $contact, $adresse, $origine, $journaliste, $le): array {
        $coffre = app(CoffreClesPersonnes::class);
        [$depart, $contenu, $inscription, $sequence] = array_map(fn (): string => (string) Str::uuid(), range(1, 4));
        $injection = (string) DB::table('envoi_injections_locales')->insertGetId(['workspace_id' => $ws, 'cle_idempotence' => "seq-{$inscription}-1", 'adaptateur' => 'kumo'], 'id_injection');
        $e = EmpreinteRegistre::calculer($ws, $adresse);
        DB::table('envoi_departs')->insert(['id' => $depart, 'workspace_id' => $ws, 'user_id' => $t->proprio->id, 'cle_depart' => "seq-{$inscription}-1", 'empreinte_destinataire' => $e, 'empreinte_message' => hash('sha256', $depart)]);
        DB::table('envoi_contenus_envoyes')->insert(['id' => $contenu, 'workspace_id' => $ws, 'depart_id' => $depart, 'objet_chiffre' => $coffre->chiffrer($ws, $adresse, "Objet {$texte}"), 'texte_chiffre' => $coffre->chiffrer($ws, $adresse, $texte)]);
        DB::table('envoi_registre_envois')->insert(['workspace_id' => $ws, 'depart_id' => $depart, 'empreinte_destinataire' => $e, 'contenu_id' => $contenu, 'origine' => $origine, 'contact_id' => $contact, 'journaliste_id' => $journaliste, 'parti_le' => $le]);
        if ($contact !== null) {
            DB::table('envoi_sequences')->insert(['id' => $sequence, 'workspace_id' => $ws, 'nom' => 'Sequence ZZ']);
            DB::table('envoi_inscriptions')->insert(['id' => $inscription, 'workspace_id' => $ws, 'sequence_id' => $sequence, 'contact_id' => $contact, 'entreprise_id' => $t->fiche, 'empreinte_adresse' => ListeSuppression::empreinte($adresse),
                'repli_generique' => false, 'etape_courante' => 2, 'prochaine_echeance' => now()->addDays(3), 'version_figee' => '{"etapes":[]}', 'statut' => 'arretee', 'motif_arret' => 'test', 'arretee_le' => now()]);
            DB::table('envoi_messages')->insert(['workspace_id' => $ws, 'inscription_id' => $inscription, 'etape' => 1, 'statut' => 'envoye', 'message_id' => "<{$inscription}@zz.test>", 'id_injection' => $injection]);
        }

        return ['contenu' => $contenu, 'injection' => $injection];
    });
}

/** Une réponse relevée, écrite comme `StockerReponse`. */
function deeReponse(object $t, string $texte, string $de = DEE_SUJET, ?string $injection = null, ?int $ficheChoisie = null, string $jusquAu = '2099-01-01'): int
{
    static $uid = 0;
    $uid++;

    return WorkspaceContext::run($t->espace, function () use ($t, $texte, $de, $injection, $ficheChoisie, $jusquAu, $uid): int {
        $evenement = DB::table('envoi_evenements')->insertGetId(['workspace_id' => $t->espace, 'boite' => 'zz', 'uid_validity' => 1, 'uid' => $uid, 'empreinte_message' => hash('sha256', "r{$uid}"), 'classe' => 'reponse_humaine',
            'statut' => $injection === null ? 'a_rattacher' : 'rattache', 'id_injection' => $injection, 'empreinte_expediteur' => ListeSuppression::empreinte($de), 'recu_le' => now()->subDay()]);
        $id = (int) DB::table('envoi_reponses')->insertGetId(['workspace_id' => $t->espace, 'evenement_id' => $evenement, 'objet_chiffre' => Crypt::encryptString("Re: {$texte}"), 'extrait_chiffre' => Crypt::encryptString($texte),
            'expediteur_chiffre' => Crypt::encryptString($de), 'empreinte_expediteur' => ListeSuppression::empreinte($de), 'recue_le' => now()->subDay(), 'conserver_jusqu_au' => $jusquAu]);
        if ($ficheChoisie !== null) {
            DB::table('envoi_reponses_classements')->insert(['workspace_id' => $t->espace, 'reponse_id' => $id, 'geste' => 'fiche', 'classement' => 'question', 'confiance' => 100, 'auteur' => 'humain', 'auteur_id' => $t->proprio->id, 'contact_id' => $ficheChoisie]);
        }

        return $id;
    });
}

/** @param  list<string>  $fiches  @return array<string, mixed> le dossier, ouvert comme la personne */
function deeDossier(object $t, array $fiches = [], string $sujet = DEE_SUJET): array
{
    $id = (int) RgpdRequest::create(['workspace_id' => $t->espace, 'type' => 'access', 'status' => 'pending', 'subject_email' => $sujet, 'requested_at' => now()])->id;
    setPermissionsTeamId($t->espace);
    $jeton = Banc::sousRls(fn () => test()->actingAs($t->proprio)->postJson("/api/v1/rgpd/requests/{$id}/process", $fiches === [] ? [] : ['fiches' => $fiches]))->assertOk()->json('result.token');
    auth()->forgetGuards();
    WorkspaceContext::clear();
    RateLimiter::clear(md5('magic-link127.0.0.1'));

    return Banc::sousRls(fn () => test()->getJson('/api/v1/rgpd/export/' . $jeton))->assertOk()->json();
}

test('ses messages et sa réponse sont dans le dossier, texte compris ; adresses d’autrui et lien masqués ; la lecture est journalisée', function () {
    $m = deeEnvoi($this, "Bonjour Marie, voyez paul@autre.test.\nSe désinscrire : https://app.exemple.test/desinscription/jeton123", $this->marie);
    deeEnvoi($this, 'Second message', $this->marie, strtoupper(DEE_SUJET));
    deeReponse($this, 'Oui, écrivez à paul@autre.test', DEE_SUJET, $m['injection']);

    $d = deeDossier($this);
    expect(array_column($d['messages_envoyes'], 'statut'))->toBe(['ok', 'ok'])
        ->and($d['messages_envoyes'][0])->toHaveKeys(['envoye_le', 'origine', 'objet'])
        ->and($d['messages_envoyes'][0]['texte'])->toContain('Bonjour Marie')->toContain('[adresse d’une autre personne]')->not->toContain('jeton123')
        ->and($d['messages_envoyes'][1]['texte'])->toBe('Second message')
        ->and($d['reponses_recues'])->toHaveCount(1)->and($d['reponses_recues'][0]['texte'])->toBe('Oui, écrivez à [adresse d’une autre personne]')
        ->and($d['echanges_perimetre'])->toBe('espace_courant')->and($d['a_verifier']['elements'])->toBe(0)
        ->and(json_encode($d, JSON_UNESCAPED_UNICODE))->not->toContain('paul@autre.test');
    expect(DB::table('envoi_lectures_contenu')->where('user_id', $this->proprio->id)->where('portee', 'objet_texte')->count())->toBe(2);
});

test('rien d’une autre personne ni d’un autre espace', function () {
    $paul = Banc::contact($this->espace, $this->fiche, ['first_name' => 'Paul', 'last_name' => 'Secret', 'email' => 'paul@echanges.test']);
    $aPaul = deeEnvoi($this, 'Secret écrit à Paul', $paul, 'paul@echanges.test');
    deeReponse($this, 'Secret de Paul', 'paul@echanges.test', $aPaul['injection']);
    $b = Banc::espace();
    deeEnvoi($this, 'Secret de l’autre espace', null, DEE_SUJET, 'campagne', $b);

    $d = deeDossier($this);
    expect($d['messages_envoyes'])->toBe([])->and($d['reponses_recues'])->toBe([])->and($d['a_verifier']['elements'])->toBe(0)->and(json_encode($d))->not->toContain('Secret');
});

test('au doute, retenu et compté : fiche partie à une autre adresse, réponse d’un collègue, réponse rangée ailleurs', function () {
    $parti = Banc::contact($this->espace, $this->fiche, ['first_name' => 'Paul', 'last_name' => 'Secret', 'email' => 'paul@echanges.test']);
    deeEnvoi($this, 'Secret, écrit à Paul quand il avait cette adresse', $parti);
    $m = deeEnvoi($this, 'Pour Marie', $this->marie);
    deeReponse($this, 'Secret, le collègue répond', 'collegue@echanges.test', $m['injection']);
    deeReponse($this, 'Secret, rangée chez Paul', DEE_SUJET, $m['injection'], $parti);

    $d = deeDossier($this);
    expect(array_column($d['messages_envoyes'], 'texte'))->toBe(['Pour Marie'])->and($d['reponses_recues'])->toBe([])
        ->and($d['a_verifier'])->toMatchArray(['fiches' => 0, 'elements' => 3])->and($d['a_verifier']['message'])->toContain('n’ont pas été joints')
        ->and(json_encode($d))->not->toContain('Secret');
});

test('adresse partagée : seuls les échanges de la fiche désignée partent ; sans désignation, aucun', function () {
    $paul = Banc::contact($this->espace, $this->fiche, ['first_name' => 'Paul', 'last_name' => 'Secret', 'email' => DEE_SUJET, 'person_key' => 'cle-marie']);
    $m = deeEnvoi($this, 'Pour Marie', $this->marie);
    $p = deeEnvoi($this, 'Secret pour Paul', $paul);
    deeEnvoi($this, 'Secret sans fiche', null, DEE_SUJET, 'individuel');
    deeReponse($this, 'Réponse de Marie', DEE_SUJET, $m['injection']);
    deeReponse($this, 'Secret, réponse de Paul', DEE_SUJET, $p['injection']);
    deeReponse($this, 'Secret, réponse sans fiche');

    $d = deeDossier($this);
    expect($d['messages_envoyes'])->toBe([])->and($d['reponses_recues'])->toBe([])->and($d['a_verifier']['elements'])->toBe(6);
    expect(DB::table('envoi_lectures_contenu')->count())->toBe(0); // rien n'est déchiffré pour rien

    $d = deeDossier($this, ["contacts:{$this->marie}"]);
    expect(array_column($d['messages_envoyes'], 'texte'))->toBe(['Pour Marie'])->and(array_column($d['reponses_recues'], 'texte'))->toBe(['Réponse de Marie'])
        ->and(json_encode($d))->not->toContain('Secret');
});

test('un journaliste d’un autre nom à la même adresse : son message est retenu', function () {
    $j = fn (string $prenom): int => (int) DB::table('journalists')->insertGetId(['workspace_id' => $this->espace, 'first_name' => $prenom, 'last_name' => 'Exemple', 'email' => DEE_SUJET, 'source' => 'test', 'created_at' => now(), 'updated_at' => now()]);
    deeEnvoi($this, 'Presse, à Marie', null, DEE_SUJET, 'presse', null, $j('Marie'));
    expect(array_column(deeDossier($this)['messages_envoyes'], 'texte'))->toBe(['Presse, à Marie']);

    deeEnvoi($this, 'Secret, à Zoe', null, DEE_SUJET, 'presse', null, $j('Zoe'));
    $d = deeDossier($this, ["contacts:{$this->marie}"]);
    expect($d['messages_envoyes'])->toBe([])->and(json_encode($d))->not->toContain('Secret');
});

test('un texte qu’on ne joint pas laisse sa date et sa raison, et compte ; une clé détruite ne laisse rien à vérifier', function () {
    $masque = deeEnvoi($this, 'Secret masqué', $this->marie);
    (new MasquageRegistre)->masquer($this->espace, $masque['contenu'], $this->proprio->id, 'décision écrite');
    deeEnvoi($this, 'Secret de la boîte d’un collègue', $this->marie, DEE_SUJET, 'boite_externe');
    deeReponse($this, 'Secret trop ancien', DEE_SUJET, null, null, '2020-01-01');
    $illisible = deeReponse($this, 'Secret illisible');
    DB::unprepared('SET session_replication_role = replica');
    DB::table('envoi_reponses')->where('id', $illisible)->update(['extrait_chiffre' => 'abîmé']);
    DB::unprepared('SET session_replication_role = DEFAULT');

    $d = deeDossier($this);
    expect(array_column($d['messages_envoyes'], 'statut'))->toBe(['masque', 'boite_personnelle'])->and(array_column($d['reponses_recues'], 'statut'))->toBe(['conservation_depassee', 'illisible'])
        ->and(array_filter([...array_column($d['messages_envoyes'], 'texte'), ...array_column($d['reponses_recues'], 'texte')]))->toBe([])
        ->and($d['a_verifier']['elements'])->toBe(4)->and(json_encode($d))->not->toContain('Secret');

    $autre = 'zoe@echanges.test';
    deeEnvoi($this, 'Secret effacé', Banc::contact($this->espace, $this->fiche, ['first_name' => 'Zoe', 'last_name' => 'Exemple', 'email' => $autre]), $autre);
    app(CoffreClesPersonnes::class)->detruire($this->espace, $autre, 'decision-test', 'test');
    $d = deeDossier($this, [], $autre);
    expect(array_column($d['messages_envoyes'], 'statut'))->toBe(['cle_detruite'])->and($d['a_verifier']['elements'])->toBe(0);
});

test('sans la clé du registre : le dossier part quand même, et dit que des envois n’ont pas pu être lus', function () {
    deeEnvoi($this, 'Pour Marie', $this->marie);
    config(['envoi.cle_empreinte_personnes' => '']);
    $d = deeDossier($this);
    expect($d['messages_envoyes'])->toBe([])->and($d['contacts'])->toHaveCount(1)->and($d['a_verifier']['elements'])->toBe(1);
});
