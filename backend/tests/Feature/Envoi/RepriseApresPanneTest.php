<?php

/**
 * P1-REPRISE — reprise après panne, preuve par ARRÊT BRUTAL. Des processus réels (même méthode que `PlafondConcurrenceTest`) font
 * tourner la vraie chaîne (ChefOrchestre -> Sequenceur -> PasserelleLocale -> FauxServeurPersistant) et se tuent eux-mêmes par
 * SIGKILL à quatre points nommés ; un second processus reprend. Aucun réseau, aucun vrai message (`ENVOI_REEL_ACTIF` reste faux :
 * la porte n'est ouverte que dans le processus fils, en mémoire), adresses en `example.test`.
 * Les données sont écrites en auto-commit (les processus fils ne voient pas une transaction de test), puis retirées à la fin.
 */

use App\Crm\FichesProtegees;
use App\Envoi\Depot\DepotSocleDb;
use App\Envoi\Reglages\DepotReglages;
use App\Envoi\Sequence\Inscriptions;
use App\Envoi\Sequence\LecteurFicheDb;
use App\Socle\Espace\FonctionsEspace;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\ExpectationFailedException;
use Tests\Support\AuteurRegistre;
use Tests\Support\DoublonsFixtures as F;
use Tests\Support\EspaceValide;
use Tests\Support\FauxServeurPersistant;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const REPRISE_PLAFOND = 2;

/**
 * Un lundi lointain (an 2100), fixé par scénario : 7 lundis possibles, choisis par `crc32(point) % 7`. Deux points peuvent partager le même lundi
 * (c'est le cas de `apres_temps_A` et `pendant_appel`, tous deux à 0) : sans effet, car `repNettoyer` efface `envoi_compteur_global`
 * par jour et les tests passent en séquence. Les compteurs sont écrits pour de bon ;
 * d'autres tests de l'envoi tirent aussi des jours en 2100 (au hasard), une rencontre est improbable mais pas exclue, d'où le
 * nettoyage ciblé de `repNettoyer`.
 */
function repLundi(string $point): DateTimeImmutable
{
    return (new DateTimeImmutable('2100-01-04 10:00:00', new DateTimeZone('Europe/Paris')))->modify('+' . (7 * (crc32($point) % 7)) . ' days');
}

/**
 * Espace complet avec TROIS inscriptions échues dans l'ordre (la première est celle où le processus meurt).
 *
 * @return array{ws: string, ins: list<string>}
 */
