<?php

/**
 * Reprise après restauration : état SAUVÉ, puis oppositions et envois, puis RETOUR à l'état sauvé (vrai retour en arrière PostgreSQL ; les
 * fichiers hors base, eux, restent), puis rattrapage. Aucun réseau, aucun envoi réel, adresses en `example.test`.
 */

use App\Crm\FichesProtegees;
use App\Envoi\Chauffe\ResolveurEnMemoire;
use App\Envoi\Chauffe\ResolveurFournisseur;
use App\Envoi\Conformite\RegistreOppositionManuel;
use App\Envoi\Depot\DepotSocle;
use App\Envoi\Depot\DepotSocleDb;
use App\Envoi\Desinscription\EnregistrerOpposition;
use App\Envoi\Desinscription\InscriptionsEnvoi;
use App\Envoi\Imap\LecteurBoiteMemoire;
use App\Envoi\Imap\MessageBrut;
use App\Envoi\Imap\RecepteurRetours;
use App\Envoi\Imap\RegistreMessagesEnvoyes;
use App\Envoi\Imap\ReleveImap;
use App\Envoi\Orchestration\EssaiABlanc;
use App\Envoi\Orchestration\PorteEnvoiReelle;
use App\Envoi\PasserelleLocale;
use App\Envoi\Reglages\DepotReglages;
use App\Envoi\Restauration\JournalHorsBase;
use App\Envoi\Restauration\TemoinBase;
use App\Envoi\Sequence\Inscriptions;
use App\Envoi\Sequence\LecteurFicheDb;
use App\Envoi\Sequence\SourceExpeditionDb;
use App\Envoi\Serveur\Contrat\EvenementSuivi;
use App\Envoi\Serveur\Contrat\LotSuivi;
use App\Envoi\Serveur\Contrat\TireurEvenements;
use App\Envoi\Simulateur\FauxServeurEnvoi;
use App\Services\Dedup\DeduplicationService;
use App\Socle\Espace\FonctionsEspace;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\Support\AuteurRegistre;
use Tests\Support\DoublonsFixtures as F;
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
});

afterEach(function () {
    Carbon::setTestNow();
    array_map(unlink(...), glob($this->dossier . '/*') ?: []);
    @rmdir($this->dossier);
});

function restDns(string $ws): void
{
    DB::table('envoi_domaines')->updateOrInsert(['workspace_id' => $ws, 'nom' => 'zz-rest.example.test'], ['achete_le' => '2025-01-01', 'flux' => 'prospection', 'adaptateur' => 'faux',
        'dmarc_verifie_le' => now()->format('c'), 'spf_verifie_le' => now()->format('c'), 'dkim_verifie_le' => now()->format('c')]);
}

/** @return string identifiant de l'inscription, échue à l'heure courante */
function restInscrire(object $t, string $adresse): string
{
    return WorkspaceContext::run($t->ws, function () use ($t, $adresse): string {
        $avant = now()->subDays(3)->format('c');
        $e = F::fiche($t->ws, 'ZZ ' . Str::random(6), ['country_code' => 'FR', 'first_info_at' => $avant]);
        F::lier($t->ws, $e, F::tag($t->ws, FichesProtegees::TAG_FEDERATIONS));
        $contact = (int) DB::table('contacts')->insertGetId(['workspace_id' => $t->ws, 'company_id' => $e, 'last_name' => 'Fictif', 'email' => $adresse, 'email_status' => 'valid', 'created_at' => $avant, 'first_info_at' => $avant]);
        DB::table('envoi_verdicts_adresse')->insert(['workspace_id' => $t->ws, 'empreinte_adresse' => ListeSuppression::empreinte($adresse), 'verdict' => 'valide', 'verifie_le' => $avant, 'source' => 'test']);

        return (new Inscriptions(new LecteurFicheDb))->inscrire($t->ws, $t->sequence, $contact, now()->toDateTimeImmutable());
    });
}

/** Un cycle réel : séquenceur -> passerelle (porte de production) -> faux serveur. */
function restCycle(object $t, string $instant): void
{
    Carbon::setTestNow(Carbon::parse($instant, 'UTC'));
    WorkspaceContext::run($t->ws, function () use ($t): void {
        restDns($t->ws);
        $passerelle = new PasserelleLocale($t->serveur, new DepotSocleDb, fn (): bool => app(PorteEnvoiReelle::class)->ouverte(), 100, null, '', 100, fn (): ?string => WorkspaceContext::current());
        app(SourceExpeditionDb::class)->sequenceurPour($t->ws, $passerelle, new LecteurFicheDb, 'prospection')->executer($t->ws, now()->toDateTimeImmutable());
    });
}

