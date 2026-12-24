<?php

namespace Tests\Feature\Envoi;

use App\Crm\Doublons\FusionFiches;
use App\Crm\Doublons\Rapprochement;
use App\Crm\NePasDemarcher\NePasDemarcher;
use App\Envoi\Campagnes\DepotCampagnes;
use App\Envoi\Campagnes\SelectionDestinataires;
use App\Envoi\Reponses\ServiceReponses;
use App\Envoi\Reponses\StockerReponse;
use App\Envoi\Sequence\Evenement;
use App\Envoi\Sequence\Inscriptions;
use App\Envoi\Sequence\LecteurFicheDb;
use App\Services\Audit\AuditHashChain;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Envoi\Routes\BaseRoutesEnvoi;
use Tests\Support\ContratOpenApiEnvoi;
use Tests\Support\DoublonsFixtures as F;

/** Recette, suites 7 : « Étendre à toute l'organisation » d'un STOP est vraiment enregistré. Données fictives (example.test), aucun envoi. */
uses(BaseRoutesEnvoi::class)->group('envoi');

const SEO_SIREN = '111111118';

/** Réponse reçue, sans fiche : [id de la réponse, id de l'événement, adresse]. */
function seoReponse(string $ws, string $nom = 'zoe'): array
{
    $adresse = $nom . '@societe-a.example.test';
    $cle = hash('sha256', Str::random(20));
    $evenement = WorkspaceContext::run($ws, fn () => DB::table('envoi_evenements')->insertGetId([
        'workspace_id' => $ws, 'boite' => 'b@example.test', 'uid_validity' => 1, 'uid' => random_int(1, 1_000_000), 'empreinte_message' => $cle,
        'classe' => 'reponse_humaine', 'statut' => 'a_rattacher', 'empreinte_expediteur' => ListeSuppression::empreinte($adresse), 'recu_le' => now(),
    ]));
    app(StockerReponse::class)->enregistrer($ws, $cle, 'Objet de test', 'Texte de test.', $adresse, 'reponse_humaine');

    return [(int) WorkspaceContext::run($ws, fn () => DB::table('envoi_reponses')->where('evenement_id', $evenement)->value('id')), (int) $evenement, $adresse];
}

function seoEntreprise(string $ws, ?string $siren, string $denomination = 'ZZ Societe fictive'): int
{
    return (int) WorkspaceContext::run($ws, fn () => DB::table('companies')->insertGetId(['workspace_id' => $ws, 'siren' => $siren, 'foreign_id' => $siren === null ? 'ZZ-1' : null, 'denomination' => $denomination]));
}

function seoContact(string $ws, int $entreprise, string $adresse): int
{
    return (int) WorkspaceContext::run($ws, fn () => DB::table('contacts')->insertGetId([
        'workspace_id' => $ws, 'company_id' => $entreprise, 'first_name' => 'Zoe', 'last_name' => 'T-' . substr(md5($adresse), 0, 8), 'email' => $adresse, 'email_status' => 'valid', 'created_at' => now(),
    ]));
}

/** Lie la réponse à une fiche, comme le geste « fiche ». */
function seoLier(string $ws, int $reponse, int $contact): void
{
    WorkspaceContext::run($ws, fn () => DB::table('envoi_reponses_classements')->insert([
        'workspace_id' => $ws, 'reponse_id' => $reponse, 'geste' => 'fiche', 'classement' => 'question', 'confiance' => 100, 'auteur' => 'humain', 'contact_id' => $contact, 'cree_le' => now(),
    ]));
}

/** Réponse liée à la fiche d'une entreprise : [réponse, adresse, entreprise]. */
function seoMonde(string $ws, ?string $siren = SEO_SIREN): array
{
    [$id, , $adresse] = seoReponse($ws);
    $e = seoEntreprise($ws, $siren);
    seoLier($ws, $id, seoContact($ws, $e, $adresse));

    return [$id, $adresse, $e];
}

/** @return list<array{0: string, 1: ?string, 2: ?string}> toutes les lignes, tous espaces (siren, siret, fin_le) */
function seoLignes(): array
{
    return array_map(static fn ($l): array => [trim((string) $l->siren), $l->siret, $l->fin_le], DB::select('SELECT siren, siret, fin_le FROM entreprises_ne_pas_demarcher ORDER BY recu_le, id'));
}

