<?php

/**
 * Reprise après restauration : état SAUVÉ, puis oppositions et envois, puis RETOUR à l'état sauvé (vrai retour en arrière PostgreSQL ; les
 * fichiers hors base, eux, restent), puis rattrapage. TOUT est joué deux fois : sous le propriétaire de la base et sous `axion_app`, soumis à la
 * RLS et aux droits, comme en production. Aucun réseau, aucun envoi réel, adresses en `example.test`.
 */

use App\Crm\FichesProtegees;
use App\Crm\NePasDemarcher\NePasDemarcher;
use App\Crm\Rgpd\MiseAEcart;
use App\Envoi\Chauffe\ResolveurEnMemoire;
use App\Envoi\Chauffe\ResolveurFournisseur;
use App\Envoi\Chauffe\ToutArreter;
use App\Envoi\Conformite\RegistreOppositionLinkedin;
use App\Envoi\Conformite\RegistreOppositionManuel;
use App\Envoi\Contrat\MessageAEnvoyer;
use App\Envoi\Contrat\ResultatInjection;
use App\Envoi\Contrat\ServeurEnvoi;
use App\Envoi\Depot\DepotSocle;
use App\Envoi\Depot\DepotSocleDb;
use App\Envoi\Desinscription\EnregistrerOpposition;
use App\Envoi\Desinscription\InscriptionsEnvoi;
use App\Envoi\Desinscription\JetonDesinscription;
use App\Envoi\Exceptions\EnvoiRefuse;
use App\Envoi\Exceptions\InjectionIncertaine;
use App\Envoi\Imap\LecteurBoiteMemoire;
use App\Envoi\Imap\MessageBrut;
use App\Envoi\Imap\RecepteurRetours;
use App\Envoi\Imap\RegistreMessagesEnvoyes;
use App\Envoi\Imap\ReleveImap;
use App\Envoi\Orchestration\EssaiABlanc;
use App\Envoi\Orchestration\PorteEnvoiReelle;
use App\Envoi\PasserelleLocale;
use App\Envoi\Reglages\DepotReglages;
use App\Envoi\Restauration\CaptureRefus;
use App\Envoi\Restauration\JournalHorsBase;
use App\Envoi\Restauration\TemoinBase;
use App\Envoi\Sequence\DepotSequences;
use App\Envoi\Sequence\Evenement;
use App\Envoi\Sequence\Inscriptions;
use App\Envoi\Sequence\LecteurFicheDb;
use App\Envoi\Sequence\SourceExpeditionDb;
use App\Envoi\Serveur\Contrat\EvenementSuivi;
use App\Envoi\Serveur\Contrat\LotSuivi;
use App\Envoi\Serveur\Contrat\TireurEvenements;
use App\Envoi\Simulateur\FauxServeurEnvoi;
use App\Models\RgpdRequest;
use App\Services\Dedup\DeduplicationService;
use App\Socle\Espace\FonctionsEspace;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Carbon\Carbon;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Monolog\Handler\AbstractProcessingHandler;
use Monolog\LogRecord;
use Tests\Support\AuteurRegistre;
use Tests\Support\BancCampagne;
use Tests\Support\DoublonsFixtures as F;
use Tests\Support\ServeurEspion;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const REST_SAUVEGARDE = '2026-02-02 03:00:00'; // un lundi, 3 h UTC
const REST_COMMANDE = 'envoi:restauration-rattraper';

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse(REST_SAUVEGARDE, 'UTC'));
    $this->dossier = sys_get_temp_dir() . '/axion-restauration-' . Str::random(12);
    config([
        'envoi.hors_base_dossier' => $this->dossier, 'envoi.reel_actif' => true, 'envoi.k1_actif' => true, 'envoi.smtp_tolere_transaction_englobante' => true, 'envoi.cle_desinscription' => str_repeat('k', 40), 'envoi.cle_empreinte' => str_repeat('e', 40),
        'envoi.desinscription_hote' => 'app', 'envoi.desinscription_hotes' => ['app' => 'https://app.example.test', 'api' => 'https://api.example.test'],
    ]);
    app()->forgetInstance(TemoinBase::class);
    $this->ws = AuteurRegistre::espace('zz-rest');
    FonctionsEspace::regler($this->ws, 'federations', true);
    (new DepotSocleDb)->eteindreTemoins($this->ws, 'test');
    WorkspaceContext::run($this->ws, function (): void {
        app(DepotReglages::class)->enregistrerIdentite($this->ws, [
            'raison_sociale' => 'ZZ Expediteur', 'forme' => 'SAS', 'adresse_postale' => '1 rue de l\'Exemple, 00000 Ville-Test',
            'signature' => 'Equipe ZZ', 'lien_rendez_vous' => null, 'bloc_information' => 'Source publique (article 14 du RGPD).',
        ], 'test');
        restDns($this->ws);
        $this->boite = (string) Str::uuid();
        DB::table('envoi_boites')->insert(['id' => $this->boite, 'workspace_id' => $this->ws, 'adresse' => 'contact@zz-rest.example.test', 'hote' => 'imap.example.test', 'port' => 587, 'identifiants_chiffres' => 'x']);
        $this->sequence = (string) Str::uuid();
        DB::table('envoi_sequences')->insert(['id' => $this->sequence, 'workspace_id' => $this->ws, 'nom' => 'Séquence test', 'fenetre_debut' => 9, 'fenetre_fin' => 17]);
        foreach ([1 => 0, 2 => 2] as $rang => $delai) {
            DB::table('envoi_sequence_etapes')->insert(['workspace_id' => $this->ws, 'sequence_id' => $this->sequence, 'rang' => $rang, 'delai_jours_ouvres' => $delai, 'sujet' => "Sujet {$rang}", 'corps' => "Corps {$rang}"]);
        }
    });
    $this->serveur = new FauxServeurEnvoi(true, DB::transactionLevel() + 1); // la simulation se joue dans un point de sauvegarde
    $this->lecteur = new LecteurBoiteMemoire;
    $this->lecteur->definirUidValidity($this->boite, 1);
    app()->bind(ReleveImap::class, fn () => new ReleveImap($this->lecteur, app(RegistreMessagesEnvoyes::class), app(RecepteurRetours::class)));
    app()->instance(ResolveurFournisseur::class, new ResolveurEnMemoire);
    Artisan::call(REST_COMMANDE, ['--premiere-pose' => true, '--auteur' => 'test']);
    if ($this->providedData()[0] === 'axion_app') {
        DB::unprepared('SET LOCAL ROLE axion_app');
    }
})->with(['proprietaire', 'axion_app']);

afterEach(function () {
    Carbon::setTestNow();
    array_map(unlink(...), glob($this->dossier . '/*') ?: []);
    @rmdir($this->dossier);
});

/** Préparatifs que l'application ne fait pas elle-même (contrôles DNS du jour, fiches fictives) : sous le propriétaire, puis retour au rôle joué. */
function restPreparer(Closure $f): mixed
{
    $role = DB::selectOne('SELECT current_user AS u')->u;
    DB::unprepared('RESET ROLE');
    $r = $f();
    DB::unprepared("SET LOCAL ROLE \"{$role}\"");

    return $r;
}

function restDns(string $ws): void
{
    DB::table('envoi_domaines')->updateOrInsert(['workspace_id' => $ws, 'nom' => 'zz-rest.example.test'], ['achete_le' => '2025-01-01', 'flux' => 'prospection', 'adaptateur' => 'faux',
        'dmarc_verifie_le' => now()->format('c'), 'spf_verifie_le' => now()->format('c'), 'dkim_verifie_le' => now()->format('c')]);
}

/** @return string identifiant de l'inscription, échue à l'heure courante */
function restInscrire(object $t, string $adresse): string
{
    return restPreparer(fn (): string => WorkspaceContext::run($t->ws, function () use ($t, $adresse): string {
        $avant = now()->subDays(3)->format('c');
        $e = F::fiche($t->ws, 'ZZ ' . Str::random(6), ['country_code' => 'FR', 'first_info_at' => $avant]);
        F::lier($t->ws, $e, F::tag($t->ws, FichesProtegees::TAG_FEDERATIONS));
        $contact = (int) DB::table('contacts')->insertGetId(['workspace_id' => $t->ws, 'company_id' => $e, 'last_name' => 'Fictif', 'email' => $adresse, 'email_status' => 'valid', 'created_at' => $avant, 'first_info_at' => $avant]);
        DB::table('envoi_verdicts_adresse')->insert(['workspace_id' => $t->ws, 'empreinte_adresse' => ListeSuppression::empreinte($adresse), 'verdict' => 'valide', 'verifie_le' => $avant, 'source' => 'test']);

        return (new Inscriptions(new LecteurFicheDb))->inscrire($t->ws, $t->sequence, $contact, now()->toDateTimeImmutable());
    }));
}

/** Un cycle réel : séquenceur -> passerelle (porte de production) -> faux serveur. */
function restCycle(object $t, string $instant): void
{
    Carbon::setTestNow(Carbon::parse($instant, 'UTC'));
    WorkspaceContext::run($t->ws, function () use ($t): void {
        restPreparer(fn () => restDns($t->ws));
        $passerelle = new PasserelleLocale($t->serveur, new DepotSocleDb, fn (): bool => app(PorteEnvoiReelle::class)->ouverte(), 100, null, '', 100, fn (): ?string => WorkspaceContext::current());
        app(SourceExpeditionDb::class)->sequenceurPour($t->ws, $passerelle, new LecteurFicheDb, 'prospection')->executer($t->ws, now()->toDateTimeImmutable());
    });
}

/** Joue $entre après la sauvegarde, puis rend la base à l'état sauvé. Son identité change (vraie détection : test « tables recréées »). */
function restRestaurer(object $t, Closure $entre): void
{
    DB::beginTransaction();
    $entre();
    DB::rollBack();
    WorkspaceContext::clear();
    $f = $t->dossier . '/' . TemoinBase::FICHIER;
    is_file($f) && file_put_contents($f, json_encode(['identite' => 'base-d-avant'] + json_decode((string) file_get_contents($f), true)));
}

