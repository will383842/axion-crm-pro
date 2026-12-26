<?php

use App\Envoi\Chauffe\DepotChauffe;
use App\Envoi\Exceptions\RefusDefinitifServeur;
use App\Envoi\Sante\Constat;
use App\Envoi\Sante\DepotSanteDb;
use App\Envoi\Sante\EmetteurAlerteSante;
use App\Envoi\Sante\MesuresSante;
use App\Envoi\Sante\SondeSante;
use App\Envoi\Sante\SuperviseurSante;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\BancCampagne;
use Tests\TestCase;

/**
 * « Retours muets » pour TOUTES les boîtes (PR #1241) : une boîte qui envoie par le serveur Kumo n'a aucune ligne dans `envoi_injections_smtp`. Sa relève
 * arrêtée passait inaperçue, et les envois continuaient sans que les STOP soient lus. Lu SOUS `axion_app` (RLS), données fictives, aucun envoi réel.
 */
uses(TestCase::class, RefreshDatabase::class)->group('envoi');

beforeEach(function () {
    config(['envoi.cle_empreinte' => 'cle-de-test-rm', 'envoi.cle_desinscription' => str_repeat('k', 40), 'envoi.desinscription_hote' => 'app',
        'envoi.desinscription_hotes' => ['app' => 'https://app.example.test', 'api' => 'https://api.example.test'], 'envoi.plafond_jour' => 20]);
    Http::preventStrayRequests();
});

afterEach(fn () => Carbon::setTestNow());

function rmA(int $minutes): DateTimeImmutable
{
    return BancCampagne::jour('15:00')->modify("-{$minutes} minutes");
}

/** Un message inscrit au registre des envoyés, relié à une injection de la clé donnée (`envoi_injections_locales`), comme `Sequenceur` et `EssaiTemoins`. */
function rmKumo(string $ws, string $cle, int $minutes): void
{
    DB::table('envoi_injections_locales')->insertOrIgnore(['workspace_id' => $ws, 'cle_idempotence' => $cle, 'adaptateur' => 'kumo']);
    rmParti($ws, (string) DB::table('envoi_injections_locales')->where('workspace_id', $ws)->where('cle_idempotence', $cle)->value('id_injection'), $minutes);
}

function rmSmtp(string $ws, string $boite, int $minutes): void
{
    $inj = (string) Str::uuid();
    DB::table('envoi_injections_smtp')->insert(['workspace_id' => $ws, 'boite_id' => $boite, 'id_injection' => $inj, 'cle_idempotence' => 'k-' . $inj, 'etat' => 'accepte']);
    rmParti($ws, $inj, $minutes);
}

function rmParti(string $ws, string $injection, int $minutes): void
{
    DB::table('envoi_messages_envoyes')->insert(['workspace_id' => $ws, 'message_id_empreinte' => hash('sha256', Str::random(20)), 'id_injection' => $injection, 'empreinte_destinataire' => str_repeat('d', 64), 'cree_le' => rmA($minutes)->format('c')]);
}

function rmReleve(string $ws, string $boite, int $minutes): void
{
    DB::table('envoi_curseurs_imap')->updateOrInsert(['workspace_id' => $ws, 'boite' => $boite], ['uid_validity' => 1, 'dernier_uid' => 1, 'maj_le' => rmA($minutes)->format('c')]);
}

/** Espace, serveur actif et deux inscriptions figées sur la boîte. @return array{0: BancCampagne, 1: list<string>} */
function rmBanc(): array
{
    $banc = BancCampagne::espace();
    $banc->campagne(2);
    DB::table('envoi_serveurs')->insert(['workspace_id' => $banc->ws, 'source' => 'src', 'url_base' => 'https://envoi.example.test']);
    DB::table('envoi_inscriptions')->where('workspace_id', $banc->ws)->update(['boite_id' => $banc->boite]);

    return [$banc, [(string) $banc->inscriptionDe(1)->id, (string) $banc->inscriptionDe(2)->id]];
}

