<?php

namespace Tests\Feature\Envoi;

use App\Envoi\Chiffrement\CoffreClesPersonnes;
use App\Envoi\Registre\EmpreinteRegistre;
use App\Envoi\Reponses\EchangesEnvoyes;
use App\Models\Workspace;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Envoi\Routes\BaseRoutesEnvoi;
use Tests\Support\ContratOpenApiEnvoi;
use Tests\Support\DoublonsFixtures as F;

/**
 * Recette, suites 13 — « Répondre » montre ce qui est déjà parti, avec son état réel, et une clé de rejeu reconnaît un envoi déjà fait.
 * Aucun envoi : les départs sont écrits à la main. Fixtures fictives (exemple.test).
 */
uses(BaseRoutesEnvoi::class)->group('envoi');

const ECH_PERSONNE = 'zoe@exemple.test';

/** Une inscription de la personne. */
function echInscription(Workspace $ws, string $statut = 'active'): string
{
    $entreprise = F::fiche($ws->id, 'ZZ Entreprise ' . Str::random(4));
    [$seq, $ins] = [(string) Str::uuid(), (string) Str::uuid()];
    DB::table('envoi_sequences')->insert(['id' => $seq, 'workspace_id' => $ws->id, 'nom' => 'Sequence ZZ']);
    DB::table('envoi_inscriptions')->insert(['id' => $ins, 'workspace_id' => $ws->id, 'sequence_id' => $seq, 'contact_id' => F::contact($ws->id, $entreprise, 'Zoe', 'Martin'),
        'entreprise_id' => $entreprise, 'empreinte_adresse' => ListeSuppression::empreinte(ECH_PERSONNE), 'prochaine_echeance' => now(), 'version_figee' => '{}',
        'statut' => $statut, ...($statut === 'active' ? [] : ['motif_arret' => 'reponse', 'arretee_le' => now()])]);

    return $ins;
}

/** Un message de cette inscription ; rend son identifiant d'injection. */
function echMessage(Workspace $ws, string $ins, int $etape, string $statut = 'envoye'): string
{
    $inj = (string) DB::table('envoi_injections_locales')->insertGetId(
        ['workspace_id' => $ws->id, 'cle_idempotence' => "seq-{$ins}-{$etape}", 'adaptateur' => 'faux'],
        'id_injection',
    );
    DB::table('envoi_messages')->insert(['workspace_id' => $ws->id, 'inscription_id' => $ins, 'etape' => $etape, 'statut' => $statut,
        'message_id' => '<' . Str::uuid() . '@exemple.test>', 'id_injection' => $inj, 'maj_le' => now()->subDays(10 - $etape)]);

    return $inj;
}

/** Un départ au registre, avec son texte chiffré ; rend l'identifiant du contenu. */
function echDepart(object $t, string $cle, string $issue = 'parti', string $personne = ECH_PERSONNE): string
{
    [$ws, $depart, $contenu] = [$t->ws->id, (string) Str::uuid(), (string) Str::uuid()];
    $emp = EmpreinteRegistre::calculer($ws, $personne);
    DB::table('envoi_departs')->insert(['id' => $depart, 'workspace_id' => $ws, 'user_id' => $t->owner->id, 'cle_depart' => $cle, 'empreinte_destinataire' => $emp,
        'empreinte_message' => str_starts_with($cle, 'reponse-') ? EchangesEnvoyes::empreinteTexte($cle, 'Texte') : hash('sha256', $depart), 'issue' => $issue, 'motif_abandon' => $issue === 'abandonne' ? 'essai' : null]);
    if ($issue === 'parti') {
        $coffre = app(CoffreClesPersonnes::class);
        DB::table('envoi_contenus_envoyes')->insert(['id' => $contenu, 'workspace_id' => $ws, 'depart_id' => $depart,
            'objet_chiffre' => $coffre->chiffrer($ws, $personne, 'Objet parti'), 'texte_chiffre' => $coffre->chiffrer($ws, $personne, 'Texte parti')]);
        DB::table('envoi_registre_envois')->insert(['workspace_id' => $ws, 'depart_id' => $depart, 'empreinte_destinataire' => $emp, 'contenu_id' => $contenu, 'origine' => 'individuel', 'parti_le' => now()->subDays(9)]);
    }

    return $contenu;
}