/** @return array{int, string} */
function restRattraper(array $options = []): array
{
    $code = Artisan::call(REST_COMMANDE, $options + ['--sauvegarde-le' => REST_SAUVEGARDE, '--auteur' => 'test', '--reste-verifie' => true]);

    return [$code, Artisan::output()];
}

/** Gestes humains après le rattrapage : sortir du mode témoins, lever « Tout arrêter », puis relever la séquence. */
function restReprendre(object $t): void
{
    app(DepotSocle::class)->eteindreTemoins($t->ws, 'test');
    app(DepotSocle::class)->leverToutArreter($t->ws, 'test');
    app(DepotSequences::class)->geste($t->ws, $t->sequence, 'reprise', 'test');
}

function restOuverte(): bool
{
    return app(PorteEnvoiReelle::class)->ouverte();
}

function restMessage(object $t, string $ins, int $rang = 1): ?stdClass
{
    return WorkspaceContext::run($t->ws, fn () => DB::table('envoi_messages')->where('inscription_id', $ins)->where('etape', $rang)->first());
}

function restSource(object $t, Closure $tirer): void
{
    restPreparer(fn () => WorkspaceContext::run($t->ws, fn () => DB::table('envoi_serveurs')->insert(['workspace_id' => $t->ws, 'source' => 'srv1', 'url_base' => 'https://zz.invalid', 'epoque_passerelle' => '0123456789abcdef'])));
    app()->instance(TireurEvenements::class, new class($tirer) implements TireurEvenements
    {
        public function __construct(private readonly Closure $f) {}

        public function tirer(string $workspaceId, string $source, ?string $curseur, int $limite, DateTimeImmutable $depuis, bool $reprise = false): LotSuivi
        {
            return ($this->f)($curseur);
        }
    });
}

test('simulation complète : aucun message renvoyé, le lien, le STOP par courriel, le rebond et l\'opposition du CRM sont repris, puis la suite repart', function () {
    [$a, $b, $c, $d] = array_map(fn (string $n) => restInscrire($this, "{$n}@client.example.test"), ['lien', 'stop', 'rebond', 'normal']);
    $rebond = null;
    restSource($this, function (?string $curseur) use (&$rebond): LotSuivi {
        return new LotSuivi($curseur === null && $rebond !== null ? [new EvenementSuivi('e:1', 1, 'rebond_dur', $rebond)] : [], '1', '0123456789abcdef');
    });
    restRestaurer($this, function () use ($a, $b, $c, &$rebond): void {
        restCycle($this, '2026-02-02 09:00:00');
        expect($this->serveur->appels)->toBe(4)->and(restMessage($this, $a)->statut)->toBe('envoye');
        $rebond = restMessage($this, $c)->id_injection;
        $ref = InscriptionsEnvoi::creer($this->ws, 'lien@client.example.test'); // lien né APRÈS la sauvegarde : perdu avec elle
        app(EnregistrerOpposition::class)->executer($this->ws, $ref, EnregistrerOpposition::CANAL_ONE_CLICK);
        app(DeduplicationService::class)->addOptOut('crm@client.example.test', '06 00 00 00 00', 'zz-ecran');
        $this->lecteur->deposer($this->boite, new MessageBrut(1, 'r1@mx.example.test', restMessage($this, $b)->message_id, [], 'stop@client.example.test', now()->toDateTimeImmutable(), 'Re: Sujet 1', 'STOP', [], null, null, null));
    });
    expect(restMessage($this, $a))->toBeNull()->and(DB::table('opt_out')->count())->toBe(0);

    // Fermé tout seul, sans aucune déclaration : rien ne repart.
    expect(restOuverte())->toBeFalse();
    restCycle($this, '2026-02-02 12:00:00');
    expect($this->serveur->appels)->toBe(4);

    [$code, $sortie] = restRattraper();
    expect($code)->toBe(0, $sortie)->and($sortie)->not->toContain('@')->and(restOuverte())->toBeTrue()
        ->and(app(DepotSocle::class)->toutArreter($this->ws))->toBeTrue() // l'arrêt général reste à lever par un humain
        ->and(restMessage($this, $a)->statut)->toBe('envoye') // inscription close : le séquenceur n'y reviendra pas, le message est conclu
        ->and($sortie)->toContain('4 message(s) déjà parti(s)')->toContain('0 STOP sans message retrouvé'); // le STOP a retrouvé SON message
    foreach (['lien', 'stop', 'crm'] as $n) {
        expect(DB::table('opt_out')->where('email_hash', ListeSuppression::empreinte("{$n}@client.example.test"))->exists())->toBeTrue($n);
    }
    expect(ListeSuppression::estSupprimee('rebond@client.example.test'))->toBeTrue()
        ->and(DB::table('opt_out')->where('phone', '0600000000')->exists())->toBeTrue();

    restReprendre($this);
    restCycle($this, '2026-02-03 13:00:00');
    expect($this->serveur->appels)->toBe(4) // déjà partis : conclus sans rappeler le serveur
        ->and(restMessage($this, $d)->statut)->toBe('envoye');
    restCycle($this, '2026-02-06 13:00:00');
    expect($this->serveur->appels)->toBe(5) // seule la relance de la personne sans opposition
        ->and(restMessage($this, $d, 2)->statut)->toBe('envoye')->and(restMessage($this, $a, 2))->toBeNull()
        ->and(restMessage($this, $b, 2))->toBeNull()->and(restMessage($this, $c, 2))->toBeNull();
});

test('rejouable : une boîte en panne laisse l\'envoi fermé et le code en échec, la relance termine sans rien doubler', function () {
    $ins = restInscrire($this, 'normal@client.example.test');
    restRestaurer($this, fn () => restCycle($this, '2026-02-02 09:00:00'));
    $this->lecteur->mettreEnPanne($this->boite);

    [$code, $sortie] = restRattraper();
    expect($code)->toBe(1)->and($sortie)->toContain('TROU')->toContain('boîte')->and(restOuverte())->toBeFalse();

    $this->lecteur->retablir($this->boite);
    $compte = fn (): array => WorkspaceContext::run($this->ws, fn (): array => array_map(fn (string $t): int => DB::table($t)->where('workspace_id', $this->ws)->count(), ['envoi_messages', 'envoi_departs', 'envoi_registre_envois', 'envoi_messages_envoyes', 'envoi_injections_locales']));
    $avant = $compte();
    expect(restRattraper()[0])->toBe(0)->and(restOuverte())->toBeTrue()->and($compte())->toBe($avant)->and($avant)->toBe([1, 1, 1, 1, 1])
        ->and(restRattraper()[0])->toBe(0)->and($compte())->toBe($avant)->and(restMessage($this, $ins)->statut)->toBe('reserve');
});

test('message refusé pour de bon par le serveur : il n\'est pas tenu pour parti ; issue inconnue : il l\'est', function () {
    $ins = restInscrire($this, 'normal@client.example.test');
    $journal = app(JournalHorsBase::class);
    restRestaurer($this, function () use ($journal): void {
        config(['envoi.reel_actif' => false]); // refus certain, noté
        restCycle($this, '2026-02-02 09:00:00');
        config(['envoi.reel_actif' => true]);
        $types = [];
        $journal->lire(function (string $type) use (&$types): void {
            $types[] = $type;
        });
        expect($types)->toContain('depart', 'refus')->and($this->serveur->appels)->toBe(0);
    });
    expect(restRattraper()[0])->toBe(0)->and(restMessage($this, $ins))->toBeNull();
    restReprendre($this);
    restCycle($this, '2026-02-03 09:00:00');
    expect($this->serveur->appels)->toBe(1);
});

test('journal hors base perdu : l\'envoi reste fermé ; écarter les personnes touchées le rouvre sans jamais leur écrire', function () {
    $parti = restInscrire($this, 'touchee@client.example.test');
    restRestaurer($this, fn () => restCycle($this, '2026-02-02 09:00:00'));
    unlink($this->dossier . '/' . JournalHorsBase::FICHIER);

    [$code, $sortie] = restRattraper();
    expect($code)->toBe(1)->and($sortie)->toContain('journal hors base')->and(restOuverte())->toBeFalse();

    app(JournalHorsBase::class)->noter('pose'); // un journal recommencé après la sauvegarde ne comble rien
    [$code, $sortie] = restRattraper();
    expect($code)->toBe(1)->and($sortie)->toContain('commencé après la sauvegarde')->and(restOuverte())->toBeFalse();

    [$code, $sortie] = restRattraper(['--ecarter-personnes-touchees' => true, '--reprise-le' => now()->format('c')]);
    expect($code)->toBe(0, $sortie)->and($sortie)->toContain('1 personne(s) mise(s) à l’écart')->and(restOuverte())->toBeTrue();
    restReprendre($this);
    restCycle($this, '2026-02-03 09:00:00');
    expect($this->serveur->appels)->toBe(1)->and(WorkspaceContext::run($this->ws, fn () => DB::table('envoi_inscriptions')->where('id', $parti)->value('statut')))->toBe('arretee');
});

test('STOP sans message retrouvé : l\'expéditeur est opposé ; réponse hostile non rattachée : trou, l\'envoi reste fermé', function () {
    $depot = fn (int $uid, string $de, string $texte) => $this->lecteur->deposer($this->boite, new MessageBrut($uid, "r{$uid}@mx.example.test", null, [], $de, now()->toDateTimeImmutable(), 'Bonjour', $texte, [], null, null, null));
    restRestaurer($this, fn () => $depot(1, 'inconnu@client.example.test', 'STOP'));
    expect(restRattraper()[0])->toBe(0)->and(DB::table('opt_out')->where('email_hash', ListeSuppression::empreinte('inconnu@client.example.test'))->exists())->toBeTrue();

    $depot(2, 'fache@client.example.test', 'Je porte plainte, c’est du harcèlement et du spam.');
    [$code, $sortie] = restRattraper();
    expect($code)->toBe(1)->and($sortie)->toContain('hostile')->and(restOuverte())->toBeFalse();
});