function repEspace(DateTimeImmutable $lundi, int $etapes = 1): array
{
    $precedente = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_owner'); // connexion hors de la transaction du test : tout est validé pour de bon
    $ws = null;
    try {
        $ws = AuteurRegistre::espace('zz-reprise');
        DB::table('workspaces')->where('id', $ws)->update(['settings' => json_encode(['produits' => ['envoi' => 'actif']])]);
        config(['envoi.cle_desinscription' => str_repeat('k', 40), 'envoi.desinscription_hote' => 'app', 'envoi.desinscription_hotes' => ['app' => 'https://app.example.test', 'api' => 'https://api.example.test']]);
        FonctionsEspace::regler($ws, 'federations', true);
        (new DepotSocleDb)->eteindreTemoins($ws, 'test-reprise');
        WorkspaceContext::set($ws);
        app(DepotReglages::class)->enregistrerIdentite($ws, [
            'raison_sociale' => 'ZZ Expediteur', 'forme' => 'SAS', 'adresse_postale' => '1 rue de l\'Exemple, 00000 Ville-Test',
            'signature' => 'Equipe ZZ', 'lien_rendez_vous' => null, 'bloc_information' => 'Source publique (article 14 du RGPD).',
        ], 'test');
        $jour = $lundi->format('c');
        DB::table('envoi_domaines')->insert(['workspace_id' => $ws, 'nom' => 'zz-reprise.example.test', 'achete_le' => '2026-01-01', 'dmarc_verifie_le' => $jour, 'spf_verifie_le' => $jour, 'dkim_verifie_le' => $jour, 'flux' => 'prospection']);
        DB::table('envoi_boites')->insert(['workspace_id' => $ws, 'adresse' => 'contact@zz-reprise.example.test', 'hote' => 'imap.example.test', 'port' => 587, 'identifiants_chiffres' => 'x']);
        $sid = (string) Str::uuid();
        DB::table('envoi_sequences')->insert(['id' => $sid, 'workspace_id' => $ws, 'nom' => 'Séquence test', 'fenetre_debut' => 9, 'fenetre_fin' => 17]);
        foreach (range(1, $etapes) as $rang) {
            DB::table('envoi_sequence_etapes')->insert(['workspace_id' => $ws, 'sequence_id' => $sid, 'rang' => $rang, 'delai_jours_ouvres' => $rang === 1 ? 0 : 5, 'sujet' => 'Sujet', 'corps' => 'Corps']);
        }
        $ids = [];
        foreach ([1, 2, 3] as $i) {
            $adresse = "dest{$i}@client.example.test";
            $e = F::fiche($ws, "ZZ Entreprise {$i}", ['country_code' => 'FR', 'first_info_at' => $lundi->modify('-3 days')->format('c')]);
            F::lier($ws, $e, F::tag($ws, FichesProtegees::TAG_FEDERATIONS));
            $contact = (int) DB::table('contacts')->insertGetId([
                'workspace_id' => $ws, 'company_id' => $e, 'last_name' => "Dupont-test{$i}", 'email' => $adresse, 'email_status' => 'valid',
                'created_at' => $lundi->modify('-3 days')->format('c'), 'first_info_at' => $lundi->modify('-3 days')->format('c'),
            ]);
            DB::table('envoi_verdicts_adresse')->insert(['workspace_id' => $ws, 'empreinte_adresse' => ListeSuppression::empreinte($adresse), 'verdict' => 'valide', 'verifie_le' => $lundi->modify('-2 days')->format('c'), 'source' => 'test']);
            $ids[] = (new Inscriptions(new LecteurFicheDb))->inscrire($ws, $sid, $contact, $lundi);
        }
        // Ordre de traitement fixé : l'inscription 1 d'abord, puis 2, puis 3.
        foreach ($ids as $k => $id) {
            DB::table('envoi_inscriptions')->where('id', $id)->update(['prochaine_echeance' => $lundi->modify('-' . (30 - $k) . ' minutes')->format('c')]);
        }
        WorkspaceContext::clear();

        return ['ws' => $ws, 'ins' => $ids];
    } catch (Throwable $e) {
        // Échec en cours de montage : l'appelant n'a pas reçu l'identifiant, on retire ici ce qui a déjà été validé.
        if ($ws !== null) {
            try {
                repNettoyer($ws, $lundi);
            } catch (Throwable) {
                // le nettoyage échoue à son tour : on ne masque pas l'exception d'origine
            }
        }
        throw $e;
    } finally {
        DB::setDefaultConnection($precedente);
    }
}

function repNettoyer(string $ws, DateTimeImmutable $lundi): void
{
    EspaceValide::retirer($ws, $lundi->format('Y-m-d'));
}

/** @return array{0: resource, 1: array<int, resource>} */
function repLancer(string $ws, string $run, string $point, DateTimeImmutable $instant): array
{
    $env = array_merge(getenv(), ['APP_ENV' => 'testing', 'CACHE_STORE' => 'array', 'ENVOI_REEL_ACTIF' => 'false', FauxServeurPersistant::ENV_TABLE => FauxServeurPersistant::table()]);
    $p = proc_open([PHP_BINARY, base_path('tests/Support/ouvrier_cycle.php'), $ws, $run, $point, $instant->format('c'), (string) REPRISE_PLAFOND], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), $env);
    expect(is_resource($p))->toBeTrue();

    return [$p, $pipes];
}

/**
 * Lance un ouvrier, attend sa fin.
 *
 * @return array{signal: ?int, code: int, sortie: ?array<string, mixed>, erreur: string}
 */
function repOuvrier(string $ws, string $run, string $point, DateTimeImmutable $instant): array
{
    return repAttendre(...repLancer($ws, $run, $point, $instant));
}

/**
 * @param  resource  $p
 * @param  array<int, resource>  $pipes
 * @return array{signal: ?int, code: int, sortie: ?array<string, mixed>, erreur: string}
 */
function repAttendre($p, array $pipes): array
{
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    // Les tubes fermés ne prouvent pas que le processus est réapé : on attend sa fin, puis le PREMIER relevé donne code et signal.
    $debut = microtime(true);
    do {
        $etat = proc_get_status($p);
        if (! $etat['running']) {
            break;
        }
        usleep(10000);
    } while (microtime(true) - $debut < 30);
    proc_close($p);

    return [
        'signal' => ($etat['signaled'] ?? false) ? (int) $etat['termsig'] : null,
        'code' => (int) $etat['exitcode'],
        'sortie' => json_decode(trim($out), true),
        'erreur' => $err . $out,
    ];
}

