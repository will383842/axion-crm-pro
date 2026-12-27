<?php

use App\Envoi\Campagnes\ConstructionSequence;
use App\Envoi\Campagnes\DepotCampagnes;
use App\Envoi\Campagnes\GestesCampagne;
use App\Envoi\Campagnes\LectureCampagnes;
use App\Envoi\Campagnes\MaterialisationCampagne;
use App\Envoi\Campagnes\MaterialisationRefusee;
use App\Envoi\Campagnes\ReetalementStock;
use App\Envoi\Campagnes\RepliGenerique;
use App\Envoi\Campagnes\SelectionDestinataires;
use App\Envoi\Creation\ServiceMessagesTypes;
use App\Envoi\Depot\DepotSocle;
use App\Envoi\Exceptions\CampagneRefusee;
use App\Envoi\Sequence\JoursOuvres;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\Support\BancCampagne;
use Tests\Support\EntreprisesOrdinaires as O;
use Tests\TestCase;

/*
 * « Changer la date » déplace vraiment les premiers messages, que la préparation ait eu lieu avant ou après. Joué sous le rôle applicatif et
 * sous le propriétaire. Horloge figée au lundi 16/11/2026, 7 h (Paris). Données fictives (`*.example.test`), aucun envoi.
 */
uses(TestCase::class, RefreshDatabase::class)->group('envoi');

const CDE_MODES = ['app', 'proprio'];

function cdeLe(string $quand): DateTimeImmutable
{
    return new DateTimeImmutable($quand, new DateTimeZone('Europe/Paris'));
}

beforeEach(function () {
    config(['envoi.plafond_jour' => 20]);
    Carbon::setTestNow(cdeLe('2026-11-16 07:00'));
});

afterEach(function () {
    MaterialisationCampagne::$niveauTolere = 0;
    Carbon::setTestNow();
});

/** Campagne « programmee » de $n entreprises, départ saisi au mercredi 18/11 (J+2). @return array{string, string} espace, campagne */
function cdeProgrammee(int $n = 3, ?string $debut = '2026-11-18 09:00', int $premierDelai = 0): array
{
    $ws = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $ws, 'name' => 'Cde', 'slug' => 'cde-' . substr($ws, 0, 8), 'created_at' => now(), 'updated_at' => now()]);
    $liste = (int) DB::table('listes_manuelles')->insertGetId(['workspace_id' => $ws, 'nom' => 'Liste']);
    for ($i = 1; $i <= $n; $i++) {
        $e = (int) DB::table('companies')->insertGetId(O::fiche($ws, ['workspace_id' => $ws, 'denomination' => 'Société fictive', 'discovery_source' => 'insee']));
        DB::table('contacts')->insert(['workspace_id' => $ws, 'company_id' => $e, 'first_name' => 'Prenom', 'last_name' => 'Nom' . $i, 'email' => "prenom.nom{$i}.{$e}@societe.example.test", 'email_status' => 'valid']);
        DB::table('listes_manuelles_membres')->insert(['workspace_id' => $ws, 'liste_id' => $liste, 'company_id' => $e, 'origine' => 'coche']);
    }
    $sequence = [];
    foreach ([$premierDelai, 3] as $i => $delai) {
        $m = app(ServiceMessagesTypes::class)->creer($ws, 'Etape ' . ($i + 1), 'Objet ' . ($i + 1), 'Corps ' . ($i + 1), 'le fondateur');
        app(ServiceMessagesTypes::class)->valider($ws, $m['id'], 1);
        $sequence[] = ['etape' => $i + 1, 'message_id' => $m['id'], 'delai_jours' => $delai];
    }
    $contenu = ['sequence' => $sequence] + ($debut === null ? [] : ['debut_le' => cdeLe($debut)->format('c')]);
    $depot = app(DepotCampagnes::class);
    $id = $depot->creer($ws, 'Campagne fictive', ['type' => 'liste', 'reference' => (string) $liste, 'libelle' => 'Liste fictive'], [], 2, ['contenu' => $contenu, 'etapes_faites' => []], 'le fondateur');
    cdeValider($ws, $id);

    return [$ws, $id];
}