test('événements du serveur perdus : trou, et il le reste à la relance', function () {
    restSource($this, fn (?string $curseur): LotSuivi => new LotSuivi($curseur === null ? [new EvenementSuivi('e:5', 5, 'livre', '')] : [], '5', '0123456789abcdef'));
    restRestaurer($this, fn () => null);
    foreach ([1, 2] as $passage) {
        [$code, $sortie] = restRattraper();
        expect($code)->toBe(1, "passage {$passage}")->and($sortie)->toContain('événements')->and(restOuverte())->toBeFalse();
    }
});

test('serveur d\'envoi illisible : trou', function () {
    restSource($this, fn () => throw new RuntimeException('réseau'));
    restRestaurer($this, fn () => null);
    [$code, $sortie] = restRattraper();
    expect($code)->toBe(1)->and($sortie)->toContain('serveur d’envoi srv1')->and(restOuverte())->toBeFalse();
});

test('au doute, fermé : témoin absent, illisible, d\'une autre base ou base muette', function () {
    $fichier = $this->dossier . '/' . TemoinBase::FICHIER;
    expect(restOuverte())->toBeTrue();
    $bon = (string) file_get_contents($fichier);
    foreach (['{', '{}', '[]', str_replace('sain', 'autre', $bon)] as $contenu) {
        file_put_contents($fichier, $contenu);
        expect(restOuverte())->toBeFalse($contenu);
    }
    unlink($fichier);
    expect(restOuverte())->toBeFalse()
        ->and((new TemoinBase($this->dossier, fn () => throw new RuntimeException))->ferme())->not->toBeNull();
    file_put_contents($fichier, $bon);
    expect(restOuverte())->toBeTrue()
        ->and((new TemoinBase($this->dossier, fn (): string => 'autre'))->ferme())->toBe('base_changee');
    config(['envoi.reel_actif' => false]);
    expect(restOuverte())->toBeFalse();
});

test('déclarer ferme l\'envoi, base restaurée ou non, et arme l\'arrêt général ; date future, absente ou auteur absent : refus', function () {
    expect(Artisan::call('envoi:restauration-declarer', ['--sauvegarde-le' => '2099-02-01', '--auteur' => 'test']))->toBe(1)
        ->and(Artisan::call('envoi:restauration-declarer', ['--auteur' => 'test']))->toBe(1)
        ->and(Artisan::call('envoi:restauration-declarer', ['--sauvegarde-le' => REST_SAUVEGARDE]))->toBe(1)
        ->and(restOuverte())->toBeTrue();
    expect(Artisan::call('envoi:restauration-declarer', ['--sauvegarde-le' => REST_SAUVEGARDE, '--auteur' => 'test']))->toBe(0)
        ->and(restOuverte())->toBeFalse()->and(app(DepotSocle::class)->toutArreter($this->ws))->toBeTrue();
    // La date déclarée suffit au rattrapage.
    expect(Artisan::call(REST_COMMANDE, ['--auteur' => 'test', '--reste-verifie' => true]))->toBe(0)->and(restOuverte())->toBeTrue();
});

test('première pose : un refus au journal ne l\'empêche pas ; un témoin, un départ ou une base qui a envoyé, si', function () {
    $pose = fn (): int => Artisan::call(REST_COMMANDE, ['--premiere-pose' => true, '--auteur' => 'test']);
    $temoin = $this->dossier . '/' . TemoinBase::FICHIER;
    $journal = $this->dossier . '/' . JournalHorsBase::FICHIER;
    unlink($journal);
    expect($pose())->toBe(1); // le témoin seul suffit à refuser

    unlink($temoin);
    app(DeduplicationService::class)->addOptOut('avant@client.example.test', null, 'zz'); // déployé, envoi éteint, un refus reçu
    expect(is_file($journal))->toBeTrue()->and($pose())->toBe(0)->and(restOuverte())->toBeTrue();

    unlink($temoin);
    app(JournalHorsBase::class)->noter('depart', ['tentative' => 't']);
    expect($pose())->toBe(1)->and(Artisan::output())->toContain('alors que rien n’a été restauré')->and(restOuverte())->toBeFalse();
    unlink($journal);
    (new DepotSocleDb)->reserverInjection($this->ws, now()->toDateTimeImmutable(), 'seq-x', now()->toDateTimeImmutable());
    expect($pose())->toBe(1)->and(restOuverte())->toBeFalse();
});

test('faux blocage : témoin perdu, base jamais restaurée, le rattrapage à la date du moment rouvre', function () {
    restInscrire($this, 'normal@client.example.test');
    restCycle($this, '2026-02-02 09:00:00');
    unlink($this->dossier . '/' . TemoinBase::FICHIER);
    expect(restOuverte())->toBeFalse();
    [$code, $sortie] = restRattraper(['--sauvegarde-le' => now()->format('c')]);
    expect($code)->toBe(0, $sortie)->and(restOuverte())->toBeTrue();
});

test('le journal est chiffré, compte les lignes illisibles, et une ligne coupée n\'abîme pas la suivante', function () {
    $journal = app(JournalHorsBase::class);
    app(DeduplicationService::class)->addOptOut('clair@client.example.test', '06 11 11 11 11', 'zz');
    $f = $this->dossier . '/' . JournalHorsBase::FICHIER;
    expect((string) file_get_contents($f))->not->toContain('0611111111')->not->toContain(ListeSuppression::empreinte('clair@client.example.test'))
        ->and(fileperms($f) & 0777)->toBe(0600);
    file_put_contents($f, 'coup', FILE_APPEND);
    $journal->noter('refus', ['tentative' => 'apres']);
    $lues = [];
    $illisibles = $journal->lire(function (string $type, array $d) use (&$lues): void {
        $lues[] = $d['tentative'] ?? null;
    });
    expect($illisibles)->toBe(1)->and($lues)->toContain('apres');
    restRestaurer($this, fn () => null);
    expect(restRattraper()[0])->toBe(1); // une ligne illisible est un trou
});

test('journal impossible à écrire : le message ne part pas, l\'opposition est quand même enregistrée et signalée', function () {
    restInscrire($this, 'normal@client.example.test');
    file_put_contents($this->dossier . '-bloque', '');
    app()->instance(JournalHorsBase::class, new JournalHorsBase($this->dossier . '-bloque'));
    Log::spy();
    try {
        restCycle($this, '2026-02-02 09:00:00');
        app(DeduplicationService::class)->addOptOut('x@client.example.test', null, 'zz');
    } finally {
        unlink($this->dossier . '-bloque');
    }
    expect($this->serveur->appels)->toBe(0)->and(DB::table('opt_out')->count())->toBe(2);
    Log::shouldHaveReceived('critical')->withArgs(fn (string $m): bool => str_contains($m, 'journal hors base'));
});

test('verrou du journal tenu par un processus figé : rien ne part, le cycle s\'arrête au premier, le refus reçu devient un trou ; libéré, tout part', function () {
    $ids = array_map(fn (string $n) => restInscrire($this, "{$n}@client.example.test"), ['un', 'deux', 'trois']);
    config(['envoi.journal_verrou_secondes' => 1]);
    $fige = proc_open([PHP_BINARY, base_path('tests/Support/verrou-journal.php'), 'tenir', $this->dossier], [], $tubes, base_path(), array_merge(getenv(), ['APP_ENV' => 'testing']));
    try {
        for ($i = 0; $i < 1000 && ! file_exists($this->dossier . '/tenu'); $i++) {
            usleep(10_000);
            clearstatcache();
        }
        $debut = hrtime(true);
        restCycle($this, '2026-02-02 09:00:00');
        expect($this->serveur->appels)->toBe(0)->and((hrtime(true) - $debut) / 1e9)->toBeGreaterThanOrEqual(1.0)->toBeLessThan(4.0); // une seule inscription tentée (deux écritures), pas trois
        $erreurs = WorkspaceContext::run($this->ws, fn () => DB::table('envoi_inscriptions')->whereIn('id', $ids)->where('statut', 'active')->orderBy('id')->pluck('derniere_erreur')->filter()->all());
        expect($erreurs)->toHaveCount(1)->and(implode($erreurs))->toContain('JournalOccupe');
        app(DeduplicationService::class)->addOptOut('refus@client.example.test', null, 'zz');
        expect(DB::table('opt_out')->count())->toBe(2)->and(is_file($this->dossier . '/' . JournalHorsBase::MARQUE))->toBeTrue(); // un refus n'est jamais bloqué, ni oublié en silence
    } finally {
        proc_terminate($fige, 9);
        proc_close($fige);
    }
    foreach (['10:00:00', '12:30:00', '14:00:00'] as $heure) {
        restCycle($this, "2026-02-02 {$heure}");
    }
    expect($this->serveur->appels)->toBe(3);
    restRestaurer($this, fn () => null);
    [$code, $sortie] = restRattraper();
    expect($code)->toBe(1)->and($sortie)->toContain('ne sont pas au journal');
});

test('tables recréées par une vraie restauration : l\'identité change ; elle porte celle du serveur PostgreSQL', function () {
    expect((new TemoinBase($this->dossier))->ferme())->toBeNull();
    $serveur = DB::selectOne('SELECT system_identifier::text AS i FROM pg_control_system()')->i;
    expect(json_decode((string) file_get_contents($this->dossier . '/' . TemoinBase::FICHIER), true)['identite'])->toStartWith($serveur . ':');
    DB::unprepared('RESET ROLE; ALTER TABLE envoi_journal_commandes RENAME TO zz_avant; CREATE TABLE envoi_journal_commandes (LIKE zz_avant INCLUDING ALL)');
    expect((new TemoinBase($this->dossier))->ferme())->toBe('base_changee');
});

