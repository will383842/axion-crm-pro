<?php

/**
 * Type « entreprises » OUVERT : ni l'apporteur ni son entreprise ne sont inscrits ou servis, fiches fusionnées, ajout tardif et relances
 * compris ; un espace n'influence pas l'autre ; seule la commande ouvre le type. Données fictives (`*.example.test`), serveur simulé.
 */

use App\Crm\Campagnes\EligibiliteAdresse;
use App\Crm\Campagnes\Segments;
use App\Crm\Doublons\FusionFiches;
use App\Crm\Doublons\Rapprochement;
use App\Envoi\Campagnes\DepotCampagnes;
use App\Envoi\Campagnes\LotDestinataires;
use App\Envoi\Campagnes\SelectionDestinataires;
use App\Envoi\Depot\DepotSocleDb;
use App\Envoi\Gardes\EnvoiAutorise;
use App\Envoi\PasserelleLocale;
use App\Envoi\Sequence\ComposeurSequence;
use App\Envoi\Sequence\DemandeComposition;
use App\Envoi\Sequence\Inscriptions;
use App\Envoi\Sequence\LecteurFicheDb;
use App\Envoi\Sequence\ParametresExpedition;
use App\Envoi\Sequence\Sequenceur;
use App\Envoi\Simulateur\FauxServeurEnvoi;
use App\Socle\Espace\FonctionsEspace;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Support\AuteurRegistre;
use Tests\Support\DoublonsFixtures as F;
use Tests\Support\EntreprisesOrdinaires as O;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class)->group('envoi', 'rgpd');

const ATO_DOMAINE = 'zz-envoi.example.invalid';

beforeEach(function () {
    $this->lundi = new DateTimeImmutable('2026-11-16 10:00:00', new DateTimeZone('Europe/Paris'));
    $this->maintenant = $this->lundi;
    Carbon::setTestNow(Carbon::instance($this->lundi));
    $this->ws = AuteurRegistre::espace('zz-ato');
    config(['crm.ingest.business_workspace' => F::slug($this->ws)]);
    $this->reseau = (string) DB::table('workspaces')->where('slug', 'reseau-apporteurs')->value('id');
    (new DepotSocleDb)->eteindreTemoins($this->ws, 'test-ato');
    WorkspaceContext::set($this->ws);
    DB::table('envoi_domaines')->insert(['workspace_id' => $this->ws, 'nom' => ATO_DOMAINE, 'achete_le' => '2026-01-01']);
    $this->faux = new FauxServeurEnvoi;
});

afterEach(function () {
    WorkspaceContext::clear();
    Carbon::setTestNow();
});

/** @param  list<string>  $adresses */
function atoApporteur(object $t, array $adresses): void
{
    DB::table('reseau_apporteurs')->insert(['id' => $id = (string) Str::uuid(), 'workspace_id' => $t->reseau, 'reference_externe' => 'ato-ref-' . substr($id, 0, 12),
        'type' => 'societe', 'statut' => 'actif', 'empreintes' => '{' . implode(',', array_map(ListeSuppression::empreinte(...), $adresses)) . '}']);
}

/**
 * Une entreprise ordinaire (le type est ouvert par `EntreprisesOrdinaires`) et ses personnes.
 *
 * @param  list<string>  $emails
 * @param  array<string, mixed>  $plus
 * @return array{0: int, 1: list<int>} entreprise, contacts
 */
function atoFiche(string $ws, array $emails, array $plus = []): array
{
    $le = now()->subDays(3);
    $e = F::fiche($ws, 'ZZ Entreprise', O::fiche($ws, $plus + ['country_code' => 'FR', 'relation_type' => 'prospect', 'lifecycle_stage' => 'nouveau', 'first_info_at' => $le]));
    $contacts = [];
    foreach ($emails as $email) {
        $contacts[] = (int) DB::table('contacts')->insertGetId(['workspace_id' => $ws, 'company_id' => $e, 'last_name' => 'Fictif-' . Str::random(6),
            'email' => $email, 'email_status' => 'valid', 'created_at' => $le, 'first_info_at' => $le]);
        DB::table('envoi_verdicts_adresse')->insert(['workspace_id' => $ws, 'empreinte_adresse' => ListeSuppression::empreinte($email), 'verdict' => 'valide', 'verifie_le' => now()->subDay(), 'source' => 'test']);
    }

    return [$e, $contacts];
}