/**
 * Alertes critiques d'un cycle. La sortie du fils DOIT être un JSON valide portant la clé `critiques` : sinon `[]` passerait
 * pour « aucune alerte » alors que rien n'a été lu.
 *
 * @param  array{signal: ?int, code: int, sortie: ?array<string, mixed>, erreur: string}  $cycle
 * @return list<string>
 */
function repCritiques(array $cycle, string $nom): array
{
    expect(is_array($cycle['sortie']))->toBeTrue("sortie du {$nom} : JSON invalide ou absent : " . $cycle['erreur']);
    expect(is_array($cycle['sortie']['critiques'] ?? null))->toBeTrue("sortie du {$nom} : clé « critiques » absente : " . $cycle['erreur']);

    return array_values(array_map('strval', $cycle['sortie']['critiques']));
}

/** @return array<string, mixed> photo de l'état durable (lue sur la connexion propriétaire, sans contexte : le propriétaire contourne la RLS) */
function repPhoto(string $ws, string $run): array
{
    $o = DB::connection('pgsql_owner');

    return [
        'appels' => FauxServeurPersistant::appels($run),
        'messages' => $o->table('envoi_messages')->where('workspace_id', $ws)->orderBy('etape')->orderBy('inscription_id')->pluck('statut', 'inscription_id')->all(),
        'inscriptions' => $o->table('envoi_inscriptions')->where('workspace_id', $ws)->orderBy('id')->pluck('statut', 'id')->all(),
        'registre' => (int) $o->table('envoi_messages_envoyes')->where('workspace_id', $ws)->count(),
        'compteur' => (int) $o->table('envoi_compteur_espace')->where('workspace_id', $ws)->sum('n'),
    ];
}

/**
 * Déroule un scénario : cycle 1 tué au point donné, cycle 2 (+2 h, la réservation est « ancienne »), cycle 3 (+3 h, rien ne doit bouger).
 *
 * @return array{ws: string, ins: list<string>, run: string, photo: array<string, mixed>, apres2: array<string, mixed>, critiques: list<string>, critiques3: list<string>, cycle3: array<string, mixed>}
 */
function repScenario(string $point, ?Closure $casserLaReprise = null): array
{
    $lundi = repLundi($point);
    $run = (string) Str::uuid();
    $e = null;
    try {
        FauxServeurPersistant::creerTable();
        $e = repEspace($lundi);
        $premier = repOuvrier($e['ws'], $run, $point, $lundi);
        expect($premier['signal'])->toBe(9, "le processus devait mourir par SIGKILL ({$point}) : " . $premier['erreur']);
        $photo = repPhoto($e['ws'], $run);
        if ($casserLaReprise !== null) {
            $casserLaReprise($e, $run);
        }
        $deux = repOuvrier($e['ws'], $run, 'aucun', $lundi->modify('+2 hours'));
        expect($deux['code'])->toBe(0, 'reprise en échec : ' . $deux['erreur']);
        $critiques = repCritiques($deux, 'cycle 2');
        $apres2 = repPhoto($e['ws'], $run);
        $trois = repOuvrier($e['ws'], $run, 'aucun', $lundi->modify('+3 hours'));
        expect($trois['code'])->toBe(0, 'troisième cycle en échec : ' . $trois['erreur']);
        $critiques3 = repCritiques($trois, 'cycle 3');
        $critiques = array_merge($critiques, $critiques3);

        return $e + ['run' => $run, 'photo' => $photo, 'apres2' => $apres2, 'critiques' => $critiques, 'critiques3' => $critiques3, 'cycle3' => repPhoto($e['ws'], $run)];
    } finally {
        if ($e !== null) {
            repNettoyer($e['ws'], $lundi);
        }
        FauxServeurPersistant::retirerTable();
    }
}

/** Invariants communs : jamais deux appels pour une clé, plafond respecté, un troisième cycle ne change rien. */
function repInvariants(array $r): void
{
    foreach ($r['cycle3']['appels'] as $cle => $n) {
        expect($n)->toBe(1, "la clé {$cle} a été injectée {$n} fois");
    }
    expect(array_sum($r['cycle3']['appels']))->toBeLessThanOrEqual(REPRISE_PLAFOND)
        ->and($r['cycle3']['compteur'])->toBeLessThanOrEqual(REPRISE_PLAFOND)
        ->and($r['cycle3'])->toEqual($r['apres2']);
}