test('fermé, la relève et le tirage planifiés attendent : un retour lu trop tôt perdrait son message d\'origine, donc son effet', function () {
    config(['envoi.releve_actif' => true, 'envoi.fourre_tout.espace' => $this->ws, 'envoi.fourre_tout.boites' => ['zz-rest.example.test' => $this->boite]]);
    $tirages = 0;
    restSource($this, function () use (&$tirages): LotSuivi {
        $tirages++;

        return new LotSuivi([], null, '0123456789abcdef');
    });
    $this->lecteur->deposer($this->boite, new MessageBrut(1, 'r1@mx.example.test', null, [], 'a@client.example.test', now()->subHour()->toDateTimeImmutable(), 'Bonjour', 'Merci.', [], null, null, null));
    $lus = fn (): int => WorkspaceContext::run($this->ws, fn (): int => DB::table('envoi_evenements')->count());
    app(TemoinBase::class)->declarer(now()->toDateTimeImmutable(), 'test');
    foreach (['envoi:releve-imap', 'envoi:releve-fourre-tout', 'envoi:tirer-evenements'] as $commande) {
        expect(Artisan::call($commande))->toBe(0)->and(Artisan::output())->toContain('en attente');
        expect($lus())->toBe(0)->and($tirages)->toBe(0);
    }
    app(TemoinBase::class)->constater('test');
    Artisan::call('envoi:tirer-evenements');
    Artisan::call('envoi:releve-imap');
    expect($lus())->toBe(1)->and($tirages)->toBe(1);
});

test('inscription née après la sauvegarde : elle est perdue, mais le même message ne repart pas vers la même personne', function () {
    restRestaurer($this, function (): void {
        restInscrire($this, 'nouvelle@client.example.test');
        restCycle($this, '2026-02-02 09:00:00');
    });
    [$code, $sortie] = restRattraper();
    expect($code)->toBe(0, $sortie)->and($sortie)->toContain('1 dont inscription née après la sauvegarde');
    restReprendre($this);
    Carbon::setTestNow(Carbon::parse('2026-02-03 09:00:00', 'UTC'));
    $ins = restInscrire($this, 'nouvelle@client.example.test'); // campagne recréée
    restCycle($this, '2026-02-03 13:00:00');
    expect($this->serveur->appels)->toBe(1)
        ->and(WorkspaceContext::run($this->ws, fn () => DB::table('envoi_inscriptions')->where('id', $ins)->value('motif_arret')))->toBe('garde:deja_recu');
});

test('départ impossible à reprendre : trou, les boîtes ne sont pas lues sans lui ; le trou accepté écarte cette personne', function () {
    $empreinte = ListeSuppression::empreinte('perdue@client.example.test');
    app(JournalHorsBase::class)->noter('depart', ['tentative' => 't', 'ws' => $this->ws, 'cle' => 'seq-x-1', 'rang' => 1, 'empreinte' => $empreinte, 'inscription' => [], 'injection' => null, 'message' => null, 'depart' => null]);
    restRestaurer($this, fn () => null);
    [$code, $sortie] = restRattraper();
    expect($code)->toBe(1)->and($sortie)->toContain('1 message(s) parti(s) non repris')->toContain('0 boîte(s) relue(s)')->and($sortie)->not->toContain($empreinte);
    expect(restRattraper(['--ecarter-personnes-touchees' => true, '--reprise-le' => now()->format('c')])[0])->toBe(0)->and(ListeSuppression::estSupprimee('perdue@client.example.test'))->toBeTrue();
});

test('toutes les voies d\'opposition sont reprises, et un lien né après la sauvegarde reste utilisable', function () {
    $ref = null;
    restRestaurer($this, function () use (&$ref): void {
        $ref = InscriptionsEnvoi::creer($this->ws, 'plus-tard@client.example.test');
        WorkspaceContext::run($this->ws, function (): void {
            (new RegistreOppositionManuel)->inscrire($this->ws, 'domaine', 'refus.example.test', 'demande reçue', 'test');
        });
        // Écriture par lot, comme l'import d'un fichier d'oppositions.
        DB::table('opt_out')->insert(array_map(fn (string $n): array => ['email_hash' => ListeSuppression::empreinte("{$n}@client.example.test"), 'scope' => 'business', 'source' => 'registre_manuel', 'created_at' => now()], ['l1', 'l2']));
        ListeSuppression::inscrire('rebond@client.example.test', ListeSuppression::REBOND_DUR, 'zz');
    });
    expect(InscriptionsEnvoi::existe($this->ws, $ref))->toBeFalse()->and(restRattraper()[0])->toBe(0);
    expect(ListeSuppression::estSupprimee('rebond@client.example.test'))->toBeTrue()
        ->and(DB::table('opt_out')->whereIn('email_hash', array_map(ListeSuppression::empreinte(...), ['l1@client.example.test', 'l2@client.example.test']))->count())->toBe(2)
        ->and(WorkspaceContext::run($this->ws, fn (): bool => RegistreOppositionManuel::refuse($this->ws, 'x@refus.example.test', null)))->toBeTrue()
        ->and(app(EnregistrerOpposition::class)->executer($this->ws, $ref, EnregistrerOpposition::CANAL_PAGE))->toBeTrue()
        ->and(DB::table('opt_out')->where('email_hash', ListeSuppression::empreinte('plus-tard@client.example.test'))->exists())->toBeTrue();
    $avant = [DB::table('opt_out')->count(), DB::table('email_suppressions')->sum('occurrences')];
    restRattraper();
    expect([DB::table('opt_out')->count(), DB::table('email_suppressions')->sum('occurrences')])->toBe($avant);
});

test('refus écrit sous une forme inconnue : alerte et trou', function (string $role, string $sql) {
    Log::spy();
    restRestaurer($this, fn () => DB::statement($sql, [str_repeat('a', 64)]));
    Log::shouldHaveReceived('critical')->withArgs(fn (string $m): bool => str_contains($m, 'journal hors base'));
    [$code, $sortie] = restRattraper();
    expect($code)->toBe(1)->and($sortie)->toContain('ne sont pas au journal')->and(restOuverte())->toBeFalse();
})->with(["INSERT INTO opt_out (scope, source, email_hash) SELECT 'business', 'zz', ?"]);

test('modification brute d\'une source de refus : trou', function () {
    restRestaurer($this, fn () => DB::statement('UPDATE personnes AS p SET opposition_at = now() WHERE p.email_hash = ?', ['x']));
    [$code, $sortie] = restRattraper();
    expect($code)->toBe(1)->and($sortie)->toContain('personnes');
});

test('l\'essai à blanc n\'écrit rien au journal', function () {
    DB::unprepared('RESET ROLE');
    $f = $this->dossier . '/' . JournalHorsBase::FICHIER;
    $avant = filesize($f);
    Carbon::setTestNow(); // l'essai a sa propre horloge
    expect(app(EssaiABlanc::class)->executer($this->ws, 'test')->reussi())->toBeTrue();
    clearstatcache();
    expect(filesize($f))->toBe($avant);
});

test('toute la machine revenue en arrière : le journal semble complet, l\'option en fait un trou', function () {
    restRestaurer($this, fn () => null);
    [$code, $sortie] = restRattraper(['--machine-entiere' => true]);
    expect($code)->toBe(1)->and($sortie)->toContain('toute la machine')->and(restOuverte())->toBeFalse();
});

/**
 * Chaque refus lu par la porte : [écriture, ce qu'elle vise]. L'inscription existe AVANT la sauvegarde, le refus arrive après.
 *
 * @return array<string, Closure(object, stdClass): void>
 */
function restRefus(): array
{
    return [
        'entreprise à ne pas démarcher (STOP étendu)' => fn (object $t, stdClass $c) => WorkspaceContext::run($t->ws, fn () => NePasDemarcher::exclureSansFin($t->ws, $c->siren)),
        'entreprise à ne pas démarcher (liste du site)' => fn (object $t, stdClass $c) => NePasDemarcher::recevoir($t->ws, [['siren' => $c->siren, 'siret' => null, 'fin_le' => null]]),
        'liste du site : exclue, levée, exclue de nouveau' => function (object $t, stdClass $c): void {
            foreach ([null, '2020-01-01', null] as $fin) {
                NePasDemarcher::recevoir($t->ws, [['siren' => $c->siren, 'siret' => null, 'fin_le' => $fin]]);
            }
        },
        'opposition article 21' => fn (object $t, stdClass $c) => WorkspaceContext::run($t->ws, fn () => RgpdRequest::create(['workspace_id' => $t->ws, 'type' => 'opposition', 'status' => 'pending', 'subject_email' => $c->email, 'requested_at' => now(), 'metadata' => []])),
        'article 21, puis traitée' => fn (object $t, stdClass $c) => WorkspaceContext::run($t->ws, function () use ($t, $c): void {
            $d = RgpdRequest::create(['workspace_id' => $t->ws, 'type' => 'opposition', 'status' => 'pending', 'subject_email' => $c->email, 'requested_at' => now(), 'metadata' => []]);
            $d->update(['status' => 'done']);
        }),
        'profil LinkedIn' => fn (object $t, stdClass $c) => (new RegistreOppositionLinkedin)->inscrire($t->ws, $c->linkedin_url, 'demande reçue', 'test', 'manuel'),
        'personne mise à l\'écart' => fn (object $t, stdClass $c) => WorkspaceContext::run($t->ws, fn () => MiseAEcart::personnes([$c->personne_id], 'zz')),
        'désabonnement de la lettre' => fn (object $t, stdClass $c) => app(DeduplicationService::class)->addOptOut($c->email, null, 'zz', null, ['lettre']),
        'registre manuel, organisation' => fn (object $t, stdClass $c) => WorkspaceContext::run($t->ws, fn () => (new RegistreOppositionManuel)->inscrire($t->ws, 'organisation', $c->siren, 'demande reçue', 'test')),
        'réponse d\'un collègue' => fn (object $t, stdClass $c) => WorkspaceContext::run($t->ws, fn () => (new Inscriptions(new LecteurFicheDb))->evenement($t->ws, $c->inscription_id, Evenement::REPONSE, now()->toDateTimeImmutable())),
    ];
}

