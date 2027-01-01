<?php

/**
 * Information de la personne (art. 14) : un message qui porte la mention et qui est LIVRÉ date `contacts.first_info_at`, une seule fois ;
 * un rebond, avant ou après, l'empêche ou la retire. La règle des 30 jours (`EnvoiAutorise`) ne change pas. Données FICTIVES, aucun réseau.
 */

use App\Crm\FichesProtegees;
use App\Envoi\Chauffe\ResolveurEnMemoire;
use App\Envoi\Chauffe\ResolveurFournisseur;
use App\Envoi\Contrat\ResultatInjection;
use App\Envoi\Contrat\ServeurEnvoi;
use App\Envoi\Depot\DepotSocleDb;
use App\Envoi\EmpreinteTemoin;
use App\Envoi\Gardes\DemandeEnvoi;
use App\Envoi\Gardes\EnvoiAutorise;
use App\Envoi\Imap\ClasseRetour;
use App\Envoi\Imap\RecepteurRetours;
use App\Envoi\Imap\RetourDetecte;
use App\Envoi\PasserelleLocale;
use App\Envoi\Reglages\DepotReglages;
use App\Envoi\Retours\AppliquerRetour;
use App\Envoi\Sequence\ComposeurSequence;
use App\Envoi\Sequence\ComposeurSequenceMessage;
use App\Envoi\Sequence\DemandeComposition;
use App\Envoi\Sequence\Inscriptions;
use App\Envoi\Sequence\LecteurFicheDb;
use App\Envoi\Sequence\MentionAttendue;
use App\Envoi\Sequence\Sequenceur;
use App\Envoi\Sequence\SourceExpeditionDb;
use App\Envoi\Serveur\Contrat\EvenementSuivi;
use App\Envoi\Serveur\Contrat\LotSuivi;
use App\Envoi\Serveur\Contrat\TireurEvenements;
use App\Envoi\Serveur\TirageEvenements;
use App\Envoi\Simulateur\FauxServeurEnvoi;
use App\Socle\Alertes\Alerte;
use App\Socle\Espace\FonctionsEspace;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AuteurRegistre;
use Tests\Support\BancCampagne;
use Tests\Support\DoublonsFixtures as F;
use Tests\Support\ServeurEspion;
use Tests\Support\ServeurEspionDedoublonneur;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class)->group('envoi');

const INFO_DOMAINE = 'zz-info.example.test';

beforeEach(function () {
    config(['envoi.cle_desinscription' => str_repeat('k', 40), 'envoi.cle_empreinte' => str_repeat('c', 40), 'envoi.desinscription_hote' => 'app',
        'envoi.desinscription_hotes' => ['app' => 'https://app.example.test', 'api' => 'https://api.example.test']]);
    app()->instance(ResolveurFournisseur::class, new ResolveurEnMemoire);
    $this->lundi = new DateTimeImmutable('2026-11-16 10:00:00', new DateTimeZone('Europe/Paris'));
    $this->travelTo($this->lundi);
    $this->a = infoDossier($this, 'dest@client.example.test');
});

afterEach(function () {
    try {
        WorkspaceContext::clear();
    } catch (Throwable) {
    }
});

/** Un espace complet et UN contact inscrit à une séquence de deux étapes, collecté il y a 25 jours, jamais informé. */
function infoDossier(object $t, string $adresse, int $etapes = 2): object
{
    $ws = AuteurRegistre::espace('zz-info');
    FonctionsEspace::regler($ws, 'federations', true);
    (new DepotSocleDb)->eteindreTemoins($ws, 'test-info');

    return WorkspaceContext::run($ws, function () use ($t, $ws, $adresse, $etapes): object {
        app(DepotReglages::class)->enregistrerIdentite($ws, [
            'raison_sociale' => 'ZZ Expéditeur', 'forme' => 'SAS', 'adresse_postale' => "1 rue de l'Exemple\n00000 Ville-Test", 'signature' => 'Equipe ZZ',
            'lien_rendez_vous' => null, 'bloc_information' => "Vos données viennent d'une source publique & vérifiable (article 14 du RGPD).\nVous pouvez vous opposer à tout moment, sans donner de raison.",
        ], 'test');
        DB::table('envoi_domaines')->insert(['workspace_id' => $ws, 'nom' => INFO_DOMAINE, 'achete_le' => '2026-01-01']);
        DB::table('envoi_boites')->insert(['workspace_id' => $ws, 'adresse' => 'contact@' . INFO_DOMAINE, 'hote' => 'imap.example.test', 'port' => 587, 'identifiants_chiffres' => 'x']);
        DB::table('envoi_serveurs')->insert(['workspace_id' => $ws, 'source' => 'srv1', 'url_base' => 'https://zz.invalid', 'epoque_passerelle' => '0123456789abcdef']);
        $sid = (string) Str::uuid();
        DB::table('envoi_sequences')->insert(['id' => $sid, 'workspace_id' => $ws, 'nom' => 'Séquence test', 'fenetre_debut' => 9, 'fenetre_fin' => 17]);
        foreach (array_slice([1 => 0, 2 => 5, 3 => 5], 0, $etapes, true) as $rang => $delai) {
            DB::table('envoi_sequence_etapes')->insert(['workspace_id' => $ws, 'sequence_id' => $sid, 'rang' => $rang, 'delai_jours_ouvres' => $delai, 'sujet' => "Sujet {$rang}", 'corps' => "Corps {$rang}"]);
        }
        $collecte = $t->lundi->modify('-25 days')->format('c');
        $e = F::fiche($ws, 'ZZ Entreprise', ['country_code' => 'FR']);
        F::lier($ws, $e, F::tag($ws, FichesProtegees::TAG_FEDERATIONS));
        $contact = (int) DB::table('contacts')->insertGetId(['workspace_id' => $ws, 'company_id' => $e, 'last_name' => 'Dupont-test', 'email' => $adresse, 'email_status' => 'valid', 'created_at' => $collecte]);
        DB::table('envoi_verdicts_adresse')->insert(['workspace_id' => $ws, 'empreinte_adresse' => ListeSuppression::empreinte($adresse), 'verdict' => 'valide', 'verifie_le' => $t->lundi->modify('-2 days')->format('c'), 'source' => 'test']);

        return (object) ['ws' => $ws, 'adresse' => $adresse, 'contact' => $contact, 'entreprise' => $e, 'ins' => (new Inscriptions(new LecteurFicheDb))->inscrire($ws, $sid, $contact, $t->lundi)];
    });
}

