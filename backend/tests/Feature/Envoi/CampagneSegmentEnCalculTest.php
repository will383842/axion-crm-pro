<?php

use App\Console\Commands\EnvoiCampagnesMaterialiser;
use App\Crm\Sites\CandidatsSite;
use App\Crm\Sites\CurseurTraitement;
use App\Crm\Sites\VerificationSite;
use App\Envoi\Campagnes\DepotCampagnes;
use App\Envoi\Campagnes\GestesCampagne;
use App\Envoi\Campagnes\LectureCampagnes;
use App\Envoi\Campagnes\MaterialisationCampagne;
use App\Envoi\Campagnes\RaisonBlocage;
use App\Envoi\Creation\AssistantCreation;
use App\Envoi\Creation\ErreurCreation;
use App\Envoi\Creation\ServiceMessagesTypes;
use App\Envoi\Exceptions\CampagneRefusee;
use App\Jobs\RefreshAudienceChunkJob;
use App\Models\EmailAudience;
use App\Services\Audiences\AudienceBuilderService;
use App\Services\Audiences\SuiviCalcul;
use App\Support\ListeSuppression;
use Illuminate\Bus\BatchRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\ContratOpenApiEnvoi;
use Tests\Support\DoublonsFixtures as F;
use Tests\Support\EntreprisesOrdinaires as O;
use Tests\Support\LienCampagneSequence;
use Tests\TestCase;

/*
 * Une campagne ne fige jamais une cible depuis un segment en calcul, ou dont le dernier calcul n'est pas allé au bout : elle attend, le dit,
 * et reprend seule. Le segment est « grand » (seuil abaissé à 1 fiche) ; sa file ne prend aucune tâche, le test les joue une à une.
 * Commande jouée sous le rôle applicatif. Données fictives, aucun envoi.
 */
uses(TestCase::class, RefreshDatabase::class)->group('envoi');

beforeEach(function () {
    config(['envoi.plafond_jour' => 50, 'crm.audiences.seuil_lot' => 1, 'crm.audiences.taille_lot' => 1]);
    $this->ws = F::espace('zz-csc');
    config(['crm.ingest.business_workspace' => F::slug($this->ws)]);
    $this->fins = new ArrayObject;
    $this->contacts = [];
    foreach (range(1, 4) as $i) {
        $e = (int) DB::table('companies')->insertGetId(O::fiche($this->ws, ['workspace_id' => $this->ws, 'denomination' => 'Société fictive', 'region_code' => '84', 'discovery_source' => 'insee']));
        $this->contacts[] = (int) DB::table('contacts')->insertGetId(['workspace_id' => $this->ws, 'company_id' => $e, 'first_name' => 'Prenom', 'last_name' => "Nom{$i}",
            'email' => "prenom.nom{$i}@societe{$i}.example.test", 'email_status' => 'valid']);
    }
    $this->segment = EmailAudience::create(['workspace_id' => $this->ws, 'name' => 'ZZ grand', 'is_active' => true, 'auto_refresh' => true,
        'criteria' => ['all' => [['field' => 'region_code', 'op' => 'eq', 'value' => '84']]]]);
});

afterEach(function () {
    MaterialisationCampagne::$niveauTolere = 0;
    EnvoiCampagnesMaterialiser::$horloge = null;
    Carbon::setTestNow();
});

function cscCampagne(): string
{
    $t = test();
    $m = app(ServiceMessagesTypes::class)->creer($t->ws, 'Etape', 'Objet ' . Str::random(5), 'Corps', 'le fondateur');
    app(ServiceMessagesTypes::class)->valider($t->ws, $m['id'], 1);
    $depot = app(DepotCampagnes::class);
    $id = $depot->creer(
        $t->ws,
        'Campagne fictive',
        ['type' => 'audience', 'reference' => (string) $t->segment->id, 'libelle' => 'ZZ grand'],
        [],
        1,
        ['contenu' => ['cible' => ['type' => 'audience', 'reference' => (string) $t->segment->id, 'libelle' => 'ZZ grand'], 'sequence' => [['etape' => 1, 'message_id' => $m['id'], 'delai_jours' => 0]]], 'etapes_faites' => [], 'exclure_deja_recus' => false],
        'le fondateur',
    );
    $depot->transitionner($t->ws, $id, 'a_valider', 1, 'le fondateur', 'test', 'cle-csc-' . Str::random(12));
    DB::table('envoi_campagnes')->where('id', $id)->update(['statut' => 'programmee', 'version' => 3]);
    DB::table('envoi_campagnes_journal')->insert(['workspace_id' => $t->ws, 'campagne_id' => $id, 'transition' => 'a_valider>programmee', 'auteur' => 'le fondateur',
        'motif' => 'test', 'cle_idempotence' => 'cle-j-' . Str::random(12), 'cree_le' => DB::raw("now() - interval '10 minutes'")]);

    return $id;
}

