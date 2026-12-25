<?php

namespace Tests\Feature\Envoi;

use App\Crm\Doublons\FusionFiches;
use App\Crm\Doublons\Rapprochement;
use App\Crm\NePasDemarcher\NePasDemarcher;
use App\Envoi\Conformite\RegistreOppositionLinkedin;
use App\Envoi\Conformite\RegistreOppositionManuel;
use App\Envoi\Reponses\ServiceReponses;
use App\Models\Workspace;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\Feature\Envoi\Routes\BaseRoutesEnvoi;
use Tests\Support\ContratOpenApiEnvoi;
use Tests\Support\DoublonsFixtures as F;

/**
 * Avant l'ouverture des envois — « Répondre » refuse, avant tout effet, une personne opposée, une adresse fermée (celle qui a répondu, celle de
 * la fiche, celle à qui on avait écrit) ou une organisation à ne pas démarcher. Aucun envoi. Fixtures fictives (exemple.test).
 */
uses(BaseRoutesEnvoi::class)->group('envoi');

const REF_REPOND = 'alex.repond@exemple.test';
const REF_FICHE = 'alex.fiche@autre-exemple.test';
const REF_ORIGINE = 'alex.origine@origine-exemple.test';

/** Une réponse reçue ; `$origine` : empreinte de l'adresse à qui on avait écrit. */
function refReponse(Workspace $ws, ?string $origine = null, string $de = REF_REPOND): int
{
    $evt = DB::table('envoi_evenements')->insertGetId(['workspace_id' => $ws->id, 'boite' => 'b@exemple.test', 'uid_validity' => 1, 'uid' => random_int(1, 1_000_000_000),
        'empreinte_message' => hash('sha256', Str::random(20)), 'classe' => 'reponse_humaine', 'statut' => 'a_rattacher', 'empreinte_expediteur' => ListeSuppression::empreinte($de),
        'empreinte_destinataire' => $origine === null ? null : ListeSuppression::empreinte($origine), 'recu_le' => now()]);
    $id = (int) DB::table('envoi_reponses')->insertGetId(['workspace_id' => $ws->id, 'evenement_id' => $evt, 'objet_chiffre' => Crypt::encryptString('Objet'),
        'extrait_chiffre' => Crypt::encryptString('Texte reçu'), 'expediteur_chiffre' => Crypt::encryptString($de),
        'empreinte_expediteur' => ListeSuppression::empreinte($de), 'recue_le' => now(), 'conserver_jusqu_au' => now()->addYear()->toDateString()]);
    DB::table('envoi_reponses_classements')->insert(['workspace_id' => $ws->id, 'reponse_id' => $id, 'geste' => 'classement', 'classement' => 'question', 'auteur' => 'classificateur', 'confiance' => 80]);

    return $id;
}

/** La fiche liée à la réponse par le geste « fiche ». */
function refLier(Workspace $ws, int $reponse, int $contact): void
{
    DB::table('envoi_reponses_classements')->insert(['workspace_id' => $ws->id, 'reponse_id' => $reponse, 'geste' => 'fiche', 'classement' => 'question', 'auteur' => 'humain', 'contact_id' => $contact, 'confiance' => 80]);
}

/** Une inscription à une séquence, rattachée à la réponse par l'adresse qui a répondu. */
function refInscrire(Workspace $ws, int $entreprise, int $contact, string $adresse = REF_REPOND, bool $repli = false): void
{
    $seq = (string) Str::uuid();
    DB::table('envoi_sequences')->insert(['id' => $seq, 'workspace_id' => $ws->id, 'nom' => 'Sequence ZZ']);
    DB::table('envoi_inscriptions')->insert(['id' => (string) Str::uuid(), 'workspace_id' => $ws->id, 'sequence_id' => $seq, 'contact_id' => $contact, 'entreprise_id' => $entreprise,
        'empreinte_adresse' => ListeSuppression::empreinte($adresse), 'repli_generique' => $repli, 'prochaine_echeance' => now(), 'version_figee' => $repli ? '{"etapes":[{}]}' : '{}', 'statut' => 'active']);
}

/** Envoie la réponse et vérifie : le code attendu, une phrase, au contrat, et rien d'écrit. */
function refRepondre(object $t, int $id, string $code): string
{
    $tables = ['envoi_departs', 'envoi_reponses_classements', 'envoi_oppositions', 'activities'];
    $compter = fn (): array => array_map(static fn (string $table): int => DB::table($table)->count(), $tables);
    $avant = $compter();
    $r = $t->actingAs($t->owner)->postJson("/api/v1/envoi/reponses/{$id}/repondre", ['corps' => 'Texte', 'cle_rejeu' => (string) Str::uuid()])->assertStatus(409)->assertJsonPath('error', $code);
    expect(ContratOpenApiEnvoi::ecartsReponse('reponses.yaml', '/envoi/reponses/{id}/repondre', 'post', 409, $r->json()))->toBe([])
        ->and($compter())->toBe($avant)->and($r->getContent())->not->toContain('exemple.test');

    return (string) $r->json('message');
}

beforeEach(function () {
    $this->ws = $this->espace(true);
    $this->owner = $this->compte($this->ws, 'owner');
    WorkspaceContext::set($this->ws->id);
    $this->entreprise = F::fiche($this->ws->id, 'ZZ Entreprise');
    $this->contact = F::contact($this->ws->id, $this->entreprise, 'Alex', 'ZZFICHE', ['email' => REF_FICHE]);
    F::contact($this->ws->id, $this->entreprise, 'Alex', 'ZZORIGINE', ['email' => REF_ORIGINE]);
});

test('témoin : personne n’est opposé, seul le palier 0 refuse', function () {
    $id = refReponse($this->ws, REF_ORIGINE);
    refLier($this->ws, $id, $this->contact);
    refRepondre($this, $id, 'envoi_ferme_palier_0');
});

