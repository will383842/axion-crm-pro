<?php

/**
 * Après une restauration rattrapée, espace SANS feu vert : le cercle fermé (reprise <= feu vert <= témoins <= reprise) et sa seule sortie,
 * `envoi:restauration-file-vide`. Vraie commande de rattrapage, vraie chaîne jusqu'au client signé ; la passerelle distante est simulée. Aucun réseau,
 * aucun envoi réel, données fictives.
 */

use App\Console\Commands\EnvoiRestaurationFileVide;
use App\Envoi\Contrat\MessageAEnvoyer;
use App\Envoi\Contrat\ServeurEnvoi;
use App\Envoi\Depot\DepotSocleDb;
use App\Envoi\Exceptions\EnvoiRefuse;
use App\Envoi\FeuVert\ListeFeuVert;
use App\Envoi\Imap\LecteurBoiteMemoire;
use App\Envoi\Imap\RecepteurRetours;
use App\Envoi\Imap\RegistreMessagesEnvoyes;
use App\Envoi\Imap\ReleveImap;
use App\Envoi\JourEnvoi;
use App\Envoi\Restauration\JournalHorsBase;
use App\Envoi\Restauration\Rattrapage;
use App\Envoi\Restauration\TemoinBase;
use App\Envoi\Serveur\Contrat\LotSuivi;
use App\Envoi\Serveur\Contrat\TireurEvenements;
use App\Envoi\Serveur\JournalCommandes;
use App\Envoi\Serveur\Kumo\RegistreInjections;
use App\Envoi\Serveur\RejoueurCommandes;
use App\Support\WorkspaceContext;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AccordFeuVert;
use Tests\Support\EspaceTemoins;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class)->group('envoi');

const RT_COMMANDE = 'envoi:restauration-file-vide';

beforeEach(function () {
    $this->pki = (string) tempnam(sys_get_temp_dir(), 'rest-temoins');
    $this->dossier = sys_get_temp_dir() . '/axion-rest-temoins-' . Str::random(12);
    EspaceTemoins::reglages($this->pki);
    config(['envoi.serveur.tolere_transaction_englobante' => true, 'envoi.smtp_tolere_transaction_englobante' => true, 'envoi.hors_base_dossier' => $this->dossier]);
    app()->instance(TemoinBase::class, new TemoinBase($this->dossier, static fn (): string => 'base-de-test'));
    $this->recus = [];
    $this->commandes = [];
    $this->sante = fn (): array => [200, ['mesures' => ['ntp_synchro' => true]]]; // comme aujourd'hui : la file n'est pas mesurée
    $this->surCommande = fn (string $commande): ?array => null;
    EspaceTemoins::serveur(function (Request $r, string $a): ?array {
        $this->recus[] = $a;

        return null;
    }, function (Request $r): ?array {
        if (str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/sante')) {
            return ($this->sante)();
        }
        $this->commandes[] = $c = (string) (json_decode($r->body(), true)['commande'] ?? '');

        return ($this->surCommande)($c);
    });
    app()->instance(TireurEvenements::class, new class implements TireurEvenements
    {
        public function tirer(string $workspaceId, string $source, ?string $curseur, int $limite, DateTimeImmutable $depuis, bool $reprise = false): LotSuivi
        {
            return new LotSuivi([], null, '0123456789abcdef');
        }
    });
    $this->ws = EspaceTemoins::creer();
    $boites = new LecteurBoiteMemoire;
    foreach (WorkspaceContext::run($this->ws, fn () => DB::table('envoi_boites')->where('workspace_id', $this->ws)->orderBy('id')->pluck('id')) as $b) {
        $boites->definirUidValidity((string) $b, 1);
    }
    app()->bind(ReleveImap::class, fn () => new ReleveImap($boites, app(RegistreMessagesEnvoyes::class), app(RecepteurRetours::class)));
    $midi = now()->toImmutable();
    Carbon::setTestNow($midi->subDay()); // le journal hors base existait avant la sauvegarde
    app(JournalHorsBase::class)->noter('pose');
    Carbon::setTestNow($midi);
    app(TemoinBase::class)->constater('test');
});