/** Un passage de la supervision, serveur sain, sous le rôle applicatif. @return array{alertes: list<string>, pauses: list<string>, ouverts: list<string>} */
function rmPassage(string $ws, int $minutes = 0): array
{
    $quand = rmA($minutes);
    $sonde = new class($quand) implements SondeSante
    {
        public function __construct(private readonly DateTimeImmutable $quand) {}

        public function mesurer(string $workspaceId, string $source): MesuresSante
        {
            return MesuresSante::depuis(['file_age_s' => 10, 'disque_libre_pct' => 60.0, 'memoire_libre_pct' => 50.0, 'certificat_jours' => 80, 'tunnel_ok' => true, 'ntp_synchro' => true, 'horloge_unix' => $this->quand->getTimestamp()]);
        }
    };
    $emetteur = new class implements EmetteurAlerteSante
    {
        /** @var list<string> */
        public array $codes = [];

        public function alerter(string $workspaceId, string $source, Constat $c): bool
        {
            $this->codes[] = $c->code . '/' . $c->gravite;

            return true;
        }
    };

    return BancCampagne::sous('app', function () use ($ws, $quand, $sonde, $emetteur): array {
        (new SuperviseurSante($sonde, new DepotSanteDb, $emetteur, new DepotChauffe, null, (array) config('envoi.sante')))->superviser($ws, 'src', $quand);

        return ['alertes' => $emetteur->codes, 'pauses' => array_map(fn ($p) => $p->motif, (new DepotChauffe)->pausesActives($ws, $quand)),
            'ouverts' => array_keys((new DepotSanteDb)->constatsOuverts($ws, SuperviseurSante::ESPACE))];
    });
}

const RM_MUET = ['alertes' => ['retours_muets/critique'], 'pauses' => ['sante:retours_muets'], 'ouverts' => ['retours_muets']];
const RM_SAIN = ['alertes' => [], 'pauses' => [], 'ouverts' => []];

test('relève arrêtée : alerte critique et pause quel que soit le serveur d’envoi ; relève saine ou aucun envoi : rien', function (array $kumo, array $smtp, ?int $releve, bool $muet) {
    [$banc, $ins] = rmBanc();
    foreach ($kumo as $n => $minutes) {
        rmKumo($banc->ws, "seq-{$ins[$n]}-1", $minutes);
    }
    foreach ($smtp as $minutes) {
        rmSmtp($banc->ws, $banc->boite, $minutes);
    }
    if ($releve !== null) {
        rmReleve($banc->ws, $banc->boite, $releve);
    }
    expect(rmPassage($banc->ws))->toBe($muet ? RM_MUET : RM_SAIN);
})->with([
    'SMTP direct, relève arrêtée' => [[], [180, 30], 300, true],
    'SMTP direct, relève saine' => [[], [180, 30], 5, false],
    'Kumo, jamais relevée' => [[180, 30], [], null, true],
    'Kumo, relève arrêtée' => [[180, 30], [], 300, true],
    'Kumo, relève saine' => [[180, 30], [], 5, false],
    'Kumo, relève saine il y a 1 h 59' => [[180, 30], [], 119, false],
    'Kumo, la campagne vient de démarrer' => [[90, 30], [], null, false],
    'Kumo, campagne finie' => [[300, 200], [], null, false],
    'les deux : le vieux message par Kumo, le récent en SMTP direct' => [[180], [30], 300, true],
    'les deux : le vieux message en SMTP direct, le récent par Kumo' => [[30], [180], 300, true],
    'les deux, relève saine' => [[180, 30], [180, 30], 5, false],
    'aucun envoi' => [[], [], null, false],
]);

test('reprise de la relève d’une boîte Kumo : le constat se referme, la pause attend une décision humaine', function () {
    [$banc, $ins] = rmBanc();
    rmKumo($banc->ws, "seq-{$ins[0]}-1", 180);
    rmKumo($banc->ws, "seq-{$ins[1]}-1", 30);
    expect(rmPassage($banc->ws, 10))->toBe(RM_MUET);
    rmReleve($banc->ws, $banc->boite, 1);
    expect(rmPassage($banc->ws))->toBe(['alertes' => [], 'pauses' => ['sante:retours_muets'], 'ouverts' => []]);
});