/** Lance le calcul du segment ; $file = 'null' : personne ne prend les tâches. Rend l'identifiant du lot. */
function cscCalculer(string $file = 'null'): string
{
    config(["queue.connections.zz_{$file}" => ['driver' => $file], 'queue.default' => "zz_{$file}"]);
    app(AudienceBuilderService::class)->refresh(test()->segment->fresh());

    $lot = (string) DB::table('job_batches')->where('name', 'audience-refresh-' . test()->segment->id)->orderByDesc('id')->value('id');
    // Gardée comme par un worker qui a déjà lu le lot : « Mettre à jour » la retire de la base.
    test()->fins[$lot] = app(BatchRepository::class)->find($lot)?->options['finally'][0] ?? null;

    return $lot;
}

/** Le morceau de rang N : la plage de la N-ième fiche. */
function cscMorceau(string $lot, int $rang): RefreshAudienceChunkJob
{
    $fiches = DB::table('contacts')->whereIn('id', test()->contacts)->orderBy('company_id')->pluck('company_id')->all();

    return (new RefreshAudienceChunkJob((int) test()->segment->id, $fiches[$rang], $fiches[$rang + 1] ?? null, AudienceBuilderService::empreinte(test()->segment->fresh())))->pourEspace(test()->ws)->withBatchId($lot);
}

/** Un worker : joue ces tâches du lot. */
function cscTaches(string $lot, int ...$rangs): void
{
    foreach ($rangs as $rang) {
        cscMorceau($lot, $rang)->handle(app(AudienceBuilderService::class));
    }
}

/** La fin du lot, avec ou sans morceau en échec. */
function cscFin(string $lot, int $echecs = 0): void
{
    DB::table('job_batches')->where('id', $lot)->update(['pending_jobs' => $echecs, 'failed_jobs' => $echecs, 'finished_at' => $echecs > 0 ? null : time()]);
    (test()->fins[$lot])(app(BatchRepository::class)->find($lot));
}

/** Le passage de chaque minute, sous le rôle applicatif. */
function cscMinute(): string
{
    EnvoiCampagnesMaterialiser::$horloge = static fn (): DateTimeImmutable => new DateTimeImmutable('2026-11-16 10:00', new DateTimeZone('Europe/Paris'));
    MaterialisationCampagne::$niveauTolere = DB::transactionLevel();
    DB::statement('SET LOCAL ROLE "' . config('database.connections.pgsql_app.username') . '"');
    try {
        Artisan::call(EnvoiCampagnesMaterialiser::SIGNATURE_PLANIFIEE);

        return Artisan::output();
    } finally {
        DB::statement('RESET ROLE');
    }
}

/** @return list<int> contacts inscrits, doublons compris */
function cscInscrits(): array
{
    return DB::table('envoi_inscriptions')->where('workspace_id', test()->ws)->orderBy('contact_id')->pluck('contact_id')->map(intval(...))->all();
}

function cscEtat(string $campagne): ?string
{
    return DB::table('envoi_campagnes_materialisations')->where('campagne_id', $campagne)->value('etat');
}

/** @return array{code: string, message: string}|null la raison dite par la liste et par la fiche */
function cscRaison(string $campagne): ?array
{
    $fiche = (new LectureCampagnes)->fiche(test()->ws, $campagne)['campagne'];
    expect(collect((new LectureCampagnes)->liste(test()->ws, null, null, 1, 100)['data'])->firstWhere('id', $campagne)['blocage'])->toBe($fiche['blocage'])
        ->and(ContratOpenApiEnvoi::ecarts('campagnes.yaml', 'CampagneSuivi', $fiche))->toBe([]);

    return $fiche['blocage'];
}