function seoOpposees(string $ws): array
{
    return WorkspaceContext::run($ws, fn () => DB::table('envoi_oppositions')->orderBy('id')->pluck('empreinte_adresse')->all());
}

beforeEach(function () {
    $this->ws = $this->espace(true);
    $this->owner = $this->compte($this->ws, 'owner');
    $this->stop = fn (int $id, mixed $etendre = true, string $classement = 'stop') => $this->actingAs($this->owner)
        ->postJson("/api/v1/envoi/reponses/{$id}/classer", ['classement' => $classement, 'toute_organisation' => $etendre]);
});

test('STOP étendu : l’entreprise n’est plus à démarcher, sans date de fin ; une seule personne opposée ; le rejeu n’ajoute rien', function () {
    [$id, $adresse, $e] = seoMonde($this->ws->id);
    $collegue = seoContact($this->ws->id, $e, 'paul@societe-a.example.test');

    foreach ([1, 2] as $_) {
        $r = ($this->stop)($id)->assertOk()->assertJsonPath('resume_crm.extension_organisation', 'enregistree')->assertJsonPath('resume_crm.opposition', true);
        expect(ContratOpenApiEnvoi::ecarts('reponses.yaml', 'ResumeCrm', $r->json('resume_crm')))->toBe([]);
    }

    expect(seoLignes())->toBe([[SEO_SIREN, null, null]])
        ->and(seoOpposees($this->ws->id))->toBe([ListeSuppression::empreinte($adresse)])
        ->and(DB::table('email_suppressions')->where('email_hash', ListeSuppression::empreinte('paul@societe-a.example.test'))->count())->toBe(0)
        ->and(DB::table('opt_out')->where('email_hash', ListeSuppression::empreinte('paul@societe-a.example.test'))->count())->toBe(0)
        ->and(WorkspaceContext::run($this->ws->id, fn () => DB::table('contacts')->where('id', $collegue)->whereNull('deleted_at')->count()))->toBe(1);
});

test('la sélection des envois lit cette ligne : tout l’espace est écarté pour ce SIREN, et les autres espaces aussi', function () {
    [$id] = seoMonde($this->ws->id);
    $autre = $this->espace(true);
    $choisir = function (string $ws, string $siren): array {
        $e = WorkspaceContext::run($ws, fn () => DB::table('companies')->where('workspace_id', $ws)->where('siren', $siren)->value('id')) ?? seoEntreprise($ws, $siren);
        seoContact($ws, (int) $e, Str::random(8) . '@societe-a.example.test');
        $liste = (int) DB::table('listes_manuelles')->insertGetId(['workspace_id' => $ws, 'nom' => 'Liste ' . Str::random(6)]);
        DB::table('listes_manuelles_membres')->insert(['workspace_id' => $ws, 'liste_id' => $liste, 'company_id' => $e, 'origine' => 'coche']);
        $campagne = app(DepotCampagnes::class)->creer($ws, 'Campagne fictive', ['type' => 'liste', 'reference' => (string) $liste, 'libelle' => 'Cible'], [], 1, [], 'le fondateur');

        return (new SelectionDestinataires)->lot($ws, $campagne, 'entreprises')->compteurs;
    };
    expect($choisir($this->ws->id, SEO_SIREN)['ne_pas_demarcher'])->toBe(0);
    ($this->stop)($id)->assertOk();
    expect($choisir($this->ws->id, SEO_SIREN)['ne_pas_demarcher'])->toBe(1)
        ->and($choisir($autre->id, SEO_SIREN)['ne_pas_demarcher'])->toBe(1)
        ->and($choisir($autre->id, '222222226')['ne_pas_demarcher'])->toBe(0);
});

test('un STOP déjà classé puis étendu est pris ; sans extension demandée, rien n’est écrit et la réponse n’en parle pas', function () {
    [$id] = seoMonde($this->ws->id);
    $this->actingAs($this->owner)->postJson("/api/v1/envoi/reponses/{$id}/classer", ['classement' => 'stop'])->assertOk()->assertJsonMissingPath('resume_crm.extension_organisation');
    ($this->stop)($id, false)->assertOk()->assertJsonMissingPath('resume_crm.extension_organisation');
    expect(seoLignes())->toBe([]);
    ($this->stop)($id)->assertOk()->assertJsonPath('resume_crm.extension_organisation', 'enregistree');
    expect(seoLignes())->toBe([[SEO_SIREN, null, null]]);
});