test('adresse opposée : refus, que ce soit celle qui a répondu, celle de la fiche ou celle d’origine', function (string $adresse, string $source) {
    $id = refReponse($this->ws, REF_ORIGINE);
    refLier($this->ws, $id, $this->contact);
    match ($source) {
        'liste globale' => DB::table('opt_out')->insert(['email_hash' => ListeSuppression::empreinte($adresse), 'scope' => 'business', 'reason' => 'unsubscribe', 'source' => 'test']),
        'demande d’opposition' => DB::table('rgpd_requests')->insert(['workspace_id' => $this->ws->id, 'type' => 'opposition', 'status' => 'pending', 'subject_email' => $adresse]),
        'domaine au registre' => F::opposerDomaine($this->ws->id, substr($adresse, strpos($adresse, '@') + 1)),
    };
    expect(refRepondre($this, $id, 'personne_opposee'))->toContain('on ne lui écrit plus')->toContain('pas partie');
})->with([REF_REPOND, REF_FICHE, REF_ORIGINE])->with(['liste globale', 'demande d’opposition', 'domaine au registre']);

test('la fiche de l’inscription compte aussi, sans geste « fiche »', function () {
    $id = refReponse($this->ws);
    refInscrire($this->ws, $this->entreprise, $this->contact);
    refRepondre($this, $id, 'envoi_ferme_palier_0');
    F::opposerDomaine($this->ws->id, 'autre-exemple.test');
    refRepondre($this, $id, 'personne_opposee');
});

test('STOP posé sur une autre réponse de la même adresse : refus', function () {
    [$une, $autre] = [refReponse($this->ws), refReponse($this->ws)];
    $this->actingAs($this->owner)->postJson("/api/v1/envoi/reponses/{$une}/classer", ['classement' => 'stop'])->assertOk();
    refRepondre($this, $autre, 'personne_opposee');
});

test('STOP classé : ses deux adresses sont fermées dans un seul ordre, quel que soit le sens de l’échange', function (string $origine, string $de) {
    $id = refReponse($this->ws, $origine, $de);
    $this->actingAs($this->owner)->postJson("/api/v1/envoi/reponses/{$id}/classer", ['classement' => 'stop'])->assertOk();
    $attendu = [ListeSuppression::empreinte(REF_REPOND), ListeSuppression::empreinte(REF_ORIGINE)];
    sort($attendu);
    expect(DB::table('envoi_oppositions')->orderBy('id')->pluck('empreinte_adresse')->map(fn ($e): string => trim((string) $e))->all())->toBe($attendu);
})->with([[REF_ORIGINE, REF_REPOND], [REF_REPOND, REF_ORIGINE]]);

test('adresse qui rebondit : fermée, sans dire que la personne a refusé', function () {
    $id = refReponse($this->ws);
    DB::table('email_suppressions')->insert(['email_hash' => ListeSuppression::empreinte(REF_REPOND), 'scope' => 'business', 'reason' => ListeSuppression::REBOND_DUR, 'source' => 'test']);
    expect(refRepondre($this, $id, 'adresse_fermee'))->not->toContain('à l’écart');
});

test('organisation à ne pas démarcher : refus, par la fiche comme par l’inscription ; témoin : une exclusion finie ne compte plus', function (string $chemin) {
    $id = refReponse($this->ws);
    $chemin === 'fiche' ? refLier($this->ws, $id, $this->contact) : refInscrire($this->ws, $this->entreprise, $this->contact);
    $siren = (string) DB::table('companies')->where('id', $this->entreprise)->value('siren');
    NePasDemarcher::recevoir($this->ws->id, [['siren' => $siren, 'siret' => null, 'fin_le' => now()->subDays(3)->toDateString()]]);
    refRepondre($this, $id, 'envoi_ferme_palier_0');
    NePasDemarcher::recevoir($this->ws->id, [['siren' => $siren, 'siret' => null, 'fin_le' => null]]);
    expect(refRepondre($this, $id, 'organisation_ecartee'))->toContain('organisation');
})->with(['fiche', 'inscription']);

test('organisation au registre d’opposition : refus', function () {
    $id = refReponse($this->ws);
    refLier($this->ws, $id, $this->contact);
    F::opposerOrganisation($this->ws->id, (string) DB::table('companies')->where('id', $this->entreprise)->value('siren'));
    refRepondre($this, $id, 'organisation_ecartee');
});

test('fiche en règle, mais l’inscription vient d’une organisation à ne pas démarcher : refus', function () {
    $id = refReponse($this->ws);
    $autre = F::fiche($this->ws->id, 'ZZ Autre');
    refInscrire($this->ws, $autre, F::contact($this->ws->id, $autre, 'Alex', 'ZZAUTRE'));
    refLier($this->ws, $id, $this->contact);
    F::opposerOrganisation($this->ws->id, (string) DB::table('companies')->where('id', $autre)->value('siren'));
    refRepondre($this, $id, 'organisation_ecartee');
});

test('registre illisible : refus, et le journal ne porte aucune adresse', function (string $table, string $colonne) {
    $id = refReponse($this->ws);
    refLier($this->ws, $id, $this->contact);
    Log::spy();
    DB::statement("ALTER TABLE {$table} RENAME COLUMN {$colonne} TO zz_{$colonne}");
    expect(refRepondre($this, $id, 'opposition_illisible'))->toContain('pas pu vérifier');
    // La chaîne d'audit écrit aussi une erreur, une fois par processus : seule la nôtre est comptée, aucune ne porte d'adresse.
    Log::shouldHaveReceived('error')->withArgs(fn (string $m, array $c = []): bool => str_starts_with($m, 'envoi.repondre_opposition_illisible'))->once();
    Log::shouldNotHaveReceived('error', fn (string $m, array $c = []): bool => str_contains($m . json_encode($c), 'exemple.test'));
})->with([['envoi_oppositions_registre', 'portee'], ['rgpd_requests', 'subject_email'], ['contacts', 'email']]);