/** Sélection d'une liste d'entreprises, sous le rôle ordinaire de la base si `$app`. */
function atoLot(object $t, array $entreprises, bool $app = false): LotDestinataires
{
    $liste = (string) DB::table('listes_manuelles')->insertGetId(['workspace_id' => $t->ws, 'nom' => 'Liste ' . Str::random(6)]);
    foreach ($entreprises as $e) {
        DB::table('listes_manuelles_membres')->insert(['company_id' => $e, 'contact_id' => null, 'workspace_id' => $t->ws, 'liste_id' => $liste, 'origine' => 'coche']);
    }
    $campagne = app(DepotCampagnes::class)->creer($t->ws, 'Campagne fictive', ['type' => 'liste', 'reference' => $liste, 'libelle' => 'Cible fictive'], [], 1, [], 'test');
    if ($app) {
        DB::statement('SET LOCAL ROLE "' . str_replace('"', '""', (string) config('database.connections.pgsql_app.username')) . '"');
    }
    try {
        return (new SelectionDestinataires)->lot($t->ws, $campagne, 'entreprises');
    } finally {
        if ($app) {
            DB::statement('RESET ROLE');
        }
    }
}

/** @return list<int> */
function atoRetenues(LotDestinataires $lot): array
{
    return array_map(static fn ($d): int => (int) $d->entrepriseId, $lot->destinataires);
}

function atoInscrire(object $t, int $contact): string
{
    $sequence = (string) Str::uuid();
    DB::table('envoi_sequences')->insert(['id' => $sequence, 'workspace_id' => $t->ws, 'nom' => 'Séquence fictive', 'fenetre_debut' => 9, 'fenetre_fin' => 17]);
    foreach ([1 => 0, 2 => 2] as $rang => $delai) {
        DB::table('envoi_sequence_etapes')->insert(['workspace_id' => $t->ws, 'sequence_id' => $sequence, 'rang' => $rang, 'delai_jours_ouvres' => $delai, 'sujet' => 'Sujet ' . $rang, 'corps' => 'Corps ' . $sequence]);
    }

    return (new Inscriptions(new LecteurFicheDb))->inscrire($t->ws, $sequence, $contact, $t->maintenant);
}

function atoTraiter(object $t, string $inscription): string
{
    DB::table('envoi_domaines')->where('workspace_id', $t->ws)->update(array_fill_keys(['dmarc_verifie_le', 'spf_verifie_le', 'dkim_verifie_le'], $t->maintenant->format('c')));
    $composeur = new class implements ComposeurSequence
    {
        public function composer(DemandeComposition $d): string
        {
            return "Message-ID: {$d->messageId}\r\nSubject: {$d->sujet}\r\n\r\n{$d->corps}";
        }
    };

    return (new Sequenceur(
        new PasserelleLocale($t->faux, new DepotSocleDb, true, 300, fn () => $t->maintenant, $t->ws, 300, fn () => WorkspaceContext::current()),
        new LecteurFicheDb,
        $composeur,
        new ParametresExpedition(ATO_DOMAINE, 'from@' . ATO_DOMAINE, 'ZZ Expediteur SAS'),
    ))->traiter($t->ws, $inscription, $t->maintenant);
}

test('fiche fusionnée : l’apporteur connu par la seule adresse générale de l’absorbée ; son entreprise reste écartée, à la sélection et au départ', function () {
    [$garde, $c] = atoFiche($this->ws, ['collegue@gardee.example.test'], ['email_generic' => 'contact@gardee.example.test']);
    $absorbee = F::sansSiren($this->ws, 'ZZ Entreprise', ['email_generic' => 'patron@absorbee.example.test']);
    [$libre] = atoFiche($this->ws, ['lea.libre@libre.example.test']);
    atoApporteur($this, ['patron@absorbee.example.test']);
    $fusion = app(FusionFiches::class)->fusionner($this->ws, $garde, $absorbee, Rapprochement::NOM_CP, FusionFiches::MODE_MANUEL);

    $lot = atoLot($this, [$garde, $libre]);

    expect($fusion)->not->toBeNull()->and(atoRetenues($lot))->toBe([$libre])->and($lot->compteurs[EligibiliteAdresse::HORS_PROSPECTION])->toBe(1)
        ->and((new LecteurFicheDb)->lire($this->ws, $c[0])?->segment)->toBeNull();
});