afterEach(function () {
    Carbon::setTestNow();
    WorkspaceContext::clear();
    @unlink($this->pki);
    array_map(unlink(...), glob($this->dossier . '/*') ?: []);
    @rmdir($this->dossier);
});

/** @return array{0: int, 1: string} */
function rtLancer(string $commande, array $arguments): array
{
    WorkspaceContext::clear();
    $code = Artisan::call($commande, $arguments);

    return [$code, Artisan::output()];
}

/** Vraie commande de rattrapage, puis levée de « Tout arrêter » le lendemain, comme au runbook. Espace sans feu vert : le serveur reste en pause. */
function rtRattrape(object $t, bool $lever = true): void
{
    [$code, $sortie] = rtLancer('envoi:restauration-rattraper', ['--sauvegarde-le' => now()->subHour()->utc()->format('Y-m-d\TH:i:s\Z'), '--auteur' => 'testeur', '--reste-verifie' => true]);
    expect($code)->toBe(0, $sortie);
    if ($lever) {
        [$code, $sortie] = rtReprendre($t);
        expect($code)->toBe(1)->and($sortie)->toContain('feu vert')->toContain(RT_COMMANDE); // la sortie est nommée là où l'on bute
    }
    Artisan::call('envoi:sante');
    $t->commandes = [];
}

/** @return array{0: int, 1: string} */
function rtReprendre(object $t): array
{
    return rtLancer('envoi:reprendre', ['workspace' => $t->ws, '--auteur' => 'testeur']);
}

/** @return array{0: int, 1: string} */
function rtOuvrir(object $t, array $options = []): array
{
    return rtLancer(RT_COMMANDE, $options + ['workspace' => $t->ws, '--auteur' => 'testeur', '--motif' => 'File du serveur regardée : zéro message.', '--file-vide' => true]);
}

/** @return array{0: int, 1: string} */
function rtEssais(object $t): array
{
    return rtLancer('envoi:temoins-envoyer', ['workspace' => $t->ws, '--auteur' => 'testeur']);
}

/** Message remis à la vraie passerelle, marqué « essai » ou non. */
function rtInjecter(object $t, string $a, bool $essai): string
{
    $d = EspaceTemoins::domaine($t->ws);
    $corps = "From: contact@{$d}\r\nList-Unsubscribe: <https://app.example.test/u/abc>, <mailto:contact@{$d}>\r\nList-Unsubscribe-Post: List-Unsubscribe=One-Click\r\nSubject: S\r\n\r\nCorps";
    $id = (string) Str::uuid();

    return WorkspaceContext::run($t->ws, function () use ($t, $a, $d, $corps, $id, $essai): string {
        try {
            $m = new MessageAEnvoyer($t->ws, $a, "contact@{$d}", 'S', $corps, 'k-' . $id, $id, 'rb-' . str_replace('-', '', $id) . '0123456789@bounce.' . $d, ...($essai ? ['essaiTemoin' => true] : []));

            return app(ServeurEnvoi::class)->injecter($m)->accepte ? 'accepte' : 'reporte';
        } catch (EnvoiRefuse $e) {
            return $e->getMessage();
        }
    });
}

function rtJournal(object $t, string $commande): int
{
    return DB::table('envoi_journal_commandes')->where('workspace_id', $t->ws)->where('commande', $commande)->count();
}

function rtFerme(object $t): void
{
    $avant = count($t->recus);
    expect(app(RegistreInjections::class)->enPause($t->ws))->toBeTrue()->and(app(RegistreInjections::class)->ouvertAuxTemoins($t->ws))->toBeFalse()
        ->and(rtInjecter($t, EspaceTemoins::adresse('gmail'), true))->not->toBe('accepte')->and($t->recus)->toHaveCount($avant);
}