/** « Relier à une fiche » ; `$lever` : la personne connectée confirme lever le contrôle de l'adresse d'origine. */
function refRelier(object $t, int $id, bool $lever, bool $aSonNom = true): void
{
    $r = $t->actingAs($t->owner)->postJson("/api/v1/envoi/reponses/{$id}/creer-fiche", ['prenom' => 'Alex', 'nom' => 'ZZRELIE', 'organisation' => 'ZZ Entreprise', 'provenance' => 'test'] + ($lever ? ['lever_doute' => true] : []))->assertOk();
    // Sans demande de lever le doute, le champ n'y est pas ; demandé : vrai seulement si la confirmation est notée au nom de qui la fait.
    expect($r->json('doute_leve'))->toBe($lever ? $aSonNom : null)
        ->and(ContratOpenApiEnvoi::ecartsReponse('reponses.yaml', '/envoi/reponses/{id}/creer-fiche', 'post', 200, $r->json()))->toBe([]);
}

/** Les gestes « fiche » de cette réponse : auteur, contact, doute levé. */
function refGestes(int $id): array
{
    return DB::table('envoi_reponses_classements')->where('reponse_id', $id)->where('geste', 'fiche')->orderBy('id')->get()
        ->map(fn ($g): array => [$g->auteur_id, (int) $g->contact_id, $g->auteur_id !== null && (int) $g->confiance === ServiceReponses::DOUTE_LEVE])->all();
}

test('adresse d’origine introuvable : refus qui dit quoi faire ; seule une confirmation expresse lève le doute, notée avec son auteur, une seule fois', function () {
    $id = refReponse($this->ws, 'partie@exemple.test');
    expect(refRepondre($this, $id, 'origine_introuvable'))->toContain('reliez cette réponse à la bonne fiche');
    refRelier($this, $id, false);
    refRepondre($this, $id, 'origine_introuvable');
    refRelier($this, $id, true);
    refRelier($this, $id, true);
    refRepondre($this, $id, 'envoi_ferme_palier_0');
    $contact = (int) DB::table('contacts')->where('email', REF_REPOND)->value('id');
    expect(refGestes($id))->toBe([[$this->owner->id, $contact, false], [$this->owner->id, $contact, true]]);
});

test('déjà reliée : le doute est quand même montré ; le lever garde la fiche déjà choisie ; reliée ensuite à une autre fiche, le doute revient', function () {
    $id = refReponse($this->ws, 'partie@exemple.test');
    refLier($this->ws, $id, $this->contact);
    refRepondre($this, $id, 'origine_introuvable');
    refRelier($this, $id, true);
    refRepondre($this, $id, 'envoi_ferme_palier_0');
    expect(refGestes($id))->toBe([[null, $this->contact, false], [$this->owner->id, $this->contact, true]])
        ->and(DB::table('contacts')->where('email', REF_REPOND)->exists())->toBeFalse();
    refRelier($this, $id, false);
    refRepondre($this, $id, 'origine_introuvable');
});

test('confirmer sans qu’il y ait de doute ne note aucun doute levé ; une valeur autre que vrai ou faux est refusée', function () {
    $id = refReponse($this->ws);
    refRelier($this, $id, true, aSonNom: false);
    expect(array_column(refGestes($id), 2))->toBe([false]);
    $this->actingAs($this->owner)->postJson("/api/v1/envoi/reponses/{$id}/creer-fiche", ['prenom' => 'A', 'nom' => 'B', 'provenance' => 'test', 'lever_doute' => 'oui'])->assertStatus(422);
});

test('« enregistrée à votre nom » seulement si c’est vrai : pas quand un collègue a déjà levé le doute, ni quand une opposition arrive avant', function (string $course, string $code, array $gestes) {
    $id = refReponse($this->ws, 'partie@exemple.test');
    refLier($this->ws, $id, $this->contact);
    refRepondre($this, $id, 'origine_introuvable');
    $collegue = $this->compte($this->ws, 'owner');
    if ($course === 'collègue') {
        app(ServiceReponses::class)->creerFiche($this->ws->id, $collegue->id, $id, 'Alex', 'ZZRELIE', null, 'test', true);
    } else {
        $course === 'opposition après sa confirmation' && refRelier($this, $id, true);
        F::opposerDomaine($this->ws->id, 'autre-exemple.test');
    }
    refRelier($this, $id, true, aSonNom: false);
    refRepondre($this, $id, $code);
    $noms = ['collègue' => $collegue->id, 'moi' => $this->owner->id];
    expect(array_column(array_filter(refGestes($id), fn (array $g): bool => $g[2]), 0))->toBe(array_map(fn (string $n): string => $noms[$n], $gestes));
})->with([['collègue', 'envoi_ferme_palier_0', ['collègue']], ['opposition', 'personne_opposee', []], ['opposition après sa confirmation', 'personne_opposee', ['moi']]]);

test('adresse d’origine introuvable, mais dans une liste : c’est l’opposition qui est dite, même une fois le doute levé', function (string $source, string $code) {
    $id = refReponse($this->ws, 'partie@exemple.test');
    refRelier($this, $id, true);
    $empreinte = ListeSuppression::empreinte('partie@exemple.test');
    match ($source) {
        'liste globale' => DB::table('opt_out')->insert(['email_hash' => $empreinte, 'scope' => 'business', 'reason' => 'unsubscribe', 'source' => 'test']),
        'demande d’opposition' => DB::table('rgpd_requests')->insert(['workspace_id' => $this->ws->id, 'type' => 'opposition', 'status' => 'pending', 'subject_email' => 'Partie@exemple.test']),
        'adresse au registre' => (new RegistreOppositionManuel)->inscrire($this->ws->id, 'adresse', 'partie@exemple.test', 'test', 'test'),
        'rebond' => DB::table('email_suppressions')->insert(['email_hash' => $empreinte, 'scope' => 'business', 'reason' => ListeSuppression::REBOND_DUR, 'source' => 'test']),
    };
    refRepondre($this, $id, $code);
})->with([['liste globale', 'personne_opposee'], ['demande d’opposition', 'personne_opposee'], ['adresse au registre', 'personne_opposee'], ['rebond', 'adresse_fermee']]);