test('par domaine : l’apporteur connu par l’adresse générale peu courante d’une autre fiche', function () {
    [$sienne, $c] = atoFiche($this->ws, ['collegue@groupe-sien.example.test']);
    [$libre] = atoFiche($this->ws, ['lea.libre@libre.example.test']);
    atoFiche($this->ws, [], ['email_generic' => 'Atelier@Groupe-Sien.example.test']);
    atoApporteur($this, ['atelier@groupe-sien.example.test']);

    expect(atoRetenues(atoLot($this, [$sienne, $libre])))->toBe([$libre])
        ->and((new LecteurFicheDb)->lire($this->ws, $c[0])?->segment)->toBeNull();
});

test('ajouté APRÈS la préparation : ni lui, ni son collègue, ni une personne à son domaine ne sont servis ; un autre part', function (int $cas) {
    [, [$lui, $collegue]] = atoFiche($this->ws, ['patron@tardif.example.test', 'collegue@autre-domaine.example.test']);
    [, [$memeDomaine]] = atoFiche($this->ws, ['voisin@tardif.example.test']);
    [, [$libre]] = atoFiche($this->ws, ['lea.libre@libre.example.test']);
    $vise = atoInscrire($this, [$lui, $collegue, $memeDomaine][$cas]);
    $temoin = atoInscrire($this, $libre);
    atoApporteur($this, ['patron@tardif.example.test']);

    expect(atoTraiter($this, $vise))->toBe(Sequenceur::REFUSE)->and($this->faux->appels)->toBe(0)
        ->and(DB::table('envoi_inscriptions')->where('id', $vise)->value('motif_arret'))->toBe('garde:' . EnvoiAutorise::SEGMENT_INCONNU)
        ->and(atoTraiter($this, $temoin))->toBe(Sequenceur::ENVOYE)->and($this->faux->appels)->toBe(1);
})->with(['lui' => 0, 'son collègue' => 1, 'à son domaine' => 2]);

test('relance : le premier message est parti, son collègue devient apporteur, la relance ne part jamais', function () {
    [, [$c]] = atoFiche($this->ws, ['collegue@relance.example.test', 'zz.apporteur.fictif@gmail.com']);
    $inscription = atoInscrire($this, $c);
    expect(atoTraiter($this, $inscription))->toBe(Sequenceur::ENVOYE);
    atoApporteur($this, ['zz.apporteur.fictif@gmail.com']);
    $this->maintenant = $this->lundi->modify('+2 days');
    Carbon::setTestNow(Carbon::instance($this->maintenant));

    expect(atoTraiter($this, $inscription))->toBe(Sequenceur::REFUSE)->and($this->faux->appels)->toBe(1);
});

test('type FERMÉ : le collègue d’un apporteur attend comme les autres, sans être arrêté, et rien n’est lu pour le relier ; rouvert, il est refusé', function () {
    [$sienne, [$c]] = atoFiche($this->ws, ['collegue@ferme.example.test', 'zz.apporteur.fictif@gmail.com']);
    DB::table('contacts')->where('email', 'zz.apporteur.fictif@gmail.com')->update(['deleted_at' => now()]); // vivant, il serait compté pour lui-même
    atoApporteur($this, ['zz.apporteur.fictif@gmail.com']);
    FonctionsEspace::regler($this->ws, Segments::ENTREPRISES, false);
    DB::enableQueryLog();

    $lot = atoLot($this, [$sienne]);
    $inscription = atoInscrire($this, $c);
    $issue = atoTraiter($this, $inscription);

    $relie = array_filter(array_column(DB::getQueryLog(), 'query'), static fn (string $q): bool => str_contains($q, 'split_part(c.email'));
    DB::disableQueryLog();
    expect($lot->destinataires)->toBe([])->and($lot->compteurs[SelectionDestinataires::SEGMENT_FERME])->toBe(1)->and($relie)->toBe([])
        ->and($issue)->toBe(Sequenceur::REPORTE)->and(DB::table('envoi_inscriptions')->where('id', $inscription)->value('statut'))->toBe('active');

    FonctionsEspace::regler($this->ws, Segments::ENTREPRISES, true);
    $this->maintenant = $this->lundi->modify('+2 days');
    Carbon::setTestNow(Carbon::instance($this->maintenant));
    expect(atoTraiter($this, $inscription))->toBe(Sequenceur::REFUSE)->and($this->faux->appels)->toBe(0);
});