/** La réponse de la personne, rattachée à cette injection. */
function echReponse(Workspace $ws, ?string $injection, string $de = ECH_PERSONNE): int
{
    $evt = DB::table('envoi_evenements')->insertGetId(['workspace_id' => $ws->id, 'boite' => 'b@exemple.test', 'uid_validity' => 1, 'uid' => random_int(1, 1_000_000_000),
        'empreinte_message' => hash('sha256', Str::random(20)), 'classe' => 'reponse_humaine', 'statut' => $injection === null ? 'a_rattacher' : 'rattache', 'id_injection' => $injection,
        'empreinte_expediteur' => ListeSuppression::empreinte($de), 'recu_le' => now()]);
    $id = (int) DB::table('envoi_reponses')->insertGetId(['workspace_id' => $ws->id, 'evenement_id' => $evt, 'objet_chiffre' => Crypt::encryptString('Objet'),
        'extrait_chiffre' => Crypt::encryptString('Texte reçu'), 'expediteur_chiffre' => Crypt::encryptString($de),
        'empreinte_expediteur' => ListeSuppression::empreinte($de), 'recue_le' => now(), 'conserver_jusqu_au' => now()->addYear()->toDateString()]);
    DB::table('envoi_reponses_classements')->insert(['workspace_id' => $ws->id, 'reponse_id' => $id, 'geste' => 'classement', 'classement' => 'question', 'auteur' => 'classificateur', 'confiance' => 80]);

    return $id;
}

function echEvenementServeur(Workspace $ws, string $injection, string $type): void
{
    DB::table('envoi_evenements_serveur')->insert(['workspace_id' => $ws->id, 'source' => 'essai', 'epoque' => str_repeat('a', 16), 'sequence' => random_int(1, 1_000_000_000),
        'event_id' => (string) Str::uuid(), 'type' => $type, 'id_injection' => $injection]);
}

function echLire(object $t, int $id): array
{
    $corps = $t->actingAs($t->owner)->getJson("/api/v1/envoi/reponses/{$id}")->assertOk()->json();
    expect(ContratOpenApiEnvoi::ecartsReponse('reponses.yaml', '/envoi/reponses/{id}', 'get', 200, $corps))->toBe([]);

    return $corps;
}

beforeEach(function () {
    $this->ws = $this->espace(true);
    $this->owner = $this->compte($this->ws, 'owner');
    WorkspaceContext::set($this->ws->id);
});

test('le fil montre les messages déjà envoyés, du plus ancien au plus récent, sans texte ni déchiffrement ; le texte se lit par le registre', function () {
    $ins = echInscription($this->ws);
    $inj = echMessage($this->ws, $ins, 1);
    echMessage($this->ws, $ins, 2);
    $contenu = echDepart($this, "seq-{$ins}-1");
    $corps = echLire($this, echReponse($this->ws, $inj));

    expect(array_column($corps['fil'], 'sens'))->toBe(['envoye', 'envoye', 'recu'])
        ->and(array_column($corps['fil'], 'etape'))->toBe([1, 2])
        ->and($corps['fil_complet'])->toBeTrue()
        ->and($corps['fil'][0]['corps'])->toBeNull()->and($corps['fil'][0]['contenu_id'])->toBe($contenu)
        ->and($corps['fil'][1]['contenu_id'])->toBeNull()
        ->and($corps['fil'][2]['corps'])->toBe('Texte reçu')
        ->and(DB::table('envoi_lectures_contenu')->count())->toBe(0);
    $this->actingAs($this->owner)->postJson("/api/v1/envoi/registre/contenus/{$contenu}/lecture", ['personne' => $corps['reponse']['de'], 'motif' => 'essai'])
        ->assertOk()->assertJsonPath('data.texte', 'Texte parti');
});

