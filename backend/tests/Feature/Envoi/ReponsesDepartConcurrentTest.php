<?php

/**
 * UN STOP PENDANT LA RÉSERVATION D'UN DÉPART : il gagne toujours, sans interblocage. Aucun envoi, rien ne l'appelle encore.
 *
 * La course est JOUÉE : de vrais processus PHP, chacun sa connexion, arrêtés en plein milieu par une troisième. Sans `RefreshDatabase` : les
 * sessions doivent voir des données validées. Espace propre au test, nettoyé à la fin. Fixtures fictives.
 */

use App\Crm\Doublons\VerrousContacts;
use App\Envoi\Desinscription\EnregistrerOpposition;
use App\Envoi\Desinscription\OpposerAdresse;
use App\Envoi\Imap\BilanReleve;
use App\Envoi\Imap\LecteurBoiteMemoire;
use App\Envoi\Imap\MessageBrut;
use App\Envoi\Imap\MessageOrigine;
use App\Envoi\Imap\RecepteurRetours;
use App\Envoi\Imap\RegistreMessagesEnvoyesMemoire;
use App\Envoi\Imap\ReleveImap;
use App\Envoi\Imap\ReleveIncomplete;
use App\Envoi\Imap\RetourDetecte;
use App\Envoi\Reponses\ServiceReponses;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

uses(TestCase::class)->group('envoi');

const RDC_REPOND = 'alex.course@zz-depart.test';
const RDC_FICHE = 'alex.fiche@zz-depart.test';
const RDC_PROFIL = 'https://www.linkedin.com/in/zz.depart';
const RDC_SIREN = '949999916';

/** Requêtes où un processus s'arrête. */
const RDC_APRES_LISTE = 'regexp_replace(regexp_replace('; // la liste à verrouiller vient d'être lue, aucun verrou n'est pris
const RDC_PREMIER_REGISTRE = 'from "envoi_oppositions"';
const RDC_DERNIER_REGISTRE = 'ne_pas_demarcher_exclues';
const RDC_DEPART_ECRIT = 'insert into "envoi_departs"';

