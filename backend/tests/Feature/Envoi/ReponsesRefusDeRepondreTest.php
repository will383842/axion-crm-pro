<?php

namespace Tests\Feature\Envoi;

use App\Crm\NePasDemarcher\NePasDemarcher;
use App\Envoi\Conformite\RegistreOppositionManuel;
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
    Log::shouldHaveReceived('error')->once()->withArgs(fn (string $m, array $c): bool => ! str_contains($m . json_encode($c), 'exemple.test'));
})->with([['envoi_oppositions_registre', 'portee'], ['rgpd_requests', 'subject_email'], ['contacts', 'email']]);

test('adresse d’origine introuvable dans les fiches : refus qui dit quoi faire ; reliée à la fiche de la personne, elle peut partir', function () {
    $id = refReponse($this->ws, 'partie@exemple.test');
    expect(refRepondre($this, $id, 'origine_introuvable'))->toContain('Reliez cette réponse à la bonne fiche');
    refLier($this->ws, $id, $this->contact);
    refRepondre($this, $id, 'envoi_ferme_palier_0');
});

test('adresse d’origine introuvable, mais dans une liste : c’est l’opposition qui est dite, même reliée à une fiche', function (string $source, string $code) {
    $id = refReponse($this->ws, 'partie@exemple.test');
    refLier($this->ws, $id, $this->contact);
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