/** Un tour du séquenceur de PRODUCTION (faux serveur) à l'instant voulu ; `$composeur` remplace le composeur réel. */
function infoCycle(object $d, DateTimeImmutable $quand, ?ComposeurSequence $composeur = null, ?FauxServeurEnvoi $faux = null): array
{
    return WorkspaceContext::run($d->ws, function () use ($d, $quand, $composeur, $faux): array {
        $jour = $quand->format('c');
        DB::table('envoi_domaines')->where('workspace_id', $d->ws)->update(['dmarc_verifie_le' => $jour, 'spf_verifie_le' => $jour, 'dkim_verifie_le' => $jour]);
        $passerelle = new PasserelleLocale($faux ?? new FauxServeurEnvoi, new DepotSocleDb, true, 300, fn () => $quand, $d->ws, 300, fn () => WorkspaceContext::current());
        $source = app(SourceExpeditionDb::class);

        return ($composeur === null ? $source->sequenceurPour($d->ws, $passerelle, new LecteurFicheDb)
            : new Sequenceur($passerelle, new LecteurFicheDb, $composeur, $source->parametresPour($d->ws)))->executer($d->ws, $quand);
    });
}

function infoInjection(object $d, int $etape = 1): string
{
    return (string) DB::table('envoi_injections_locales')->where('workspace_id', $d->ws)->where('cle_idempotence', Sequenceur::cleDepart($d->ins, $etape))->value('id_injection');
}

/** Tire cet événement par le VRAI rangement, sous le rôle applicatif (RLS) sauf mention contraire ; le même numéro est un rejeu. */
function infoEvenement(object $d, string $type, ?string $injection = null, int $seq = 1, string $ws = '', bool $observation = false, string $mode = 'app'): int
{
    $evenement = new EvenementSuivi("e:{$seq}", $seq, $type, $injection ?? infoInjection($d), $observation);
    $tireur = new class($evenement) implements TireurEvenements
    {
        public function __construct(private readonly EvenementSuivi $e) {}

        public function tirer(string $workspaceId, string $source, ?string $curseur, int $limite, DateTimeImmutable $depuis, bool $reprise = false): LotSuivi
        {
            return new LotSuivi([$this->e], (string) $this->e->seq, '0123456789abcdef');
        }
    };

    return BancCampagne::sous($mode, fn (): int => (new TirageEvenements($tireur, app(AppliquerRetour::class), app(Alerte::class)))->tirer($ws === '' ? $d->ws : $ws, 'srv1'));
}

function infoDate(object $d): ?string
{
    $v = DB::table('contacts')->where('id', $d->contact)->value('first_info_at');

    return $v === null ? null : (new DateTimeImmutable((string) $v))->setTimezone(new DateTimeZone('Europe/Paris'))->format('Y-m-d H:i:s');
}

function infoRetour(object $d, ClasseRetour $classe, ?string $code = null): void
{
    $retour = new RetourDetecte($classe, infoInjection($d), $d->adresse, null, 'cle-' . Str::random(8), codeDsn: $code);
    BancCampagne::sous('app', fn () => app(RecepteurRetours::class)->recevoir($d->ws, $retour));
}

/** Le composeur réel, dont la mention est tronquée dans la version « html » ou « texte » (« aucun » : intacte). */
function infoComposeur(object $d, string $defaut): ComposeurSequence
{
    $reel = WorkspaceContext::run($d->ws, fn () => app(SourceExpeditionDb::class)->composeurPour($d->ws));

    return new class($reel, $defaut) implements ComposeurSequence, MentionAttendue
    {
        public function __construct(private readonly ComposeurSequenceMessage $reel, private readonly string $defaut) {}

        public function mentionAttendue(): string
        {
            return $this->reel->mentionAttendue();
        }

        public function composer(DemandeComposition $d): string
        {
            $brut = $this->reel->composer($d);
            $parties = explode('Content-Type: text/html', $brut);
            $vider = fn (string $s): string => str_replace('sans donner de raison', 'sans', (string) preg_replace('/=\r\n/', '', $s));

            return match ($this->defaut) {
                'html' => $parties[0] . 'Content-Type: text/html' . $vider($parties[1]),
                'texte' => $vider($parties[0]) . 'Content-Type: text/html' . $parties[1],
                default => $brut,
            };
        }
    };
}