test('grand segment en cours de calcul (vide, puis partiel) : la campagne attend, le dit, puis reprend seule', function () {
    $id = cscCampagne();
    $lot = cscCalculer();
    cscMinute();
    expect(cscEtat($id))->toBe('en_cours')->and(cscInscrits())->toBe([]);

    cscTaches($lot, 0, 1);
    cscMinute();
    expect(cscEtat($id))->toBe('en_cours')->and(cscInscrits())->toBe([])
        ->and(cscRaison($id))->toBe(['code' => 'segment_incomplet', 'message' => SuiviCalcul::EN_COURS . RaisonBlocage::REPRISE_SEULE]);

    cscTaches($lot, 2, 3);
    cscFin($lot);
    cscMinute();
    expect(cscEtat($id))->toBe('terminee')->and(cscInscrits())->toBe($this->contacts)->and(cscRaison($id)['code'] ?? null)->not->toBe('segment_incomplet');
});

test('calcul qui démarre PENDANT la matérialisation : elle s\'arrête, puis finit sans doublon ni personne opposée', function () {
    cscCalculer('sync');
    $id = cscCampagne();
    $this->app->when(MaterialisationCampagne::class)->needs('$tailleLot')->give(1);
    $this->app->when(MaterialisationCampagne::class)->needs('$lotsParAppel')->give(1);
    cscMinute();
    expect(cscInscrits())->toBe([$this->contacts[0]]);
    // Cette personne a fini sa séquence : seule l'unicité (séquence, contact) de la base la protège encore.
    DB::table('envoi_inscriptions')->where('contact_id', $this->contacts[0])->update(['statut' => 'terminee']);

    $lot = cscCalculer();
    cscTaches($lot, 0);
    cscMinute();
    expect(cscInscrits())->toBe([$this->contacts[0]])->and(cscEtat($id))->toBe('en_cours');

    ListeSuppression::inscrire('prenom.nom3@societe3.example.test', ListeSuppression::PLAINTE, 'test');
    cscTaches($lot, 1, 2, 3);
    cscFin($lot);
    foreach (range(1, 6) as $_) {
        cscMinute();
    }
    expect(cscEtat($id))->toBe('terminee')->and(cscInscrits())->toBe([$this->contacts[0], $this->contacts[1], $this->contacts[3]]);
});

test('morceau en échec : le segment n\'est pas daté comme complet, la campagne attend et le geste la débloque', function () {
    $id = cscCampagne();
    $lot = cscCalculer();
    cscTaches($lot, 0, 1, 2);
    cscFin($lot, 1);
    cscMinute();

    expect($this->segment->fresh()->refreshed_at)->toBeNull()->and($this->segment->fresh()->member_count)->toBe(3)
        ->and(cscInscrits())->toBe([])->and(cscRaison($id)['message'])->toBe(SuiviCalcul::COUPE . RaisonBlocage::REPRISE_SEULE);

    cscCalculer('sync');
    cscMinute();
    expect(cscEtat($id))->toBe('terminee')->and(cscInscrits())->toBe($this->contacts);
});

test('calcul bloqué depuis plus de 3 h : dit clairement ; « Mettre à jour » annule l\'ancien, qui ne peut plus rien écrire ni dater', function () {
    $id = cscCampagne();
    $mort = cscCalculer();
    DB::table('job_batches')->where('id', $mort)->update(['created_at' => now()->subHours(4)->getTimestamp()]);
    cscMinute();
    expect(cscRaison($id)['message'])->toBe(SuiviCalcul::LONG . RaisonBlocage::REPRISE_SEULE);

    // Une tâche de l'ancien calcul a déjà lu ses fiches quand le nouveau démarre : elle ne doit plus rien insérer.
    $neuf = '';
    $lent = new class(function () use (&$neuf): void {
        $neuf = cscCalculer();
    }) extends AudienceBuilderService
    {
        public function __construct(private readonly Closure $pendant) {}

        public function lignesMembres(EmailAudience $audience, array $companyIds): array
        {
            $lignes = parent::lignesMembres($audience, $companyIds);
            ($this->pendant)();

            return $lignes;
        }
    };
    cscMorceau($mort, 0)->handle($lent);
    cscTaches($mort, 1, 2, 3);
    cscFin($mort);
    expect($this->segment->fresh()->refreshed_at)->toBeNull()->and(DB::table('audience_members')->count())->toBe(0)
        ->and(cscRaison($id)['message'])->toBe(SuiviCalcul::EN_COURS . RaisonBlocage::REPRISE_SEULE);

    cscTaches($neuf, 0, 1, 2, 3);
    cscFin($neuf);
    cscMinute();
    expect(cscEtat($id))->toBe('terminee')->and(cscInscrits())->toBe($this->contacts);
});