beforeEach(function () {
    $this->ws = F::espace('zz-depart-course');
    WorkspaceContext::set($this->ws);
    $this->user = (string) Str::uuid();
    DB::table('users')->insert(['id' => $this->user, 'email' => "zz-{$this->user}@zz-depart.test", 'name' => 'ZZ', 'password_hash' => 'x', 'created_at' => now(), 'updated_at' => now()]);
    $contact = F::contact($this->ws, $this->entreprise = F::fiche($this->ws, 'ZZ Course', ['siren' => RDC_SIREN]), 'Alex', 'ZZCOURSE', ['email' => RDC_FICHE, 'linkedin_url' => RDC_PROFIL]);
    $this->contact = $contact;
    $evt = DB::table('envoi_evenements')->insertGetId(['workspace_id' => $this->ws, 'boite' => 'b@zz-depart.test', 'uid_validity' => 1, 'uid' => random_int(1, 1_000_000_000), 'empreinte_message' => hash('sha256', Str::random(20)),
        'classe' => 'reponse_humaine', 'statut' => 'a_rattacher', 'empreinte_expediteur' => ListeSuppression::empreinte(RDC_REPOND), 'recu_le' => now()]);
    $this->reponse = (int) DB::table('envoi_reponses')->insertGetId(['workspace_id' => $this->ws, 'evenement_id' => $evt, 'objet_chiffre' => Crypt::encryptString('Objet'), 'extrait_chiffre' => Crypt::encryptString('Texte reçu'),
        'expediteur_chiffre' => Crypt::encryptString(RDC_REPOND), 'empreinte_expediteur' => ListeSuppression::empreinte(RDC_REPOND), 'recue_le' => now(), 'conserver_jusqu_au' => now()->addYear()->toDateString()]);
    foreach ([['classement', null], ['fiche', $contact]] as [$geste, $fiche]) {
        DB::table('envoi_reponses_classements')->insert(['workspace_id' => $this->ws, 'reponse_id' => $this->reponse, 'geste' => $geste, 'classement' => 'question', 'auteur' => 'classificateur', 'confiance' => 80, 'contact_id' => $fiche]);
    }
    $this->lien = (string) Str::uuid();
    $this->lienId = DB::table('envoi_liens_desinscription')->insertGetId(['workspace_id' => $this->ws, 'reference' => $this->lien, 'empreinte_adresse' => ListeSuppression::empreinte(RDC_FICHE), 'portee' => 'business']);
    $this->cle = (string) Str::uuid();
    $this->ouvriers = [];
    $this->pause = '';
    $c = config('database.connections.pgsql');
    $this->tiers = new PDO(sprintf('pgsql:host=%s;port=%s;dbname=%s', $c['host'], $c['port'], $c['database']), $c['username'], $c['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
});

afterEach(function () {
    if ($this->tiers->inTransaction()) {
        $this->tiers->rollBack();
    }
    array_map(rdcFinir(...), $this->ouvriers);
    [$ws, $user] = [$this->ws, $this->user];
    DB::transaction(function () use ($ws, $user): void {
        // Tables en ajout seul : la garde n'est levée que pour les lignes de ce test, dans cette transaction.
        DB::statement("SET LOCAL session_replication_role = 'replica'");
        foreach (DB::select("SELECT table_name AS t FROM information_schema.columns JOIN information_schema.tables USING (table_schema, table_name)
                              WHERE table_schema = 'public' AND column_name = 'workspace_id' AND table_type = 'BASE TABLE'") as $table) {
            DB::table($table->t)->where('workspace_id', $ws)->delete();
        }
        $empreintes = array_map(ListeSuppression::empreinte(...), [RDC_REPOND, RDC_FICHE, 'alex.nouvelle@zz-depart.test']);
        DB::table('opt_out')->whereIn('email_hash', $empreintes)->delete();
        DB::table('email_suppressions')->whereIn('email_hash', $empreintes)->delete();
        DB::table('crm_outbound_events')->whereIn('email_hash', $empreintes)->delete();
        DB::table('users')->where('id', $user)->delete();
        DB::table('workspaces')->where('id', $ws)->delete();
    });
    WorkspaceContext::clear();
});

/** @return array{0: resource, 1: array<int, resource>} */
function rdcLancer(object $t, float $depart, string ...$args): array
{
    $c = config('database.connections.pgsql');
    $p = proc_open([PHP_BINARY, base_path('tests/Support/reponse-depart-concurrent.php'), $t->ws, sprintf('%.4F', $depart), ...$args], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tubes, base_path(), array_merge(getenv(), [
        'APP_ENV' => 'testing', 'APP_KEY' => (string) config('app.key'), 'ENVOI_REEL_ACTIF' => 'false', 'DB_HOST' => (string) $c['host'], 'DB_PORT' => (string) $c['port'],
        'DB_DATABASE' => (string) $c['database'], 'DB_USERNAME' => (string) $c['username'], 'DB_PASSWORD' => (string) $c['password'], 'LOG_CHANNEL' => 'null',
        'ENVOI_CLE_EMPREINTE_PERSONNES' => (string) config('envoi.cle_empreinte_personnes'), 'ZZ_PAUSE' => $t->pause ?? '',
        // Comme en production : le rôle applicatif, sous RLS.
        'CRM_DB_APP_ROLE_ENABLED' => 'true', 'DB_APP_USERNAME' => (string) config('database.connections.pgsql_app.username'), 'DB_APP_PASSWORD' => (string) config('database.connections.pgsql_app.password'),
    ]));
    expect($p)->not->toBeFalse();

    return $t->ouvriers[] = [$p, $tubes];
}

/** Lance un processus qui s'arrêtera après cette requête, jusqu'à `rdcReprendre`. */
function rdcArreterApres(object $t, string $requete, string ...$args): array
{
    if (! $t->tiers->inTransaction()) {
        $t->tiers->beginTransaction();
        $t->tiers->prepare('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))')->execute(['zz_pause|' . $t->ws]);
    }
    $t->pause = $requete;
    $ouvrier = rdcLancer($t, 0, ...$args);
    $t->pause = '';

    return $ouvrier;
}

function rdcReprendre(object $t): void
{
    $t->tiers->rollBack();
}

function rdcFinir(array $ouvrier): string
{
    [$p, $tubes] = $ouvrier;
    if (! is_resource($p)) {
        return '';
    }
    $sortie = trim(stream_get_contents($tubes[1]) . "\n" . stream_get_contents($tubes[2]));
    proc_close($p);

    return $sortie;
}

function rdcAttendreBloques(int $n): void
{
    for ($i = 0; $i < 600; $i++) {
        $bloques = (int) DB::selectOne('SELECT count(*) AS n FROM pg_stat_activity WHERE datname = current_database() AND cardinality(pg_blocking_pids(pid)) > 0')->n;
        if ($bloques >= $n) {
            return;
        }
        usleep(25000);
    }
    expect($bloques)->toBe($n, 'les processus ne se sont pas arrêtés où il faut');
}

/** Après la course : ce qui a été réservé n'est jamais confirmé, et la clé ne repart pas. */
function rdcLeStopGagne(object $t): void
{
    $service = app(ServiceReponses::class);
    foreach (DB::table('envoi_departs')->where('workspace_id', $t->ws)->where('issue', 'en_cours')->pluck('cle_depart') as $cle) {
        expect($service->confirmerDepart($t->ws, $t->reponse, $cle))->toBe('personne_opposee');
    }
    expect(DB::table('envoi_departs')->where('workspace_id', $t->ws)->where('issue', '<>', 'abandonne')->count())->toBe(0)
        ->and($service->reserverDepart($t->ws, $t->user, $t->reponse, $t->cle, 'Texte'))->toBe(['personne_opposee', null]);
}

test('STOP reçu pendant la réservation : il attend, s’écrit, et le départ réservé ne part pas', function (string $geste, string $cible, string $arret) {
    $reservation = rdcArreterApres($this, $arret, 'reserver', $this->user, (string) $this->reponse, $this->cle);
    rdcAttendreBloques(1);
    $stop = rdcLancer($this, 0, $geste, $cible === 'lien' ? $this->lien : $cible);
    rdcAttendreBloques(2); // les verrous sont pris avant de lire le premier registre
    expect(DB::table('envoi_oppositions')->where('workspace_id', $this->ws)->count())->toBe(0);
    rdcReprendre($this);

    expect(rdcFinir($reservation))->toBe('reserve')->and(rdcFinir($stop))->toBe('stop écrit')
        ->and(DB::table('envoi_oppositions')->where('workspace_id', $this->ws)->count())->toBe(1);
    rdcLeStopGagne($this);
})->with(['adresse qui a répondu' => ['stop', RDC_REPOND], 'adresse de la fiche' => ['stop', RDC_FICHE], 'par le lien' => ['lien', 'lien']])
    ->with(['départ écrit' => [RDC_DEPART_ECRIT], 'premier registre lu' => [RDC_PREMIER_REGISTRE]]);

test('une adresse nouvelle apparaît, déjà opposée, entre la lecture de la liste et les verrous : elle est vue', function (string $geste) {
    [, $cle] = $geste === 'confirmer' ? app(ServiceReponses::class)->reserverDepart($this->ws, $this->user, $this->reponse, $this->cle, 'Texte') : ['', ''];
    $ouvrier = rdcArreterApres($this, RDC_APRES_LISTE, $geste, ...($geste === 'confirmer' ? [(string) $this->reponse, $cle] : [$this->user, (string) $this->reponse, $this->cle]));
    rdcAttendreBloques(1);
    rdcInscrire($this, $this->contact, 'alex.nouvelle@zz-depart.test', 'terminee');
    expect(rdcFinir(rdcLancer($this, 0, 'stop', 'alex.nouvelle@zz-depart.test')))->toBe('stop écrit');
    rdcReprendre($this);
    expect(rdcFinir($ouvrier))->toBe('personne_opposee');
    rdcLeStopGagne($this);
})->with(['reserver', 'confirmer']);

test('refus par profil LinkedIn ou « à ne pas démarcher » pendant la confirmation : en train de s’écrire, il l’emporte ; arrivé après, il attend qu’elle finisse', function (string $geste, string $cible, string $table, string $code) {
    $service = app(ServiceReponses::class);
    [, $cle] = $service->reserverDepart($this->ws, $this->user, $this->reponse, $this->cle, 'Texte');
    $confirmation = rdcArreterApres($this, RDC_DERNIER_REGISTRE, 'confirmer', (string) $this->reponse, $cle);
    rdcAttendreBloques(1);
    $refus = rdcLancer($this, 0, $geste, $cible);
    rdcAttendreBloques(2);
    expect(DB::table($table)->where('workspace_id', $this->ws)->count())->toBe(0);
    rdcReprendre($this);
    expect(rdcFinir($confirmation))->toBe('peut partir')->and(rdcFinir($refus))->toBe('refus écrit')
        ->and($service->reserverDepart($this->ws, $this->user, $this->reponse, (string) Str::uuid(), 'Texte'))->toBe([$code, null]);
})->with(['profil' => ['profil', RDC_PROFIL, 'envoi_oppositions_linkedin', 'personne_opposee'], 'SIREN' => ['siren', RDC_SIREN, 'entreprises_ne_pas_demarcher', 'organisation_ecartee']]);

test('refus par profil ou SIREN déjà en train de s’écrire : la confirmation est refusée sans l’attendre, le départ abandonné', function (string $geste, string $cible, string $arret) {
    $service = app(ServiceReponses::class);
    [, $cle] = $service->reserverDepart($this->ws, $this->user, $this->reponse, $this->cle, 'Texte');
    $refus = rdcArreterApres($this, $arret, $geste, $cible);
    rdcAttendreBloques(1);
    expect($service->confirmerDepart($this->ws, $this->reponse, $cle))->toBe('opposition_illisible')
        ->and(DB::table('envoi_departs')->where('workspace_id', $this->ws)->sole()->issue)->toBe('abandonne');
    rdcReprendre($this);
    expect(rdcFinir($refus))->toBe('refus écrit');
})->with(['profil' => ['profil', RDC_PROFIL, 'into "envoi_oppositions_linkedin"'], 'SIREN' => ['siren', RDC_SIREN, 'INSERT INTO entreprises_ne_pas_demarcher']]);

test('la ligne du compte ou la réponse tenue ailleurs : refus au bout d’une seconde, rien d’écrit ; libérée, tout repart', function () {
    DB::statement("SET lock_timeout = '6s'"); // sans le délai court, le test échoue au lieu de se bloquer
    $service = app(ServiceReponses::class);
    $reserver = fn (): array => $service->reserverDepart($this->ws, $this->user, $this->reponse, $this->cle, 'Texte');
    $tenir = function (string $sql, string $valeur): float {
        $this->tiers->beginTransaction();
        $this->tiers->prepare($sql)->execute([$valeur]);

        return microtime(true);
    };
    $debut = $tenir('SELECT 1 FROM users WHERE id = ? FOR UPDATE', $this->user);
    expect($reserver())->toBe(['opposition_illisible', null])->and(microtime(true) - $debut)->toBeLessThan(3.0)->and(DB::table('envoi_departs')->where('workspace_id', $this->ws)->count())->toBe(0);
    $this->tiers->rollBack();
    [$etat, $cle] = $reserver();
    $debut = $tenir('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', "envoi_reponse|{$this->ws}|{$this->reponse}");
    expect($etat)->toBe('reserve')->and($service->confirmerDepart($this->ws, $this->reponse, $cle))->toBe('opposition_illisible')->and(microtime(true) - $debut)->toBeLessThan(3.0);
    $this->tiers->rollBack();
    expect($service->confirmerDepart($this->ws, $this->reponse, $cle))->toBeNull()->and(DB::scalar('SHOW lock_timeout'))->toBe('6s'); // le délai court ne reste pas sur la connexion
    DB::statement('RESET lock_timeout');
});

/** Une inscription en son nom, et l'injection de son premier message. */
function rdcInscrire(object $t, int $contact, string $adresse, string $statut = 'active', bool $repli = false): string
{
    DB::table('envoi_sequences')->insert(['id' => $s = (string) Str::uuid(), 'workspace_id' => $t->ws, 'nom' => 'Sequence ZZ']);
    DB::table('envoi_inscriptions')->insert(['id' => $i = (string) Str::uuid(), 'workspace_id' => $t->ws, 'sequence_id' => $s, 'contact_id' => $contact, 'entreprise_id' => $t->entreprise,
        'empreinte_adresse' => ListeSuppression::empreinte($adresse), 'repli_generique' => $repli, 'prochaine_echeance' => now(), 'version_figee' => $repli ? '{"etapes":[{}]}' : '{}', 'statut' => $statut]);
    $injection = (string) DB::table('envoi_injections_locales')->insertGetId(['workspace_id' => $t->ws, 'cle_idempotence' => "seq-{$i}-1", 'adaptateur' => 'faux'], 'id_injection');
    DB::table('envoi_messages')->insert(['workspace_id' => $t->ws, 'inscription_id' => $i, 'etape' => 1, 'statut' => 'envoye', 'message_id' => "<{$i}@zz-depart.test>", 'id_injection' => $injection, 'maj_le' => now()]);

    return $injection;
}

/** @return list<string> les adresses opposées, sans doublon */
function rdcOpposees(object $t): array
{
    return DB::table('envoi_oppositions')->where('workspace_id', $t->ws)->orderBy('empreinte_adresse')->pluck('empreinte_adresse')->map(static fn ($e): string => trim((string) $e))->all();
}

test('deux relèves, deux STOP croisés sur les deux mêmes adresses : un seul ordre de verrous, aucun n’est même rejoué', function () {
    $injection = (string) DB::table('envoi_injections_locales')->insertGetId(['workspace_id' => $this->ws, 'cle_idempotence' => 'zz-croise', 'adaptateur' => 'faux'], 'id_injection');
    $releves = [];
    foreach ([[RDC_FICHE, RDC_REPOND], [RDC_REPOND, RDC_FICHE]] as $n => [$ecritA, $repondDe]) {
        $releves[] = rdcArreterApres($this, 'INSERT INTO envoi_oppositions', 'releve', "b{$n}@zz-depart.test", $ecritA, $repondDe, $injection);
    }
    rdcAttendreBloques(2);
    rdcReprendre($this);
    expect(array_map(rdcFinir(...), $releves))->each->toBe('1 rattaché, 0 échec, du premier coup')
        ->and(rdcOpposees($this))->toHaveCount(2);
});

test('deux relèves, deux collègues de la même entreprise : l’interblocage est rejoué aussitôt, les deux STOP sont écrits, aucun échec compté', function () {
    $releves = [];
    foreach ([RDC_REPOND => $this->contact, RDC_FICHE => F::contact($this->ws, $this->entreprise, 'Zoe', 'ZZCOLLEGUE')] as $adresse => $contact) {
        $injections[$adresse] = rdcInscrire($this, $contact, $adresse);
    }
    foreach ($injections as $adresse => $injection) {
        // Chacun tient sa propre inscription, et va demander celle de l'autre.
        $releves[] = rdcArreterApres($this, 'from "envoi_inscriptions" where "workspace_id" = ? and "id" = ? limit 1 for update', 'releve', "b-{$adresse}", $adresse, $adresse, $injection);
    }
    rdcAttendreBloques(2);
    rdcReprendre($this);
    $rendus = array_map(rdcFinir(...), $releves);
    sort($rendus);
    expect($rendus)->toBe(['1 rattaché, 0 échec, du premier coup', '1 rattaché, 0 échec, rejoué'])->and(rdcOpposees($this))->toHaveCount(2)
        ->and(DB::table('envoi_echecs_releve')->where('workspace_id', $this->ws)->count())->toBe(0)
        ->and(DB::table('envoi_inscriptions')->where('workspace_id', $this->ws)->where('statut', 'active')->count())->toBe(0);
});

/** Une relève d'un seul STOP ; `$recevoir(n)` joue le n-ième essai. @return array{0: ?BilanReleve, 1: int} bilan (null : incomplète), essais */
function rdcRelever(object $t, Closure $recevoir): array
{
    $recepteur = new class($recevoir) implements RecepteurRetours
    {
        public int $essais = 0;

        public function __construct(private readonly Closure $recevoir) {}

        public function recevoir(string $workspaceId, RetourDetecte $retour): void
        {
            ($this->recevoir)(++$this->essais);
        }
    };
    $injection = (string) DB::table('envoi_injections_locales')->insertGetId(['workspace_id' => $t->ws, 'cle_idempotence' => 'zz-seul', 'adaptateur' => 'faux'], 'id_injection');
    ($lecteur = new LecteurBoiteMemoire)->deposer('b@zz-depart.test', new MessageBrut(1, 'stop-seul', 'envoi-seul', [], RDC_REPOND, new DateTimeImmutable('-1 hour'), 'Re: bonjour', 'STOP'));
    ($registre = new RegistreMessagesEnvoyesMemoire)->noter('envoi-seul', new MessageOrigine($injection, RDC_REPOND));
    try {
        return [(new ReleveImap($lecteur, $registre, $recepteur))->relever($t->ws, 'b@zz-depart.test'), $recepteur->essais];
    } catch (ReleveIncomplete) {
        return [null, $recepteur->essais];
    }
}

/** Une erreur de la base avalée en route : la transaction est annulée, personne ne le dit. */
function rdcAvaler(): void
{
    try {
        DB::statement('SELECT 1 / 0');
    } catch (QueryException) {
        // comme une étape qui « ne bloque jamais »
    }
}

test('transaction annulée en silence : le message n’est jamais compté comme relevé, il est rejoué aussitôt', function () {
    [$bilan, $essais] = rdcRelever($this, fn (int $n) => $n === 1 ? rdcAvaler() : null);
    expect([$bilan?->nouveaux, $essais])->toBe([1, 2])->and(DB::table('envoi_evenements')->where('workspace_id', $this->ws)->where('boite', 'b@zz-depart.test')->where('classe', 'desinscription')->count())->toBe(1);
});

test('STOP qui échoue à chaque essai : nombre borné, puis un échec compté comme avant ; une autre panne n’est pas rejouée', function (string $panne, int $attendus) {
    $jouer = fn () => match ($panne) {
        'transaction annulée' => rdcAvaler(),
        'interblocage' => throw new DeadlockException('deadlock detected'),
        'autre' => throw new RuntimeException('x'),
    };
    expect(rdcRelever($this, $jouer))->toBe([null, $attendus])->and(DB::table('envoi_echecs_releve')->where('workspace_id', $this->ws)->count())->toBe(1)
        ->and(DB::table('envoi_curseurs_imap')->where('workspace_id', $this->ws)->value('dernier_uid'))->toBe(0); // relu au passage suivant ; l'alerte vient au troisième
})->with([['transaction annulée', VerrousContacts::ESSAIS], ['interblocage', VerrousContacts::ESSAIS], ['autre', 1]]);

test('opposition perdue par un interblocage, à n’importe quelle étape : rejouée aussitôt, écrite une fois', function (string $geste, string $requete) {
    DB::table('envoi_reglages')->insert(['workspace_id' => $this->ws, 'cle' => 'envoi.repli_generique', 'valeur' => 'true', 'auteur' => 'fondateur']);
    rdcInscrire($this, $this->contact, RDC_FICHE, repli: true); // adresse générale : le SIREN est fermé aussi
    $pannes = 0;
    DB::listen(function ($q) use (&$pannes, $requete): void {
        if ($pannes === 0 && str_contains($q->sql, $requete)) {
            $pannes++;
            throw new DeadlockException('deadlock detected');
        }
    });
    $geste === 'lien' ? app(EnregistrerOpposition::class)->executer($this->ws, $this->lien, 'page') : app(OpposerAdresse::class)->executer($this->ws, ListeSuppression::empreinte(RDC_FICHE), 'reponse');
    expect($pannes)->toBe(1)->and(rdcOpposees($this))->toBe([ListeSuppression::empreinte(RDC_FICHE)])
        ->and(DB::table('envoi_oppositions_registre')->where('workspace_id', $this->ws)->where('portee', 'organisation')->count())->toBe($geste === 'lien' ? 0 : 1);
})->with([['lien', 'INSERT INTO envoi_oppositions'], ['STOP', 'from "envoi_liens_desinscription" where "workspace_id" = ? and "empreinte_adresse"'], ['STOP', '"envoi_oppositions_registre"']]);

test('STOP en train de s’écrire : la réservation est refusée tout de suite, sans l’attendre ni le gêner', function (string $geste) {
    // Le STOP s'arrête sur son opposition, son verrou pris : la même ligne est en train d'être insérée ailleurs.
    $this->tiers->beginTransaction();
    $this->tiers->prepare('INSERT INTO envoi_oppositions (workspace_id, lien_id, empreinte_adresse, canal) VALUES (?, ?, ?, ?)')
        ->execute([$this->ws, $this->lienId, ListeSuppression::empreinte(RDC_FICHE), 'page']);
    $stop = rdcLancer($this, 0, $geste, $geste === 'lien' ? $this->lien : RDC_FICHE);
    rdcAttendreBloques(1);
    expect(rdcFinir(rdcLancer($this, 0, 'reserver', $this->user, (string) $this->reponse, $this->cle)))->toBe('opposition_illisible')
        ->and(DB::table('envoi_departs')->where('workspace_id', $this->ws)->count())->toBe(0);
    $this->tiers->rollBack();
    expect(rdcFinir($stop))->toBe('stop écrit');
    rdcLeStopGagne($this);
})->with(['stop', 'lien']);

test('la même clé deux fois en même temps : un seul départ, l’autre apprend qu’il est en cours', function () {
    $premier = rdcArreterApres($this, RDC_DEPART_ECRIT, 'reserver', $this->user, (string) $this->reponse, $this->cle);
    rdcAttendreBloques(1);
    $second = rdcLancer($this, 0, 'reserver', $this->user, (string) $this->reponse, $this->cle);
    rdcAttendreBloques(2);
    rdcReprendre($this);
    expect([rdcFinir($premier), rdcFinir($second)])->toBe(['reserve', 'en_cours'])->and(DB::table('envoi_departs')->where('workspace_id', $this->ws)->count())->toBe(1);
});

test('tous en même temps : aucun interblocage, chaque STOP est écrit, aucun départ ne survit', function () {
    $a = microtime(true) + 1.5;
    $stops = [rdcLancer($this, $a, 'stop', RDC_FICHE, RDC_REPOND), rdcLancer($this, $a, 'lien', $this->lien)];
    $departs = array_map(fn (int $n): array => rdcLancer($this, $a + $n / 100, 'reserver', $this->user, (string) $this->reponse, $n === 0 ? $this->cle : (string) Str::uuid()), range(0, 3));
    expect(array_map(rdcFinir(...), $stops))->toBe(['stop écrit', 'stop écrit']);
    foreach (array_map(rdcFinir(...), $departs) as $rendu) {
        expect($rendu)->toBeIn(['reserve', 'opposition_illisible', 'personne_opposee']);
    }
    expect(DB::table('envoi_oppositions')->where('workspace_id', $this->ws)->count())->toBe(2);
    rdcLeStopGagne($this);
});