/**
 * Le serveur accepte le message, puis le processus meurt avant la conclusion ; `$entre` se passe ; la reprise recompose le message et la
 * passerelle répond « déjà accepté » : rien ne repart.
 */
function infoReprise(object $t, object $d, Closure $entre, int $heures = 2, ?ComposeurSequence $composeur = null): void
{
    [$n, $faux] = [0, new FauxServeurEnvoi];
    foreach ([0, $heures] as $h) {
        $quand = $t->lundi->modify("+{$h} hours");
        $t->travelTo($quand);
        $passerelle = new PasserelleLocale($faux, new DepotSocleDb, true, 300, fn () => $quand, $d->ws, 300, fn () => WorkspaceContext::current());
        $serveur = new ServeurEspion(function ($m) use ($passerelle, &$n) {
            $r = $passerelle->injecter($m);

            return ++$n === 1 ? throw new RuntimeException('plantage simulé') : $r;
        });
        WorkspaceContext::run($d->ws, function () use ($d, $quand, $serveur, $composeur, $h): void {
            $jour = $quand->format('c');
            DB::table('envoi_domaines')->where('workspace_id', $d->ws)->update(['dmarc_verifie_le' => $jour, 'spf_verifie_le' => $jour, 'dkim_verifie_le' => $jour]);
            $source = app(SourceExpeditionDb::class);
            $reel = $source->composeurPour($d->ws);
            (new Sequenceur($serveur, new LecteurFicheDb, $h > 0 && $composeur !== null ? $composeur : $reel, $source->parametresPour($d->ws)))->executer($d->ws, $quand);
        });
        if ($h === 0) {
            $entre();
        }
    }
    expect($n)->toBe(2)->and($faux->lireEvenements(null)->evenements)->toHaveCount(1)
        ->and(DB::table('envoi_messages')->where('inscription_id', $d->ins)->value('statut'))->toBe('envoye')
        ->and(DB::table('envoi_journal_commandes')->where('workspace_id', $d->ws)->where('commande', 'information_mention')->count())->toBe(2);
}

/** Réponse de la PORTE d'envoi 40 jours après la collecte, l'adresse ayant été corrigée : null = elle laisserait écrire à la personne. */
function infoPorte(object $t, object $d): ?string
{
    return WorkspaceContext::run($d->ws, function () use ($t, $d): ?string {
        $quand = $t->lundi->modify('+15 days');
        $jour = $quand->format('c');
        DB::table('contacts')->where('id', $d->contact)->update(['email' => 'corrigee@client.example.test', 'email_status' => 'valid']);
        DB::table('envoi_verdicts_adresse')->insert(['workspace_id' => $d->ws, 'empreinte_adresse' => ListeSuppression::empreinte('corrigee@client.example.test'), 'verdict' => 'valide', 'verifie_le' => $jour, 'source' => 'test']);
        DB::table('envoi_domaines')->where('workspace_id', $d->ws)->update(['dmarc_verifie_le' => $jour, 'spf_verifie_le' => $jour, 'dkim_verifie_le' => $jour]);
        $f = (new LecteurFicheDb)->lire($d->ws, $d->contact);

        return EnvoiAutorise::verifier(new DemandeEnvoi($d->ws, $f->email, $f->occurrences, $f->pays, $f->siren, INFO_DOMAINE, 'ZZ SAS', $f->collecteeLe, $f->premiereInfoLe, $f->segment), $quand)->refus;
    });
}

function infoDevientTemoin(object $d): void
{
    DB::table('envoi_temoins')->insert(['workspace_id' => $d->ws, 'empreinte' => EmpreinteTemoin::pourDecision($d->adresse), 'libelle' => 't', 'fournisseur' => 'gmail']);
}

test('LE DÉFAUT : premier message livré avant 30 jours, la relance après 30 jours part ; sans livraison constatée, elle reste fermée', function (string $mode) {
    $b = infoDossier($this, 'autre@client.example.test');
    foreach ([$this->a, $b] as $d) {
        expect(infoCycle($d, $this->lundi))->toBe([Sequenceur::ENVOYE => 1])->and(infoDate($d))->toBeNull(); // accepté par le serveur ≠ livré
    }
    $this->travelTo($this->lundi->modify('+2 days'));
    infoEvenement($this->a, 'livre', mode: $mode);

    // La date du DÉPART, pas celle de la lecture de l'événement ; seulement la bonne personne, dans le bon espace.
    expect(infoDate($this->a))->toBe('2026-11-16 10:00:00')->and(infoDate($b))->toBeNull()
        ->and(DB::table('companies')->where('id', $this->a->entreprise)->value('first_info_at'))->toBeNull();

    $relance = $this->lundi->modify('+8 days'); // 33 jours après la collecte
    expect(infoCycle($this->a, $relance))->toBe([Sequenceur::ENVOYE => 1])->and(infoCycle($b, $relance))->toBe([Sequenceur::REPORTE => 1])
        ->and(DB::table('envoi_messages')->where('inscription_id', $b->ins)->where('etape', 2)->value('refus'))->toBe('art14_information_non_donnee_j30')
        ->and(DB::table('envoi_inscriptions')->where('id', $b->ins)->value('statut'))->toBe('active'); // elle attend la preuve de livraison
})->with(['proprio', 'app']);