test('fiche en règle liée à la main, inscription par une entreprise fusionnée depuis : l’opposition de la fiche gardée ou de l’absorbée compte', function (?string $sirenAbsorbee, string $source) {
    $gardee = F::fiche($this->ws->id, 'ZZ Gardee');
    $absorbee = F::fiche($this->ws->id, 'ZZ Absorbee', ['siren' => $sirenAbsorbee, 'deleted_at' => now()]);
    DB::table('fusions_fiches')->insert(['workspace_id' => $this->ws->id, 'garde_id' => $gardee, 'absorbee_id' => $absorbee, 'motif' => 'nom_cp', 'mode' => 'manuel', 'absorbee_supprimee_le' => now()]);
    $id = refReponse($this->ws);
    refInscrire($this->ws, $absorbee, F::contact($this->ws->id, $gardee, 'Alex', 'ZZFUSION'));
    refLier($this->ws, $id, $this->contact);
    refRepondre($this, $id, 'envoi_ferme_palier_0');
    $siren = $sirenAbsorbee ?? (string) DB::table('companies')->where('id', $gardee)->value('siren');
    match ($source) {
        'à ne pas démarcher' => NePasDemarcher::recevoir($this->ws->id, [['siren' => $siren, 'siret' => null, 'fin_le' => null]]),
        'registre' => F::opposerOrganisation($this->ws->id, $siren),
        'STOP étendu' => NePasDemarcher::exclureSansFin($this->ws->id, $siren),
    };
    refRepondre($this, $id, 'organisation_ecartee');
})->with([[null], ['949999901']])->with(['à ne pas démarcher', 'registre', 'STOP étendu']);

test('même fiche de personne, deux adresses : le STOP reçu de l’une ferme la réponse à l’autre, sans rien ajouter au registre', function (string $lien) {
    $stop = refReponse($this->ws, null, 'alex.autre@exemple.test');
    refLier($this->ws, $stop, $this->contact);
    $id = refReponse($this->ws);
    $lien === 'fiche' ? refLier($this->ws, $id, $this->contact) : refInscrire($this->ws, $this->entreprise, $this->contact);
    refRepondre($this, $id, 'envoi_ferme_palier_0');
    $this->actingAs($this->owner)->postJson("/api/v1/envoi/reponses/{$stop}/classer", ['classement' => 'stop'])->assertOk();
    refRepondre($this, $id, 'personne_opposee');
    expect(DB::table('envoi_oppositions')->pluck('empreinte_adresse')->map(fn ($e) => trim((string) $e))->all())->toBe([ListeSuppression::empreinte('alex.autre@exemple.test')]);
})->with(['fiche', 'inscription']);

/** La vraie fusion ; `$absorbee` disparaît dans `$gardee`. */
function refFusionner(Workspace $ws, int $gardee, int $absorbee): void
{
    WorkspaceContext::run($ws->id, fn (): int => app(FusionFiches::class)->fusionner($ws->id, $gardee, $absorbee, Rapprochement::NOM_CP, FusionFiches::MODE_MANUEL));
}

test('vraie fusion, SIREN de l’absorbée seule : la personne, déplacée sur la gardée, reste refusée', function (string $source) {
    $gardee = F::sansSiren($this->ws->id, 'ZZ Jumelle');
    $absorbee = F::sansSiren($this->ws->id, 'ZZ Jumelle');
    $personne = F::contact($this->ws->id, $absorbee, 'Alex', 'ZZDEPLACE');
    DB::table('companies')->where('id', $absorbee)->update(['siren' => '949999902']);
    $source === 'registre' ? F::opposerOrganisation($this->ws->id, '949999902') : NePasDemarcher::exclureSansFin($this->ws->id, '949999902');
    $id = refReponse($this->ws);
    refLier($this->ws, $id, $personne);
    refRepondre($this, $id, 'organisation_ecartee');
    refFusionner($this->ws, $gardee, $absorbee);
    expect((int) DB::table('contacts')->where('id', $personne)->value('company_id'))->toBe($gardee);
    refRepondre($this, $id, 'organisation_ecartee');
})->with(['registre', 'à ne pas démarcher']);

test('vraie fusion, homonyme resté sur l’absorbée : l’opposition de la gardée, ou d’une autre absorbée, compte', function (string $opposee) {
    $gardee = F::fiche($this->ws->id, 'ZZ Jumelle', ['siren' => '949999903']);
    [$absorbee, $autre] = [F::sansSiren($this->ws->id, 'ZZ Jumelle'), F::sansSiren($this->ws->id, 'ZZ Jumelle')];
    F::contact($this->ws->id, $gardee, 'Alex', 'ZZJUMEAU');
    $reste = F::contact($this->ws->id, $absorbee, 'Alex', 'ZZJUMEAU');
    refFusionner($this->ws, $gardee, $absorbee);
    refFusionner($this->ws, $gardee, $autre);
    DB::table('companies')->where('id', $autre)->update(['siren' => '949999904']);
    expect((int) DB::table('contacts')->where('id', $reste)->value('company_id'))->toBe($absorbee);
    $id = refReponse($this->ws);
    refLier($this->ws, $id, $reste);
    refRepondre($this, $id, 'envoi_ferme_palier_0');
    NePasDemarcher::exclureSansFin($this->ws->id, $opposee);
    refRepondre($this, $id, 'organisation_ecartee');
})->with(['949999903', '949999904']);