test('par boîte : la relève vivante de l’une ne cache pas l’autre, et chaque message compte pour SA boîte, une seule fois', function () {
    [$banc, $ins] = rmBanc();
    $autre = (string) Str::uuid();
    DB::table('envoi_boites')->insert(['id' => $autre, 'workspace_id' => $banc->ws, 'adresse' => 'autre@' . BancCampagne::DOMAINE, 'hote' => 'imap.example.test', 'port' => 587, 'chiffrement' => 'starttls', 'identifiants_chiffres' => 'banc']);
    foreach ([180, 30] as $rang => $minutes) {
        rmKumo($banc->ws, "seq-{$ins[0]}-" . ($rang + 1), $minutes);
        rmSmtp($banc->ws, $autre, $minutes);
    }
    rmReleve($banc->ws, $autre, 5);
    $lire = fn (string $boite): int => BancCampagne::sous('app', fn () => (new DepotSanteDb)->envoisEntre($banc->ws, null, rmA(0), $boite));
    $deux = [$banc->boite, $autre];
    sort($deux);
    expect($lire($banc->boite))->toBe(2)->and($lire($autre))->toBe(2)
        ->and(BancCampagne::sous('app', fn () => (new DepotSanteDb)->boitesAvecEnvoisDepuis($banc->ws, rmA(120))))->toBe($deux)
        ->and(BancCampagne::sous('app', fn () => (new DepotSanteDb)->envoisEntre($banc->ws, rmA(180), rmA(30))))->toBe(2) // sans boîte : tout l'espace, bornes ( ; ]
        ->and(rmPassage($banc->ws))->toBe(RM_MUET);
    rmReleve($banc->ws, $banc->boite, 5);
    rmReleve($banc->ws, $autre, 300);
    expect(rmPassage($banc->ws)['ouverts'])->toBe(['retours_muets']);
});

test('message rendu par une restauration sous un second identifiant : compté pour la boîte de son inscription', function () {
    [$banc, $ins] = rmBanc();
    rmKumo($banc->ws, "seq-{$ins[0]}-1~parti", 180);
    rmKumo($banc->ws, "seq-{$ins[1]}-1", 30);
    expect(rmPassage($banc->ws))->toBe(RM_MUET);
});

test('essai aux témoins : il n’appartient à aucune boîte, il ne déclenche rien ni ne casse la lecture', function () {
    [$banc] = rmBanc();
    rmKumo($banc->ws, 'temoin-2026-11-16-' . str_repeat('a', 32), 180);
    rmKumo($banc->ws, 'temoin-2026-11-16-' . str_repeat('b', 32), 30);
    expect(rmPassage($banc->ws))->toBe(RM_SAIN)
        ->and(BancCampagne::sous('app', fn () => (new DepotSanteDb)->boitesAvecEnvoisDepuis($banc->ws, rmA(120))))->toBe([]);
});

test('deux espaces : la relève arrêtée de l’un ne met pas l’autre en pause, même sans RLS', function () {
    [$muet, $ins] = rmBanc();
    [$sain, $insSain] = rmBanc();
    foreach ([[$muet, $ins], [$sain, $insSain]] as [$banc, $i]) {
        rmKumo($banc->ws, "seq-{$i[0]}-1", 180);
        rmKumo($banc->ws, "seq-{$i[1]}-1", 30);
    }
    rmReleve($sain->ws, $sain->boite, 5);
    expect(rmPassage($sain->ws))->toBe(RM_SAIN)->and(rmPassage($muet->ws))->toBe(RM_MUET)->and(rmPassage($sain->ws))->toBe(RM_SAIN);
    // Clé d'injection d'un espace citant l'inscription d'un autre : jamais la boîte de l'autre, y compris pour un rôle qui voit tout.
    rmKumo($sain->ws, "seq-{$ins[0]}-2", 30);
    $boites = fn (): array => (new DepotSanteDb)->boitesAvecEnvoisDepuis($sain->ws, rmA(120));
    expect($boites())->toBe([$sain->boite])->and(BancCampagne::sous('app', $boites))->toBe([$sain->boite])
        ->and((new DepotSanteDb)->envoisEntre($sain->ws, null, null, $muet->boite))->toBe(0);
});