test('une seule fois : événement rejoué, relance livrée ou date déjà connue ne changent rien', function () {
    infoCycle($this->a, $this->lundi);
    expect(infoEvenement($this->a, 'livre'))->toBe(1)->and(infoEvenement($this->a, 'livre'))->toBe(0);
    infoEvenement($this->a, 'livre', seq: 2);
    infoCycle($this->a, $this->lundi->modify('+8 days'));
    infoEvenement($this->a, 'livre', infoInjection($this->a, 2), 3);
    expect(infoDate($this->a))->toBe('2026-11-16 10:00:00')
        ->and(DB::table('envoi_journal_commandes')->where('workspace_id', $this->a->ws)->where('commande', 'information_donnee')->orderBy('id')->pluck('cle_idempotence')->all())
        ->toBe([Sequenceur::cleDepart($this->a->ins, 1), Sequenceur::cleDepart($this->a->ins, 2)]); // une par message livré, malgré les rejeux

    $b = infoDossier($this, 'connu@client.example.test');
    DB::table('contacts')->where('id', $b->contact)->update(['first_info_at' => '2026-11-01 09:00:00+01']);
    infoCycle($b, $this->lundi);
    infoEvenement($b, 'livre');
    infoEvenement($b, 'rebond_dur', seq: 2); // le rebond ne retire que la date posée par CE message
    expect(infoDate($b))->toBe('2026-11-01 09:00:00');
});

test('seul « livre » informe : ni acceptation, ni report, ni refus, ni événement d’un autre espace ou inconnu', function () {
    infoCycle($this->a, $this->lundi);
    foreach (['reception', 'report', 'inconnu', 'alerte_config', 'rebond_mou'] as $i => $type) {
        infoEvenement($this->a, $type, seq: $i + 1);
        expect(infoDate($this->a))->toBeNull($type);
    }

    $b = infoDossier($this, 'voisin@client.example.test');
    infoCycle($b, $this->lundi);
    infoEvenement($b, 'livre', infoInjection($b), 9, $this->a->ws, mode: 'proprio'); // l'identifiant de B lu par l'espace A
    infoEvenement($b, 'livre', (string) Str::uuid(), 1);
    infoEvenement($b, 'livre', '', 2);
    expect(infoDate($b))->toBeNull()->and(infoDate($this->a))->toBeNull();

    DB::table('envoi_messages')->where('inscription_id', $b->ins)->update(['statut' => 'refuse']);
    infoEvenement($b, 'livre', seq: 3); // contradictoire : on ne conclut pas
    expect(infoDate($b))->toBeNull();
});

test('sans la mention complète dans les DEUX versions du message, rien n’est noté', function (string $defaut) {
    expect(infoCycle($this->a, $this->lundi, infoComposeur($this->a, $defaut)))->toBe([Sequenceur::ENVOYE => 1]);
    infoEvenement($this->a, 'livre');
    expect(infoDate($this->a) !== null)->toBe($defaut === 'aucun');
})->with(['html', 'texte', 'aucun']);

test('message parti à un témoin, repli sur l’adresse générale, adresse changée ou fiche retirée : rien n’est noté', function (string $cas) {
    if ($cas === 'repli') {
        $this->a = infoDossier($this, 'contact@client.example.test', 1);
    }
    if ($cas === 'temoin') {
        infoDevientTemoin($this->a);
    }
    expect(infoCycle($this->a, $this->lundi))->toBe([Sequenceur::ENVOYE => 1]);
    match ($cas) {
        // Colonne figée à l'inscription : gardes suspendues le temps de la poser.
        'repli' => DB::unprepared("SET LOCAL session_replication_role = replica; UPDATE envoi_inscriptions SET repli_generique = true WHERE id = '{$this->a->ins}'; SET LOCAL session_replication_role = origin"),
        'adresse' => DB::table('contacts')->where('id', $this->a->contact)->update(['email' => 'nouvelle@client.example.test']),
        'retiree' => DB::table('contacts')->where('id', $this->a->contact)->update(['deleted_at' => now()]),
        default => null,
    };
    infoEvenement($this->a, 'livre');
    expect(infoDate($this->a))->toBeNull();
})->with(['temoin', 'repli', 'adresse', 'retiree']);

test('rebond APRÈS la livraison : la date posée par ce message est retirée, sa trace reste, un « livré » rejoué ne la remet pas', function (string $voie) {
    infoCycle($this->a, $this->lundi);
    infoEvenement($this->a, 'livre');
    expect(infoDate($this->a))->not->toBeNull();

    match ($voie) {
        'serveur dur' => infoEvenement($this->a, 'rebond_dur', seq: 2),
        'serveur observé' => infoEvenement($this->a, 'rebond_dur', seq: 2, observation: true),
        'serveur mou' => infoEvenement($this->a, 'rebond_mou', seq: 2),
        'serveur authentification' => infoEvenement($this->a, 'alerte_config', seq: 2),
        'serveur sans règle' => infoEvenement($this->a, 'inconnu', seq: 2),
        'relève politique' => infoRetour($this->a, ClasseRetour::AutoReponse, '5.7.1'),
        'relève dur' => infoRetour($this->a, ClasseRetour::RebondDur),
        default => infoRetour($this->a, ClasseRetour::RebondMou),
    };
    expect(infoDate($this->a))->toBeNull();
    infoEvenement($this->a, 'livre', seq: 3);
    infoRetour($this->a, ClasseRetour::RebondMou);
    expect(infoDate($this->a))->toBeNull();

    $traces = DB::table('envoi_journal_commandes')->where('workspace_id', $this->a->ws)->where('commande', 'like', 'information_%')->orderBy('id')->get(['commande', 'details']);
    expect($traces->pluck('commande')->all())->toBe(['information_mention', 'information_donnee', 'information_rebond', 'information_retiree'])
        ->and($traces->toJson())->not->toContain('@')->and($traces->last()->details)->toContain('2026-11-16T10:00:00');
})->with(['serveur dur', 'serveur observé', 'serveur mou', 'serveur authentification', 'serveur sans règle', 'relève dur', 'relève politique', 'relève mou']);