/** Brouillon -> programmée, par la matrice réelle ; la validation est datée de dix minutes (délai d'annulation clos). */
function cdeValider(string $ws, string $id): void
{
    foreach (['a_valider', 'programmee'] as $vers) {
        $version = (int) DB::table('envoi_campagnes')->where('id', $id)->value('version');
        app(DepotCampagnes::class)->transitionner($ws, $id, $vers, $version, 'le fondateur', 'test', 'cle-cde-' . Str::random(12));
    }
    DB::statement("SET LOCAL session_replication_role = 'replica'");   // journal en ajout seul
    DB::table('envoi_campagnes_journal')->where('campagne_id', $id)->update(['cree_le' => DB::raw("now() - interval '10 minutes'")]);
    DB::statement("SET LOCAL session_replication_role = 'origin'");
}

function cdeSous(string $mode, Closure $f): mixed
{
    MaterialisationCampagne::$niveauTolere = DB::transactionLevel();
    if ($mode === 'proprio') {
        return $f();
    }
    DB::statement('SET LOCAL ROLE "' . str_replace('"', '""', (string) config('database.connections.pgsql_app.username')) . '"');
    try {
        return $f();
    } finally {
        DB::statement('RESET ROLE');
    }
}

function cdePreparer(string $ws, string $id): void
{
    app(MaterialisationCampagne::class)->materialiser($ws, $id, cdeLe('2026-11-16 07:00'));
}

function cdeChanger(string $ws, string $id, string $le, ?string $cle = null): stdClass
{
    return app(GestesCampagne::class)->changerDate($ws, $id, cdeLe($le), 'le fondateur', $cle);
}

/** @return list<string> échéances (Paris), croissantes */
function cdeEcheances(string $ws): array
{
    return WorkspaceContext::run($ws, fn (): array => DB::table('envoi_inscriptions')->where('workspace_id', $ws)->orderBy('prochaine_echeance')->orderBy('id')
        ->selectRaw("to_char(prochaine_echeance AT TIME ZONE 'Europe/Paris', 'YYYY-MM-DD HH24:MI:SS') AS e")->pluck('e')->all());
}

/** Toutes les échéances tiennent : pas avant $le, jours ouvrés, dans la fenêtre 9 h - 17 h, $plafond par jour au plus. */
function cdeVerifier(array $echeances, string $le, int $n, string $contexte, int $plafond = 20): void
{
    expect($echeances)->toHaveCount($n, $contexte);
    foreach ($echeances as $e) {
        expect($e >= $le)->toBeTrue("{$contexte} : {$e} avant {$le}")->and(JoursOuvres::estOuvre(cdeLe($e)))->toBeTrue("{$contexte} : {$e}")
            ->and(substr($e, 11) >= '09:00:00' && substr($e, 11) < '17:00:00')->toBeTrue("{$contexte} : {$e}");
    }
    expect(max(array_count_values(array_map(fn (string $e): string => substr($e, 0, 10), $echeances))))->toBeLessThanOrEqual($plafond, $contexte);
}

