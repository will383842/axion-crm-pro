<?php

namespace Tests\Feature\Envoi;

use App\Crm\Doublons\FusionFiches;
use App\Crm\Doublons\Rapprochement;
use App\Crm\NePasDemarcher\NePasDemarcher;
use App\Envoi\Campagnes\DepotCampagnes;
use App\Envoi\Campagnes\SelectionDestinataires;
use App\Envoi\Reponses\EffetsClassement;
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
    return (int) WorkspaceContext::run($ws, fn () => DB::table('companies')->insertGetId(['workspace_id' => $ws, 'siren' => $siren, 'foreign_id' => $siren === null ? 'ZZ-' . substr(md5($denomination), 0, 8) : null, 'denomination' => $denomination]));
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

test('chaîne A, B, C : la tâche vise la fiche gardée ou la personne déplacée, puis revient avec elle quand tout est annulé', function (string $chemin, ?int $homonyme) {
    $this->mock(AuditHashChain::class)->shouldReceive('record')->andReturn(1);
    $ws = $this->ws->id;
    [$id, , $adresse] = seoReponse($ws);
    $fiches = [seoEntreprise($ws, null, 'ZZ A'), F::fiche($ws, 'ZZ B', ['siren' => null]), F::fiche($ws, 'ZZ C', ['siren' => null])];
    $contact = seoContact($ws, $fiches[0], $adresse);
    $chemin === 'fiche' ? seoLier($ws, $id, $contact) : seoEnvoi($ws, $contact);
    if ($homonyme !== null) { // la personne s'arrête alors sur la fiche d'avant, à la corbeille
        WorkspaceContext::run($ws, fn () => DB::table('contacts')->insert(['workspace_id' => $ws, 'company_id' => $fiches[$homonyme], 'first_name' => 'Zoe', 'last_name' => 'T-' . substr(md5($adresse), 0, 8), 'created_at' => now()]));
    }
    seoFusionner($ws, ...$fiches);
    $this->actingAs($this->owner)->postJson("/api/v1/envoi/reponses/{$id}/classer", ['classement' => 'pas_maintenant'])->assertOk();
    $sujet = fn (): array => array_values((array) WorkspaceContext::run($ws, fn () => DB::table('activities')->where('kind', 'task')->select('subject_type', 'subject_id')->sole()));
    $personne = $chemin === 'fiche' && $homonyme === null;
    expect($sujet())->toBe($personne ? ['contact', $contact] : ['company', $fiches[2]]);

    foreach (DB::table('fusions_fiches')->where('workspace_id', $ws)->orderByDesc('id')->pluck('id') as $rang => $fusion) {
        WorkspaceContext::run($ws, fn () => app(FusionFiches::class)->annuler($ws, (int) $fusion));
        expect($sujet())->toBe($personne ? ['contact', $contact] : ['company', $fiches[1 - $rang]]);
    }
})->with(['fiche', 'envoi'])->with(['sans homonyme' => null, 'homonyme sur B' => 1, 'homonyme sur C' => 2]);

// ── Recette, suites 9 : l'état des entreprises est lu pour toute la liste à la fois ──

/** SIREN fictif valide (clé de Luhn), différent pour chaque numéro. */
function seoSiren(int $n): string
{
    $base = sprintf('9%07d', $n);
    $somme = 0;
    foreach (array_reverse(str_split($base)) as $rang => $c) {
        $x = (int) $c * ($rang % 2 === 0 ? 2 : 1);
        $somme += $x > 9 ? $x - 9 : $x;
    }

    return $base . ((10 - $somme % 10) % 10);
}

/** Exécute sous le rôle applicatif, soumis à la RLS, dans le contexte de l'espace. */
function seoSousRoleApplicatif(string $ws, \Closure $faire): mixed
{
    WorkspaceContext::set($ws);
    DB::statement('SET ROLE "' . str_replace('"', '""', (string) config('database.connections.pgsql_app.username')) . '"');
    try {
        expect(DB::selectOne('SELECT rolbypassrls OR rolsuper AS oui FROM pg_roles WHERE rolname = current_user')->oui)->toBeFalse();

        return $faire();
    } finally {
        DB::statement('RESET ROLE');
    }
}