/** Message ordinaire tenu pour remis au serveur il y a $jours jours. */
function rtRemis(object $t, string $cle, int $jours, string $statut = 'acceptee', array $details = []): string
{
    $jour = JourEnvoi::de()->modify("-{$jours} days");
    WorkspaceContext::run($t->ws, function () use ($t, $cle, $jour, $statut, $details): void {
        $id = (string) Str::uuid();
        DB::table('envoi_injections_locales')->insert(['workspace_id' => $t->ws, 'cle_idempotence' => $cle, 'id_injection' => $id, 'adaptateur' => 'kumo']);
        (new DepotSocleDb)->reserverInjection($t->ws, $jour, $cle, $jour, $details);
        (new DepotSocleDb)->concluireInjection($t->ws, $jour, $cle, $statut, $statut === 'acceptee' ? $id : null);
    });

    return (string) DB::table('envoi_injections_locales')->where('workspace_id', $t->ws)->where('cle_idempotence', $cle)->value('id_injection');
}

function rtEvenement(object $t, string $id, string $type): void
{
    $n = 1 + DB::table('envoi_evenements_serveur')->count();
    WorkspaceContext::run($t->ws, fn () => DB::table('envoi_evenements_serveur')->insert(['workspace_id' => $t->ws, 'source' => 'srv1', 'epoque' => '0123456789abcdef', 'sequence' => $n, 'event_id' => "e:{$n}", 'type' => $type, 'id_injection' => $id, 'observation' => false]));
}

// ── Le cercle, puis sa sortie ────────────────────────────────────────────────

test('le cercle complet : bloqué, ouvert aux seuls témoins, puis feu vert ET reprise normale pour tout le reste', function () {
    rtRattrape($this);
    [$code, $sortie] = rtEssais($this);
    expect($code)->toBe(1)->and($sortie)->toContain('reporté')->and($this->recus)->toBe([]); // le blocage reproduit

    [$code, $sortie] = rtOuvrir($this);
    expect($code)->toBe(0, $sortie)->and($sortie)->toContain('SEULS essais aux témoins')->and($this->commandes)->toBe(['reprise'])
        ->and(rtJournal($this, JournalCommandes::TEMOINS_ROUVERTS))->toBe(1);
    $geste = DB::table('envoi_journal_commandes')->where('workspace_id', $this->ws)->where('commande', JournalCommandes::FILE_ATTESTEE)->sole();
    expect($geste->auteur)->toBe('testeur')->and(json_decode($geste->details, true))->toBe(['motif' => 'File du serveur regardée : zéro message.', 'source' => 'srv1', 'file_age_s' => null]);

    [$code, $sortie] = rtEssais($this);
    expect($code)->toBe(0, $sortie)->and($this->recus)->toHaveCount(6);

    // Tout le reste est fermé : message ordinaire même à un témoin, essai marqué vers un autre.
    $temoin = EspaceTemoins::adresse('gmail');
    expect(rtInjecter($this, $temoin, false))->toContain('feu_vert_non_accorde')->and(rtInjecter($this, 'dest@client.example.test', false))->toContain('hors de la liste')
        ->and(rtInjecter($this, 'dest@client.example.test', true))->toContain('hors de la liste')->and($this->recus)->toHaveCount(6);

    // Feu vert accordé, mais pas de reprise normale : toujours fermé.
    foreach (EspaceTemoins::NON_PROUVES as $point) {
        EspaceTemoins::prouver($this->ws, $point);
    }
    AccordFeuVert::poser($this->ws);
    Carbon::setTestNow(now()->addDay()); // le lendemain, contrôles du jour refaits
    EspaceTemoins::routine($this->ws);
    Artisan::call('envoi:sante');
    expect(app(ListeFeuVert::class)->motifsDeNePasContinuer($this->ws))->toBe([]);
    expect(rtInjecter($this, $temoin, false))->toBe('reporte')->and($this->recus)->toHaveCount(6);
    [$code, $sortie] = rtReprendre($this);
    expect($code)->toBe(0, $sortie)->and(app(RegistreInjections::class)->enPause($this->ws))->toBeFalse()->and(rtInjecter($this, $temoin, false))->toBe('accepte');
});