test('entreprise inconnue ou sans SIREN : le STOP de la personne est gardé, et l’extension est dite impossible', function (string $etat) {
    [$id, $adresse] = $etat === 'sans_siren' ? seoMonde($this->ws->id, null) : [seoReponse($this->ws->id)[0], 'zoe@societe-a.example.test'];
    ($this->stop)($id)->assertOk()->assertJsonPath('classement', 'stop')->assertJsonPath('resume_crm.opposition', true)->assertJsonPath('resume_crm.extension_organisation', $etat);
    expect(seoOpposees($this->ws->id))->toBe([ListeSuppression::empreinte($adresse)])->and(seoLignes())->toBe([]);
})->with(['entreprise_inconnue', 'sans_siren']);

test('booléen strict : toute autre valeur est refusée (422) et rien n’est écrit', function (mixed $valeur) {
    [$id] = seoMonde($this->ws->id);
    ($this->stop)($id, $valeur)->assertStatus(422)->assertJsonPath('error', 'validation');
    expect(seoOpposees($this->ws->id))->toBe([])->and(seoLignes())->toBe([]);
})->with([['true'], ['1'], [1], [0], [null], [[]]]);

test('étendre un classement qui n’est pas un STOP : refusé (422), jamais ignoré en silence ; « faux » reste admis', function () {
    [$id] = seoMonde($this->ws->id);
    ($this->stop)($id, true, 'refus')->assertStatus(422);
    ($this->stop)($id, false, 'refus')->assertOk();
    expect(seoLignes())->toBe([]);
});

test('sans fiche liée, l’entreprise vient de l’inscription du destinataire ; deux entreprises possibles : on ne devine pas', function (int $combien) {
    [$id, , $adresse] = seoReponse($this->ws->id);
    $sirens = WorkspaceContext::run($this->ws->id, function () use ($adresse, $combien): array {
        $ws = $this->ws->id;
        $sirens = [];
        foreach (range(1, $combien) as $n) {
            $sid = (string) Str::uuid();
            DB::table('envoi_sequences')->insert(['id' => $sid, 'workspace_id' => $ws, 'nom' => 'Séquence ' . $n, 'fenetre_debut' => 9, 'fenetre_fin' => 17]);
            DB::table('envoi_sequence_etapes')->insert(['workspace_id' => $ws, 'sequence_id' => $sid, 'rang' => 1, 'delai_jours_ouvres' => 0, 'sujet' => 'Sujet', 'corps' => 'Corps']);
            $e = F::fiche($ws, 'ZZ Entreprise ' . $n);
            $service = new Inscriptions(new LecteurFicheDb);
            $inscription = $service->inscrire($ws, $sid, seoContact($ws, $e, $adresse), new \DateTimeImmutable('now'));
            if ($n < $combien) {
                $service->evenement($ws, $inscription, Evenement::REPONSE, new \DateTimeImmutable('now')); // une seule inscription active par adresse
            }
            $sirens[] = trim((string) DB::table('companies')->where('id', $e)->value('siren'));
        }

        return $sirens;
    });
    foreach ([1, 2] as $_) { // au rejeu, l'inscription est déjà fermée par le premier STOP
        ($this->stop)($id)->assertOk()->assertJsonPath('resume_crm.extension_organisation', $combien === 1 ? 'enregistree' : 'entreprise_inconnue');
    }
    expect(seoLignes())->toBe($combien === 1 ? [[$sirens[0], null, null]] : [])->and(seoOpposees($this->ws->id))->toHaveCount(1);
})->with([1, 2]);