test('l’état est celui du registre et du serveur, jamais supposé', function (string $statut, string $inscription, ?string $evenement, string $etat) {
    $ins = echInscription($this->ws, $inscription);
    $inj = echMessage($this->ws, $ins, 1, $statut);
    if ($evenement !== null) {
        echEvenementServeur($this->ws, $inj, $evenement);
    }
    expect(echLire($this, echReponse($this->ws, $inj))['fil'][0]['etat'])->toBe($etat);
})->with([
    'parti, remise inconnue' => ['envoye', 'active', null, 'parti'],
    'remis' => ['envoye', 'active', 'livre', 'livre'],
    'rebond dur' => ['envoye', 'active', 'rebond_dur', 'non_remis'],
    'rebond mou : pas encore un échec' => ['envoye', 'active', 'rebond_mou', 'parti'],
    'réservé : personne ne sait' => ['reserve', 'arretee', null, 'a_verifier'],
    'réservé, puis remis : il est parti' => ['reserve', 'arretee', 'livre', 'livre'],
    'reporté' => ['reporte', 'active', null, 'en_attente'],
    'reporté puis arrêté : il ne partira pas' => ['reporte', 'arretee', null, 'non_parti'],
    'refusé' => ['refuse', 'arretee', null, 'non_parti'],
]);

test('un rebond dur lu dans la boîte compte aussi', function () {
    $inj = echMessage($this->ws, echInscription($this->ws), 1);
    DB::table('envoi_evenements')->insert(['workspace_id' => $this->ws->id, 'boite' => 'b@exemple.test', 'uid_validity' => 1, 'uid' => 7, 'empreinte_message' => hash('sha256', 'rebond'),
        'classe' => 'rebond_dur', 'statut' => 'rattache', 'id_injection' => $inj, 'empreinte_expediteur' => str_repeat('b', 64), 'recu_le' => now()]);
    expect(echLire($this, echReponse($this->ws, $inj))['fil'][0]['etat'])->toBe('non_remis');
});

test('les réponses envoyées depuis l’outil sont dans le fil de LEUR réponse seulement', function () {
    $id = echReponse($this->ws, null);
    $autre = echReponse($this->ws, null, 'autre@exemple.test');
    foreach (['parti', 'en_cours', 'abandonne'] as $issue) {
        echDepart($this, EchangesEnvoyes::cleReponse($id, (string) Str::uuid()), $issue);
    }
    $etats = array_column(array_filter(echLire($this, $id)['fil'], fn (array $m): bool => $m['sens'] === 'envoye'), 'etat');
    sort($etats);
    expect($etats)->toBe(['a_verifier', 'non_parti', 'parti'])
        ->and(array_column(echLire($this, $autre)['fil'], 'sens'))->toBe(['recu']);
});

test('la personne répond d’une autre adresse : l’échange est montré, son texte n’est pas proposé', function () {
    $ins = echInscription($this->ws);
    $inj = echMessage($this->ws, $ins, 1);
    echDepart($this, "seq-{$ins}-1");
    $envoye = echLire($this, echReponse($this->ws, $inj, 'zoe.perso@exemple.test'))['fil'][0];
    expect($envoye['etat'])->toBe('parti')->and($envoye['contenu_id'])->toBeNull();
});

test('un autre espace n’apporte aucun échange', function () {
    $etranger = $this->espace(true);
    WorkspaceContext::run($etranger->id, fn () => echMessage($etranger, echInscription($etranger), 1));
    expect(array_column(echLire($this, echReponse($this->ws, null))['fil'], 'sens'))->toBe(['recu']);
});