/** Copie $n fois l'inscription préparée (contacts fictifs, sans fiche). */
function cdeGonfler(string $ws, int $n): void
{
    DB::statement("INSERT INTO envoi_inscriptions (workspace_id, sequence_id, population, contact_id, entreprise_id, empreinte_adresse, prochaine_echeance, version_figee)
        SELECT i.workspace_id, i.sequence_id, i.population, 900000000 + g, 900000000 + g, encode(sha256(('fictif' || g || i.workspace_id)::bytea), 'hex'), i.prochaine_echeance, i.version_figee
          FROM (SELECT * FROM envoi_inscriptions WHERE workspace_id = ? LIMIT 1) i, generate_series(1, ?::int) g", [$ws, $n]);
}

test('reculer (J+40) et avancer (J+1), avant ou après la préparation : les échéances suivent la date affichée', function () {
    foreach (CDE_MODES as $mode) {
        foreach (['2026-12-28 09:00' => '2026-12-28', '2026-11-17 09:00' => '2026-11-17'] as $le => $jour) {
            foreach (['avant', 'après'] as $ordre) {
                [$ws, $id] = cdeProgrammee();
                $c = cdeSous($mode, function () use ($ws, $id, $le, $ordre): stdClass {
                    if ($ordre === 'après') {
                        cdePreparer($ws, $id);
                    }
                    $c = cdeChanger($ws, $id, $le);
                    if ($ordre === 'avant') {
                        cdePreparer($ws, $id);
                    }

                    return $c;
                });
                $echeances = cdeEcheances($ws);
                cdeVerifier($echeances, $le, 3, "{$mode}, {$le}, changée {$ordre} la préparation");
                expect(substr($echeances[2], 0, 10))->toBe($jour)
                    ->and(LectureCampagnes::exposer($c)['prochain_envoi_le'])->toBe(cdeLe($le)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'));
            }
        }
    }
});

test('avancer à tout de suite : jamais avant la fin du délai d\'annulation, ni hors fenêtre', function () {
    [$ws, $id] = cdeProgrammee();
    DB::statement("SET LOCAL session_replication_role = 'replica'");
    DB::table('envoi_campagnes_journal')->where('campagne_id', $id)->update(['cree_le' => DB::raw('now()')]);
    DB::statement("SET LOCAL session_replication_role = 'origin'");
    cdeSous('app', function () use ($ws, $id): void {
        cdeChanger($ws, $id, '2026-11-16 07:01');
        expect(fn () => cdePreparer($ws, $id))->toThrow(MaterialisationRefusee::class);   // délai ouvert : ni séquence, ni inscription
    });
    expect(cdeEcheances($ws))->toBe([])->and(DB::table('envoi_campagnes')->where('id', $id)->value('sequence_id'))->toBeNull();
});

test('week-end et jour férié : le premier jour ouvré suivant, après le délai du premier message', function () {
    foreach (['2026-11-21 03:00' => '2026-11-23', '2026-12-25 10:00' => '2026-12-28'] as $le => $attendu) {
        [$ws, $id] = cdeProgrammee();
        cdeSous('app', function () use ($ws, $id, $le): void {
            cdePreparer($ws, $id);
            cdeChanger($ws, $id, $le);
        });
        cdeVerifier(cdeEcheances($ws), $le, 3, $le);
        expect(substr(cdeEcheances($ws)[2], 0, 10))->toBe($attendu);
    }
    [$ws, $id] = cdeProgrammee(3, '2026-11-18 09:00', 2);
    cdeSous('app', function () use ($ws, $id): void {
        cdePreparer($ws, $id);
        cdeChanger($ws, $id, '2026-12-03 09:00');   // jeudi, plus deux jours ouvrés
    });
    expect(substr(cdeEcheances($ws)[0], 0, 10))->toBe('2026-12-07');
});

test('préparation en cours pendant le changement : le lot calculé sur l\'ancienne date n\'est pas écrit, la reprise suit la nouvelle', function () {
    foreach (CDE_MODES as $mode) {
        [$ws, $id] = cdeProgrammee(5);
        $lots = 0;
        // Le deuxième lot est déjà lu quand la personne change la date.
        DB::listen(function ($q) use (&$lots, $ws, $id): void {
            if (str_starts_with($q->sql, 'SELECT DISTINCT ON (empreinte_adresse)') && in_array($ws, $q->bindings, true) && ++$lots === 2) {
                cdeChanger($ws, $id, '2026-12-28 09:00');
            }
        });
        $service = new MaterialisationCampagne(app(DepotCampagnes::class), new SelectionDestinataires, app(ConstructionSequence::class), app(DepotSocle::class), 2, 5);
        $motif = cdeSous($mode, function () use ($service, $ws, $id): ?string {
            try {
                $service->materialiser($ws, $id, cdeLe('2026-11-16 07:00'));

                return null;
            } catch (MaterialisationRefusee $e) {
                return $e->reessayable ? $e->motif : 'definitif';
            }
        });
        expect($motif)->toBe('concurrence', $mode);
        cdeVerifier(cdeEcheances($ws), '2026-12-28 09:00', 2, "{$mode}, premier lot déplacé");
        cdeSous($mode, fn () => $service->materialiser($ws, $id, cdeLe('2026-11-16 07:01')));
        cdeVerifier(cdeEcheances($ws), '2026-12-28 09:00', 5, "{$mode}, préparation finie");
    }
});

test('campagne en cours ou en pause : refus inchangé, aucune échéance ne bouge', function () {
    foreach (CDE_MODES as $mode) {
        [$ws, $id] = cdeProgrammee();
        cdeSous($mode, function () use ($ws, $id, $mode): void {
            cdePreparer($ws, $id);
            $avant = cdeEcheances($ws);
            expect($avant)->toHaveCount(3);
            foreach (['lancer', 'pause'] as $geste) {
                app(GestesCampagne::class)->{$geste}($ws, $id, 'le fondateur', null);
                expect(fn () => cdeChanger($ws, $id, '2026-12-28 09:00'))->toThrow(CampagneRefusee::class)
                    ->and(cdeEcheances($ws))->toBe($avant, "{$mode} {$geste}");
            }
        });
    }
});

test('deux changements de suite, rejeu et double clic : la dernière date gagne, chaque effet n\'a lieu qu\'une fois', function () {
    [$ws, $id] = cdeProgrammee();
    $validee = DB::table('envoi_campagnes')->where('id', $id)->first(['nom', 'cible', 'boites', 'saisie']);
    cdeSous('app', function () use ($ws, $id): void {
        cdePreparer($ws, $id);
        cdeChanger($ws, $id, '2026-12-28 09:00', 'cle-premiere');
        cdeChanger($ws, $id, '2026-12-02 09:00', 'cle-seconde');
        $etat = fn (): array => WorkspaceContext::run($ws, fn (): array => [cdeEcheances($ws), DB::table('envoi_campagnes')->where('id', $id)->value('version'), DB::table('envoi_journal_commandes')->where('workspace_id', $ws)->where('commande', 'campagne.date')->count()]);
        $avant = $etat();
        cdeVerifier($avant[0], '2026-12-02 09:00', 3, 'deux changements');
        expect(substr($avant[0][2], 0, 10))->toBe('2026-12-02')->and($avant[2])->toBe(2);
        cdeChanger($ws, $id, '2026-12-28 09:00', 'cle-premiere');   // rejeu de la première demande
        cdeChanger($ws, $id, '2026-12-02 09:00');                   // double clic sans clé
        expect($etat())->toBe($avant);
    });
    expect(DB::table('envoi_campagnes')->where('id', $id)->first(['nom', 'cible', 'boites', 'saisie']))->toEqual($validee);
});

test('autre espace : introuvable, et ses échéances ne bougent pas', function () {
    foreach (CDE_MODES as $mode) {
        [$ws, $id] = cdeProgrammee();
        [$autre, $sien] = cdeProgrammee();
        cdeSous($mode, function () use ($ws, $id, $autre, $sien): void {
            cdePreparer($ws, $id);
            cdePreparer($autre, $sien);
            $avant = cdeEcheances($autre);
            expect(fn () => cdeChanger($autre, $id, '2026-12-28 09:00'))->toThrow(CampagneRefusee::class);
            cdeChanger($ws, $id, '2026-12-28 09:00');
            expect(cdeEcheances($autre))->toBe($avant)->not->toBe([]);
        });
    }
});

test('1 000 inscriptions : quotas tenus avec une autre campagne en place, nombre de requêtes constant', function () {
    $requetes = [];
    $compte = 0;
    DB::listen(function () use (&$compte): void {
        $compte++;
    });
    foreach ([10, 1000] as $n) {
        [$ws, $id] = cdeProgrammee(1);
        cdePreparerProprio($ws, $id);
        cdeGonfler($ws, $n - 1);
        // Une autre séquence tient déjà quinze des vingt places du 28/12.
        $autre = (string) Str::uuid();
        DB::table('envoi_sequences')->insert(['id' => $autre, 'workspace_id' => $ws, 'nom' => 'Séquence libre']);
        for ($i = 0; $i < 15; $i++) {
            DB::table('envoi_inscriptions')->insert(['workspace_id' => $ws, 'sequence_id' => $autre, 'contact_id' => 800000000 + $i, 'entreprise_id' => 1, 'empreinte_adresse' => ListeSuppression::empreinte("libre{$i}.{$ws}@societe.example.test"),
                'prochaine_echeance' => '2026-12-28 10:00:00+01', 'version_figee' => '{}']);
        }
        $compte = 0;
        cdeSous('app', fn () => cdeChanger($ws, $id, '2026-12-28 09:00'));
        $requetes[] = $compte;
        cdeVerifier(cdeEcheances($ws), '2026-12-28 09:00', $n + 15, "{$n} inscriptions");
    }
    expect($requetes[1])->toBe($requetes[0]);
});

function cdePreparerProprio(string $ws, string $id): void
{
    cdeSous('proprio', fn () => cdePreparer($ws, $id));
}

test('replis sur l\'adresse générale : leur plafond par jour tient aussi après le changement', function () {
    [$ws, $id] = cdeProgrammee(1);
    cdePreparerProprio($ws, $id);
    cdeGonfler($ws, 30);
    DB::statement("SET LOCAL session_replication_role = 'replica'");   // le repli est posé sans passer par la sélection
    DB::statement("UPDATE envoi_inscriptions SET repli_generique = true, version_figee = jsonb_set(version_figee, '{etapes}', jsonb_build_array(version_figee->'etapes'->0)) WHERE workspace_id = ? AND contact_id BETWEEN 900000001 AND 900000012", [$ws]);
    DB::statement("SET LOCAL session_replication_role = 'origin'");
    cdeSous('app', fn () => cdeChanger($ws, $id, '2026-12-28 09:00'));
    cdeVerifier(cdeEcheances($ws), '2026-12-28 09:00', 31, 'replis');
    $parJour = DB::table('envoi_inscriptions')->where('workspace_id', $ws)->where('repli_generique', true)->selectRaw("(prochaine_echeance AT TIME ZONE 'Europe/Paris')::date AS j, count(*) AS n")->groupBy('j')->pluck('n')->all();
    expect(array_sum($parJour))->toBe(12)->and(max($parJour))->toBeLessThanOrEqual(RepliGenerique::PLAFOND_DEFAUT);
});

test('échéances restées avant la date (changement antérieur au correctif) : recalées, même porte fermée', function () {
    foreach (CDE_MODES as $mode) {
        [$ws, $id] = cdeProgrammee();
        cdePreparerProprio($ws, $id);
        DB::table('envoi_campagnes')->where('id', $id)->update(['envoi_prevu_le' => '2026-12-28 09:00:00+01', 'version' => DB::raw('version + 1')]);
        cdeSous($mode, function () use ($ws, $mode): void {
            expect(app(ReetalementStock::class)->reetaler($ws, cdeLe('2026-11-16 07:00')))->toBe(3, $mode);
            cdeVerifier(cdeEcheances($ws), '2026-12-28 09:00', 3, $mode);
            expect(app(ReetalementStock::class)->reetaler($ws, cdeLe('2026-11-16 07:01')))->toBe(0, $mode);
        });
    }
});

test('séquenceur : aucun premier message avant la date affichée, même sur une échéance échue ; les relances gardent leur calendrier', function () {
    config(['envoi.cle_empreinte' => 'cle-de-test-cde', 'envoi.cle_desinscription' => str_repeat('k', 40), 'envoi.desinscription_hote' => 'app',
        'envoi.desinscription_hotes' => ['app' => 'https://app.example.test', 'api' => 'https://api.example.test']]);
    $banc = BancCampagne::espace();
    $id = $banc->campagne(1, 2, 3);
    app(GestesCampagne::class)->changerDate($banc->ws, $id, cdeLe('2026-11-25 09:00'), 'le fondateur', null);
    $banc->lancer($id);
    DB::table('envoi_inscriptions')->where('workspace_id', $banc->ws)->update(['prochaine_echeance' => '2026-11-17 09:30:00+01']);

    $banc->tic(cdeLe('2026-11-17 10:00'));
    expect($banc->injectes)->toBe([])->and(cdeEcheances($banc->ws)[0])->toBe('2026-11-25 09:00:00')
        ->and(DB::table('envoi_inscriptions')->where('workspace_id', $banc->ws)->value('reports'))->toBe(0);

    $banc->tic(cdeLe('2026-11-25 10:00'));
    expect($banc->injectes)->toHaveCount(1);
    $relance = cdeEcheances($banc->ws);
    // La date affichée ne retient que le premier message.
    DB::table('envoi_campagnes')->where('id', $id)->update(['envoi_prevu_le' => '2027-01-20 09:00:00+01', 'version' => DB::raw('version + 1')]);
    app(ReetalementStock::class)->reetaler($banc->ws, cdeLe('2026-11-25 11:00'));
    expect(cdeEcheances($banc->ws))->toBe($relance);
    $banc->tic(cdeLe('2026-11-30 10:30'));
    expect($banc->injectes)->toHaveCount(2);
});

test('une seule date : la fiche et le calendrier montrent celle que suit la préparation, et une nouvelle validation repart de la saisie', function () {
    [$ws, $id] = cdeProgrammee();
    $lecture = app(LectureCampagnes::class);
    $jours = fn (): array => array_column($lecture->calendrier($ws, CarbonImmutable::parse('2026-11-16'), CarbonImmutable::parse('2026-12-31')), 'jour');
    expect($lecture->fiche($ws, $id)['campagne']['prochain_envoi_le'])->toBe('2026-11-18T08:00:00Z')->and($jours())->toBe(['2026-11-18']);
    cdeChanger($ws, $id, '2026-12-28 09:00');
    expect($jours())->toBe(['2026-12-28']);

    // Campagne commencée : la date passée n'est plus un « prochain » départ.
    $commencee = ['statut' => 'en_cours'] + (array) DB::table('envoi_campagnes')->where('id', $id)->first();
    expect(LectureCampagnes::exposer((object) $commencee)['prochain_envoi_le'])->not->toBeNull();
    Carbon::setTestNow(cdeLe('2026-12-28 09:01'));
    expect(LectureCampagnes::exposer((object) $commencee)['prochain_envoi_le'])->toBeNull();
    Carbon::setTestNow(cdeLe('2026-11-16 07:00'));

    // Validation annulée : le brouillon montre la date saisie ; validé de nouveau, il part à celle-ci.
    foreach (['a_valider', 'brouillon'] as $vers) {
        app(DepotCampagnes::class)->transitionner($ws, $id, $vers, (int) DB::table('envoi_campagnes')->where('id', $id)->value('version'), 'le fondateur', 'test', 'cle-cde-' . Str::random(12));
    }
    expect($lecture->fiche($ws, $id)['campagne']['prochain_envoi_le'])->toBeNull();
    cdeValider($ws, $id);
    cdePreparerProprio($ws, $id);
    expect($jours())->toBe(['2026-11-18'])->and(substr(cdeEcheances($ws)[2], 0, 10))->toBe('2026-11-18');
});

/** Le décalage des échéances échoue avec cette erreur de la base (déclencheur annulé avec l'essai). */
function cdeCasserDecalage(string $code, string $message): void
{
    DB::unprepared("CREATE OR REPLACE FUNCTION cde_casser() RETURNS trigger LANGUAGE plpgsql AS \$\$ BEGIN RAISE EXCEPTION '{$message}' USING ERRCODE = '{$code}'; END \$\$;
        CREATE OR REPLACE TRIGGER cde_casser BEFORE UPDATE ON envoi_inscriptions FOR EACH ROW EXECUTE FUNCTION cde_casser()");
}

test('interblocage pendant le changement (transaction avortée, 25P02) : refus « concurrence », rien d\'écrit, origine journalisée sans donnée', function () {
    foreach (CDE_MODES as $mode) {
        [$ws, $id] = cdeProgrammee();
        cdePreparerProprio($ws, $id);
        $avant = cdeEcheances($ws);
        cdeCasserDecalage('40P01', 'deadlock detected');
        Log::spy();
        $refus = cdeSous($mode, function () use ($ws, $id): ?string {
            try {
                cdeChanger($ws, $id, '2026-12-28 09:00');

                return null;
            } catch (CampagneRefusee $e) {
                return $e->codeErreur;
            }
        });
        expect($refus)->toBe('concurrence', $mode)->and(cdeEcheances($ws))->toBe($avant);
        Log::shouldHaveReceived('log')->withArgs(fn (string $n, string $m, array $c): bool => $n === 'warning' && $c === ['workspace_id' => $ws, 'campagne_id' => $id, 'origine_sqlstate' => '40P01'])->once();
        DB::unprepared('DROP TRIGGER cde_casser ON envoi_inscriptions');
    }
});

test('25P02 sans concurrence à l\'origine : l\'erreur n\'est pas présentée comme « réessayez »', function () {
    [$ws, $id] = cdeProgrammee();
    cdePreparerProprio($ws, $id);
    cdeCasserDecalage('25P02', 'transaction avortee pour une autre raison');
    Log::spy();
    expect(fn () => cdeSous('app', fn () => cdeChanger($ws, $id, '2026-12-28 09:00')))->toThrow(QueryException::class);
    Log::shouldHaveReceived('log')->withArgs(fn (string $n, string $m, array $c): bool => $n === 'error' && $c === ['workspace_id' => $ws, 'campagne_id' => $id, 'origine_sqlstate' => '25P02'])->once();
});

test('replis en surplus : jamais plus que leur plafond le même jour, même au-delà de l\'horizon et sans date à venir', function () {
    [$ws, $id] = cdeProgrammee(1, null);
    cdePreparerProprio($ws, $id);
    cdeGonfler($ws, 79);
    DB::statement("SET LOCAL session_replication_role = 'replica'");
    DB::statement("UPDATE envoi_inscriptions SET repli_generique = true, prochaine_echeance = '2026-11-13 10:00:00+01', version_figee = jsonb_set(version_figee, '{etapes}', jsonb_build_array(version_figee->'etapes'->0)) WHERE workspace_id = ?", [$ws]);
    DB::statement("SET LOCAL session_replication_role = 'origin'");
    cdeSous('app', fn () => app(ReetalementStock::class)->reetaler($ws, cdeLe('2026-11-16 07:00')));
    cdeVerifier(cdeEcheances($ws), '2026-11-16 07:00', 80, 'replis en surplus', RepliGenerique::PLAFOND_DEFAUT);
});

test('programmée, jamais lancée, date passée : aucun « prochain départ » sur la fiche ni la liste', function () {
    [$ws, $id] = cdeProgrammee();
    $lecture = app(LectureCampagnes::class);
    Carbon::setTestNow(cdeLe('2026-11-18 09:01'));
    expect($lecture->fiche($ws, $id)['campagne']['prochain_envoi_le'])->toBeNull()
        ->and($lecture->liste($ws, null, null, 1, 10)['data'][0]['prochain_envoi_le'])->toBeNull();
});

test('même date redemandée (sans clé ou avec une nouvelle clé) : les échéances sont replacées ; le rejeu d\'une clé ne fait rien', function () {
    foreach ([null, 'cle-nouvelle'] as $cle) {
        [$ws, $id] = cdeProgrammee();
        cdePreparerProprio($ws, $id);
        config(['envoi.plafond_jour' => 0]);   // plafond nul ce jour-là : les messages partent après l'horizon
        cdeSous('app', fn () => cdeChanger($ws, $id, '2026-11-17 09:00', 'cle-d-origine'));
        config(['envoi.plafond_jour' => 20]);
        $loin = cdeEcheances($ws);
        expect(substr($loin[0], 0, 10) > '2026-12-01')->toBeTrue($loin[0]);
        cdeSous('app', fn () => cdeChanger($ws, $id, '2026-11-17 09:00', 'cle-d-origine'));
        expect(cdeEcheances($ws))->toBe($loin);
        cdeSous('app', fn () => cdeChanger($ws, $id, '2026-11-17 09:00', $cle));
        cdeVerifier(cdeEcheances($ws), '2026-11-17 09:00', 3, $cle ?? 'sans clé');
        expect(substr(cdeEcheances($ws)[2], 0, 10))->toBe('2026-11-17');
    }
});