test('date corrigée à la main après la livraison : un rebond ne la retire pas', function () {
    infoCycle($this->a, $this->lundi);
    infoEvenement($this->a, 'livre');
    DB::table('contacts')->where('id', $this->a->contact)->update(['first_info_at' => '2026-11-02 09:00:00+01']);
    infoEvenement($this->a, 'rebond_dur', seq: 2);
    expect(infoDate($this->a))->toBe('2026-11-02 09:00:00');
});

test('date plus tardive venue d’ailleurs : une livraison ne la fait pas reculer', function () {
    infoCycle($this->a, $this->lundi);
    DB::table('contacts')->where('id', $this->a->contact)->update(['first_info_at' => '2026-11-20 09:00:00+01']);
    infoEvenement($this->a, 'livre');
    expect(infoDate($this->a))->toBe('2026-11-20 09:00:00');
});

test('message d’abord retenu, parti le lendemain : la date est celle du vrai départ', function () {
    $faux = new FauxServeurEnvoi;
    $faux->pause();
    expect(infoCycle($this->a, $this->lundi, null, $faux))->toBe([Sequenceur::REPORTE => 1]);
    infoEvenement($this->a, 'livre'); // contradictoire avec « retenu » : rien
    expect(infoDate($this->a))->toBeNull();
    $faux->reprise();
    expect(infoCycle($this->a, $this->lundi->modify('+1 day +1 hour'), null, $faux))->toBe([Sequenceur::ENVOYE => 1]);
    infoEvenement($this->a, 'livre', seq: 2);
    expect(infoDate($this->a))->toBe('2026-11-17 11:00:00');
});

test('plantage puis reprise du même message : la date est celle de la dernière tentative, jamais plus tôt que le vrai départ', function () {
    $n = 0;
    $serveur = new ServeurEspion(function () use (&$n) {
        return ++$n === 1 ? throw new RuntimeException('plantage simulé') : ResultatInjection::accepte('srv-2');
    });
    foreach ([0, 2] as $heures) {
        $quand = $this->lundi->modify("+{$heures} hours");
        $jour = $quand->format('c');
        DB::table('envoi_domaines')->where('workspace_id', $this->a->ws)->update(['dmarc_verifie_le' => $jour, 'spf_verifie_le' => $jour, 'dkim_verifie_le' => $jour]);
        WorkspaceContext::run($this->a->ws, fn () => app(SourceExpeditionDb::class)->sequenceurPour($this->a->ws, $serveur, new LecteurFicheDb)->executer($this->a->ws, $quand));
    }
    infoEvenement($this->a, 'livre');
    expect($n)->toBe(2)->and(infoDate($this->a))->toBe('2026-11-16 12:00:00');
});

test('plantage, livraison, reprise, puis rebond : la date posée est retirée et la personne reste fermée à 30 jours', function (string $voie, string $reprise) {
    infoReprise($this, $this->a, function () use ($reprise): void {
        infoEvenement($this->a, 'livre');
        expect(infoDate($this->a))->toBe('2026-11-16 10:00:00');
        if ($reprise === 'devenue témoin') {
            infoDevientTemoin($this->a);
        }
    }, composeur: $reprise === 'mention incomplète' ? infoComposeur($this->a, 'html') : null);
    match ($voie) {
        'serveur dur' => infoEvenement($this->a, 'rebond_dur', seq: 2),
        'serveur mou' => infoEvenement($this->a, 'rebond_mou', seq: 2),
        'relève dur' => infoRetour($this->a, ClasseRetour::RebondDur),
        default => infoRetour($this->a, ClasseRetour::RebondMou),
    };
    expect(infoDate($this->a))->toBeNull()->and(infoPorte($this, $this->a))->toBe(EnvoiAutorise::ART14_DEPASSE);
})->with(['serveur dur', 'serveur mou', 'relève dur', 'relève mou'])->with(['ordinaire', 'devenue témoin', 'mention incomplète']);

test('plantage, rebond, reprise trois jours plus tard, puis « livré » : le rebond est toujours vu, la personne reste fermée', function () {
    infoReprise($this, $this->a, fn () => infoEvenement($this->a, 'rebond_mou'), 72);
    infoEvenement($this->a, 'livre', seq: 2);
    expect(infoDate($this->a))->toBeNull()->and(infoPorte($this, $this->a))->toBe(EnvoiAutorise::ART14_DEPASSE);
});