test('sans --file-vide : tout est vérifié, rien n’est changé', function () {
    rtRattrape($this);
    [$code, $sortie] = rtOuvrir($this, ['--file-vide' => false]);
    expect($code)->toBe(1)->and($sortie)->toContain('relancer avec --file-vide')->toContain('ne mesure pas sa file')->not->toContain('REFUSÉ')
        ->and($this->commandes)->toBe([])->and(rtJournal($this, JournalCommandes::FILE_ATTESTEE))->toBe(0);
    rtFerme($this);
    $this->sante = fn (): array => [200, ['mesures' => ['file_age_s' => 0]]];
    expect(rtOuvrir($this, ['--file-vide' => false])[1])->toContain('mesure une file vide')->and(rtOuvrir($this)[0])->toBe(0);
});

test('relancée une fois ouverte : code 0, aucune commande de plus au serveur, aucune ligne de plus', function () {
    rtRattrape($this);
    rtOuvrir($this);
    expect(rtOuvrir($this)[0])->toBe(0)->and($this->commandes)->toBe(['reprise'])->and(rtJournal($this, JournalCommandes::FILE_ATTESTEE))->toBe(1);
});

// ── Dans le doute, refus ─────────────────────────────────────────────────────

test('chaque doute, seul, refuse : aucune reprise au serveur, aucun essai servi', function (string $dit, Closure $casser) {
    rtRattrape($this);
    $casser($this);
    [$code, $sortie] = rtOuvrir($this);
    expect($code)->toBe(1)->and($sortie)->toContain('REFUSÉ')->toContain($dit)->not->toContain('@')->and($this->commandes)->toBe([])
        ->and(rtJournal($this, JournalCommandes::TEMOINS_ROUVERTS))->toBe(0)->and(rtJournal($this, JournalCommandes::FILE_ATTESTEE))->toBe(0);
    rtFerme($this);
})->with([
    'rattrapage non terminé' => ['rattrapage_a_faire', fn () => app(TemoinBase::class)->declarer(now()->toDateTimeImmutable(), 'test')],
    'date de reprise à venir' => ['pas encore atteinte', fn () => app(TemoinBase::class)->constater('test', now()->addDay()->toDateTimeImmutable())],
    'envoi réel éteint' => ['ENVOI_REEL_ACTIF', fn () => config(['envoi.reel_actif' => false])],
    'tout arrêter' => ['envoi:reprendre', fn ($t) => (new DepotSocleDb)->armerToutArreter($t->ws, 'test')],
    'point rouge' => ['auto.frein_temoins_branche', fn () => config(['envoi.temoins_releve_actif' => false])],
    'mode témoins éteint' => ['auto.mode_temoins_vrai', fn ($t) => AccordFeuVert::sortirDesTemoins($t->ws)],
    'envoi en route' => ['sans issue connue', fn ($t) => (new DepotSocleDb)->reserverInjection($t->ws, JourEnvoi::de(), 'seq-x-1', now()->toDateTimeImmutable())],
    'message remis, sort inconnu' => ['1 message(s) remis', fn ($t) => rtRemis($t, 'seq-x-1', 1)],
    'message d’issue incertaine' => ['1 message(s) remis', fn ($t) => rtRemis($t, 'seq-x-1', 8, 'a_verifier')],
    'message remis, seulement reporté' => ['1 message(s) remis', fn ($t) => rtEvenement($t, rtRemis($t, 'seq-x-1', 1), 'report')],
    'serveur muet' => ['ne répond pas', fn ($t) => $t->sante = fn () => throw new RuntimeException('réseau')],
    'serveur en erreur' => ['ne répond pas', fn ($t) => $t->sante = fn () => [500, []]],
    'réponse inconnue' => ['n’est pas reconnue', fn ($t) => $t->sante = fn () => [200, ['mesures' => ['inconnue' => 1]]]],
    'file mesurée non vide' => ['file n’est pas vide', fn ($t) => $t->sante = fn () => [200, ['mesures' => ['file_age_s' => 1]]]],
    'aucun serveur actif' => ['exactement un serveur', fn ($t) => DB::table('envoi_serveurs')->where('workspace_id', $t->ws)->update(['actif' => false])],
    'base illisible' => ['vérification impossible', fn () => DB::connection()->beforeExecuting(fn (string $sql) => str_contains($sql, 'split_part') ? throw new RuntimeException('base en panne') : null)],
]);