/** Une personne complète, inscrite : fiche avec SIREN, profil LinkedIn et personne liée par l'empreinte. */
function restPersonne(object $t, string $adresse): stdClass
{
    $ins = restInscrire($t, $adresse);

    return WorkspaceContext::run($t->ws, function () use ($t, $adresse, $ins): stdClass {
        DB::table('contacts')->where('workspace_id', $t->ws)->where('email', $adresse)->update(['linkedin_url' => 'https://www.linkedin.com/in/zz-fictif-test']);
        DB::table('companies')->where('workspace_id', $t->ws)->update(['siren' => '100000009']); // fictif, clé de contrôle juste
        $c = DB::table('contacts as c')->join('companies as o', 'o.id', '=', 'c.company_id')->where('c.workspace_id', $t->ws)->where('c.email', $adresse)->first(['c.email', 'c.linkedin_url', 'o.siren', 'c.deleted_at']);
        $c->siren = trim((string) $c->siren);
        $c->inscription_id = $ins;
        $c->personne_id = (int) DB::table('personnes')->insertGetId(['workspace_id' => $t->ws, 'email' => $adresse, 'email_hash' => ListeSuppression::empreinte($adresse), 'person_key' => 'zz-' . Str::random(20), 'premiere_source' => 'zz', 'premiere_source_at' => now(), 'legal_basis' => 'legitimate_interest_b2b']);

        return $c;
    });
}

test('chaque refus lu par la porte, reçu après la sauvegarde, bloque encore après le rattrapage', function (string $role, string $refus) {
    $c = restPersonne($this, 'refus@client.example.test');
    restRestaurer($this, fn () => restRefus()[$refus]($this, $c));
    foreach ([1, 2] as $passage) { // rejouable
        [$code, $sortie] = restRattraper();
        expect($code)->toBe(0, $sortie);
    }
    restReprendre($this);
    restCycle($this, '2026-02-03 13:00:00');
    expect($this->serveur->appels)->toBe(0);
})->with(array_keys(restRefus()));

test('témoin : la même personne sans refus reçoit bien le message, et une demande article 21 finalement refusée ne la bloque pas', function () {
    $c = restPersonne($this, 'refus@client.example.test');
    restRestaurer($this, fn () => WorkspaceContext::run($this->ws, function () use ($c): void {
        $d = RgpdRequest::create(['workspace_id' => $this->ws, 'type' => 'opposition', 'status' => 'pending', 'subject_email' => $c->email, 'requested_at' => now(), 'metadata' => []]);
        $d->update(['status' => 'rejected']);
    }));
    expect(restRattraper()[0])->toBe(0);
    expect(WorkspaceContext::run($this->ws, fn () => DB::table('rgpd_requests')->where('workspace_id', $this->ws)->pluck('status')->all()))->toBe(['rejected']);
    restReprendre($this);
    restCycle($this, '2026-02-03 13:00:00');
    expect($this->serveur->appels)->toBe(1);
});

test('refus d\'une personne ou d\'une inscription née après la sauvegarde : il vaut encore si elle est recréée', function (string $role, string $refus) {
    restRestaurer($this, function () use ($refus): void {
        restRefus()[$refus]($this, restPersonne($this, 'neuve@client.example.test'));
    });
    [$code, $sortie] = restRattraper();
    expect($code)->toBe(0, $sortie)->and(restOuverte())->toBeTrue();
    restReprendre($this);
    Carbon::setTestNow(Carbon::parse('2026-02-03 09:00:00', 'UTC'));
    restInscrire($this, 'neuve@client.example.test');
    restCycle($this, '2026-02-03 13:00:00');
    expect($this->serveur->appels)->toBe(0);
})->with(['personne mise à l\'écart', 'réponse d\'un collègue', 'opposition article 21']);

test('réponse à une inscription née après la sauvegarde, entreprise connue : aucun collègue n\'est relancé', function () {
    $collegue = restPersonne($this, 'collegue@client.example.test');
    restRestaurer($this, function (): void {
        $ins = restInscrire($this, 'repond@client.example.test');
        WorkspaceContext::run($this->ws, function () use ($ins): void {
            $entreprise = DB::table('contacts')->where('workspace_id', $this->ws)->where('email', 'collegue@client.example.test')->value('company_id'); // lecture consciente de deleted_at
            DB::table('envoi_inscriptions_evenements')->insertOrIgnore(['workspace_id' => $this->ws, 'inscription_id' => $ins, 'entreprise_id' => $entreprise,
                'empreinte_adresse' => ListeSuppression::empreinte('repond@client.example.test'), 'evenement' => Evenement::REPONSE, 'recu_le' => now()->format('c')]);
        });
    });
    [$code, $sortie] = restRattraper();
    expect($code)->toBe(0, $sortie)->and(ListeSuppression::estSupprimee('repond@client.example.test'))->toBeTrue()
        ->and(WorkspaceContext::run($this->ws, fn (): bool => RegistreOppositionManuel::refuse($this->ws, 'x@autre.example.test', $collegue->siren)))->toBeTrue();
    restReprendre($this);
    restCycle($this, '2026-02-03 13:00:00');
    expect($this->serveur->appels)->toBe(0);
});

test('les pauses : séquence et campagne actives repartent en pause, c\'est dit, et rien ne part sans un geste', function () {
    restInscrire($this, 'normal@client.example.test');
    restRestaurer($this, fn () => app(DepotSequences::class)->geste($this->ws, $this->sequence, 'pause', 'test'));
    [$code, $sortie] = restRattraper();
    expect($code)->toBe(0, $sortie)->and($sortie)->toContain('1 séquence(s) sans campagne remise(s) en pause')->toContain('mise en pause après la sauvegarde');
    app(DepotSocle::class)->eteindreTemoins($this->ws, 'test');
    app(DepotSocle::class)->leverToutArreter($this->ws, 'test');
    restCycle($this, '2026-02-03 13:00:00');
    expect($this->serveur->appels)->toBe(0);
    app(DepotSequences::class)->geste($this->ws, $this->sequence, 'reprise', 'test');
    restCycle($this, '2026-02-03 13:10:00');
    expect($this->serveur->appels)->toBe(1);
});

test('une campagne en cours est remise en pause, sa séquence avec elle', function () {
    DB::unprepared('RESET ROLE');
    $banc = BancCampagne::espace();
    $id = WorkspaceContext::run($banc->ws, function () use ($banc): string {
        $id = $banc->campagne();
        $banc->lancer($id);

        return $id;
    });
    if ($this->providedData()[0] === 'axion_app') {
        DB::unprepared('SET LOCAL ROLE axion_app');
    }
    $etat = fn (): array => WorkspaceContext::run($banc->ws, fn (): array => [
        DB::table('envoi_campagnes')->where('id', $id)->value('statut'),
        DB::table('envoi_sequences_gestes')->where('workspace_id', $banc->ws)->orderByDesc('cree_le')->orderByDesc('id')->value('geste'),
    ]);
    expect($etat())->toBe(['en_cours', 'reprise']);
    [, $sortie] = restRattraper();
    expect($etat())->toBe(['en_pause', 'pause'])->and($sortie)->toContain('1 campagne(s) remise(s) en pause');
});

test('ce qui n\'est pas suivi est un trou déclaré, levé seulement par l\'attestation', function () {
    restRestaurer($this, fn () => null);
    [$code, $sortie] = restRattraper(['--reste-verifie' => false]);
    expect($code)->toBe(1)->and($sortie)->toContain('--reste-verifie')->toContain('fiches retirées ou corrigées')->and(restOuverte())->toBeFalse()
        ->and(restRattraper()[0])->toBe(0);
});

test('journal perdu, personne née après la sauvegarde : fermé sans date de reprise, puis jusqu\'à elle ; la campagne recréée ne repart pas avant', function () {
    restRestaurer($this, function (): void {
        restInscrire($this, 'inconnue@client.example.test');
        restCycle($this, '2026-02-02 09:00:00');
    });
    unlink($this->dossier . '/' . JournalHorsBase::FICHIER);
    $ecarter = ['--ecarter-personnes-touchees' => true];
    foreach ([[], ['--reprise-le' => '2026-01-01'], ['--reprise-le' => 'bientôt']] as $sansDate) {
        [$code, $sortie] = restRattraper($ecarter + $sansDate);
        expect($code)->toBe(1)->and($sortie)->toContain('exige --reprise-le')->and(restOuverte())->toBeFalse();
    }
    [$code, $sortie] = restRattraper($ecarter + ['--reprise-le' => '2026-02-10T08:00:00Z']);
    expect($code)->toBe(0, $sortie)->and($sortie)->toContain('10/02/2026')->and(restOuverte())->toBeFalse()
        ->and(app(TemoinBase::class)->aRattraper())->toBeFalse(); // les boîtes, elles, se relèvent
    restReprendre($this);
    Carbon::setTestNow(Carbon::parse('2026-02-03 09:00:00', 'UTC'));
    restInscrire($this, 'inconnue@client.example.test');
    restCycle($this, '2026-02-03 13:00:00');
    expect($this->serveur->appels)->toBe(1); // celui d'avant la restauration
    Carbon::setTestNow(Carbon::parse('2026-02-10 08:00:00', 'UTC'));
    expect(restOuverte())->toBeTrue();
});

test('journal perdu, refus saisi au CRM, échéance future : la personne connue est écartée', function () {
    $ins = restInscrire($this, 'future@client.example.test');
    WorkspaceContext::run($this->ws, fn () => DB::table('envoi_inscriptions')->where('id', $ins)->update(['prochaine_echeance' => '2026-02-12T09:00:00Z']));
    restRestaurer($this, fn () => app(DeduplicationService::class)->addOptOut('future@client.example.test', null, 'zz'));
    unlink($this->dossier . '/' . JournalHorsBase::FICHIER);
    expect(restRattraper(['--ecarter-personnes-touchees' => true, '--reprise-le' => now()->format('c')])[0])->toBe(0);
    restReprendre($this);
    restCycle($this, '2026-02-12 13:00:00');
    expect($this->serveur->appels)->toBe(0);
});

test('un refus écrit alors que le journal ne s\'écrit plus devient un trou', function () {
    $f = $this->dossier . '/' . JournalHorsBase::FICHIER;
    restRestaurer($this, function () use ($f): void {
        rename($f, $f . '.garde');
        mkdir($f); // plus rien ne peut s'y écrire
        app(DeduplicationService::class)->addOptOut('x@client.example.test', null, 'zz');
        rmdir($f);
        rename($f . '.garde', $f);
    });
    expect(is_file($this->dossier . '/' . JournalHorsBase::MARQUE))->toBeTrue();
    [$code, $sortie] = restRattraper();
    expect($code)->toBe(1)->and($sortie)->toContain('ne sont pas au journal')->and(restOuverte())->toBeFalse();
});