test('une fin datée, une levée reçue ailleurs ou une ligne par établissement ne dispensent pas d’écrire', function (string $ou, ?string $siret, ?string $fin) {
    [$id] = seoMonde($this->ws->id);
    $autre = $this->espace(true);
    NePasDemarcher::recevoir($this->ws->id, [['siren' => SEO_SIREN, 'siret' => $siret, 'fin_le' => $ou === 'ici' ? $fin : null]]);
    if ($ou === 'ailleurs') {
        NePasDemarcher::recevoir($autre->id, [['siren' => SEO_SIREN, 'siret' => $siret, 'fin_le' => $fin]]);
    }
    WorkspaceContext::set($this->ws->id);
    DB::statement('SET ROLE "' . str_replace('"', '""', (string) config('database.connections.pgsql_app.username')) . '"');
    try {
        foreach ([1, 2] as $_) {
            $r = app(ServiceReponses::class)->classer($this->ws->id, (string) Str::uuid(), $id, 'stop', false, true);
            expect($r['resume_crm']['extension_organisation'])->toBe('enregistree');
        }
    } finally {
        DB::statement('RESET ROLE');
    }
    $lignes = seoLignes();
    expect($lignes)->toHaveCount($ou === 'ici' ? 2 : 3)->and(end($lignes))->toBe([SEO_SIREN, null, null])
        ->and(NePasDemarcher::exclues($this->ws->id, [SEO_SIREN], '2999-01-01'))->toBe([SEO_SIREN => true]);
})->with([
    'fin future' => ['ici', null, '2027-06-30'],
    'levée ici' => ['ici', null, '2020-01-01'],
    'levée dans un autre espace' => ['ailleurs', null, '2020-01-01'],
    'établissement seul' => ['ici', '11111111800011', null],
]);

test('même transaction que le classement : un échec après l’extension n’en laisse rien, et le STOP se redemande', function () {
    [$id, $adresse] = seoMonde($this->ws->id);
    $casse = new class extends \Exception {};
    DB::listen(function ($q) use (&$arme, $casse): void {
        if (($arme ?? false) && str_contains($q->sql, 'INSERT INTO entreprises_ne_pas_demarcher')) {
            throw $casse;
        }
    });
    $arme = true;
    expect(fn () => app(ServiceReponses::class)->classer($this->ws->id, (string) Str::uuid(), $id, 'stop', false, true))->toThrow($casse::class);
    $arme = false;
    expect(seoLignes())->toBe([])->and(seoOpposees($this->ws->id))->toBe([ListeSuppression::empreinte($adresse)])
        ->and(WorkspaceContext::run($this->ws->id, fn () => DB::table('envoi_reponses_classements')->where('geste', 'classement')->where('auteur', 'humain')->count()))->toBe(0);
    ($this->stop)($id)->assertOk();
    expect(seoLignes())->toBe([[SEO_SIREN, null, null]]);
});

// ── Recette, suites 8 : l'écran sait quelle entreprise un STOP étendu viserait, et si elle est déjà exclue ──

/** Inscription du contact à une séquence, puis son envoi : [inscription, identifiant d'injection]. */
function seoEnvoi(string $ws, int $contact): array
{
    return WorkspaceContext::run($ws, function () use ($ws, $contact): array {
        $sid = (string) Str::uuid();
        DB::table('envoi_sequences')->insert(['id' => $sid, 'workspace_id' => $ws, 'nom' => 'Séquence fictive', 'fenetre_debut' => 9, 'fenetre_fin' => 17]);
        DB::table('envoi_sequence_etapes')->insert(['workspace_id' => $ws, 'sequence_id' => $sid, 'rang' => 1, 'delai_jours_ouvres' => 0, 'sujet' => 'Sujet', 'corps' => 'Corps']);
        $inscription = (new Inscriptions(new LecteurFicheDb))->inscrire($ws, $sid, $contact, new \DateTimeImmutable('now'));
        DB::table('envoi_messages')->insert(['workspace_id' => $ws, 'inscription_id' => $inscription, 'etape' => 1, 'statut' => 'envoye', 'message_id' => 'm-' . Str::uuid() . '@example.test']);

        return [$inscription, (string) DB::table('envoi_injections_locales')->insertGetId(['workspace_id' => $ws, 'cle_idempotence' => "seq-{$inscription}-1", 'adaptateur' => 'faux'], 'id_injection')];
    });
}

/** Fusionne chaque fiche dans la suivante : la dernière est la gardée. */
function seoFusionner(string $ws, int ...$fiches): void
{
    WorkspaceContext::run($ws, function () use ($ws, $fiches): void {
        foreach (array_slice($fiches, 1) as $rang => $garde) {
            app(FusionFiches::class)->fusionner($ws, $garde, $fiches[$rang], Rapprochement::NOM_CP, FusionFiches::MODE_MANUEL, null, null, 'test');
        }
    });
}