test('un rattrapage en cours ailleurs : refus', function () {
    rtRattrape($this);
    $autre = DB::connection('pgsql_owner');
    $autre->select('SELECT pg_advisory_lock(hashtextextended(?, 0))', [Rattrapage::VERROU]);
    try {
        [$code, $sortie] = rtOuvrir($this);
        expect($code)->toBe(1)->and($sortie)->toContain('en cours')->and($this->commandes)->toBe([]);
    } finally {
        $autre->select('SELECT pg_advisory_unlock(hashtextextended(?, 0))', [Rattrapage::VERROU]);
    }
    expect(rtOuvrir($this)[0])->toBe(0);
    expect((bool) $autre->selectOne('SELECT pg_try_advisory_lock(hashtextextended(?, 0)) AS ok', [Rattrapage::VERROU])->ok)->toBeTrue(); // rendu à la fin
    $autre->select('SELECT pg_advisory_unlock(hashtextextended(?, 0))', [Rattrapage::VERROU]);
});

test('sans rattrapage dans CET espace, ou sans pause : la commande ne sert à rien et ne change rien', function () {
    rtRattrape($this);
    $autre = EspaceTemoins::creer(); // né après le rattrapage
    app(RegistreInjections::class)->fixerPause($autre, true);
    [$code, $sortie] = rtOuvrir($this, ['workspace' => $autre]);
    expect($code)->toBe(1)->and($sortie)->toContain('aucun rattrapage')->and($this->commandes)->toBe([]);
    app(RegistreInjections::class)->fixerPause($this->ws, false);
    [$code, $sortie] = rtOuvrir($this);
    expect($code)->toBe(1)->and($sortie)->toContain('rien n’est en pause')->and($this->commandes)->toBe([])->and(app(RegistreInjections::class)->enPause($this->ws))->toBeFalse();
});

test('un message livré, rejeté pour de bon, trop vieux pour être en file, ou un essai : ne retient pas', function () {
    rtRattrape($this);
    rtEvenement($this, rtRemis($this, 'seq-livre-1', 1), 'livre');
    rtEvenement($this, rtRemis($this, 'seq-rebond-1', 1), 'rebond_dur');
    rtRemis($this, 'seq-vieux-1', 9);
    rtRemis($this, 'temoin-x', 1, 'acceptee', ['essai' => 'temoin']);
    [$code, $sortie] = rtOuvrir($this);
    expect($code)->toBe(0, $sortie);
});

test('reprise non confirmée par le serveur : fermé, pause renvoyée, et le rejoueur ne la rejoue jamais', function (Closure $reponse) {
    rtRattrape($this);
    $this->surCommande = fn (string $c): ?array => $c === 'reprise' ? $reponse() : null;
    [$code, $sortie] = rtOuvrir($this);
    expect($code)->toBe(1)->and($sortie)->toContain('pas confirmé sa reprise')->toContain('remis en pause')->and($this->commandes)->toBe(['reprise', 'pause'])
        ->and(rtJournal($this, JournalCommandes::FILE_ATTESTEE))->toBe(1); // le geste reste écrit
    rtFerme($this);
    $this->surCommande = fn (): ?array => null;
    app(RejoueurCommandes::class)->rejouer();
    expect($this->commandes)->toBe(['reprise', 'pause']);
    rtFerme($this);
})->with([
    'erreur 500' => [fn () => [500, []]],
    'réponse d’une autre commande' => [fn () => [200, ['statut' => 'ok', 'commande_id' => 'autre']]],
    'coupure' => [fn () => throw new RuntimeException('réseau')],
]);