test('les campagnes qui attendent un segment ne prennent pas la place des autres', function () {
    cscCalculer();
    foreach (range(0, EnvoiCampagnesMaterialiser::CAMPAGNES_PAR_TOUR) as $_) {
        cscCampagne();
    }
    expect(cscMinute())->toContain('hors_borne=0')->toContain('a_reessayer=21')->toContain('erreurs=0');
});

test('assistant : pas de compte inventé, la cible est dite provisoire et les contrôles le disent', function () {
    $id = cscCampagne();
    $lot = cscCalculer();
    cscTaches($lot, 0);
    $assistant = app(AssistantCreation::class);
    $refus = null;
    try {
        $assistant->estimer($this->ws, ['type' => 'audience', 'reference' => (string) $this->segment->id], $id);
    } catch (ErreurCreation $e) {
        $refus = $e;
    }
    $lire = fn (): array => collect($assistant->cibles($this->ws, null, null, (string) $this->segment->id))->firstWhere('type', 'audience');
    $controle = fn (): array => collect($assistant->controles($this->ws, $assistant->lire($this->ws, $id))['controles'])->firstWhere('code', 'cible_non_vide');

    expect($refus?->statut)->toBe(409)->and($refus?->getMessage())->toBe(SuiviCalcul::EN_COURS)
        ->and($lire()['provisoire'] ?? null)->toBeTrue()->and(ContratOpenApiEnvoi::ecarts('creation.yaml', 'CibleProposee', $lire()))->toBe([])
        ->and($controle())->toMatchArray(['etat' => 'attention', 'detail' => SuiviCalcul::EN_COURS]);

    cscTaches($lot, 1, 2, 3);
    cscFin($lot);
    expect($lire()['provisoire'])->toBeFalse()->and($controle())->toMatchArray(['etat' => 'ok', 'detail' => null]);
});

test('vérification des sites d\'un segment incomplet : refus, le curseur ne bouge pas', function (string $commande, string $cle) {
    Http::fake();
    cscCalculer();
    CurseurTraitement::ecrire($this->ws, $cle = $cle::cleCurseur((int) $this->segment->id), 1);

    expect(Artisan::call($commande, ['--audience' => (string) $this->segment->id, '--forcer' => true]))->toBe(1)
        ->and(Artisan::output())->toContain(SuiviCalcul::EN_COURS)
        ->and(CurseurTraitement::lire($this->ws, $cle))->toBe(1);
})->with([['crm:entreprises:verifier-sites', VerificationSite::class], ['crm:entreprises:chercher-site-prouve', CandidatsSite::class]]);

test('segment chargé pendant un calcul, recalculé après sa fin : la date est vidée avec les membres, la campagne attend', function () {
    $id = cscCampagne();
    $lot = cscCalculer();
    $charge = $this->segment->fresh();   // la commande de nuit charge tous les segments d'un coup
    cscTaches($lot, 0, 1, 2, 3);
    cscFin($lot);
    expect($this->segment->fresh()->refreshed_at)->not->toBeNull();

    app(AudienceBuilderService::class)->refresh($charge);
    cscMinute();

    expect(DB::table('audience_members')->count())->toBe(0)->and($this->segment->fresh()->refreshed_at)->toBeNull()
        ->and(cscEtat($id))->toBe('en_cours');
});

test('lot déjà marqué fini, pas encore daté : le calcul relancé l\'annule, sa fin ne date pas le segment vidé', function () {
    $id = cscCampagne();
    $lot = cscCalculer();
    cscTaches($lot, 0, 1, 2, 3);
    $fini = time() - 60;
    DB::table('job_batches')->where('id', $lot)->update(['pending_jobs' => 0, 'finished_at' => $fini]);   // Laravel marque AVANT d'appeler `finally`
    cscCalculer();
    ($this->fins[$lot])(app(BatchRepository::class)->find($lot));
    cscMinute();

    expect($this->segment->fresh()->refreshed_at)->toBeNull()->and(cscEtat($id))->toBe('en_cours')
        ->and((int) DB::table('job_batches')->where('id', $lot)->value('finished_at'))->toBe($fini);
});