test('registre illisible : la réponse reste lisible, et le fil se dit incomplet', function () {
    $id = echReponse($this->ws, echMessage($this->ws, echInscription($this->ws), 1));
    DB::statement('ALTER TABLE envoi_messages RENAME COLUMN etape TO etape_zz');
    $corps = echLire($this, $id);
    expect($corps['fil_complet'])->toBeFalse()->and($corps['fil'][0]['corps'])->toBe('Texte reçu');
});

test('clé de rejeu : un envoi déjà parti est reconnu et ne repart pas', function () {
    [$id, $cle] = [echReponse($this->ws, null), (string) Str::uuid()];
    echDepart($this, EchangesEnvoyes::cleReponse($id, $cle));
    $avant = DB::table('envoi_departs')->count();
    $r = $this->actingAs($this->owner)->postJson("/api/v1/envoi/reponses/{$id}/repondre", ['corps' => 'Texte', 'cle_rejeu' => $cle])->assertOk()->assertJsonPath('resume_crm', null);
    expect(ContratOpenApiEnvoi::ecarts('reponses.yaml', 'ReponseApresGeste', $r->json()))->toBe([])
        ->and(DB::table('envoi_departs')->count())->toBe($avant)->and($this->resolutions)->toBe(0);
});

test('clé de rejeu : départ jamais confirmé, 409 ; abandonné ou inconnu, le refus ordinaire du palier 0', function (?string $issue, string $code) {
    [$id, $cle] = [echReponse($this->ws, null), (string) Str::uuid()];
    if ($issue !== null) {
        echDepart($this, EchangesEnvoyes::cleReponse($id, $cle), $issue);
    }
    $this->actingAs($this->owner)->postJson("/api/v1/envoi/reponses/{$id}/repondre", ['corps' => 'Texte', 'cle_rejeu' => $cle])->assertStatus(409)->assertJsonPath('error', $code);
    expect($this->resolutions)->toBe(0);
})->with([['en_cours', 'depart_non_confirme'], ['abandonne', 'envoi_ferme_palier_0'], [null, 'envoi_ferme_palier_0']]);

test('clé de rejeu : la clé d’une autre réponse ne vaut rien ici, une clé mal formée est refusée', function () {
    [$id, $autre, $cle] = [echReponse($this->ws, null), echReponse($this->ws, null), (string) Str::uuid()];
    echDepart($this, EchangesEnvoyes::cleReponse($autre, $cle));
    $envoyer = fn (mixed $c) => $this->actingAs($this->owner)->postJson("/api/v1/envoi/reponses/{$id}/repondre", ['corps' => 'Texte', 'cle_rejeu' => $c]);
    $envoyer($cle)->assertStatus(409)->assertJsonPath('error', 'envoi_ferme_palier_0');
    foreach (['pas-une-cle', '%', 12, null, ['x']] as $mauvaise) {
        $envoyer($mauvaise)->assertStatus(422);
    }
});

test('clé de rejeu : le même texte est reconnu, un texte différent sous la même clé est refusé, rien n’est écrit', function (string $issue) {
    [$id, $cle] = [echReponse($this->ws, null), (string) Str::uuid()];
    echDepart($this, EchangesEnvoyes::cleReponse($id, $cle), $issue);
    $avant = DB::table('envoi_departs')->count();
    $envoyer = fn (string $corps) => $this->actingAs($this->owner)->postJson("/api/v1/envoi/reponses/{$id}/repondre", ['corps' => $corps, 'cle_rejeu' => $cle]);
    $envoyer('Autre texte')->assertStatus(409)->assertJsonPath('error', 'cle_autre_contenu');
    expect($envoyer(" Texte\n")->json('error'))->not->toBe('cle_autre_contenu')
        ->and(DB::table('envoi_departs')->count())->toBe($avant)->and($this->resolutions)->toBe(0);
})->with(['parti', 'en_cours', 'abandonne']);