function seoRattacher(string $ws, int $evenement, string $injection): void
{
    WorkspaceContext::run($ws, fn () => DB::table('envoi_rattachements')->insert(['workspace_id' => $ws, 'evenement_id' => $evenement, 'id_injection' => $injection, 'empreinte_destinataire' => str_repeat('a', 64), 'decide_par' => 'test']));
}

/** STOP humain déjà classé, écrit tel quel. */
function seoClasserStop(string $ws, int ...$reponses): void
{
    WorkspaceContext::run($ws, fn () => DB::table('envoi_reponses_classements')->insert(array_map(
        fn (int $r): array => ['workspace_id' => $ws, 'reponse_id' => $r, 'geste' => 'classement', 'classement' => 'stop', 'confiance' => 100, 'auteur' => 'humain', 'cree_le' => now()],
        array_values($reponses),
    )));
}

/** @return array<int, array<string, mixed>|null> état de l'entreprise de chaque ligne de la liste, par réponse */
function seoEtatsListe(string $ws): array
{
    return array_column(app(ServiceReponses::class)->lister($ws, 'traitees', null, null, 1, 100)['data'], 'extension_stop', 'id');
}

/**
 * Le calcul UNITAIRE, celui de l'écriture : `EffetsClassement::entreprises`, `stopEnVigueur`, `exclues`, une réponse à la fois.
 *
 * @return array{etat: string, exclue: bool, organisation: string|null}
 */
function seoEtatUnitaire(string $ws, int $reponse): array
{
    return WorkspaceContext::run($ws, function () use ($ws, $reponse): array {
        $l = DB::table('envoi_reponses')->where('id', $reponse)->first(['id', 'evenement_id', 'empreinte_expediteur']);
        $entreprises = (new EffetsClassement)->entreprises($ws, $l);
        if (count($entreprises) !== 1) {
            return ['etat' => 'entreprise_inconnue', 'exclue' => false, 'organisation' => null];
        }
        $siren = reset($entreprises);
        $nom = DB::table('companies')->where('id', array_key_first($entreprises))->value('denomination');
        if (preg_match('/^[0-9]{9}$/D', $siren) !== 1) {
            return ['etat' => 'sans_siren', 'exclue' => false, 'organisation' => $nom];
        }

        return ['etat' => NePasDemarcher::stopEnVigueur($siren) ? 'enregistree' : 'possible', 'exclue' => NePasDemarcher::exclues($ws, [$siren]) !== [], 'organisation' => $nom];
    });
}

/**
 * Une réponse par cas, toutes classées STOP.
 *
 * @return array<string, array{0: int, 1: array{0: string, 1: bool, 2: string|null}}> cas => [réponse, [état, exclue, organisation] attendus]
 */