test('la marque « incomplet » survit dans le cache si le dossier lui-même est perdu', function () {
    $j = new JournalHorsBase('/proc/zz-impossible');
    $j->marquerIncomplet('opt_out', new RuntimeException);
    expect(app(JournalHorsBase::class)->incompletLe()?->format('c'))->toBe(now()->format('c'));
});

test('issue incertaine : le message est tenu pour parti, jamais renvoyé', function (string $role, string $cas) {
    $ins = restInscrire($this, 'normal@client.example.test');
    restRestaurer($this, function () use ($cas): void {
        Carbon::setTestNow(Carbon::parse('2026-02-02 09:00:00', 'UTC'));
        WorkspaceContext::run($this->ws, function () use ($cas): void {
            $serveur = new class($cas) extends ServeurEspion
            {
                public function __construct(private readonly string $cas) {}

                public function injecter(MessageAEnvoyer $message): ResultatInjection
                {
                    return match ($this->cas) {
                        'resultat' => ResultatInjection::incertain(now()->addDay()->toDateTimeImmutable()),
                        'refus' => throw EnvoiRefuse::issueIncertaine(),
                        default => throw new InjectionIncertaine(new RuntimeException('coupure')),
                    };
                }
            };
            app(SourceExpeditionDb::class)->sequenceurPour($this->ws, $serveur, new LecteurFicheDb, 'prospection')->executer($this->ws, now()->toDateTimeImmutable());
        });
    });
    expect(restRattraper()[0])->toBe(0);
    restReprendre($this);
    restCycle($this, '2026-02-03 13:00:00');
    expect($this->serveur->appels)->toBe(0)->and(restMessage($this, $ins)?->message_id)->toStartWith('<');
})->with(['resultat', 'refus', 'exception']);

test('message reporté sans être parti (plafond du jour) : il n\'est pas tenu pour parti', function () {
    restInscrire($this, 'normal@client.example.test');
    restRestaurer($this, function (): void {
        Carbon::setTestNow(Carbon::parse('2026-02-02 09:00:00', 'UTC'));
        WorkspaceContext::run($this->ws, function (): void {
            restPreparer(fn () => restDns($this->ws));
            $reporte = new ServeurEspion(fn (): ResultatInjection => ResultatInjection::reporte(now()->addDay()->toDateTimeImmutable()));
            app(SourceExpeditionDb::class)->sequenceurPour($this->ws, $reporte, new LecteurFicheDb, 'prospection')->executer($this->ws, now()->toDateTimeImmutable());
            expect($reporte->appels)->toBe(1);
        });
    });
    [$code, $sortie] = restRattraper();
    expect($code)->toBe(0, $sortie)->and($sortie)->toContain('0 message(s) déjà parti(s)');
    restReprendre($this);
    restCycle($this, '2026-02-03 13:00:00');
    expect($this->serveur->appels)->toBe(1);
});

test('place du jour : un message parti le jour même compte dans le plafond après le rattrapage', function () {
    restInscrire($this, 'normal@client.example.test');
    restRestaurer($this, fn () => restCycle($this, '2026-02-02 09:00:00'));
    expect((new DepotSocleDb)->injectesLe($this->ws, now()->toDateTimeImmutable()))->toBe(0);
    restRattraper();
    expect((new DepotSocleDb)->injectesLe($this->ws, now()->toDateTimeImmutable()))->toBe(1);
});

test('tirage arrêté : trou ; boîte fourre-tout relue, et trou si elle est en panne ou mal configurée', function () {
    restSource($this, fn (): LotSuivi => new LotSuivi([], null, '0123456789abcdef'));
    $fourreTout = (string) Str::uuid();
    $this->lecteur->definirUidValidity($fourreTout, 1);
    config(['envoi.fourre_tout.espace' => $this->ws, 'envoi.fourre_tout.boites' => ['zz-rest.example.test' => $fourreTout]]);
    [$code, $sortie] = restRattraper();
    expect($code)->toBe(0, $sortie)->and($sortie)->toContain('2 boîte(s) relue(s)');
    $this->lecteur->mettreEnPanne($fourreTout);
    [$code, $sortie] = restRattraper();
    expect($code)->toBe(1)->and($sortie)->toContain($fourreTout);
    config(['envoi.fourre_tout.boites' => ['zz-rest.example.test' => 'pas-un-uuid']]);
    [$code, $sortie] = restRattraper();
    expect($code)->toBe(1)->and($sortie)->toContain('mal configurée');
    config(['envoi.fourre_tout.boites' => []]);
    WorkspaceContext::run($this->ws, fn () => DB::table('envoi_serveurs')->where('workspace_id', $this->ws)->update(['tirage_bloque_le' => now(), 'tirage_bloque_motif' => 'test']));
    [$code, $sortie] = restRattraper();
    expect($code)->toBe(1)->and($sortie)->toContain('tirage arrêté');
});

test('un refus du journal impossible à remettre est un trou', function () {
    app(JournalHorsBase::class)->noter('ligne', ['table' => 'envoi_oppositions', 'ligne' => ['workspace_id' => $this->ws, 'empreinte_adresse' => 'pas-une-empreinte', 'canal' => 'page']]);
    restRestaurer($this, fn () => null);
    [$code, $sortie] = restRattraper();
    expect($code)->toBe(1)->and($sortie)->toContain('1 refus du journal non repris')->and(restOuverte())->toBeFalse();
});

test('fenêtre de 30 jours : une vieille ligne illisible ou un vieux refus n\'arrêtent rien ; un espace disparu non plus', function () {
    $journal = app(JournalHorsBase::class);
    $f = $this->dossier . '/' . JournalHorsBase::FICHIER;
    unlink($f);
    Carbon::setTestNow(Carbon::parse('2025-12-01', 'UTC'));
    $journal->noter('refus', ['tentative' => 'a']);
    file_put_contents($f, "abimee\n", FILE_APPEND);
    $journal->noter('ligne', ['table' => 'opt_out', 'ligne' => ['scope' => 'business', 'source' => 'zz', 'email_hash' => str_repeat('b', 64)]]);
    Carbon::setTestNow(Carbon::parse(REST_SAUVEGARDE, 'UTC'));
    $journal->noter('ligne', ['table' => 'envoi_oppositions', 'ligne' => ['workspace_id' => (string) Str::uuid(), 'empreinte_adresse' => str_repeat('c', 64), 'canal' => 'page']]);
    restRestaurer($this, fn () => null);
    [$code, $sortie] = restRattraper();
    expect($code)->toBe(0, $sortie)->and($sortie)->toContain('1 espace(s) né(s) après la sauvegarde')
        ->and(DB::table('opt_out')->where('email_hash', str_repeat('b', 64))->exists())->toBeFalse();
});

test('déclarée deux fois : la sauvegarde la plus ancienne l\'emporte ; deux rattrapages à la fois : le second ne fait rien', function () {
    $t = app(TemoinBase::class);
    $t->declarer(new DateTimeImmutable('2026-01-20T03:00:00Z'), 'test');
    $t->declarer(new DateTimeImmutable('2026-02-01T03:00:00Z'), 'test');
    expect($t->sauvegardeDeclaree()?->format('Y-m-d'))->toBe('2026-01-20');
    $t->constater('test');
    $autre = DB::connection('pgsql_owner');
    $autre->select("SELECT pg_advisory_lock(hashtextextended('envoi:restauration-rattraper', 0))");
    try {
        [$code, $sortie] = restRattraper();
        expect($code)->toBe(1)->and($sortie)->toContain('déjà en cours');
    } finally {
        $autre->select("SELECT pg_advisory_unlock(hashtextextended('envoi:restauration-rattraper', 0))");
    }
    expect(restRattraper()[0])->toBe(0);
});

test('écarter des personnes n\'accepte ni l\'attestation manquante ni une pause impossible', function () {
    restInscrire($this, 'normal@client.example.test');
    restRestaurer($this, fn () => null);
    $ecarter = ['--ecarter-personnes-touchees' => true, '--reprise-le' => now()->format('c')];
    restPreparer(fn () => DB::unprepared("ALTER TABLE envoi_sequences_gestes ADD CONSTRAINT zz_panne CHECK (geste <> 'pause') NOT VALID"));
    [$code, $sortie] = restRattraper($ecarter);
    expect($code)->toBe(1)->and($sortie)->toContain('mise en pause impossible')->and(restOuverte())->toBeFalse();
    restPreparer(fn () => DB::unprepared('ALTER TABLE envoi_sequences_gestes DROP CONSTRAINT zz_panne'));
    [$code, $sortie] = restRattraper($ecarter + ['--reste-verifie' => false]);
    expect($code)->toBe(1)->and($sortie)->toContain('--reste-verifie')->and(restOuverte())->toBeFalse();
    expect(restRattraper($ecarter)[0])->toBe(0)->and(restOuverte())->toBeTrue();
});

/** Espaces vivants : ceux du test, et ceux que posent les migrations. */
function restEspaces(): int
{
    return DB::table('workspaces')->whereNull('deleted_at')->count();
}

/** Serveur d'envoi espion : compte les pauses reçues derrière la vraie passerelle, porte de production comprise. */
function restEspionPause(?Closure $pause = null): stdClass
{
    $vu = (object) ['pauses' => 0];
    app()->instance('envoi.serveur_interne', new class($vu, $pause) extends ServeurEspion
    {
        public function __construct(private readonly stdClass $vu, private readonly ?Closure $quand)
        {
            parent::__construct(fn () => throw new LogicException('aucun envoi attendu'));
        }

        public function pause(): void
        {
            $this->vu->pauses++;
            $this->quand !== null && ($this->quand)();
        }
    });
    foreach ([ServeurEnvoi::class, ToutArreter::class] as $lie) {
        app()->forgetInstance($lie);
    }

    return $vu;
}

/** Journal hors base, journaux de l'application et cache : tout ce qui n'est pas la base est en panne. */
function restPannes(bool $cache = false): void
{
    config([
        'envoi.hors_base_dossier' => '/proc/zz-impossible', 'logging.default' => 'zz',
        'logging.channels.zz' => ['driver' => 'monolog', 'handler' => PanneDeJournal::class],
    ]);
    if ($cache) {
        config(['cache.default' => 'zz', 'cache.stores.zz' => ['driver' => 'zz']]);
        Cache::extend('zz', fn () => throw new RuntimeException('cache en panne'));
    }
}