/** La réponse est la suite du message parti à l'adresse générale. */
function refMessageGeneral(Workspace $ws, int $reponse, string $de): void
{
    $injection = (string) DB::table('envoi_injections_locales')->insertGetId(['workspace_id' => $ws->id, 'cle_idempotence' => 'zz-1', 'adaptateur' => 'faux'], 'id_injection');
    DB::table('envoi_messages')->insert(['workspace_id' => $ws->id, 'inscription_id' => DB::table('envoi_inscriptions')->where('workspace_id', $ws->id)->where('repli_generique', true)->value('id'),
        'etape' => 1, 'statut' => 'envoye', 'message_id' => '<zz@exemple.test>', 'id_injection' => $injection, 'maj_le' => now()]);
    DB::table('envoi_rattachements')->insert(['workspace_id' => $ws->id, 'evenement_id' => DB::table('envoi_reponses')->where('id', $reponse)->value('evenement_id'), 'id_injection' => $injection,
        'empreinte_destinataire' => ListeSuppression::empreinte($de), 'decide_par' => 'test']);
}

test('STOP reçu de l’adresse générale : il ne se transmet pas à la personne nommée ; reçu de sa propre adresse, si', function (string $stopDe, string $lien, string $code) {
    DB::table('envoi_reglages')->insert(['workspace_id' => $this->ws->id, 'cle' => 'envoi.repli_generique', 'valeur' => 'true', 'auteur' => 'fondateur']);
    $entreprise = F::sansSiren($this->ws->id, 'ZZ Accueil');
    $personne = F::contact($this->ws->id, $entreprise, 'Alex', 'ZZNOMMEE');
    refInscrire($this->ws, $entreprise, $personne, 'contact@accueil.test', true);
    $stop = refReponse($this->ws, null, $stopDe);
    if ($lien === 'message') {
        refMessageGeneral($this->ws, $stop, $stopDe);
    } else {
        refLier($this->ws, $stop, $personne);
    }
    $id = refReponse($this->ws, null, 'alex.soi@exemple.test');
    refLier($this->ws, $id, $personne);
    $this->actingAs($this->owner)->postJson("/api/v1/envoi/reponses/{$stop}/classer", ['classement' => 'stop'])->assertOk();
    refRepondre($this, $id, $code);
})->with([
    'message envoyé à l’adresse générale' => ['contact@accueil.test', 'message', 'envoi_ferme_palier_0'],
    'message envoyé à l’adresse générale, un collègue répond' => ['un.collegue@exemple.test', 'message', 'envoi_ferme_palier_0'],
    'réponse reliée à la main' => ['contact@accueil.test', 'fiche', 'envoi_ferme_palier_0'],
    'témoin : sa propre adresse, reliée à la main' => ['alex.perso@exemple.test', 'fiche', 'personne_opposee'],
]);

test('adresse à la fois propre et générale : le STOP reçu d’elle compte pour qui y était inscrit en son nom, même si sa fiche en a changé depuis', function (bool $inscriteEnSonNom, string $lien, string $code) {
    DB::table('envoi_reglages')->insert(['workspace_id' => $this->ws->id, 'cle' => 'envoi.repli_generique', 'valeur' => 'true', 'auteur' => 'fondateur']);
    $entreprise = F::sansSiren($this->ws->id, 'ZZ Accueil');
    $personne = F::contact($this->ws->id, $entreprise, 'Alex', 'ZZNOMMEE');
    $collegue = F::contact($this->ws->id, $entreprise, 'Zoe', 'ZZCOLLEGUE');
    refInscrire($this->ws, $entreprise, $inscriteEnSonNom ? $personne : $collegue, 'contact@accueil.test');
    DB::table('envoi_inscriptions')->update(['statut' => 'terminee']);
    refInscrire($this->ws, $entreprise, $personne, 'contact@accueil.test', true);
    $stop = refReponse($this->ws, null, 'contact@accueil.test');
    $lien === 'message général' ? refMessageGeneral($this->ws, $stop, 'contact@accueil.test') : refLier($this->ws, $stop, $personne);
    $id = refReponse($this->ws, null, 'alex.soi@exemple.test');
    refLier($this->ws, $id, $personne);
    refRepondre($this, $id, 'envoi_ferme_palier_0');
    $this->actingAs($this->owner)->postJson("/api/v1/envoi/reponses/{$stop}/classer", ['classement' => 'stop'])->assertOk();
    refRepondre($this, $id, $code);
})->with([
    'inscrite en son nom, STOP relié à la main' => [true, 'fiche', 'personne_opposee'],
    'inscrite en son nom, STOP au message général' => [true, 'message général', 'personne_opposee'],
    'témoin : seul un collègue y était inscrit en son nom, STOP relié à la main' => [false, 'fiche', 'envoi_ferme_palier_0'],
    'témoin : seul un collègue y était inscrit en son nom, STOP au message général' => [false, 'message général', 'envoi_ferme_palier_0'],
]);

test('règle confirmée : le STOP reçu d’une adresse la ferme pour tous ceux qui y sont inscrits en leur nom ; témoin : inscrite ailleurs, la collègue reste ouverte', function (string $adresseCollegue, string $code) {
    [$une, $collegue] = [F::contact($this->ws->id, $this->entreprise, 'Alex', 'ZZUNE'), F::contact($this->ws->id, $this->entreprise, 'Zoe', 'ZZCOLLEGUE')];
    refInscrire($this->ws, $this->entreprise, $une, 'partagee@exemple.test');
    DB::table('envoi_inscriptions')->update(['statut' => 'terminee']);
    refInscrire($this->ws, $this->entreprise, $collegue, $adresseCollegue);
    $stop = refReponse($this->ws, null, 'partagee@exemple.test');
    refLier($this->ws, $stop, $une);
    $id = refReponse($this->ws, null, 'zoe.soi@exemple.test'); // elle écrit de son adresse à elle
    refLier($this->ws, $id, $collegue);
    refRepondre($this, $id, 'envoi_ferme_palier_0');
    $this->actingAs($this->owner)->postJson("/api/v1/envoi/reponses/{$stop}/classer", ['classement' => 'stop'])->assertOk();
    refRepondre($this, $id, $code);
})->with([['partagee@exemple.test', 'personne_opposee'], ['zoe.autre@exemple.test', 'envoi_ferme_palier_0']]);