test('contrôle : sans rebond, la même reprise garde la date et la porte laisse écrire après 30 jours', function () {
    infoReprise($this, $this->a, fn () => infoEvenement($this->a, 'livre'));
    infoEvenement($this->a, 'livre', seq: 2);
    expect(infoDate($this->a))->toBe('2026-11-16 10:00:00')->and(infoPorte($this, $this->a))->toBeNull();
});

test('deux messages livrés : la date la plus ancienne gagne, et le rebond du premier laisse celle du second', function (bool $ordre) {
    DB::table('contacts')->where('id', $this->a->contact)->update(['created_at' => $this->lundi->modify('-5 days')->format('c')]);
    infoCycle($this->a, $this->lundi);
    $this->travelTo($this->lundi->modify('+7 days'));
    expect(infoCycle($this->a, $this->lundi->modify('+7 days')))->toBe([Sequenceur::ENVOYE => 1]);
    foreach ($ordre ? [1, 2] : [2, 1] as $i => $etape) {
        infoEvenement($this->a, 'livre', infoInjection($this->a, $etape), $i + 1);
    }
    expect(infoDate($this->a))->toBe('2026-11-16 10:00:00');
    infoEvenement($this->a, 'rebond_mou', infoInjection($this->a, 1), 3);
    expect(infoDate($this->a))->toBe('2026-11-23 10:00:00');
    infoEvenement($this->a, 'rebond_mou', infoInjection($this->a, 2), 4);
    expect(infoDate($this->a))->toBeNull();
})->with(['dans l’ordre' => [true], 'second lu d’abord' => [false]]);

test('rebond AVANT la livraison : rien n’est noté ; une réponse humaine, elle, ne retire rien', function () {
    infoCycle($this->a, $this->lundi);
    infoRetour($this->a, ClasseRetour::RebondDur);
    infoEvenement($this->a, 'livre');
    expect(infoDate($this->a))->toBeNull();

    $b = infoDossier($this, 'repond@client.example.test');
    infoCycle($b, $this->lundi);
    infoEvenement($b, 'livre');
    infoRetour($b, ClasseRetour::ReponseHumaine);
    infoRetour($b, ClasseRetour::AutoReponse);
    infoRetour($b, ClasseRetour::AutoReponse, '2.1.5'); // accusé de remise
    expect(infoDate($b))->toBe('2026-11-16 10:00:00');
});

test('même transaction : si le rangement de l’événement échoue ensuite, la date n’est pas posée', function () {
    infoCycle($this->a, $this->lundi);
    DB::beginTransaction();
    infoEvenement($this->a, 'livre');
    expect(infoDate($this->a))->not->toBeNull();
    DB::rollBack();
    expect(infoDate($this->a))->toBeNull()->and(DB::table('envoi_evenements_serveur')->where('workspace_id', $this->a->ws)->count())->toBe(0);
});

test('compte par espace, en lecture seule et sans donnée personnelle : même frontière de 30 jours que la porte d’envoi', function () {
    $ligne = ['workspace_id' => $this->a->ws, 'company_id' => $this->a->entreprise];
    $jour = now()->startOfDay();
    foreach ([[29, null, 'x'], [30, null, 'y'], [31, null, null], [90, -5, 'z'], [90, 5, null], [-2, null, null]] as $i => [$age, $info, $local]) {
        DB::table('contacts')->insert($ligne + ['last_name' => "Secret{$i}", 'email' => $local === null ? null : "{$local}@secret.example.test",
            'created_at' => $jour->copy()->subDays($age)->addHours(1), 'first_info_at' => $info === null ? null : now()->addDays($info)]);
    }
    DB::table('contacts')->insert($ligne + ['last_name' => 'Retire', 'created_at' => $jour->copy()->subDays(50), 'deleted_at' => now()]);
    $avant = DB::table('contacts')->orderBy('id')->get()->toJson();
    $sql = [];
    DB::listen(function ($q) use (&$sql): void {
        $sql[] = $q->sql;
    });

    expect(Artisan::call('crm:mesure:couverture-contacts', ['--information' => true]))->toBe(0);
    $sortie = Artisan::output();
    $comptes = array_keys(preg_grep('/FROM contacts/', $sql));
    foreach ($comptes as $i) { // chaque compte : lecture seule et durée bornée, juste avant
        expect(array_slice($sql, $i - 2, 2))->toBe(['SET TRANSACTION READ ONLY', "SET LOCAL statement_timeout = '300s'"]);
    }
    expect($comptes)->not->toBeEmpty()->and($sortie)->toContain('fiches, pas sur des personnes');
    // moins de 30 j : 25 (dossier) et 29 ; 30 et plus : 30, 31, et « informé » dans le futur ; dont avec e-mail : 1 ; informé : 1 ; date future : 1.
    expect($sortie)->toMatch('/' . $this->a->ws . '\s*\|\s*2\s*\|\s*3\s*\|\s*1\s*\|\s*1\s*\|\s*1\s*\|/')
        ->and($sortie)->not->toContain('@')->not->toContain('Secret')->not->toContain('Dupont')
        ->and(DB::table('contacts')->orderBy('id')->get()->toJson())->toBe($avant);
});