function seoTousLesCas(string $ws, string $autre): array
{
    $n = 0;
    $monde = function (string $cas, ?string $siren) use ($ws, &$n): array {
        [$id, $evenement, $adresse] = seoReponse($ws, 'p' . ++$n);

        return [$id, $evenement, $adresse, seoEntreprise($ws, $siren, 'ZZ ' . $cas)];
    };
    $parFiche = function (string $cas, ?string $siren) use ($ws, $monde): array {
        [$id, , $adresse, $e] = $monde($cas, $siren);
        seoLier($ws, $id, seoContact($ws, $e, $adresse));

        return [$id, $e];
    };
    $cas = [];

    [$id] = $parFiche('simple', seoSiren(1));
    $cas['fiche simple'] = [$id, ['possible', false, 'ZZ simple']];

    // Un homonyme sur la fiche gardée : la personne liée reste sur la fiche absorbée, à la corbeille.
    [$id, $a] = $parFiche('absorbee', null);
    $garde = seoEntreprise($ws, seoSiren(3), 'ZZ gardee');
    WorkspaceContext::run($ws, fn () => DB::table('contacts')->insert(['workspace_id' => $ws, 'company_id' => $garde, 'first_name' => 'Zoe', 'created_at' => now(),
        'last_name' => DB::table('contacts')->where('company_id', $a)->value('last_name')]));
    seoFusionner($ws, $a, $garde);
    $cas['fiche fusionnée'] = [$id, ['possible', false, 'ZZ gardee']];

    // Par l'envoi, l'inscription reste sur la fiche absorbée : la chaîne A, B, C se suit entièrement.
    [$id, $evenement, , $a] = $monde('A', null);
    [, $injection] = seoEnvoi($ws, seoContact($ws, $a, 'chaine@societe-a.example.test'));
    seoRattacher($ws, $evenement, $injection);
    seoFusionner($ws, $a, seoEntreprise($ws, null, 'ZZ B'), seoEntreprise($ws, seoSiren(4), 'ZZ C'));
    NePasDemarcher::exclureSansFin($ws, seoSiren(4));
    $cas['chaîne A, B, C par l’envoi rattaché, déjà étendue'] = [$id, ['enregistree', true, 'ZZ C']];

    // La fiche gardée n'a pas de SIREN : celui de l'absorbée reste.
    [$id, $evenement, , $a] = $monde('absorbee avec SIREN', seoSiren(5));
    [, $injection] = seoEnvoi($ws, seoContact($ws, $a, 'gardee-sans@societe-a.example.test'));
    seoRattacher($ws, $evenement, $injection);
    seoFusionner($ws, $a, seoEntreprise($ws, null, 'ZZ gardee sans SIREN'));
    $cas['fiche gardée sans SIREN'] = [$id, ['possible', false, 'ZZ gardee sans SIREN']];

    foreach (['id_injection', 'id_injection_serveur'] as $rang => $colonne) {
        [$id, $evenement, , $e] = $monde($colonne, seoSiren(6 + $rang));
        [$inscription, $injection] = seoEnvoi($ws, seoContact($ws, $e, $colonne . '@societe-a.example.test'));
        WorkspaceContext::run($ws, function () use ($ws, $colonne, $inscription, $injection): void {
            // La clé locale ne désigne plus l'inscription : seule la colonne du message la donne.
            $propre = (string) DB::table('envoi_injections_locales')->insertGetId(['workspace_id' => $ws, 'cle_idempotence' => 'autre-' . $injection, 'adaptateur' => 'faux'], 'id_injection');
            DB::table('envoi_messages')->where('inscription_id', $inscription)->update([$colonne => $propre]);
        });
        $propre = (string) WorkspaceContext::run($ws, fn () => DB::table('envoi_messages')->where('inscription_id', $inscription)->value($colonne));
        seoRattacher($ws, $evenement, $propre);
        $cas['message retrouvé par ' . $colonne] = [$id, ['possible', false, 'ZZ ' . $colonne]];
    }

    [$id, , $adresse, $e] = $monde('par adresse', seoSiren(8));
    seoEnvoi($ws, seoContact($ws, $e, $adresse));
    $cas['inscription de la même adresse'] = [$id, ['possible', false, 'ZZ par adresse']];

    [$id] = $parFiche('sans SIREN', null);
    $cas['sans SIREN'] = [$id, ['sans_siren', false, 'ZZ sans SIREN']];

    $cas['inconnue'] = [seoReponse($ws, 'inconnue')[0], ['entreprise_inconnue', false, null]];

    [$id] = $parFiche('stop ailleurs', seoSiren(9));
    WorkspaceContext::run($autre, fn () => NePasDemarcher::exclureSansFin($autre, seoSiren(9)));
    $cas['origine stop, autre espace'] = [$id, ['enregistree', true, 'ZZ stop ailleurs']];

    foreach ([[10, null, null, true], [11, null, '2999-01-01', true], [12, null, '2020-01-01', false], [13, seoSiren(13) . '00011', null, true]] as [$k, $siret, $fin, $exclue]) {
        [$id] = $parFiche('site ' . $k, seoSiren($k));
        NePasDemarcher::recevoir($ws, [['siren' => seoSiren($k), 'siret' => $siret, 'fin_le' => $fin]]);
        $cas['origine site ' . $k] = [$id, ['possible', $exclue, 'ZZ site ' . $k]];
    }

    [$id] = $parFiche('stop puis levee', seoSiren(14));
    WorkspaceContext::run($ws, fn () => NePasDemarcher::exclureSansFin($ws, seoSiren(14)));
    NePasDemarcher::recevoir($ws, [['siren' => seoSiren(14), 'siret' => null, 'fin_le' => '2020-01-01']]);
    $cas['stop, puis levée du site'] = [$id, ['enregistree', true, 'ZZ stop puis levee']];

    [$id] = $parFiche('deux gestes', seoSiren(15));
    seoLier($ws, $id, seoContact($ws, seoEntreprise($ws, seoSiren(16), 'ZZ derniere fiche'), 'autre-fiche@societe-a.example.test'));
    $cas['deux fiches liées, la dernière compte'] = [$id, ['possible', false, 'ZZ derniere fiche']];

    seoClasserStop($ws, ...array_values(array_column($cas, 0)));

    return $cas;
}