test('processus tué juste après l’envoi de la reprise : le rejoueur ne lève pas la pause du registre', function () {
    rtRattrape($this);
    (new JournalCommandes)->enregistrer($this->ws, (string) Str::uuid(), 'reprise', 'srv1'); // l'intention, telle que la commande l'écrit
    app(RejoueurCommandes::class)->rejouer();
    expect($this->commandes)->toBe([]);
    rtFerme($this);
});

test('un arrêt demandé pendant la reprise gagne : fermé, pause renvoyée', function () {
    rtRattrape($this);
    $this->surCommande = function (string $c): ?array {
        $c === 'reprise' && app(RegistreInjections::class)->fixerPause($this->ws, true);

        return null;
    };
    [$code, $sortie] = rtOuvrir($this);
    expect($code)->toBe(1)->and($sortie)->toContain('un arrêt a été demandé')->and($this->commandes)->toBe(['reprise', 'pause']);
    rtFerme($this);
});

test('un arrêt demandé pendant les vérifications gagne : rien n’est envoyé au serveur', function () {
    rtRattrape($this);
    $this->sante = function (): array {
        app(RegistreInjections::class)->fixerPause($this->ws, true);

        return [200, ['mesures' => ['ntp_synchro' => true]]];
    };
    [$code, $sortie] = rtOuvrir($this);
    expect($code)->toBe(1)->and($sortie)->toContain('un arrêt a été demandé')->and($this->commandes)->toBe([]);
    rtFerme($this);
});

test('une fois ouvert, tout arrêt referme ; une nouvelle attestation rouvre', function (Closure $arreter, bool $lever) {
    rtRattrape($this);
    rtOuvrir($this);
    expect(rtInjecter($this, EspaceTemoins::adresse('gmail'), true))->toBe('accepte');
    $arreter($this);
    rtFerme($this);
    $lever && rtReprendre($this);
    [$code, $sortie] = rtOuvrir($this);
    expect($code)->toBe(0, $sortie)->and(rtInjecter($this, EspaceTemoins::adresse('orange'), true))->toBe('accepte');
})->with([
    'pause automatique (5xx, identifiants refusés)' => [fn ($t) => app(RegistreInjections::class)->fixerPause($t->ws, true), false],
    '« Tout arrêter » d’ici' => [fn ($t) => rtLancer('envoi:tout-arreter', ['workspace' => $t->ws, '--auteur' => 'testeur']), true],
    '« Tout arrêter » d’un autre espace' => [fn ($t) => rtLancer('envoi:tout-arreter', ['workspace' => EspaceTemoins::creer(), '--auteur' => 'testeur']), false],
    'nouveau rattrapage noté' => [fn ($t) => (new DepotSocleDb)->journaliser($t->ws, JournalCommandes::RATTRAPAGE, 'test'), false],
    'sortie des témoins notée' => [fn ($t) => (new DepotSocleDb)->journaliser($t->ws, 'temoins_off', 'test'), false],
]);

test('l’ouverture d’un espace ne vaut pas pour un autre', function () {
    $autre = EspaceTemoins::creer();
    rtRattrape($this);
    rtOuvrir($this);
    expect(app(RegistreInjections::class)->ouvertAuxTemoins($this->ws))->toBeTrue()->and(app(RegistreInjections::class)->ouvertAuxTemoins($autre))->toBeFalse()->and(app(RegistreInjections::class)->enPause($autre))->toBeTrue();
});