/** Fusions écrites au journal seulement (garde <- absorbée) : aucune clé étrangère, des identifiants fictifs suffisent. @param list<array{int, int}> $paires */
function refJournal(Workspace $ws, array $paires): void
{
    DB::table('fusions_fiches')->insert(array_map(static fn (array $p): array => ['workspace_id' => $ws->id, 'garde_id' => $p[0], 'absorbee_id' => $p[1],
        'motif' => 'nom_cp', 'mode' => 'manuel', 'absorbee_supprimee_le' => now()], $paires));
}

test('fusions trop nombreuses pour être toutes lues : refus ; juste sous la borne : rien ne change', function (int $absorbees, string $code) {
    $id = refReponse($this->ws);
    refLier($this->ws, $id, $this->contact);
    refJournal($this->ws, array_map(fn (int $i): array => [$this->entreprise, 910_000_000 + $i], range(1, $absorbees)));
    refRepondre($this, $id, $code);
})->with([[FusionFiches::ANCRES_FICHES_MAX, 'envoi_ferme_palier_0'], [FusionFiches::ANCRES_FICHES_MAX + 1, 'opposition_illisible']]);

test('chaîne de fusions trop haute pour être remontée : refus ; juste sous la borne : l’opposition du sommet est lue', function (int $niveaux, bool $opposee, string $code) {
    $id = refReponse($this->ws);
    refLier($this->ws, $id, $this->contact);
    $sommet = F::fiche($this->ws->id, 'ZZ Sommet', ['siren' => '949999905']);
    $chaine = [$this->entreprise, ...array_map(static fn (int $i): int => 920_000_000 + $i, range(1, $niveaux - 1)), $sommet];
    refJournal($this->ws, array_map(static fn (int $i): array => [$chaine[$i + 1], $chaine[$i]], range(0, $niveaux - 1)));
    $opposee && NePasDemarcher::exclureSansFin($this->ws->id, '949999905');
    refRepondre($this, $id, $code);
})->with([
    [FusionFiches::ANCRES_NIVEAUX_MAX, false, 'envoi_ferme_palier_0'],
    [FusionFiches::ANCRES_NIVEAUX_MAX, true, 'organisation_ecartee'],
    [FusionFiches::ANCRES_NIVEAUX_MAX + 1, false, 'opposition_illisible'],
    [FusionFiches::ANCRES_NIVEAUX_MAX + 1, true, 'opposition_illisible'],
]);

test('profil LinkedIn opposé : refus par la fiche, l’inscription ou l’adresse ; profil libre, ou page d’entreprise : rien ne change ; registre illisible : refus', function (string $lien) {
    $id = refReponse($this->ws);
    match ($lien) {
        'fiche' => refLier($this->ws, $id, $this->contact),
        'inscription' => refInscrire($this->ws, $this->entreprise, $this->contact),
        'adresse' => DB::table('contacts')->where('id', $this->contact)->update(['email' => strtoupper(REF_REPOND)]),
    };
    foreach ([null, 'https://www.linkedin.com/company/zz/', 'https://fr.linkedin.com/in/zz.cible?trk=x'] as $profil) {
        DB::table('contacts')->where('id', $this->contact)->update(['linkedin_url' => $profil]);
        refRepondre($this, $id, 'envoi_ferme_palier_0');
    }
    (new RegistreOppositionLinkedin)->inscrire($this->ws->id, 'https://www.linkedin.com/in/zz.cible', 'fictive', 'test', 'manuel');
    refRepondre($this, $id, 'personne_opposee');
    DB::statement('ALTER TABLE envoi_oppositions_linkedin RENAME COLUMN empreinte TO zz_empreinte');
    refRepondre($this, $id, 'opposition_illisible');
})->with(['fiche', 'inscription', 'adresse']);

test('témoins : une autre personne de la même entreprise, ou une fiche d’organisation partagée, ne transmet pas le STOP', function (string $cas) {
    $organisation = F::contact($this->ws->id, $this->entreprise, '', '', ['email' => 'contact@accueil-exemple.test']);
    [$une, $autre] = match ($cas) {
        'autre personne' => [F::contact($this->ws->id, $this->entreprise, 'Zoe', 'ZZVOISINE'), $this->contact],
        default => [$organisation, $organisation],
    };
    $stop = refReponse($this->ws, null, 'alex.autre@exemple.test');
    refLier($this->ws, $stop, $une);
    $id = refReponse($this->ws);
    refLier($this->ws, $id, $autre);
    $this->actingAs($this->owner)->postJson("/api/v1/envoi/reponses/{$stop}/classer", ['classement' => 'stop'])->assertOk();
    refRepondre($this, $id, 'envoi_ferme_palier_0');
})->with(['autre personne', 'fiche d’organisation']);

test('témoin : une inscription à l’adresse générale de l’entreprise ne relie pas la réponse à une personne', function () {
    $stop = refReponse($this->ws, null, 'alex.autre@exemple.test');
    refLier($this->ws, $stop, $this->contact);
    $id = refReponse($this->ws);
    DB::table('envoi_reglages')->insert(['workspace_id' => $this->ws->id, 'cle' => 'envoi.repli_generique', 'valeur' => 'true', 'auteur' => 'fondateur']);
    refInscrire($this->ws, $this->entreprise, $this->contact, repli: true);
    $this->actingAs($this->owner)->postJson("/api/v1/envoi/reponses/{$stop}/classer", ['classement' => 'stop'])->assertOk();
    refRepondre($this, $id, 'envoi_ferme_palier_0');
});