test('un segment incomplet n\'est dit que dans son espace', function () {
    cscCalculer();
    $id = (int) $this->segment->id;

    expect(array_keys(SuiviCalcul::incomplets($this->ws, [$id])))->toBe([$id])
        ->and(SuiviCalcul::incomplets(F::espace('zz-csc-autre'), [$id]))->toBe([]);
});

test('lot fini, date pas encore écrite : toujours « en cours », puis « pas complet » si la date ne vient pas', function () {
    $lot = cscCalculer();
    $phrase = fn (): array => array_values(SuiviCalcul::incomplets($this->ws, [(int) $this->segment->id]));
    DB::table('job_batches')->where('id', $lot)->update(['pending_jobs' => 0, 'finished_at' => time()]);
    expect($phrase())->toBe([SuiviCalcul::EN_COURS]);

    DB::table('job_batches')->where('id', $lot)->update(['finished_at' => time() - 600]);
    expect($phrase())->toBe([SuiviCalcul::COUPE]);
});

test('« Mettre à jour » écrit la fin du lot annulé : jamais pris pour une clôture ni pour un calcul en cours', function (bool $dejaFini) {
    $lot = cscCalculer();
    if ($dejaFini) {
        DB::table('job_batches')->where('id', $lot)->update(['pending_jobs' => 0, 'finished_at' => time()]);
    }
    $neuf = cscCalculer();
    DB::table('job_batches')->where('id', $neuf)->delete();   // l'instant entre le vidage et la création du lot
    $ligne = DB::table('job_batches')->where('id', $lot)->first();
    $segment = $this->segment->fresh();

    expect($ligne->cancelled_at)->not->toBeNull()->and((int) $ligne->finished_at)->toBeGreaterThan(time() - 60)
        ->and(SuiviCalcul::enCours([(int) $segment->id]))->toBe([])
        ->and(SuiviCalcul::pour([$segment])[$segment->id]['calcul_en_cours_depuis'])->toBeNull()
        ->and(array_values(SuiviCalcul::incomplets($this->ws, [(int) $segment->id])))->toBe([SuiviCalcul::COUPE]);
})->with(['lot vivant' => [false], 'lot déjà marqué fini' => [true]]);

test('au fil de l\'eau : segment incomplet après des premières inscriptions, « Lancer » est refusé ; segment complet, la règle du calendrier décide', function () {
    cscCalculer('sync');
    $id = cscCampagne();
    config(['envoi.plafond_jour' => 1]);
    $this->app->when(MaterialisationCampagne::class)->needs('$tailleLot')->give(1);
    $this->app->when(MaterialisationCampagne::class)->needs('$lotsParAppel')->give(2);
    cscMinute();
    expect(cscInscrits())->toHaveCount(2)->and(cscEtat($id))->toBe('en_cours');
    // Calendrier plein : les autres places du mois sont prises par une autre séquence.
    Carbon::setTestNow('2026-11-16 09:00:00');
    $autre = LienCampagneSequence::creerSequence(DB::connection(), $this->ws, null, 1);
    foreach (range(0, 40) as $j) {
        DB::table('envoi_inscriptions')->insert(['workspace_id' => $this->ws, 'sequence_id' => $autre, 'contact_id' => 900000 + $j, 'entreprise_id' => 900000 + $j, 'empreinte_adresse' => hash('sha256', "autre{$j}"),
            'prochaine_echeance' => now()->addDays($j)->setTime(12, 0), 'version_figee' => '{"fenetre":{"debut":9,"fin":17},"etapes":[]}']);
    }
    $lancer = function () use ($id): string {
        try {
            return app(GestesCampagne::class)->lancer($this->ws, $id, 'le fondateur', null)->statut;
        } catch (CampagneRefusee $e) {
            return (string) $e->codeErreur;
        }
    };
    $lot = cscCalculer();
    expect(cscRaison($id)['code'] ?? null)->toBe('segment_incomplet')->and($lancer())->toBe('materialisation_en_cours');
    cscTaches($lot, 0, 1, 2, 3);
    cscFin($lot);
    expect($lancer())->toBe('en_cours');
});