/** Joue $entre après la sauvegarde, puis rend la base à l'état sauvé et change son identité (tables recréées par la restauration). */
function restRestaurer(object $t, Closure $entre): void
{
    DB::beginTransaction();
    $entre();
    DB::rollBack();
    WorkspaceContext::clear();
    DB::unprepared('ALTER TABLE envoi_journal_commandes RENAME TO zz_avant_restauration; CREATE TABLE envoi_journal_commandes (LIKE zz_avant_restauration INCLUDING ALL); INSERT INTO envoi_journal_commandes SELECT * FROM zz_avant_restauration');
}

/** @return array{int, string} */
function restRattraper(array $options = []): array
{
    $code = Artisan::call(REST_COMMANDE, $options + ['--sauvegarde-le' => REST_SAUVEGARDE, '--auteur' => 'test']);

    return [$code, Artisan::output()];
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
    WorkspaceContext::run($t->ws, fn () => DB::table('envoi_serveurs')->insert(['workspace_id' => $t->ws, 'source' => 'srv1', 'url_base' => 'https://zz.invalid', 'epoque_passerelle' => '0123456789abcdef']));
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
        ->and($sortie)->toContain('4 message(s) déjà parti(s)')->toContain('0 STOP sans message retrouvé'); // le STOP a retrouvé SON message
    foreach (['lien', 'stop', 'crm'] as $n) {
        expect(DB::table('opt_out')->where('email_hash', ListeSuppression::empreinte("{$n}@client.example.test"))->exists())->toBeTrue($n);
    }
    expect(ListeSuppression::estSupprimee('rebond@client.example.test'))->toBeTrue()
        ->and(DB::table('opt_out')->where('phone', '0600000000')->exists())->toBeTrue();

    app(DepotSocle::class)->leverToutArreter($this->ws, 'test');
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
    app(DepotSocle::class)->leverToutArreter($this->ws, 'test');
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

    [$code, $sortie] = restRattraper(['--ecarter-personnes-touchees' => true]);
    expect($code)->toBe(0, $sortie)->and($sortie)->toContain('1 personne(s) mise(s) à l’écart')->and(restOuverte())->toBeTrue();
    app(DepotSocle::class)->leverToutArreter($this->ws, 'test');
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
    expect(Artisan::call(REST_COMMANDE, ['--auteur' => 'test']))->toBe(0)->and(restOuverte())->toBeTrue();
});

test('première pose refusée si un témoin existe, si un journal existe ou si la base a déjà envoyé', function () {
    $pose = fn (): int => Artisan::call(REST_COMMANDE, ['--premiere-pose' => true, '--auteur' => 'test']);
    $journal = (string) file_get_contents($this->dossier . '/' . JournalHorsBase::FICHIER);
    unlink($this->dossier . '/' . JournalHorsBase::FICHIER);
    expect($pose())->toBe(1); // le témoin seul suffit à refuser
    file_put_contents($this->dossier . '/' . JournalHorsBase::FICHIER, $journal);
    unlink($this->dossier . '/' . TemoinBase::FICHIER);
    expect($pose())->toBe(1)->and(restOuverte())->toBeFalse();
    unlink($this->dossier . '/' . JournalHorsBase::FICHIER);
    (new DepotSocleDb)->reserverInjection($this->ws, now()->toDateTimeImmutable(), 'seq-x', now()->toDateTimeImmutable());
    expect($pose())->toBe(1)->and(restOuverte())->toBeFalse();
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

test('sous le rôle applicatif, l\'identité de la base est lisible', function () {
    DB::unprepared('SET LOCAL ROLE axion_app');
    expect((new TemoinBase($this->dossier))->ferme())->toBeNull();
    DB::unprepared('RESET ROLE');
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
    app(DepotSocle::class)->leverToutArreter($this->ws, 'test');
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
    expect(restRattraper(['--ecarter-personnes-touchees' => true])[0])->toBe(0)->and(ListeSuppression::estSupprimee('perdue@client.example.test'))->toBeTrue();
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

test('une insertion d\'opposition de forme inconnue se voit, l\'essai à blanc n\'écrit rien au journal', function () {
    $f = $this->dossier . '/' . JournalHorsBase::FICHIER;
    Log::spy();
    $avant = filesize($f);
    DB::statement("INSERT INTO opt_out (scope, source, email_hash) SELECT 'business', 'zz', ?", [str_repeat('a', 64)]);
    Log::shouldHaveReceived('critical')->once()->withArgs(fn (string $m): bool => str_contains($m, 'journal hors base'));
    clearstatcache();
    expect(filesize($f))->toBe($avant);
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