test('témoin : une opposition au téléphone ferme l’appel et le SMS, pas l’e-mail (règle existante)', function () {
    DB::table('contacts')->where('id', $this->contact)->update(['phone' => '+33199000071']);
    $id = refReponse($this->ws);
    refLier($this->ws, $id, $this->contact);
    F::opposerNumero($this->ws->id, '+33199000071');
    refRepondre($this, $id, 'envoi_ferme_palier_0');
});

test('l’opposition d’un autre espace ne se lit pas ici', function () {
    $id = refReponse($this->ws);
    $etranger = $this->espace(true);
    WorkspaceContext::run($etranger->id, fn () => F::opposerDomaine($etranger->id, 'exemple.test'));
    refRepondre($this, $id, 'envoi_ferme_palier_0');
});

test('homonymes d’une vraie fusion : le STOP de l’un, par sa réponse ou par sa fiche, ferme la réponse liée à l’autre ; témoin : un homonyme jamais relié', function (string $chemin, bool $fusion, string $code) {
    [$gardee, $absorbee] = [F::sansSiren($this->ws->id, 'ZZ Jumelle'), F::sansSiren($this->ws->id, 'ZZ Jumelle')];
    $garde = F::contact($this->ws->id, $gardee, 'Alex', 'ZZJUMEAU');
    $reste = F::contact($this->ws->id, $absorbee, 'Alex', 'ZZJUMEAU', $chemin === 'fiche' ? ['email' => 'alex.jumeau@exemple.test'] : []);
    $fusion && refFusionner($this->ws, $gardee, $absorbee);
    $id = refReponse($this->ws);
    refLier($this->ws, $id, $garde);
    refRepondre($this, $id, 'envoi_ferme_palier_0');
    if ($chemin === 'fiche') {
        DB::table('contacts')->where('id', $garde)->update(['email' => null]); // la fusion a pu recopier l'adresse
        DB::table('opt_out')->insert(['email_hash' => ListeSuppression::empreinte('alex.jumeau@exemple.test'), 'scope' => 'business', 'reason' => 'unsubscribe', 'source' => 'test']);
    } else {
        $stop = refReponse($this->ws, null, 'alex.autre@exemple.test');
        refLier($this->ws, $stop, $reste);
        $this->actingAs($this->owner)->postJson("/api/v1/envoi/reponses/{$stop}/classer", ['classement' => 'stop'])->assertOk();
    }
    refRepondre($this, $id, $code);
})->with(['réponse', 'fiche'])->with([[true, 'personne_opposee'], [false, 'envoi_ferme_palier_0']]);

/** Mise à la corbeille par la console. */
function refJeter(string $adresse): void
{
    DB::table('contacts')->where('email', $adresse)->update(['deleted_at' => now(), 'metadata' => json_encode(['retire_console_le' => now()->toIso8601String()])]);
}

test('adresse d’origine sur une fiche mise à la corbeille : le doute reste, et son domaine opposé ferme la réponse', function () {
    $id = refReponse($this->ws, REF_ORIGINE);
    refJeter(REF_ORIGINE);
    refRepondre($this, $id, 'origine_introuvable');
    F::opposerDomaine($this->ws->id, 'origine-exemple.test');
    refRepondre($this, $id, 'personne_opposee');
});

test('adresse d’origine sans inscription : son entreprise, ses alias et ses autres réponses ferment la réponse, fiche vivante ou en corbeille, même une fois le doute levé', function (string $cas, string $code, bool $corbeille) {
    $b = F::fiche($this->ws->id, 'ZZ Origine B');
    // Deux fiches portent l'adresse : la première seule ne suffit pas.
    F::contact($this->ws->id, F::fiche($this->ws->id, 'ZZ Origine A'), 'Zoe', 'ZZPREMIERE', ['email' => 'zoe.partie@b-exemple.test']);
    $origine = F::contact($this->ws->id, $b, 'Zoe', 'ZZPARTIE', ['email' => 'zoe.partie@b-exemple.test']);
    $id = refReponse($this->ws, 'zoe.partie@b-exemple.test');
    $cas === 'entreprise, réponse reliée ailleurs' && refLier($this->ws, $id, $this->contact);
    F::contact($this->ws->id, $b, 'Zoe', 'ZZALIAS', ['email' => 'zoe.partie+salon@b-exemple.test']);
    refLier($this->ws, $stop = refReponse($this->ws, null, 'zoe.autre@exemple.test'), $origine);
    $corbeille && refJeter('zoe.partie@b-exemple.test');
    refRepondre($this, $id, $corbeille ? 'origine_introuvable' : 'envoi_ferme_palier_0'); // la corbeille ne lève jamais le doute
    if ($corbeille) {
        refRelier($this, $id, true);
        refRepondre($this, $id, 'envoi_ferme_palier_0');
    }
    match ($cas) {
        'alias' => DB::table('opt_out')->insert(['email_hash' => ListeSuppression::empreinte('zoe.partie+salon@b-exemple.test'), 'scope' => 'business', 'reason' => 'unsubscribe', 'source' => 'test']),
        'STOP d’une autre adresse' => $this->actingAs($this->owner)->postJson("/api/v1/envoi/reponses/{$stop}/classer", ['classement' => 'stop'])->assertOk(),
        default => NePasDemarcher::exclureSansFin($this->ws->id, (string) DB::table('companies')->where('id', $b)->value('siren')),
    };
    refRepondre($this, $id, $code);
})->with([
    ['entreprise', 'organisation_ecartee'], ['entreprise, réponse reliée ailleurs', 'organisation_ecartee'], ['alias', 'personne_opposee'], ['STOP d’une autre adresse', 'personne_opposee'],
])->with(['vivante' => [false], 'en corbeille' => [true]]);