test('auteur et motif obligatoires, sans adresse ; espace connu ; ni planifiée ni une route', function () {
    rtRattrape($this);
    foreach ([['--auteur' => ' '], ['--auteur' => 'a@client.example.test'], ['--motif' => 'court'], ['workspace' => 'x'], ['workspace' => '00000000-0000-4000-8000-000000000001']] as $options) {
        [$code, $sortie] = rtOuvrir($this, $options);
        expect($code)->toBe(1)->and($sortie)->toContain('Rien n’est changé')->and($this->commandes)->toBe([]);
    }
    $planifiees = implode(' ', array_map(fn ($e) => (string) $e->command, app(Schedule::class)->events()));
    expect($planifiees)->toContain('envoi:cycle')->not->toContain(RT_COMMANDE);
    $usages = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path())) as $f) {
        if ($f->isFile() && preg_match('/\bReouvertureTemoins\b(?!\})/', (string) file_get_contents($f->getPathname())) === 1) {
            $usages[] = $f->getFilename();
        }
    }
    sort($usages);
    expect($usages)->toBe([class_basename(EnvoiRestaurationFileVide::class) . '.php', 'ReouvertureTemoins.php']);
});

// ── Essai aux témoins × base restaurée non constatée ─────────────────────────

test('base restaurée non constatée : aucun essai ne part, même ouvert, même avec un feu vert ; la vraie raison est dite partout', function (string $raison, string $dit, Closure $casser) {
    rtRattrape($this);
    rtOuvrir($this);
    expect(rtInjecter($this, EspaceTemoins::adresse('gmail'), true))->toBe('accepte');
    AccordFeuVert::poser($this->ws);
    $this->recus = [];
    $casser($this);
    expect(app(TemoinBase::class)->ferme())->toBe($raison);
    [$code, $sortie] = rtEssais($this);
    expect($code)->toBe(1)->and($sortie)->toContain($dit)->not->toContain('ENVOI_REEL_ACTIF')->and($this->recus)->toBe([])
        ->and(rtInjecter($this, EspaceTemoins::adresse('gmail'), false))->toContain($dit)->and($this->recus)->toBe([]);
    [$code, $sortie] = rtLancer('envoi:sante', []);
    expect($code)->toBe(1)->and($sortie)->toContain($dit);
    [$code, $sortie] = rtReprendre($this);
    expect($code)->toBe(1)->and($sortie)->toContain($dit)->not->toContain('ENVOI_REEL_ACTIF');
})->with([
    'témoin absent' => ['temoin_absent', 'envoi:restauration-rattraper', fn ($t) => unlink($t->dossier . '/' . TemoinBase::FICHIER)],
    'témoin illisible' => ['temoin_illisible', 'envoi:restauration-rattraper', fn ($t) => file_put_contents($t->dossier . '/' . TemoinBase::FICHIER, 'coupé')],
    'autre base' => ['base_changee', 'envoi:restauration-rattraper', fn ($t) => app()->instance(TemoinBase::class, new TemoinBase($t->dossier, static fn (): string => 'autre-base'))],
    'restauration déclarée' => ['rattrapage_a_faire', 'envoi:restauration-rattraper', fn () => app(TemoinBase::class)->declarer(now()->toDateTimeImmutable(), 'test')],
    'date de reprise à venir' => ['reprise_future', 'pas encore atteinte', fn () => app(TemoinBase::class)->constater('test', now()->addDay()->toDateTimeImmutable())],
]);

test('interrupteur vraiment éteint : c’est bien lui qui est cité, sans lire la base', function () {
    config(['envoi.reel_actif' => false]);
    unlink($this->dossier . '/' . TemoinBase::FICHIER);
    expect(rtEssais($this)[1])->toContain('ENVOI_REEL_ACTIF éteint')->not->toContain('restaur');
});