test('liste des STOP : l’état calculé par lot est exactement celui du calcul unitaire de l’écriture, cas par cas', function (bool $roleApplicatif) {
    $this->mock(AuditHashChain::class)->shouldReceive('record')->andReturn(1);
    $ws = $this->ws->id;
    $cas = seoTousLesCas($ws, $this->espace(true)->id);
    $lire = fn (): array => [seoEtatsListe($ws), array_map(fn (array $c): array => seoEtatUnitaire($ws, $c[0]), $cas),
        array_map(fn (array $c): array => app(ServiceReponses::class)->lire($ws, $c[0])['reponse']['extension_stop'], $cas)];
    [$liste, $unitaires, $details] = $roleApplicatif ? seoSousRoleApplicatif($ws, $lire) : $lire();

    expect($liste)->toHaveCount(count($cas));
    foreach ($cas as $nom => [$id, $attendu]) {
        expect($unitaires[$nom])->toBe(array_combine(['etat', 'exclue', 'organisation'], $attendu), "témoin, calcul unitaire : {$nom}")
            ->and($liste[$id])->toBe($unitaires[$nom], "liste : {$nom}")
            ->and($details[$nom])->toBe($unitaires[$nom], "détail : {$nom}");
    }
    // Et l'écriture elle-même rend ce que la liste annonçait.
    foreach ($cas as $nom => [$id]) {
        $rendu = app(ServiceReponses::class)->classer($ws, (string) Str::uuid(), $id, 'stop', false, true);
        expect($rendu['resume_crm']['extension_organisation'])->toBe($liste[$id]['etat'] === 'possible' ? 'enregistree' : $liste[$id]['etat'], "écriture : {$nom}");
    }
})->with(['propriétaire' => false, 'rôle applicatif sous RLS' => true]);

test('liste des STOP : le nombre de requêtes ne dépend pas du nombre de lignes', function () {
    $ws = $this->ws->id;
    $ajouter = function (int $de, int $a) use ($ws): void {
        foreach (range($de, $a) as $n) {
            [$id, , $adresse] = seoReponse($ws, 'fiche' . $n);
            seoLier($ws, $id, seoContact($ws, seoEntreprise($ws, seoSiren($n), 'ZZ ' . $n), $adresse));
            [$envoi, $evenement] = seoReponse($ws, 'envoi' . $n);
            seoRattacher($ws, $evenement, seoEnvoi($ws, seoContact($ws, seoEntreprise($ws, seoSiren(100 + $n), 'ZZ envoi ' . $n), 'dest' . $n . '@societe-a.example.test'))[1]);
            seoClasserStop($ws, $id, $envoi);
        }
    };
    $requetes = 0;
    DB::listen(function () use (&$requetes): void {
        $requetes++;
    });
    $mesurer = function (int $lignes) use ($ws, &$requetes): int {
        $requetes = 0;
        $etats = seoEtatsListe($ws);
        $faites = $requetes;
        expect(array_column($etats, 'etat'))->toBe(array_fill(0, $lignes, 'possible'));

        return $faites;
    };
    $ajouter(1, 1);
    $deux = $mesurer(2);
    $ajouter(2, 12);
    expect($mesurer(24))->toBe($deux)->and($deux)->toBeLessThanOrEqual(22);
});