/** Première réponse traitée, lue par la route de la liste. */
function seoTraitee(object $test): array
{
    return $test->actingAs($test->owner)->getJson('/api/v1/envoi/reponses?file=traitees')->assertOk()->json('data.0');
}

test('réponses traitées : une ligne STOP dit si l’entreprise est exclue, avant puis après l’extension ; un autre classement n’en parle pas', function () {
    [$id] = seoMonde($this->ws->id);
    ($this->stop)($id, false, 'refus')->assertOk();
    expect(seoTraitee($this))->not->toHaveKey('extension_stop');
    ($this->stop)($id, false)->assertOk();
    expect($ligne = seoTraitee($this))->toHaveKey('extension_stop', ['etat' => 'possible', 'exclue' => false, 'organisation' => 'ZZ Societe fictive'])
        ->and(ContratOpenApiEnvoi::ecarts('commun.yaml', 'ReponseResume', $ligne))->toBe([]);
    ($this->stop)($id)->assertOk()->assertJsonPath('resume_crm.extension_organisation', 'enregistree');
    expect(seoTraitee($this)['extension_stop'])->toBe(['etat' => 'enregistree', 'exclue' => true, 'organisation' => 'ZZ Societe fictive']);
});

test('entreprise exclue par la liste du site : dite exclue, et l’extension reste proposée puisque le site peut la lever ; date passée : pas exclue', function (string $fin, bool $exclue) {
    [$id] = seoMonde($this->ws->id);
    NePasDemarcher::recevoir($this->ws->id, [['siren' => SEO_SIREN, 'siret' => null, 'fin_le' => $fin]]);
    ($this->stop)($id, false)->assertOk();
    expect(seoTraitee($this)['extension_stop'])->toMatchArray(['etat' => 'possible', 'exclue' => $exclue]);
})->with([['2999-01-01', true], ['2020-01-01', false]]);

test('réponse sans fiche, rattachée à un envoi : le détail nomme l’entreprise de cet envoi, et l’extension l’enregistre', function () {
    $ws = $this->ws->id;
    [$id, $evenement] = seoReponse($ws, 'autre-adresse');
    $lire = fn (): array => $this->actingAs($this->owner)->getJson("/api/v1/envoi/reponses/{$id}")->assertOk()->json('reponse');
    expect($lire()['extension_stop'])->toBe(['etat' => 'entreprise_inconnue', 'exclue' => false, 'organisation' => null]);

    [, $injection] = seoEnvoi($ws, seoContact($ws, seoEntreprise($ws, SEO_SIREN), 'zoe@societe-a.example.test'));
    WorkspaceContext::run($ws, fn () => DB::table('envoi_rattachements')->insert(['workspace_id' => $ws, 'evenement_id' => $evenement, 'id_injection' => $injection, 'empreinte_destinataire' => str_repeat('a', 64), 'decide_par' => 'test']));
    expect($lire())->toMatchArray(['organisation' => null, 'extension_stop' => ['etat' => 'possible', 'exclue' => false, 'organisation' => 'ZZ Societe fictive']]);
    ($this->stop)($id)->assertOk()->assertJsonPath('resume_crm.extension_organisation', 'enregistree');
    expect(seoLignes())->toBe([[SEO_SIREN, null, null]])->and($lire()['extension_stop']['etat'])->toBe('enregistree');
});

test('entreprise sans SIREN : le détail le dit avant le geste', function () {
    [$id] = seoMonde($this->ws->id, null);
    $this->actingAs($this->owner)->getJson("/api/v1/envoi/reponses/{$id}")->assertOk()
        ->assertJsonPath('reponse.extension_stop', ['etat' => 'sans_siren', 'exclue' => false, 'organisation' => 'ZZ Societe fictive']);
});