final class PanneDeJournal extends AbstractProcessingHandler
{
    protected function write(LogRecord $record): void
    {
        throw new UnexpectedValueException('disque plein');
    }
}

test('arrêter reste toujours possible : la pause atteint le serveur quel que soit le témoin', function (string $role, string $cas) {
    $vu = restEspionPause();
    $arreter = fn (): int => Artisan::call('envoi:tout-arreter', ['workspace' => $this->ws, '--auteur' => 'test']);
    $declarer = fn (): int => Artisan::call('envoi:restauration-declarer', ['--sauvegarde-le' => REST_SAUVEGARDE, '--auteur' => 'test']);
    $ouverte = $cas === 'témoin sain';
    match ($cas) {
        'témoin sain', 'interrupteur éteint' => null,
        'base restaurée, puis arrêt', 'pendant le rattrapage' => restRestaurer($this, fn () => null),
        'témoin absent' => unlink($this->dossier . '/' . TemoinBase::FICHIER),
        'date de reprise à venir' => app(TemoinBase::class)->constater('test', new DateTimeImmutable('2026-03-01T00:00:00Z')),
        'après la déclaration' => $declarer(),
        'à la déclaration' => null,
    };
    $cas === 'interrupteur éteint' && config(['envoi.reel_actif' => false]);
    expect(restOuverte())->toBe($ouverte || $cas === 'à la déclaration');
    $vu->pauses = 0;
    match ($cas) {
        'à la déclaration' => $declarer(),
        'pendant le rattrapage' => restRattraper(),
        default => $arreter(),
    };
    expect($vu->pauses)->toBe(match ($cas) {
        'interrupteur éteint' => 0,
        'à la déclaration', 'pendant le rattrapage' => restEspaces(), // une demande par espace
        default => 1,
    });
})->with(['témoin sain', 'à la déclaration', 'après la déclaration', 'base restaurée, puis arrêt', 'pendant le rattrapage', 'témoin absent', 'date de reprise à venir', 'interrupteur éteint']);

test('serveur injoignable au moment de l\'arrêt : chaque espace est armé, le rattrapage le dit et retente à chaque passage', function () {
    $panne = true;
    $vu = restEspionPause(function () use (&$panne): void {
        $panne && throw new RuntimeException('injoignable');
    });
    $autre = restPreparer(fn (): string => AuteurRegistre::espace('zz-rest-2'));
    expect(Artisan::call('envoi:restauration-declarer', ['--sauvegarde-le' => REST_SAUVEGARDE, '--auteur' => 'test']))->toBe(0)
        ->and(Artisan::output())->toContain('en échec pour ' . restEspaces() . ' espace(s)');
    foreach ([$this->ws, $autre] as $ws) {
        expect(WorkspaceContext::run($ws, fn (): bool => app(DepotSocle::class)->toutArreter($ws)))->toBeTrue();
    }
    foreach ([1, 2] as $passage) {
        [$code, $sortie] = restRattraper();
        expect($code)->toBe(1)->and($sortie)->toContain("espace {$autre} : serveur d’envoi non mis en pause");
    }
    $panne = false;
    $vu->pauses = 0;
    expect(restRattraper()[0])->toBe(0)->and($vu->pauses)->toBe(restEspaces());
});

test('disque plein, journaux compris : le clic de désinscription répond 200 et le refus est en base', function (string $role, bool $cache) {
    $adresse = 'clic@client.example.test';
    $ref = InscriptionsEnvoi::creer($this->ws, $adresse);
    $jeton = JetonDesinscription::emettre($this->ws, $ref);
    $dossier = $this->dossier;
    restPannes($cache);
    expect(fn () => Log::critical('zz'))->toThrow(UnexpectedValueException::class); // l'instrument : les journaux sont bien en panne
    $this->post('/desinscription/' . $jeton)->assertOk();
    expect(DB::table('opt_out')->where('email_hash', ListeSuppression::empreinte($adresse))->count())->toBe(1);
    config(['envoi.hors_base_dossier' => $dossier]);
})->with(['cache vivant' => false, 'cache en panne aussi' => true]);

test('rien ne lève : ni la marque, ni le refus d\'une tentative, ni un journal impossible à construire', function () {
    restPannes(true);
    $j = new JournalHorsBase('/proc/zz-impossible');
    $j->marquerIncomplet('opt_out', new RuntimeException);
    $j->noterRefus('zz');
    $capture = new CaptureRefus(fn (): JournalHorsBase => throw new RuntimeException('zz'));
    $capture->apres(new QueryExecuted('insert into "opt_out" ("scope") values (?)', ['business'], 1.0, DB::connection()));
    $capture->avant('update "personnes" set "opposition_at" = ? where "id" = ?', [now(), 0], DB::connection());
    $capture->avant('WITH x AS (SELECT 1) UPDATE opt_out SET scope = ?', ['business'], DB::connection());
    expect(DB::selectOne('SELECT 1 AS un')->un)->toBe(1);
});

test('témoins éteints dans la sauvegarde, rallumés ensuite : le rattrapage les rallume et le dit, aucun vrai message ne part', function () {
    $ins = restInscrire($this, 'vraie@client.example.test');
    $temoins = fn (): bool => WorkspaceContext::run($this->ws, fn (): bool => app(DepotSocle::class)->modeTemoins($this->ws));
    restRestaurer($this, fn () => Artisan::call('envoi:temoins-on', ['workspace' => $this->ws, '--auteur' => 'test', '--motif' => 'frein posé après la sauvegarde', '--attente' => 0]));
    expect($temoins())->toBeFalse();
    [$code, $sortie] = restRattraper();
    expect($code)->toBe(0)->and($sortie)->toContain(restEspaces() . ' espace(s) en mode témoins')->and($temoins())->toBeTrue();
    app(DepotSocle::class)->leverToutArreter($this->ws, 'test');
    app(DepotSequences::class)->geste($this->ws, $this->sequence, 'reprise', 'test');
    restCycle($this, '2026-02-02 13:00:00');
    expect($this->serveur->appels)->toBe(0)->and(restMessage($this, $ins)?->id_injection)->toBeNull();
    // Déjà allumés : redemandé et journalisé quand même, pour qu'un feu vert de la base restaurée ne permette pas d'en sortir.
    $lignes = fn (): int => WorkspaceContext::run($this->ws, fn (): int => DB::table('envoi_journal_commandes')->where('workspace_id', $this->ws)->where('commande', 'temoins_on')->count());
    $avant = $lignes();
    expect(restRattraper()[1])->toContain(restEspaces() . ' espace(s) en mode témoins')->and($avant)->toBe(1)->and($lignes())->toBe(2);
});

test('témoins impossibles à rallumer : toujours fermé, même en écartant des personnes', function () {
    restPreparer(fn () => DB::unprepared("CREATE FUNCTION zz_refuser() RETURNS trigger LANGUAGE plpgsql AS 'BEGIN IF NEW.commande = ''temoins_on'' THEN RAISE EXCEPTION ''zz''; END IF; RETURN NEW; END'; CREATE TRIGGER zz_refuser BEFORE INSERT ON envoi_journal_commandes FOR EACH ROW EXECUTE FUNCTION zz_refuser()"));
    restRestaurer($this, fn () => null);
    [$code, $sortie] = restRattraper(['--ecarter-personnes-touchees' => true, '--reprise-le' => now()->format('c')]);
    expect($code)->toBe(1)->and($sortie)->toContain('mode témoins non rallumé')->toContain('  0 espace(s) en mode témoins')->and(restOuverte())->toBeFalse();
});

test('marque « incomplet » vide ou coupée par un disque plein : trou, à la date du fichier', function (string $role, string $contenu) {
    $marque = $this->dossier . '/' . JournalHorsBase::MARQUE;
    restRestaurer($this, fn () => null);
    file_put_contents($marque, $contenu);
    touch($marque, now()->addHour()->getTimestamp());
    [$code, $sortie] = restRattraper();
    expect($code)->toBe(1)->and($sortie)->toContain('ne sont pas au journal')->and(restOuverte())->toBeFalse();
    touch($marque, now()->subDay()->getTimestamp()); // d'avant la sauvegarde : le refus est dans la base restaurée
    clearstatcache();
    expect(restRattraper()[0])->toBe(0);
})->with(['vide' => '', 'coupée' => '2026-02-0x']);

test('écriture d\'un refus sous une forme que la capture ne relit pas : « inconnue », jamais un silence', function (string $role, string $sql) {
    $h = str_repeat('b', 64);
    restPreparer(fn () => DB::table('opt_out')->insert(['email_hash' => str_repeat('c', 64), 'scope' => 'lettre', 'source' => 'zz', 'created_at' => now()]));
    restRestaurer($this, fn () => restPreparer(fn () => DB::statement(str_replace(':h', "'{$h}'", $sql))));
    [$code, $sortie] = restRattraper();
    expect($code)->toBe(1)->and($sortie)->toContain('ne sont pas au journal (opt_out)');
})->with([
    'WITH … INSERT' => "WITH v AS (SELECT :h::text AS h) INSERT INTO opt_out (scope, source, email_hash) SELECT 'business', 'zz', h FROM v",
    'INSERT dans un WITH' => "WITH v AS (INSERT INTO public.opt_out (scope, source, email_hash) VALUES ('business', 'zz', :h) RETURNING id) SELECT * FROM v",
    'UPDATE opt_out' => "UPDATE opt_out SET scope = 'business'",
    'UPDATE de la table qualifiée' => "UPDATE \"public\".\"opt_out\" SET scope = 'business'",
    'WITH … UPDATE' => "WITH v AS (SELECT 1) UPDATE opt_out SET scope = 'business'",
    'MERGE' => "MERGE INTO opt_out o USING (SELECT :h::text AS h) v ON o.email_hash = v.h WHEN NOT MATCHED THEN INSERT (scope, source, email_hash) VALUES ('business', 'zz', v.h)",
]);