test('arrêt brutal après le temps A : le message réservé par le séquenceur part UNE fois à la reprise, celui jamais réservé aussi, le troisième attend (plafond)', function () {
    $r = repScenario('apres_temps_A');

    expect($r['photo']['appels'])->toBe([])
        ->and($r['photo']['messages'])->toHaveCount(1);
    [$i1, $i2, $i3] = $r['ins'];
    expect($r['cycle3']['appels'])->toBe(['seq-' . $i1 . '-1' => 1, 'seq-' . $i2 . '-1' => 1])
        ->and($r['cycle3']['messages'][$i1])->toBe('envoye')
        ->and($r['cycle3']['messages'][$i2])->toBe('envoye')
        ->and($r['cycle3']['messages'][$i3] ?? null)->not->toBe('envoye') // le plafond du jour le garde à l'attente
        ->and($r['cycle3']['registre'])->toBe(2);
    repInvariants($r);
});

test('arrêt brutal pendant l\'appel (rien n\'est parti) : issue incertaine, inscription arrêtée avec alerte, jamais réinjectée', function () {
    $r = repScenario('pendant_appel');

    [$i1, $i2] = $r['ins'];
    expect($r['photo']['appels'])->toBe([])
        ->and($r['cycle3']['appels'])->toBe(['seq-' . $i2 . '-1' => 1])
        ->and($r['cycle3']['inscriptions'][$i1])->not->toBe('active')
        ->and($r['cycle3']['messages'][$i1])->not->toBe('envoye')
        ->and($r['critiques'])->toContain('envoi.injection_a_verifier')
        ->and($r['critiques3'])->toBe([]) // le troisième cycle n'alerte plus rien
        ->and($r['cycle3']['messages'][$i2])->toBe('envoye');
    repInvariants($r);
});

test('arrêt brutal après l\'acceptation du faux serveur : le message n\'est PAS réinjecté, issue incertaine, inscription arrêtée avec alerte', function () {
    $r = repScenario('apres_acceptation');

    [$i1, $i2] = $r['ins'];
    expect($r['photo']['appels'])->toBe(['seq-' . $i1 . '-1' => 1])
        ->and($r['cycle3']['appels'])->toBe(['seq-' . $i1 . '-1' => 1, 'seq-' . $i2 . '-1' => 1])
        ->and($r['cycle3']['inscriptions'][$i1])->not->toBe('active')
        ->and($r['cycle3']['messages'][$i1])->not->toBe('envoye')
        ->and($r['critiques'])->toContain('envoi.injection_a_verifier')
        ->and($r['critiques3'])->toBe([]) // le troisième cycle n'alerte plus rien
        ->and($r['cycle3']['messages'][$i2])->toBe('envoye');
    repInvariants($r);
});

test('arrêt brutal pendant le temps C : le message accepté est conclu UNE fois (envoyé, registre), le serveur n\'est pas rappelé', function () {
    $r = repScenario('pendant_temps_C');

    [$i1, $i2] = $r['ins'];
    expect($r['photo']['appels'])->toBe(['seq-' . $i1 . '-1' => 1])
        ->and($r['photo']['messages'][$i1])->toBe('reserve') // la conclusion n'a jamais été validée
        ->and($r['cycle3']['appels'])->toBe(['seq-' . $i1 . '-1' => 1, 'seq-' . $i2 . '-1' => 1])
        ->and($r['cycle3']['messages'][$i1])->toBe('envoye')
        ->and($r['cycle3']['messages'][$i2])->toBe('envoye')
        ->and($r['cycle3']['registre'])->toBe(2)
        ->and($r['critiques'])->toBe([]);
    repInvariants($r);
});

/**
 * TÉMOIN OBLIGATOIRE : la preuve ne vaut que si elle peut rougir. On « retire la reprise » (la mémoire durable de la
 * passerelle et du séquenceur est effacée après la mort du processus) : le même scénario produit alors un double envoi, et le
 * détecteur des autres tests (une clé injectée plus d'une fois) le voit.
 */