test('rôle applicatif sous RLS : même état ; le STOP d’un autre espace compte, sans rien dire de lui', function () {
    [$id] = seoMonde($this->ws->id);
    [$ailleurs] = seoMonde($this->espace(true)->id);
    $etat = function () use ($id): array {
        WorkspaceContext::set($this->ws->id);
        DB::statement('SET ROLE "' . str_replace('"', '""', (string) config('database.connections.pgsql_app.username')) . '"');
        try {
            return app(ServiceReponses::class)->lire($this->ws->id, $id)['reponse']['extension_stop'];
        } finally {
            DB::statement('RESET ROLE');
        }
    };
    expect($etat())->toBe(['etat' => 'possible', 'exclue' => false, 'organisation' => 'ZZ Societe fictive']);
    $espace = (string) DB::table('envoi_reponses')->where('id', $ailleurs)->value('workspace_id');
    app(ServiceReponses::class)->classer($espace, (string) Str::uuid(), $ailleurs, 'stop', false, true);
    expect($etat())->toBe(['etat' => 'enregistree', 'exclue' => true, 'organisation' => 'ZZ Societe fictive']);
});

test('fiches fusionnées, une fois ou en chaîne A, B, C : le STOP étendu vise la fiche gardée, par la fiche liée comme par l’envoi', function (string $chemin, int $fusions) {
    $this->mock(AuditHashChain::class)->shouldReceive('record')->andReturn(1);
    $ws = $this->ws->id;
    [$id, , $adresse] = seoReponse($ws);
    $a = seoEntreprise($ws, null, 'ZZ Absorbee');
    $contact = seoContact($ws, $a, $adresse);
    $chemin === 'fiche' ? seoLier($ws, $id, $contact) : seoEnvoi($ws, $contact);
    $suite = $fusions === 2 ? [F::fiche($ws, 'ZZ Intermediaire', ['siren' => null])] : [];
    $garde = seoEntreprise($ws, SEO_SIREN, 'ZZ Gardee');
    // Un homonyme sur la première fiche gardée : la personne liée reste alors sur la fiche absorbée, à la corbeille.
    WorkspaceContext::run($ws, fn () => DB::table('contacts')->insert(['workspace_id' => $ws, 'company_id' => $suite[0] ?? $garde, 'first_name' => 'Zoe', 'last_name' => 'T-' . substr(md5($adresse), 0, 8), 'created_at' => now()]));
    seoFusionner($ws, $a, ...[...$suite, $garde]);
    expect((int) WorkspaceContext::run($ws, fn () => DB::table('contacts')->where('id', $contact)->value('company_id')))->toBe($a);

    ($this->stop)($id)->assertOk()->assertJsonPath('resume_crm.extension_organisation', 'enregistree');
    expect(seoLignes())->toBe([[SEO_SIREN, null, null]])->and(seoTraitee($this)['extension_stop'])->toBe(['etat' => 'enregistree', 'exclue' => true, 'organisation' => 'ZZ Gardee']);
})->with(['fiche', 'envoi'])->with([1, 2]);

test('tâche de suivi après fusion : elle vise la fiche gardée ; sans fusion, l’entreprise ou la personne comme avant', function (string $chemin, int $fusions) {
    $this->mock(AuditHashChain::class)->shouldReceive('record')->andReturn(1);
    $ws = $this->ws->id;
    [$id, , $adresse] = seoReponse($ws);
    $a = seoEntreprise($ws, null, 'ZZ Absorbee');
    $contact = seoContact($ws, $a, $adresse);
    $chemin === 'fiche' ? seoLier($ws, $id, $contact) : seoEnvoi($ws, $contact);
    $gardees = array_map(fn (int $n): int => F::fiche($ws, 'ZZ Gardee ' . $n, ['siren' => null]), $fusions === 0 ? [] : range(1, $fusions));
    if ($gardees !== []) {
        WorkspaceContext::run($ws, fn () => DB::table('contacts')->insert(['workspace_id' => $ws, 'company_id' => $gardees[0], 'first_name' => 'Zoe', 'last_name' => 'T-' . substr(md5($adresse), 0, 8), 'created_at' => now()]));
        seoFusionner($ws, $a, ...$gardees);
    }
    $this->actingAs($this->owner)->postJson("/api/v1/envoi/reponses/{$id}/classer", ['classement' => 'pas_maintenant'])->assertOk();
    $tache = WorkspaceContext::run($ws, fn () => DB::table('activities')->where('kind', 'task')->sole());
    expect([$tache->subject_type, (int) $tache->subject_id])->toBe($fusions === 0 && $chemin === 'fiche' ? ['contact', $contact] : ['company', end($gardees) ?: $a]);
})->with(['fiche', 'envoi'])->with([0, 1, 2]);