test('étanchéité : les fiches d’un autre espace ne relient personne ; un espace tiers ne lit qu’une opposition', function () {
    [$sienne] = atoFiche($this->ws, ['collegue@partage.example.test']);
    $autre = AuteurRegistre::espace('zz-ato-autre');
    WorkspaceContext::run($autre, fn () => atoFiche($autre, ['patron@partage.example.test']));
    atoApporteur($this, ['patron@partage.example.test']);
    WorkspaceContext::set($this->ws);

    expect(atoRetenues(atoLot($this, [$sienne], app: true)))->toBe([$sienne]);

    atoFiche($this->ws, ['patron@partage.example.test']);
    expect(atoLot($this, [$sienne], app: true)->compteurs[EligibiliteAdresse::HORS_PROSPECTION])->toBe(1);
    config(['crm.ingest.business_workspace' => F::slug($autre)]);
    $lot = atoLot($this, [$sienne], app: true);
    expect($lot->destinataires)->toBe([])->and($lot->compteurs[EligibiliteAdresse::HORS_PROSPECTION])->toBe(0)->and($lot->compteurs['opposition'])->toBe(1);
});

test('ouvrir un espace n’ouvre pas l’autre ; 30 jours pile acceptés ; le journal ne porte ni adresse ni empreinte', function () {
    $autre = AuteurRegistre::espace('zz-ato-autre');
    atoApporteur($this, ['patron@secret.example.test']);

    $code = Artisan::call('envoi:segment-entreprises', ['workspace' => $this->ws, 'action' => 'ouvrir', '--auteur' => 'Responsable Fictif', '--motif' => 'Ouverture décidée pour les essais',
        '--confirmation' => 'la liste des apporteurs est complète', '--confirmee-par' => 'Personne Fictive du site', '--confirmee-le' => '2026-10-17']);

    $ligne = DB::table('envoi_journal_commandes')->where('workspace_id', $this->ws)->where('commande', 'segment_entreprises_ouvrir')->sole();
    expect($code)->toBe(0)->and(FonctionsEspace::segmentsOuverts($this->ws))->toBe([Segments::ENTREPRISES])->and(FonctionsEspace::segmentsOuverts($autre))->toBe([])
        ->and(json_encode($ligne))->not->toContain('@')->not->toContain('secret')->not->toContain(ListeSuppression::empreinte('patron@secret.example.test'));
});

test('une seule voie ouvre le type : la commande ; ni route, ni tâche planifiée, ni autre code', function () {
    $regle = $ecrit = $appelle = [];
    foreach ([app_path(), base_path('routes'), config_path()] as $dossier) {
        foreach (File::allFiles($dossier) as $f) {
            $code = php_strip_whitespace($f->getPathname());
            $nom = $f->getFilename();
            if (preg_match('/FonctionsEspace::regler\s*\(/', $code) === 1) {
                $regle[] = $nom;
            }
            if (preg_match("/table\(\s*'fonctions_espace'\s*\)\s*->\s*(insert|update|upsert)/", $code) === 1 || preg_match('/(insert\s+into|update)\s+"?fonctions_espace/i', $code) === 1) {
                $ecrit[] = $nom;
            }
            if (str_contains($code, 'EnvoiSegmentEntreprises::class') || str_contains($code, 'envoi:segment-entreprises')) {
                $appelle[] = $nom;
            }
        }
    }
    sort($ecrit);

    expect($regle)->toBe(['EnvoiSegmentEntreprises.php'])
        // `EssaiABlanc` n'ouvre que les fédérations, dans une transaction toujours défaite.
        ->and($ecrit)->toBe(['EssaiABlanc.php', 'FonctionsEspace.php'])
        ->and($appelle)->toEqualCanonicalizing(['EnvoiSegmentEntreprises.php', 'RegistreCollectes.php']); // le second classe la commande, sans la lancer
});