test('vraie chaîne d’un domaine Kumo : le message accepté compte pour sa boîte, celui que Kumo refuse ne compte pas comme parti', function (bool $refuse) {
    [$banc] = rmBanc();
    WorkspaceContext::run($banc->ws, fn () => DB::selectOne('SELECT envoi_domaine_adaptateur_changer(?, ?, ?, ?)', [$banc->ws, BancCampagne::DOMAINE, 'kumo', 'test']));
    $campagne = (string) DB::table('envoi_campagnes')->where('workspace_id', $banc->ws)->value('id');
    BancCampagne::sous('app', fn () => $banc->lancer($campagne));
    $banc->incident = $refuse ? new RefusDefinitifServeur('refus fictif', 550) : null;
    foreach (['10:00', '11:00', '12:00'] as $heure) {
        Carbon::setTestNow(BancCampagne::jour($heure));
        BancCampagne::sous('app', fn () => $banc->tic(BancCampagne::jour($heure)));
    }
    $attendu = $refuse ? 0 : 2;
    expect(DB::table('envoi_messages')->where('workspace_id', $banc->ws)->where('statut', $refuse ? 'refuse' : 'envoye')->count())->toBe(2)
        ->and(DB::table('envoi_injections_locales')->where('workspace_id', $banc->ws)->where('adaptateur', 'kumo')->count())->toBe(2)
        ->and(DB::table('envoi_injections_smtp')->where('workspace_id', $banc->ws)->count())->toBe(0);
    BancCampagne::sous('app', fn () => WorkspaceContext::run($banc->ws, function () use ($banc, $attendu, $refuse): void {
        expect((new DepotSanteDb)->envoisEntre($banc->ws, null, null, $banc->boite))->toBe($attendu)
            ->and((new DepotSanteDb)->boitesAvecEnvoisDepuis($banc->ws, new DateTimeImmutable('2020-01-01')))->toBe($refuse ? [] : [$banc->boite]);
    }));
})->with(['accepté' => [false], 'refusé' => [true]]);

test('volume : 4 000 messages Kumo jamais relevés, lus vite sous RLS (l’inscription est trouvée par son index, jamais par balayage)', function () {
    [$banc] = rmBanc();
    [$ws, $sequence] = [$banc->ws, DB::table('envoi_inscriptions')->where('workspace_id', $banc->ws)->value('sequence_id')];
    $contact = (int) DB::table('contacts')->max('id');
    DB::statement('ALTER TABLE contacts DISABLE TRIGGER USER');
    DB::statement("INSERT INTO companies (id, workspace_id, siren, denomination, discovery_source) SELECT 9000000 + g, ?::uuid, lpad((900000000 + g)::text, 9, '0'), 'Volume ' || g, 'insee' FROM generate_series(1, 4000) g", [$ws]);
    DB::statement('ANALYZE companies');
    DB::statement("INSERT INTO contacts (id, workspace_id, company_id, first_name, last_name, email) SELECT 9000000 + g, ?::uuid, 9000000 + g, 'P', 'Volume' || g, 'v' || g || '@volume.example.test' FROM generate_series(1, 4000) g", [$ws]);
    DB::statement("INSERT INTO envoi_inscriptions (workspace_id, sequence_id, contact_id, entreprise_id, empreinte_adresse, prochaine_echeance, version_figee, boite_id)
        SELECT ?::uuid, ?::uuid, 9000000 + g, 9000000 + g, empreinte_adresse_sql('v' || g || '@volume.example.test'), now(), '{}', ?::uuid FROM generate_series(1, 4000) g", [$ws, $sequence, $banc->boite]);
    DB::statement("INSERT INTO envoi_injections_locales (workspace_id, cle_idempotence, adaptateur) SELECT workspace_id, 'seq-' || id || '-1', 'kumo' FROM envoi_inscriptions WHERE workspace_id = ? AND contact_id > ?", [$ws, $contact]);
    DB::statement("INSERT INTO envoi_messages_envoyes (workspace_id, message_id_empreinte, id_injection, empreinte_destinataire, cree_le)
        SELECT workspace_id, encode(sha256(cle_idempotence::bytea), 'hex'), id_injection, repeat('d', 64), ?::timestamptz FROM envoi_injections_locales WHERE workspace_id = ?", [rmA(180)->format('c'), $ws]);
    foreach (['envoi_inscriptions', 'envoi_injections_locales', 'envoi_messages_envoyes'] as $table) {
        DB::statement("ANALYZE {$table}");
    }
    DB::statement("SET LOCAL statement_timeout = '3s'"); // un balayage par message le dépasse largement
    expect(BancCampagne::sous('app', fn () => (new DepotSanteDb)->envoisEntre($ws, null, rmA(120), $banc->boite)))->toBe(4000)
        ->and(BancCampagne::sous('app', fn () => (new DepotSanteDb)->boitesAvecEnvoisDepuis($ws, rmA(200))))->toBe([$banc->boite]);
});