test('espace en tête ou table qualifiée : le refus est repris comme les autres', function (string $role, string $sql) {
    $h = str_repeat('b', 64);
    restRestaurer($this, fn () => DB::insert($sql, ['business', 'zz', $h]));
    expect(restRattraper()[0])->toBe(0)->and(DB::table('opt_out')->where('email_hash', $h)->count())->toBe(1);
})->with(["\n  INSERT INTO opt_out (scope, source, email_hash) VALUES (?, ?, ?)", 'insert into "public"."opt_out" ("scope", "source", "email_hash") values (?, ?, ?)', 'INSERT INTO public.opt_out (scope, source, email_hash) VALUES (?, ?, ?)']);

test('ce qui n\'est pas un refus ne fait pas de trou : définition de fonction, effets terminés, échéance reportée', function () {
    restRestaurer($this, function (): void {
        restPreparer(fn () => DB::unprepared("-- zz\nCREATE FUNCTION zz_f() RETURNS void LANGUAGE sql AS 'UPDATE opt_out SET scope = scope; INSERT INTO opt_out (scope) VALUES (NULL)'"));
        WorkspaceContext::run($this->ws, function (): void {
            DB::table('envoi_oppositions')->where('workspace_id', $this->ws)->update(['effets_termines_le' => now()]);
            DB::table('envoi_inscriptions')->where('workspace_id', $this->ws)->update(['prochaine_echeance' => now()]);
        });
        DB::select('SELECT id FROM opt_out FOR UPDATE');
    });
    expect(restRattraper()[0])->toBe(0);
});

test('adresse déjà en liste, motif aggravé après la sauvegarde : le motif le plus grave est repris', function () {
    ListeSuppression::inscrire('grave@client.example.test', ListeSuppression::REBOND_DUR, 'zz');
    restRestaurer($this, fn () => ListeSuppression::inscrire('grave@client.example.test', ListeSuppression::PLAINTE, 'zz'));
    $motif = fn (): string => (string) DB::table('email_suppressions')->where('email_hash', ListeSuppression::empreinte('grave@client.example.test'))->value('reason');
    expect($motif())->toBe(ListeSuppression::REBOND_DUR)->and(restRattraper()[0])->toBe(0)->and($motif())->toBe(ListeSuppression::PLAINTE);
});

test('personne effacée avant la sauvegarde, opposée après : son refus est repris ; sans refus, elle reste seulement effacée', function (string $role, bool $refus) {
    $c = restPersonne($this, 'refus@client.example.test');
    WorkspaceContext::run($this->ws, fn () => MiseAEcart::personnes([$c->personne_id], MiseAEcart::MOTIF_EFFACEMENT));
    $lire = fn (): array => WorkspaceContext::run($this->ws, fn (): array => (array) DB::table('personnes')->where('id', $c->personne_id)->first(['opposition_at', 'opposition_motif']));
    $avant = $lire();
    restRestaurer($this, fn () => $refus && MiseAEcart::retenirOppositionPartout(ListeSuppression::empreinte($c->email)));
    expect($lire())->toBe($avant);
    foreach ([1, 2] as $passage) { // rejouable
        [$code, $sortie] = restRattraper();
        expect($code)->toBe(0, $sortie)->and($lire())->toBe($refus ? array_replace($avant, ['opposition_motif' => MiseAEcart::MOTIF_OPPOSEE_EFFACEE]) : $avant);
    }
})->with(['opposée' => [true], 'témoin' => [false]]);

test('contact seul effacé avant la sauvegarde, opposé après : la seconde ligne d\'`opt_out` est remise, une seule fois', function () {
    $refus = fn (): array => DB::table('opt_out')->where('scope', 'business')->where('email_hash', ListeSuppression::empreinte('seul@client.example.test'))->orderBy('id')->pluck('reason')->all();
    app(DeduplicationService::class)->addOptOut('seul@client.example.test', null, 'gdpr_erasure', 'gdpr_art17');
    restRestaurer($this, fn () => MiseAEcart::retenirOppositionPartout(ListeSuppression::empreinte('seul@client.example.test')));
    expect($refus())->toBe(['gdpr_art17']);
    foreach ([1, 2] as $passage) { // rejouable
        [$code, $sortie] = restRattraper();
        expect($code)->toBe(0, $sortie)->and($refus())->toBe(['gdpr_art17', 'gdpr_art21']);
    }
});

/** @return list<array<string, mixed>> lignes du journal pour cette table */
function restNotees(string $table): array
{
    $lignes = [];
    app(JournalHorsBase::class)->lire(function (string $type, array $d) use (&$lignes, $table): void {
        $type === 'ligne' && $d['table'] === $table && $lignes[] = $d['ligne'];
    });

    return $lignes;
}

/** @return list<string> tables notées « inconnue » */
function restInconnues(): array
{
    $tables = [];
    app(JournalHorsBase::class)->lire(function (string $type, array $d) use (&$tables): void {
        $type === 'inconnue' && $tables[] = $d['table'];
    });

    return $tables;
}

test('demandes RGPD : seule l\'opposition est notée, à la création comme au changement de statut', function () {
    WorkspaceContext::run($this->ws, function (): void {
        foreach (['access', 'portability', 'erasure', 'rectification', 'opposition'] as $type) {
            $d = RgpdRequest::create(['workspace_id' => $this->ws, 'type' => $type, 'status' => 'pending', 'subject_email' => "{$type}@client.example.test", 'requested_at' => now(), 'metadata' => []]);
            $d->update(['status' => 'done']);
        }
    });
    expect(array_column(restNotees('rgpd_requests'), 'type'))->toBe(['opposition', 'opposition'])->and(restInconnues())->toBe([]);
});

test('relecture en échec dans une transaction : le refus reste, la transaction aussi, et le trou est noté', function () {
    restPreparer(fn () => DB::statement('ALTER TABLE rgpd_requests RENAME COLUMN metadata TO metadata_zz')); // l'insertion passe, la relecture échoue
    WorkspaceContext::run($this->ws, fn () => DB::transaction(function (): void {
        DB::table('rgpd_requests')->insert(['workspace_id' => $this->ws, 'type' => 'opposition', 'status' => 'pending', 'subject_email' => 'relue@client.example.test', 'requested_at' => now()]);
        expect(DB::table('rgpd_requests')->where('subject_email', 'relue@client.example.test')->count())->toBe(1);
    }));
    expect(restInconnues())->toBe(['rgpd_requests']);
});

test('ligne écrite introuvable à la relecture : « inconnue », jamais un silence', function () {
    restPreparer(fn () => DB::unprepared("CREATE FUNCTION zz_changer() RETURNS trigger LANGUAGE plpgsql AS 'BEGIN NEW.subject_email := ''zz-'' || NEW.subject_email; RETURN NEW; END'; CREATE TRIGGER zz_changer BEFORE INSERT ON rgpd_requests FOR EACH ROW EXECUTE FUNCTION zz_changer()"));
    WorkspaceContext::run($this->ws, fn () => DB::table('rgpd_requests')->insert(['workspace_id' => $this->ws, 'type' => 'opposition', 'status' => 'pending', 'subject_email' => 'x@client.example.test', 'requested_at' => now()]));
    expect(restInconnues())->toBe(['rgpd_requests'])->and(restNotees('rgpd_requests'))->toBe([]);
});

test('entreprise reçue plusieurs fois : c\'est la dernière ligne reçue qui est notée', function () {
    $dates = ['2027-01-01', '2027-02-01', '2027-03-01', '2027-04-01', '2027-05-01', '2027-06-01', '2027-07-01', '2027-08-01'];
    foreach ($dates as $rang => $fin) {
        // Heure donnée : dans la transaction d'un test, toutes les lignes auraient la même.
        WorkspaceContext::run($this->ws, fn () => DB::table('entreprises_ne_pas_demarcher')->insert(['workspace_id' => $this->ws, 'siren' => '100000009', 'siret' => null, 'fin_le' => $fin, 'empreinte' => NePasDemarcher::empreinte('100000009', null, $fin), 'origine' => 'site', 'recu_le' => now()->addMinutes($rang)]));
    }
    $notees = array_values(array_filter(restNotees('entreprises_ne_pas_demarcher'), fn (array $l): bool => $l['fin_le'] !== null));
    expect(array_column($notees, 'fin_le'))->toBe($dates);
});

test('modification de plus de 500 lignes : toutes sont notées', function () {
    WorkspaceContext::run($this->ws, function (): void {
        $lignes = array_map(fn (int $n): array => ['workspace_id' => $this->ws, 'email_hash' => hash('sha256', "zz{$n}"), 'person_key' => "zz-{$n}", 'premiere_source' => 'zz', 'premiere_source_at' => now(), 'legal_basis' => 'legitimate_interest_b2b'], range(1, 501));
        DB::table('personnes')->insert($lignes);
        expect(DB::table('personnes')->where('workspace_id', $this->ws)->update(['opposition_at' => now()]))->toBe(501);
    });
    expect(array_unique(array_column(restNotees('personnes'), 'email_hash')))->toHaveCount(501);
});

test('commande lancée en root : témoin et journal sont rendus au propriétaire de « storage »', function () {
    $racine = sys_get_temp_dir() . '/axion-storage-' . Str::random(8);
    mkdir($racine);
    $root = posix_geteuid() === 0;
    $root && chown($racine, 65534);
    $attendu = $root ? 65534 : posix_geteuid();
    $avant = storage_path();
    app()->useStoragePath($racine);
    try {
        (new TemoinBase("{$racine}/hors-base"))->declarer(now()->toDateTimeImmutable(), 'test');
        (new JournalHorsBase("{$racine}/hors-base"))->noter('pose');
        foreach (['', '/' . TemoinBase::FICHIER, '/' . JournalHorsBase::FICHIER] as $f) {
            expect(fileowner("{$racine}/hors-base{$f}"))->toBe($attendu, $f);
        }
    } finally {
        app()->useStoragePath($avant);
        array_map(unlink(...), glob("{$racine}/hors-base/*") ?: []);
        rmdir("{$racine}/hors-base");
        rmdir($racine);
    }
});