test('état illisible : la liste et le détail restent lisibles et le disent inconnu, jamais « non exclue » ; le STOP reste possible', function () {
    [$id] = seoMonde($this->ws->id);
    ($this->stop)($id, false)->assertOk();
    expect(seoTraitee($this)['extension_stop']['etat'])->toBe('possible');
    // Vraie erreur SQL : la transaction serait perdue sans point de reprise.
    DB::statement('ALTER FUNCTION ne_pas_demarcher_exclues(text[], date) RENAME TO zz_absente');

    $inconnu = ['etat' => 'inconnu', 'exclue' => null, 'organisation' => null];
    $ligne = seoTraitee($this);
    expect($ligne)->toMatchArray(['id' => (string) $id, 'classement' => 'stop', 'organisation' => 'ZZ Societe fictive', 'extension_stop' => $inconnu])
        ->and(ContratOpenApiEnvoi::ecarts('commun.yaml', 'ReponseResume', $ligne))->toBe([]);
    $this->actingAs($this->owner)->getJson("/api/v1/envoi/reponses/{$id}")->assertOk()->assertJsonPath('reponse.extension_stop', $inconnu)->assertJsonCount(1, 'fil');
    ($this->stop)($id)->assertOk()->assertJsonPath('resume_crm.extension_organisation', 'enregistree');
});

test('rôle applicatif sous RLS : fiche fusionnée et réponse rattachée par l’envoi, lues puis étendues', function (string $chemin) {
    $this->mock(AuditHashChain::class)->shouldReceive('record')->andReturn(1);
    $ws = $this->ws->id;
    [$id, $evenement, $adresse] = seoReponse($ws);
    $e = seoEntreprise($ws, $chemin === 'fiche fusionnée' ? null : SEO_SIREN, 'ZZ Premiere');
    $contact = seoContact($ws, $e, $chemin === 'fiche fusionnée' ? $adresse : 'destinataire@societe-a.example.test');
    if ($chemin === 'fiche fusionnée') {
        seoLier($ws, $id, $contact);
        $garde = seoEntreprise($ws, SEO_SIREN, 'ZZ Gardee');
        WorkspaceContext::run($ws, fn () => DB::table('contacts')->insert(['workspace_id' => $ws, 'company_id' => $garde, 'first_name' => 'Zoe', 'last_name' => 'T-' . substr(md5($adresse), 0, 8), 'created_at' => now()]));
        seoFusionner($ws, $e, $garde);
    } else {
        seoRattacher($ws, $evenement, seoEnvoi($ws, $contact)[1]);
    }
    $nom = $chemin === 'fiche fusionnée' ? 'ZZ Gardee' : 'ZZ Premiere';
    seoSousRoleApplicatif($ws, function () use ($ws, $id, $nom): void {
        $service = app(ServiceReponses::class);
        $service->classer($ws, (string) Str::uuid(), $id, 'stop');
        expect(seoEtatsListe($ws)[$id])->toBe(['etat' => 'possible', 'exclue' => false, 'organisation' => $nom]);
        expect($service->classer($ws, (string) Str::uuid(), $id, 'stop', false, true)['resume_crm']['extension_organisation'])->toBe('enregistree')
            ->and(seoEtatsListe($ws)[$id])->toBe(['etat' => 'enregistree', 'exclue' => true, 'organisation' => $nom]);
    });
    expect(seoLignes())->toBe([[SEO_SIREN, null, null]])->and(seoOpposees($ws))->toBe([ListeSuppression::empreinte($adresse)]);
})->with(['fiche fusionnée', 'envoi rattaché']);