/** Un passage du séquenceur ; `$meurt` : le processus s'arrête juste après la réponse de la passerelle. */
function infoPassage(object $t, object $d, ServeurEnvoi $faux, int $heures, bool $meurt = false, ?ComposeurSequence $composeur = null): array
{
    $quand = $t->lundi->modify("+{$heures} hours");
    $t->travelTo($quand);
    $passerelle = new PasserelleLocale($faux, new DepotSocleDb, true, 300, fn () => $quand, $d->ws, 300, fn () => WorkspaceContext::current());
    $serveur = $meurt ? new ServeurEspion(function ($m) use ($passerelle) {
        try {
            $passerelle->injecter($m);
        } finally {
            throw new RuntimeException('plantage simulé');
        }
    }) : $passerelle;

    return WorkspaceContext::run($d->ws, function () use ($d, $quand, $serveur, $composeur): array {
        $jour = $quand->format('c');
        DB::table('envoi_domaines')->where('workspace_id', $d->ws)->update(['dmarc_verifie_le' => $jour, 'spf_verifie_le' => $jour, 'dkim_verifie_le' => $jour]);
        DB::table('envoi_verdicts_adresse')->insert(['workspace_id' => $d->ws, 'empreinte_adresse' => ListeSuppression::empreinte($d->adresse), 'verdict' => 'valide', 'verifie_le' => $jour, 'source' => 'test']);
        $source = app(SourceExpeditionDb::class);

        return (new Sequenceur($serveur, new LecteurFicheDb, $composeur ?? $source->composeurPour($d->ws), $source->parametresPour($d->ws)))->executer($d->ws, $quand);
    });
}

test('accepté, plantage, porte refermée, reprise reportée : « livré » lu ensuite date l’information du VRAI départ, et rien ne repart', function (string $porte) {
    $faux = new FauxServeurEnvoi;
    $depot = new DepotSocleDb;
    infoPassage($this, $this->a, $faux, 0, meurt: true);
    $porte === 'témoins' ? $depot->rallumerTemoins($this->a->ws, 'test', 'Doute sur un message.', null) : $depot->armerToutArreter($this->a->ws, 'test');
    expect(infoPassage($this, $this->a, $faux, 2))->toBe([Sequenceur::REPORTE => 1])
        ->and(DB::table('envoi_messages')->where('inscription_id', $this->a->ins)->value('statut'))->toBe('reporte')->and(infoDate($this->a))->toBeNull();

    infoEvenement($this->a, 'livre');
    expect(infoDate($this->a))->toBe('2026-11-16 10:00:00');

    // Porte rouverte : le message se conclut sans repartir, la date reste ; un rebond la retire toujours.
    $porte === 'témoins' ? $depot->eteindreTemoins($this->a->ws, 'test') : $depot->leverToutArreter($this->a->ws, 'test');
    expect(infoPassage($this, $this->a, $faux, 26))->toBe([Sequenceur::ENVOYE => 1])->and($faux->lireEvenements(null)->evenements)->toHaveCount(1)->and(infoDate($this->a))->toBe('2026-11-16 10:00:00');
    infoEvenement($this->a, 'rebond_mou', seq: 2);
    expect(infoDate($this->a))->toBeNull();
})->with(['témoins', 'tout arrêter']);

test('accepté avec la mention, plantage, recomposé autrement : « livré » lu après la reprise est noté, au vrai départ', function (string $reprise) {
    infoReprise($this, $this->a, fn () => $reprise === 'devenue témoin' && infoDevientTemoin($this->a), composeur: $reprise === 'mention incomplète' ? infoComposeur($this->a, 'html') : null);
    infoEvenement($this->a, 'livre');
    expect(infoDate($this->a))->toBe('2026-11-16 10:00:00')->and(infoPorte($this, $this->a))->toBeNull();
})->with(['ordinaire', 'devenue témoin', 'mention incomplète']);

test('accepté SANS la mention, puis recomposé avec : le message parti n’informait pas, rien n’est noté', function () {
    $faux = new FauxServeurEnvoi;
    infoPassage($this, $this->a, $faux, 0, true, infoComposeur($this->a, 'html'));
    infoPassage($this, $this->a, $faux, 2);
    infoEvenement($this->a, 'livre');
    expect(DB::table('envoi_messages')->where('inscription_id', $this->a->ins)->value('statut'))->toBe('envoye')->and(infoDate($this->a))->toBeNull();
});

test('première composition sans la mention, issue inconnue, puis reprise complète : on ne sait pas laquelle est partie, rien n’est noté', function () {
    $n = 0;
    $serveur = new ServeurEspion(function () use (&$n) {
        return ++$n === 1 ? throw new RuntimeException('plantage simulé') : ResultatInjection::accepte('srv-2');
    });
    foreach ([[0, infoComposeur($this->a, 'html')], [2, infoComposeur($this->a, 'aucun')]] as [$heures, $composeur]) {
        $quand = $this->lundi->modify("+{$heures} hours");
        WorkspaceContext::run($this->a->ws, function () use ($quand, $serveur, $composeur): void {
            $jour = $quand->format('c');
            DB::table('envoi_domaines')->where('workspace_id', $this->a->ws)->update(['dmarc_verifie_le' => $jour, 'spf_verifie_le' => $jour, 'dkim_verifie_le' => $jour]);
            (new Sequenceur($serveur, new LecteurFicheDb, $composeur, app(SourceExpeditionDb::class)->parametresPour($this->a->ws)))->executer($this->a->ws, $quand);
        });
    }
    infoEvenement($this->a, 'livre');
    expect($n)->toBe(2)->and(DB::table('envoi_messages')->where('inscription_id', $this->a->ins)->value('statut'))->toBe('envoye')->and(infoDate($this->a))->toBeNull();
});