test('témoin : écrit à l’adresse générale par une inscription, la fiche nommée qui porte aussi cette adresse ne transmet pas son STOP', function () {
    DB::table('envoi_reglages')->insert(['workspace_id' => $this->ws->id, 'cle' => 'envoi.repli_generique', 'valeur' => 'true', 'auteur' => 'fondateur']);
    $entreprise = F::sansSiren($this->ws->id, 'ZZ Accueil');
    $nommee = F::contact($this->ws->id, $entreprise, 'Zoe', 'ZZACCUEIL', ['email' => 'contact@accueil.test']);
    refInscrire($this->ws, $entreprise, F::contact($this->ws->id, $entreprise, 'Alex', 'ZZREPLI'), 'contact@accueil.test', true);
    refLier($this->ws, $stop = refReponse($this->ws, null, 'zoe.autre@exemple.test'), $nommee);
    $this->actingAs($this->owner)->postJson("/api/v1/envoi/reponses/{$stop}/classer", ['classement' => 'stop'])->assertOk();
    refRepondre($this, refReponse($this->ws, 'contact@accueil.test', 'contact@accueil.test'), 'envoi_ferme_palier_0');
});

test('profil LinkedIn opposé sur l’homonyme d’une fusion : la réponse liée à l’autre est fermée, rien n’est inscrit ; témoins : homonyme jamais relié, page d’entreprise', function (bool $fusion, string $profil, string $code) {
    [$gardee, $absorbee] = [F::sansSiren($this->ws->id, 'ZZ Jumelle'), F::sansSiren($this->ws->id, 'ZZ Jumelle')];
    [$garde, $reste] = [F::contact($this->ws->id, $gardee, 'Alex', 'ZZJUMEAU'), F::contact($this->ws->id, $absorbee, 'Alex', 'ZZJUMEAU')];
    $fusion && refFusionner($this->ws, $gardee, $absorbee);
    DB::table('contacts')->where('id', $reste)->update(['linkedin_url' => $profil]); // sur l'homonyme seul
    refLier($this->ws, $id = refReponse($this->ws), $garde);
    refRepondre($this, $id, 'envoi_ferme_palier_0');
    (new RegistreOppositionLinkedin)->inscrire($this->ws->id, 'https://www.linkedin.com/in/zz.jumeau', 'fictive', 'test', 'manuel');
    refRepondre($this, $id, $code);
    expect(DB::table('envoi_oppositions_linkedin')->count())->toBe(1)->and(DB::table('opt_out')->count())->toBe(0)
        ->and(DB::table('contacts')->where('id', $garde)->value('linkedin_url'))->toBeNull();
    DB::statement('ALTER TABLE envoi_oppositions_linkedin RENAME COLUMN empreinte TO zz_empreinte');
    refRepondre($this, $id, $code === 'personne_opposee' ? 'opposition_illisible' : $code); // registre illisible : refus, s'il y a un profil à y chercher
})->with([
    [true, 'https://fr.linkedin.com/in/zz.jumeau?trk=x', 'personne_opposee'], [false, 'https://fr.linkedin.com/in/zz.jumeau?trk=x', 'envoi_ferme_palier_0'], [true, 'https://www.linkedin.com/company/zz.jumeau/', 'envoi_ferme_palier_0'],
]);

test('homonymes d’une fusion annulée depuis : le STOP de l’un ferme encore la réponse liée à l’autre', function () {
    [$gardee, $absorbee] = [F::sansSiren($this->ws->id, 'ZZ Jumelle'), F::sansSiren($this->ws->id, 'ZZ Jumelle')];
    [$garde, $reste] = [F::contact($this->ws->id, $gardee, 'Alex', 'ZZJUMEAU'), F::contact($this->ws->id, $absorbee, 'Alex', 'ZZJUMEAU')];
    refFusionner($this->ws, $gardee, $absorbee);
    WorkspaceContext::run($this->ws->id, fn (): array => app(FusionFiches::class)->annuler($this->ws->id, (int) DB::table('fusions_fiches')->sole()->id, 'test'));
    expect(DB::table('fusions_fiches')->sole()->annulee_at)->not->toBeNull();
    [$id, $stop] = [refReponse($this->ws), refReponse($this->ws, null, 'alex.autre@exemple.test')];
    refLier($this->ws, $id, $garde);
    refLier($this->ws, $stop, $reste);
    refRepondre($this, $id, 'envoi_ferme_palier_0');
    $this->actingAs($this->owner)->postJson("/api/v1/envoi/reponses/{$stop}/classer", ['classement' => 'stop'])->assertOk();
    refRepondre($this, $id, 'personne_opposee');
});

test('opposition posée sur un alias : elle ferme l’adresse sans alias d’une fiche de la même entreprise ; témoins : autre personne, autre entreprise', function (string $alias, bool $memeEntreprise, string $code) {
    $id = refReponse($this->ws);
    refLier($this->ws, $id, $this->contact);
    F::contact($this->ws->id, $memeEntreprise ? $this->entreprise : F::fiche($this->ws->id, 'ZZ Autre'), 'A', 'ZZALIAS', ['email' => $alias]);
    refRepondre($this, $id, 'envoi_ferme_palier_0');
    DB::table('opt_out')->insert(['email_hash' => ListeSuppression::empreinte($alias), 'scope' => 'business', 'reason' => 'unsubscribe', 'source' => 'test']);
    refRepondre($this, $id, $code);
})->with([['Alex.Repond+salon@exemple.test', true, 'personne_opposee'], ['alex.repond.fils+salon@exemple.test', true, 'envoi_ferme_palier_0'], ['alex.repond+salon@exemple.test', false, 'envoi_ferme_palier_0']]);