test('témoin : sans mémoire durable de la reprise, le message accepté est injecté DEUX fois et le détecteur le voit', function () {
    $r = repScenario('apres_acceptation', function (array $e, string $run): void {
        $o = DB::connection('pgsql_owner');
        $o->unprepared('SET session_replication_role = replica');
        try {
            $o->table('envoi_messages')->where('workspace_id', $e['ws'])->where('inscription_id', $e['ins'][0])->delete();
            $o->table('envoi_journal_commandes')->where('workspace_id', $e['ws'])->where('cle_idempotence', 'like', 'seq-' . $e['ins'][0] . '-1%')->delete();
        } finally {
            $o->unprepared('SET session_replication_role = DEFAULT');
        }
    });

    expect($r['cycle3']['appels']['seq-' . $r['ins'][0] . '-1'] ?? 0)->toBeGreaterThan(1);
    $rougit = false;
    try {
        repInvariants($r);
    } catch (Throwable) {
        $rougit = true;
    }
    expect($rougit)->toBeTrue('le détecteur d\'invariants devait rougir sur un double envoi');
});

test('garde du détecteur d\'alertes : une sortie du fils illisible ou sans « critiques » fait échouer au lieu de passer pour « aucune alerte »', function () {
    $vide = ['signal' => null, 'code' => 0, 'sortie' => null, 'erreur' => 'rien'];
    $sansCle = ['signal' => null, 'code' => 0, 'sortie' => ['bilan' => []], 'erreur' => ''];

    expect(fn () => repCritiques($vide, 'cycle test'))->toThrow(ExpectationFailedException::class)
        ->and(fn () => repCritiques($sansCle, 'cycle test'))->toThrow(ExpectationFailedException::class)
        ->and(repCritiques(['signal' => null, 'code' => 0, 'sortie' => ['critiques' => ['envoi.x']], 'erreur' => ''], 'cycle test'))->toBe(['envoi.x']);
});

test('ouvrier GELÉ deux heures avant son appel, puis réveillé : ni le message parti entre-temps, ni l\'échéance de la relance ne bougent (deux vrais processus)', function () {
    $lundi = repLundi('gele_avant_appel');
    $run = (string) Str::uuid();
    $e = $p = null;
    try {
        FauxServeurPersistant::creerTable();
        $e = repEspace($lundi, 2);
        [$i1] = $e['ins'];
        [$p, $pipes] = repLancer($e['ws'], $run, 'gele_avant_appel', $lundi);
        for ($i = 0; $i < 3000 && ! ($etat = proc_get_status($p))['stopped'] && $etat['running']; $i++) {
            usleep(10_000);
        }
        expect($etat['stopped'])->toBeTrue('le premier ouvrier devait être gelé');
        $suivi = fn (): array => DB::connection('pgsql_owner')->table('envoi_inscriptions as i')->join('envoi_messages as m', 'm.inscription_id', '=', 'i.id')->where('i.workspace_id', $e['ws'])
            ->orderBy('i.id')->orderBy('m.etape')->get(['i.id', 'i.statut as inscription', 'i.etape_courante', 'i.prochaine_echeance', 'i.reports', 'i.echecs', 'm.etape', 'm.statut', 'm.refus', 'm.maj_le'])->map(fn ($l): array => (array) $l)->all();
        expect(repPhoto($e['ws'], $run))->toMatchArray(['appels' => [], 'messages' => [$i1 => 'reserve'], 'compteur' => 1]);

        $second = repOuvrier($e['ws'], $run, 'aucun', $lundi->modify('+2 hours'));
        expect($second['code'])->toBe(0, $second['erreur']);
        $avant = $suivi();
        $photo = repPhoto($e['ws'], $run);
        $un = array_values(array_filter($avant, fn (array $l): bool => $l['id'] === $i1))[0];
        expect($un)->toMatchArray(['statut' => 'envoye', 'etape_courante' => 2])->and(new DateTimeImmutable($un['prochaine_echeance']))->toBeGreaterThan($lundi->modify('+6 days'));

        proc_terminate($p, 18); // SIGCONT
        $premier = repAttendre($p, $pipes);
        $p = null;
        expect($premier['code'])->toBe(0, $premier['erreur'])->and(repCritiques($premier, 'ouvrier réveillé'))->toBe([])
            ->and($suivi())->toBe($avant)->and(repPhoto($e['ws'], $run))->toBe($photo)
            ->and($photo['appels']['seq-' . $i1 . '-1'])->toBe(1);
    } finally {
        if ($p !== null) {
            proc_terminate($p, 9);
            proc_close($p);
        }
        if ($e !== null) {
            repNettoyer($e['ws'], $lundi);
        }
        FauxServeurPersistant::retirerTable();
    }
});