test('trois messages livrés : le rebond du premier laisse la plus ANCIENNE des deux autres dates', function (array $ordre) {
    $d = infoDossier($this, 'trois@client.example.test', 3);
    DB::table('contacts')->where('id', $d->contact)->update(['created_at' => $this->lundi->modify('-5 days')->format('c')]);
    foreach ([0, 7 * 24, 14 * 24] as $heures) {
        expect(infoPassage($this, $d, new FauxServeurEnvoi, $heures))->toBe([Sequenceur::ENVOYE => 1]);
    }
    foreach ($ordre as $i => $etape) {
        infoEvenement($d, 'livre', infoInjection($d, $etape), $i + 1);
    }
    expect(infoDate($d))->toBe('2026-11-16 10:00:00');
    infoEvenement($d, 'rebond_mou', infoInjection($d, 1), 4);
    expect(infoDate($d))->toBe('2026-11-23 10:00:00');
})->with(['dans l’ordre' => [[1, 2, 3]], 'le troisième d’abord' => [[3, 1, 2]]]);

/** Serveur qui dédoublonne : le premier appel est coupé (issue inconnue), les suivants sont acceptés. */
function infoServeurCoupe(): ServeurEspion
{
    return new ServeurEspionDedoublonneur(fn ($m, ServeurEspion $s) => $s->appels === 1 ? throw new RuntimeException('coupure') : ResultatInjection::accepte('srv-2'));
}

test('issue inconnue avec la mention, recomposé sans, puis confirmé : on ne sait pas lequel est parti, rien n’est noté', function () {
    $serveur = infoServeurCoupe();
    infoPassage($this, $this->a, $serveur, 0, meurt: true);
    expect(infoPassage($this, $this->a, $serveur, 2, false, infoComposeur($this->a, 'html')))->toBe([Sequenceur::ENVOYE => 1])->and($serveur->appels)->toBe(2);
    infoEvenement($this->a, 'livre');
    expect(infoDate($this->a))->toBeNull();
});

test('issue inconnue, puis acceptation CONFIRMÉE et plantage ; recomposé ensuite sans la mention : la date est celle d’avant la confirmation', function () {
    $serveur = infoServeurCoupe();
    infoPassage($this, $this->a, $serveur, 0, meurt: true);
    infoPassage($this, $this->a, $serveur, 2, meurt: true);
    expect(DB::table('envoi_journal_commandes')->where('workspace_id', $this->a->ws)->where('commande', 'injection_confirmee')->count())->toBe(1);
    expect(infoPassage($this, $this->a, $serveur, 5, false, infoComposeur($this->a, 'html')))->toBe([Sequenceur::ENVOYE => 1])->and($serveur->appels)->toBe(2);
    infoEvenement($this->a, 'livre');
    expect(infoDate($this->a))->toBe('2026-11-16 12:00:00');
});

test('place rendue puis reprise (« ~2 »), acceptée, plantage, recomposé sans la mention : c’est l’acceptation de la SECONDE place qui compte', function () {
    $faux = new FauxServeurEnvoi;
    $faux->pause();
    expect(infoPassage($this, $this->a, $faux, 0))->toBe([Sequenceur::REPORTE => 1]);
    $faux->reprise();
    infoPassage($this, $this->a, $faux, 25, meurt: true);
    $cle = Sequenceur::cleDepart($this->a->ins, 1);
    expect((new DepotSocleDb)->cleReservation($this->a->ws, $cle))->toBe($cle . '~2');
    expect(infoPassage($this, $this->a, $faux, 27, false, infoComposeur($this->a, 'html')))->toBe([Sequenceur::ENVOYE => 1]);
    infoEvenement($this->a, 'livre');
    expect(infoDate($this->a))->toBe('2026-11-17 11:00:00');
});

test('lecture de l’acceptation : chaque requête prend l’index unique de sa commande, même avec un gros journal', function () {
    infoCycle($this->a, $this->lundi);
    foreach (['injection_issue', 'injection_confirmee'] as $commande) {
        DB::insert("INSERT INTO envoi_journal_commandes (workspace_id, commande, auteur, jour, cle_idempotence, statut) SELECT ?, ?, 'passerelle', '2026-11-16', 'zz-' || n, 'acceptee' FROM generate_series(1, 3000) n", [$this->a->ws, $commande]);
    }
    DB::statement('ANALYZE envoi_journal_commandes');
    $requetes = [];
    DB::listen(function ($q) use (&$requetes): void {
        if (in_array('acceptee', $q->bindings, true) && array_intersect(['injection_issue', 'injection_confirmee'], $q->bindings) !== []) {
            $requetes[] = [$q->sql, $q->bindings];
        }
    });
    infoEvenement($this->a, 'livre', (string) DB::table('envoi_injections_locales')->where('cle_idempotence', Sequenceur::cleDepart($this->a->ins, 1))->value('id_injection'), mode: 'proprio');
    expect(infoDate($this->a))->not->toBeNull()->and($requetes)->not->toBeEmpty();
    foreach ($requetes as [$sql, $valeurs]) {
        $plan = implode("\n", array_column(DB::select('EXPLAIN ' . $sql, $valeurs), 'QUERY PLAN'));
        expect($plan)->toMatch('/envoi_journal_commandes_injection_(issue|confirmee)_uniq/');
    }
});
