<?php

/*
 * Lot 8c — le DÉPART d'une inscription sans contact (adresse générale de la fiche) : un seul message, le pied d'information, chaque garde
 * relue, et ce que voit le pilote. Préparation réelle, faux serveur d'envoi, données fictives (`*.example.test`), aucun réseau.
 */

use App\Crm\Emails\QualificationEmail;
use App\Envoi\Campagnes\ConstructionSequence;
use App\Envoi\Campagnes\DepotCampagnes;
use App\Envoi\Campagnes\DestinatairesCampagne;
use App\Envoi\Campagnes\ExportDestinataires;
use App\Envoi\Campagnes\MaterialisationCampagne;
use App\Envoi\Campagnes\SelectionDestinataires;
use App\Envoi\Contrat\EtatMessage;
use App\Envoi\Contrat\EtatServeur;
use App\Envoi\Contrat\LotEvenements;
use App\Envoi\Contrat\MessageAEnvoyer;
use App\Envoi\Contrat\ResultatInjection;
use App\Envoi\Contrat\SanteServeur;
use App\Envoi\Contrat\ServeurEnvoi;
use App\Envoi\Creation\ServiceMessagesTypes;
use App\Envoi\Depot\DepotSocle;
use App\Envoi\Depot\DepotSocleDb;
use App\Envoi\Desinscription\InscriptionsEnvoi;
use App\Envoi\Desinscription\JetonDesinscription;
use App\Envoi\Desinscription\OpposerAdresse;
use App\Envoi\Imap\ClasseRetour;
use App\Envoi\Imap\RecepteurRetoursSequence;
use App\Envoi\Imap\RegistreMessagesEnvoyes;
use App\Envoi\Imap\RetourDetecte;
use App\Envoi\Message\ComposeurMessage;
use App\Envoi\Message\SignatureDkim;
use App\Envoi\PasserelleLocale;
use App\Envoi\Reponses\SuggestionsRattachement;
use App\Envoi\Resultats\ActiviteBoites;
use App\Envoi\Sequence\ComposeurSequenceMessage;
use App\Envoi\Sequence\Evenement;
use App\Envoi\Sequence\Inscriptions;
use App\Envoi\Sequence\LecteurFicheDb;
use App\Envoi\Sequence\ParametresExpedition;
use App\Envoi\Sequence\Sequenceur;
use App\Envoi\Simulateur\FauxServeurEnvoi;
use App\Envoi\Verdicts\EcrivainVerdicts;
use App\Envoi\Verdicts\PreparationVerdicts;
use App\Envoi\Verdicts\RafraichissementVerdicts;
use App\Envoi\Verdicts\VerdictAdresse;
use App\Envoi\Verdicts\VerificateurAdresse;
use App\Envoi\Verdicts\VerificateurInterne;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\AuteurRegistre;
use Tests\Support\EntreprisesOrdinaires as O;
use Tests\Support\FicheJoignable;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const DAG_DOMAINE = 'zz-envoi.example.invalid';
const DAG_ADRESSE = 'contact@societe-dag.example.test';

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-11-16 09:30:00', 'Europe/Paris'));
    config(['envoi.plafond_jour' => 20, 'envoi.cle_desinscription' => 'cle-de-test-seulement-0123456789', 'envoi.desinscription_hote' => 'app',
        'envoi.desinscription_hotes' => ['app' => 'https://app.example.test', 'api' => 'https://api.example.test']]);
    Http::preventStrayRequests();
    $this->maintenant = new DateTimeImmutable('2026-11-16 10:00:00', new DateTimeZone('Europe/Paris'));
    $this->ws = AuteurRegistre::espace('zz-dag');
    DB::table('envoi_reglages')->insert(['workspace_id' => $this->ws, 'cle' => 'envoi.repli_generique', 'valeur' => 'true', 'auteur' => 'fondateur']);
    (new DepotSocleDb)->eteindreTemoins($this->ws, 'test-depart-adresse-generale');
    WorkspaceContext::set($this->ws);
    DB::table('envoi_domaines')->insert(['workspace_id' => $this->ws, 'nom' => DAG_DOMAINE, 'achete_le' => '2026-01-01']);
    $this->faux = new FauxServeurEnvoi;
    $this->serveur = dagServeur($this->faux);
});

afterEach(function () {
    MaterialisationCampagne::$niveauTolere = 0;
    Carbon::setTestNow();
    WorkspaceContext::clear();
});

/** Le faux serveur, qui garde en plus les messages reçus. */
function dagServeur(FauxServeurEnvoi $faux): ServeurEnvoi
{
    return new class($faux) implements ServeurEnvoi
    {
        /** @var list<MessageAEnvoyer> */
        public array $messages = [];

        public function __construct(private readonly FauxServeurEnvoi $faux) {}

        public function injecter(MessageAEnvoyer $message): ResultatInjection
        {
            $this->messages[] = $message;

            return $this->faux->injecter($message);
        }

        public function etatEnvoi(string $idInjection): EtatMessage
        {
            return $this->faux->etatEnvoi($idInjection);
        }

        public function pause(): void {}

        public function reprise(): void {}

        public function modeTemoins(): bool
        {
            return $this->faux->modeTemoins();
        }

        public function etat(): EtatServeur
        {
            return $this->faux->etat();
        }

        public function sante(): SanteServeur
        {
            return $this->faux->sante();
        }

        public function lireEvenements(?string $curseur, int $limite = 100): LotEvenements
        {
            return $this->faux->lireEvenements($curseur, $limite);
        }
    };
}

function dagFiche(string $ws, array $plus = [], string $adresse = DAG_ADRESSE, ?string $origine = 'site-verifie'): int
{
    return (int) DB::table('companies')->insertGetId(O::fiche($ws, $plus + FicheJoignable::attributs($adresse, 'email_valide') + [
        'workspace_id' => $ws, 'denomination' => 'Société fictive', 'country_code' => 'FR', 'discovery_source' => 'insee',
        'field_origins' => json_encode($origine === null ? new stdClass : ['email_generic' => $origine]),
    ]));
}

function dagPersonne(string $ws, int $entreprise, string $email, array $plus = []): int
{
    return (int) DB::table('contacts')->insertGetId($plus + ['workspace_id' => $ws, 'company_id' => $entreprise, 'first_name' => 'Paul', 'last_name' => 'Nom' . Str::random(8),
        'email' => $email, 'email_status' => 'valid', 'created_at' => now(), 'first_info_at' => now()->subDays(3)]);
}

/** Prépare une campagne (liste de ces fiches) par le chemin réel et rend son identifiant. */
function dagPreparer(string $ws, array $entreprises, string $corps = 'Bonjour {{prenom|à vous}}, à {{organisation|votre entreprise}}.', ?array $cible = null): string
{
    $liste = (int) DB::table('listes_manuelles')->insertGetId(['workspace_id' => $ws, 'nom' => 'Liste ' . Str::random(8)]);
    foreach ($entreprises as $e) {
        DB::table('listes_manuelles_membres')->insert(['workspace_id' => $ws, 'liste_id' => $liste, 'company_id' => $e, 'origine' => 'coche']);
    }
    $service = app(ServiceMessagesTypes::class);
    $etapes = [];
    foreach ([0, 3] as $i => $d) {
        $m = $service->creer($ws, 'Etape ' . ($i + 1) . ' ' . Str::random(6), 'Objet ' . ($i + 1), $corps, 'le fondateur');
        $service->valider($ws, $m['id'], 1);
        $etapes[] = ['etape' => $i + 1, 'message_id' => $m['id'], 'delai_jours' => $d];
    }
    $depot = app(DepotCampagnes::class);
    $cible ??= ['type' => 'liste', 'reference' => (string) $liste, 'libelle' => 'Cible fictive'];
    $id = $depot->creer($ws, 'Campagne fictive ' . Str::random(6), $cible, [], 2, ['contenu' => ['cible' => $cible, 'sequence' => $etapes], 'etapes_faites' => []], 'le fondateur');
    $depot->transitionner($ws, $id, 'a_valider', 1, 'le fondateur', 'test', 'cle-dag-' . Str::random(12));
    DB::table('envoi_campagnes')->where('id', $id)->update(['statut' => 'programmee', 'version' => 3]);
    DB::table('envoi_campagnes_journal')->insert(['workspace_id' => $ws, 'campagne_id' => $id, 'transition' => 'a_valider>programmee', 'auteur' => 'le fondateur',
        'motif' => 'test', 'cle_idempotence' => 'cle-j-' . Str::random(12), 'cree_le' => DB::raw("now() - interval '10 minutes'")]);

    $verificateur = new class implements VerificateurAdresse
    {
        public function source(): string
        {
            return VerificateurInterne::SOURCE;
        }

        public function verifier(string $ws, array $adresses, DateTimeImmutable $maintenant): array
        {
            $sortie = [];
            foreach ($adresses as $a) {
                [$v, $motif] = QualificationEmail::type($a) === 'generique' ? [VerdictAdresse::RISQUE, 'generique'] : [VerdictAdresse::VALIDE, 'a'];
                $sortie[ListeSuppression::empreinte($a)] = new VerdictAdresse($v, $motif, $maintenant);
            }

            return $sortie;
        }
    };
    MaterialisationCampagne::$niveauTolere = DB::transactionLevel();
    (new MaterialisationCampagne(
        app(DepotCampagnes::class),
        new SelectionDestinataires,
        app(ConstructionSequence::class),
        app(DepotSocle::class),
        MaterialisationCampagne::TAILLE_LOT,
        MaterialisationCampagne::LOTS_PAR_APPEL,
        new PreparationVerdicts($verificateur, app(EcrivainVerdicts::class)),
    ))
        ->materialiser($ws, $id, now()->toDateTimeImmutable());
    WorkspaceContext::set($ws);

    return $id;
}

/** La fiche, la campagne préparée, et son unique inscription. */
function dagInscrite(object $t, array $plus = []): array
{
    $e = dagFiche($t->ws, $plus);
    $campagne = dagPreparer($t->ws, [$e]);
    $inscriptions = DB::table('envoi_inscriptions')->where('workspace_id', $t->ws)->pluck('id')->all();
    expect($inscriptions)->toHaveCount(1)->and(DB::table('envoi_inscriptions')->value('contact_id'))->toBeNull();

    return [$e, (string) $inscriptions[0], $campagne];
}

function dagSequenceur(object $t): Sequenceur
{
    $jour = $t->maintenant->format('c');
    DB::table('envoi_domaines')->where('workspace_id', $t->ws)->update(['dmarc_verifie_le' => $jour, 'spf_verifie_le' => $jour, 'dkim_verifie_le' => $jour]);

    return new Sequenceur(
        new PasserelleLocale($t->serveur, new DepotSocleDb, true, 300, fn () => $t->maintenant, $t->ws, 300, fn () => WorkspaceContext::current()),
        new LecteurFicheDb,
        new ComposeurSequenceMessage(new ComposeurMessage(DAG_DOMAINE, null, SignatureDkim::Serveur), [
            'raison_sociale' => 'ZZ Expéditeur', 'forme' => 'SAS', 'adresse_postale' => '2 rue de l’Essai, 00000 Ville-Essai', 'bloc_information' => 'Bloc habituel de l’espace.',
        ]),
        new ParametresExpedition(DAG_DOMAINE, 'from@' . DAG_DOMAINE, 'ZZ Expéditeur SAS'),
    );
}

/** Échéance ramenée à maintenant, puis un passage du séquenceur sur l'inscription. */
function dagTraiter(object $t, string $ins): string
{
    DB::table('envoi_inscriptions')->where('id', $ins)->where('statut', 'active')->update(['prochaine_echeance' => $t->maintenant->format('c')]);

    return dagSequenceur($t)->traiter($t->ws, $ins, $t->maintenant);
}

function dagEtat(string $ins): array
{
    $l = DB::table('envoi_inscriptions')->where('id', $ins)->first();

    return [$l->statut, $l->motif_arret];
}

/** La partie « texte » d'un message composé, décodée. */
function dagTexte(MessageAEnvoyer $m): string
{
    [, $partie] = explode("Content-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\n", $m->corps, 2);

    return str_replace("\r\n", "\n", quoted_printable_decode(explode("\r\n--=_", $partie, 2)[0]));
}

test('8c 1 : l’adresse générale part UNE fois, sans prénom, et jamais de relance', function () {
    [$e, $ins, $campagne] = dagInscrite($this);

    expect(dagTraiter($this, $ins))->toBe(Sequenceur::ENVOYE)->and(dagEtat($ins))->toBe(['terminee', null])
        ->and($this->faux->appels)->toBe(1)->and($this->serveur->messages[0]->destinataire)->toBe(DAG_ADRESSE)
        ->and(dagTexte($this->serveur->messages[0]))->toContain('Bonjour à vous, à Société fictive.')
        ->and(DB::table('envoi_registre_envois')->whereNull('contact_id')->where('entreprise_id', $e)->count())->toBe(1);

    $this->maintenant = $this->maintenant->modify('+30 days');
    expect(dagSequenceur($this)->executer($this->ws, $this->maintenant))->toBe([])->and($this->faux->appels)->toBe(1);
    // Une autre campagne, plus tard, ne reprend pas l'entreprise : le message unique est à vie.
    dagPreparer($this->ws, [$e]);
    expect(DB::table('envoi_inscriptions')->count())->toBe(1);
});

test('8c 2 : le pied d’information est exactement celui écrit, à la place du bloc habituel', function (string $origine, string $source) {
    $e = dagFiche($this->ws, origine: $origine);
    dagPreparer($this->ws, [$e]);
    expect(dagTraiter($this, (string) DB::table('envoi_inscriptions')->value('id')))->toBe(Sequenceur::ENVOYE);

    $attendu = 'Nous écrivons à l\'adresse générale de votre entreprise, une seule fois : sans réponse de votre part, nous ne vous relancerons pas.' . "\n"
        . 'Qui nous sommes : ZZ Expéditeur SAS, 2 rue de l’Essai, 00000 Ville-Essai. Ce message est une proposition commerciale entre professionnels.' . "\n"
        . 'D\'où vient cette adresse : ' . $source . '.' . "\n"
        . 'Ce que nous gardons : le nom, les coordonnées et l\'activité de votre entreprise, 3 ans après le dernier contact, pour lui proposer nos services (intérêt légitime, article 6.1.f du RGPD). Ces informations ne sont pas vendues ; seuls notre équipe et nos prestataires d\'hébergement et d\'envoi y ont accès.' . "\n"
        . 'Ne plus être contactés : cliquez sur « Se désinscrire ». Cela vaut pour toute votre entreprise.' . "\n"
        . 'Si ces informations concernent une personne, elle peut demander à les consulter, les corriger ou les effacer, ou s\'y opposer : donnees@responsable.example.test. Elle peut aussi saisir la CNIL.';
    $texte = dagTexte($this->serveur->messages[0]);
    expect($texte)->toContain($attendu)->not->toContain('Bloc habituel de l’espace.')->toContain('Se désinscrire : https://');
})->with([
    'site de l’entreprise' => ['site-verifie', 'le site Internet de votre entreprise'],
    'annuaire public' => ['annuaire-service-public', 'un annuaire public'],
]);

test('8c 3 : une valeur manquante du pied ferme l’envoi, sans brûler le message', function (array $reglage) {
    [, $ins] = dagInscrite($this);
    config($reglage);

    expect(dagTraiter($this, $ins))->toBe(Sequenceur::REPORTE)->and($this->faux->appels)->toBe(0)
        ->and(dagEtat($ins))->toBe(['active', null])->and(DB::table('envoi_messages')->count())->toBe(0);
})->with([
    'contact' => [['notice.contact' => '']],
    'durée' => [['notice.duree' => '']],
    'contact à renseigner' => [['notice.contact' => '[adresse de contact à renseigner]']],
    'notice non validée' => [['notice.valide' => false]],
]);

test('8c 4 : origine inconnue de l’adresse : ni inscription, ni départ', function (?string $origine) {
    $e = dagFiche($this->ws, origine: $origine);
    dagPreparer($this->ws, [$e]);

    expect(DB::table('envoi_inscriptions')->count())->toBe(0);
})->with([[null], ['declared'], ['manual']]);

test('8c 5 : origine perdue entre la préparation et le départ : rien ne part', function () {
    [$e, $ins] = dagInscrite($this);
    DB::table('companies')->where('id', $e)->update(['field_origins' => json_encode(['email_generic' => 'manual'])]);

    expect(dagTraiter($this, $ins))->toBe(Sequenceur::REFUSE)->and($this->faux->appels)->toBe(0);
});

test('8c 6 : clic de désinscription ou STOP = opposition de l’ENTREPRISE, puis une collègue ajoutée est refusée', function (string $geste) {
    [$e, $ins] = dagInscrite($this);
    expect(dagTraiter($this, $ins))->toBe(Sequenceur::ENVOYE);

    if ($geste === 'clic') {
        $chemin = 'https://app.example.test/desinscription/' . JetonDesinscription::emettre($this->ws, InscriptionsEnvoi::creer($this->ws, DAG_ADRESSE));
        $this->get($chemin)->assertOk()->assertSee('toute votre entreprise');
        $this->post($chemin)->assertOk()->assertSee('toute votre entreprise');
    } else {
        app(OpposerAdresse::class)->executer($this->ws, ListeSuppression::empreinte(DAG_ADRESSE), 'reponse');
    }
    WorkspaceContext::set($this->ws);
    expect(DB::table('envoi_oppositions_registre')->where('workspace_id', $this->ws)->where('portee', 'organisation')->count())->toBe(1);

    $collegue = dagPersonne($this->ws, $e, 'julie.martin@societe-dag.example.test');
    $sequence = (string) DB::table('envoi_inscriptions')->where('id', $ins)->value('sequence_id');
    DB::table('envoi_verdicts_adresse')->insert(['workspace_id' => $this->ws, 'empreinte_adresse' => ListeSuppression::empreinte('julie.martin@societe-dag.example.test'),
        'verdict' => 'valide', 'motif' => 'a', 'verifie_le' => $this->maintenant->format('c'), 'source' => 'test']);
    $autre = (string) Str::uuid();
    DB::table('envoi_sequences')->insert(['id' => $autre, 'workspace_id' => $this->ws, 'nom' => 'Autre', 'fenetre_debut' => 9, 'fenetre_fin' => 17]);
    DB::table('envoi_sequence_etapes')->insert(['workspace_id' => $this->ws, 'sequence_id' => $autre, 'rang' => 1, 'delai_jours_ouvres' => 0, 'sujet' => 'S', 'corps' => 'C']);
    $id = (new Inscriptions(new LecteurFicheDb))->inscrire($this->ws, $autre, $collegue, $this->maintenant);

    expect(dagTraiter($this, $id))->not->toBe(Sequenceur::ENVOYE)->and($this->faux->appels)->toBe(1)->and($sequence)->not->toBe($autre);
})->with(['clic', 'stop']);

test('8c 7 : une réponse arrête l’entreprise ; un rebond n’arrête que l’adresse', function (string $evenement, bool $collegueArretee) {
    [$e, $ins] = dagInscrite($this);
    $collegue = dagPersonne($this->ws, $e, 'julie.martin@societe-dag.example.test');
    $sequence = (string) DB::table('envoi_inscriptions')->where('id', $ins)->value('sequence_id');
    $autre = (string) Str::uuid();
    DB::table('envoi_sequences')->insert(['id' => $autre, 'workspace_id' => $this->ws, 'nom' => 'Autre', 'fenetre_debut' => 9, 'fenetre_fin' => 17]);
    DB::table('envoi_sequence_etapes')->insert(['workspace_id' => $this->ws, 'sequence_id' => $autre, 'rang' => 1, 'delai_jours_ouvres' => 0, 'sujet' => 'S', 'corps' => 'C']);
    $id = (new Inscriptions(new LecteurFicheDb))->inscrire($this->ws, $autre, $collegue, $this->maintenant);

    (new Inscriptions(new LecteurFicheDb))->evenement($this->ws, $ins, $evenement, $this->maintenant);

    expect(dagEtat($id)[0])->toBe($collegueArretee ? 'arretee' : 'active')->and($sequence)->not->toBe($autre);
})->with([[Evenement::REPONSE, true], [Evenement::REBOND_DUR, false]]);

test('8c 8 : adresse changée ou personne devenue joignable entre la préparation et le départ : rien ne part', function (string $cas) {
    [$e, $ins] = dagInscrite($this);
    match ($cas) {
        'adresse changée' => DB::table('companies')->where('id', $e)->update(FicheJoignable::attributs('accueil@societe-dag.example.test', 'email_valide')),
        'adresse retirée' => DB::table('companies')->where('id', $e)->update(['email_generic' => null]),
        'personne joignable' => dagPersonne($this->ws, $e, 'julie.martin@societe-dag.example.test'),
        'personne à vérifier' => dagPersonne($this->ws, $e, 'julie.martin@societe-dag.example.test', ['email_status' => null]),
        'personne en corbeille' => dagPersonne($this->ws, $e, 'julie.martin@societe-dag.example.test', ['deleted_at' => now()]),
        'personne en quarantaine' => DB::table('companies')->where('id', $e)->update(['website' => 'https://www.societe-dag.example.test', 'website_method' => 'guess']),
        'devenue cliente' => DB::table('companies')->where('id', $e)->update(['lifecycle_stage' => 'client']),
        'société devenue santé' => DB::table('companies')->where('id', $e)->update(['naf' => '86.21Z']),
        'interrupteur éteint' => DB::table('envoi_reglages')->where('cle', 'envoi.repli_generique')->update(['valeur' => 'false']),
        'adresse partagée' => dagFiche($this->ws),
    };

    expect(dagTraiter($this, $ins))->toBeIn([Sequenceur::ARRETEE, Sequenceur::REFUSE])->and($this->faux->appels)->toBe(0);
})->with(['adresse changée', 'adresse retirée', 'personne joignable', 'personne à vérifier', 'personne en corbeille', 'personne en quarantaine', 'devenue cliente', 'société devenue santé', 'interrupteur éteint', 'adresse partagée']);

test('8c 9 : une personne à l’adresse morte ne retient pas le départ', function () {
    $e = dagFiche($this->ws);
    dagPersonne($this->ws, $e, 'paul.mort@societe-dag.example.test', ['email_status' => 'invalid']);
    dagPreparer($this->ws, [$e]);

    expect(dagTraiter($this, (string) DB::table('envoi_inscriptions')->value('id')))->toBe(Sequenceur::ENVOYE);
});

test('8c 10 : chaque garde de la porte ferme encore', function (string $garde) {
    [$e, $ins] = dagInscrite($this);
    $h = ListeSuppression::empreinte(DAG_ADRESSE);
    match ($garde) {
        'opposition' => app(OpposerAdresse::class)->executer($this->ws, $h, 'reponse'),
        'segment fermé' => DB::table('fonctions_espace')->where('espace_id', $this->ws)->update(['ouverte' => false]),
        'pays' => DB::table('companies')->where('id', $e)->update(['country_code' => 'BE']),
        'verdict' => DB::table('envoi_verdicts_adresse')->insert(['workspace_id' => $this->ws, 'empreinte_adresse' => $h, 'verdict' => 'invalide', 'motif' => 'mx',
            'verifie_le' => $this->maintenant->format('c'), 'source' => 'test']),
    };
    WorkspaceContext::set($this->ws);

    expect(dagTraiter($this, $ins))->not->toBe(Sequenceur::ENVOYE)->and($this->faux->appels)->toBe(0);
})->with(['opposition', 'segment fermé', 'pays', 'verdict']);

test('8c 11 : le verdict « adresse générale » est renouvelé avant qu’il ne soit trop vieux', function () {
    [, $ins] = dagInscrite($this);
    $plusTard = $this->maintenant->modify('+25 days');
    DB::table('envoi_inscriptions')->where('id', $ins)->update(['prochaine_echeance' => $plusTard->format('c')]);
    $verificateur = new class implements VerificateurAdresse
    {
        /** @var list<string> */
        public array $vues = [];

        public function source(): string
        {
            return VerificateurInterne::SOURCE;
        }

        public function verifier(string $ws, array $adresses, DateTimeImmutable $maintenant): array
        {
            $this->vues = [...$this->vues, ...$adresses];

            return [];
        }
    };
    DB::table('workspaces')->where('id', $this->ws)->update(['settings' => json_encode(['produits' => ['envoi' => 'actif']])]);
    (new RafraichissementVerdicts($verificateur, app(EcrivainVerdicts::class)))->passage($plusTard, $this->ws);

    expect($verificateur->vues)->toBe([DAG_ADRESSE]);
});

test('8c 12 : la liste des destinataires affiche l’adresse générale, et l’export la porte', function () {
    [, , $campagne] = dagInscrite($this);

    $page = (new DestinatairesCampagne)->page($this->ws, $campagne, null, null, '', 1, 50, false);

    expect($page['non_affichees'])->toBe(0)->and($page['data'])->toHaveCount(1)
        ->and($page['data'][0]['contact_id'])->toBeNull()->and($page['data'][0]['prenom'])->toBeNull()
        ->and($page['data'][0]['nom'])->toBe('Adresse générale de l’entreprise')->and($page['data'][0]['adresse'])->toBe(DAG_ADRESSE)
        ->and($page['data'][0]['organisation'])->toBe('Société fictive');
    $export = (new ExportDestinataires)->lignes($this->ws, $campagne, 100);
    expect($export['lignes'])->toHaveCount(1)->and($export['lignes'][0][2])->toBe(DAG_ADRESSE);
});

test('8c 13 : rattachement d’une réponse et derniers refus d’une boîte connaissent l’adresse générale', function () {
    [, $ins] = dagInscrite($this);
    expect(dagTraiter($this, $ins))->toBe(Sequenceur::ENVOYE);

    $propositions = (new SuggestionsRattachement)->pour($this->ws, 'quelqu.un@societe-dag.example.test');
    expect($propositions)->toHaveCount(1)->and($propositions[0]['libelle'])->toBe('Adresse générale, Société fictive');

    $boite = (string) Str::uuid();
    DB::table('envoi_boites')->insert(['id' => $boite, 'workspace_id' => $this->ws, 'adresse' => 'a@' . DAG_DOMAINE, 'hote' => 'imap.example.test', 'port' => 587, 'identifiants_chiffres' => 'x']);
    DB::table('envoi_inscriptions')->where('id', $ins)->update(['boite_id' => $boite]);
    $m = DB::table('envoi_messages')->where('inscription_id', $ins)->first();
    DB::table('envoi_evenements_serveur')->insert(['workspace_id' => $this->ws, 'source' => 'essai', 'epoque' => str_repeat('a', 16), 'sequence' => 1,
        'event_id' => (string) Str::uuid(), 'type' => 'rebond_dur', 'id_injection' => $m->id_injection ?? $m->id_injection_serveur, 'recu_le' => now()]);

    $refus = (new ActiviteBoites)->derniersRefus($this->ws, $boite);
    expect($refus)->toHaveCount(1)->and($refus[0]->adresse)->toBe(DAG_ADRESSE);
});

/** Une cible « segment » réglée sur « adresse générale seulement », à la place d'une liste. */
function dagSegmentGeneral(string $ws, array $entreprises): array
{
    $audience = (int) DB::table('email_audiences')->insertGetId(['workspace_id' => $ws, 'name' => 'Segment ' . Str::random(6), 'refreshed_at' => now(), 'destinataires_mode' => 'generique']);
    foreach ($entreprises as $e) {
        DB::table('audience_members')->insert(['workspace_id' => $ws, 'audience_id' => $audience, 'company_id' => $e, 'contact_id' => DB::table('contacts')->where('company_id', $e)->min('id')]);
    }

    return ['type' => 'audience', 'reference' => (string) $audience, 'libelle' => 'Cible fictive'];
}

test('R31 1 : « adresse générale seulement » n’inscrit que ce que le départ enverra', function (?string $statut, bool $inscrite) {
    $e = dagFiche($this->ws);
    dagPersonne($this->ws, $e, 'julie.martin@societe-dag.example.test', ['email_status' => $statut]);
    dagPreparer($this->ws, [$e], cible: dagSegmentGeneral($this->ws, [$e]));

    // Une personne joignable ou à vérifier : le message unique n'est pas inscrit, donc pas perdu.
    $ins = DB::table('envoi_inscriptions')->value('id');
    expect($ins !== null)->toBe($inscrite);
    if ($inscrite) {
        expect(dagTraiter($this, (string) $ins))->toBe(Sequenceur::ENVOYE)->and($this->serveur->messages[0]->destinataire)->toBe(DAG_ADRESSE);
    }
})->with(['personne joignable' => ['valid', false], 'personne à vérifier' => [null, false], 'adresse morte' => ['invalid', true]]);

test('R31 2 : adresse générale portée par un contact : même règle au départ qu’à la préparation', function (?string $apres, string $attendu) {
    $e = (int) DB::table('companies')->insertGetId(O::fiche($this->ws, ['workspace_id' => $this->ws, 'denomination' => 'Société fictive', 'country_code' => 'FR', 'discovery_source' => 'insee']));
    dagPersonne($this->ws, $e, 'paul.mort@societe-dag.example.test', ['email_status' => 'invalid']);
    $general = dagPersonne($this->ws, $e, DAG_ADRESSE);
    dagPreparer($this->ws, [$e]);
    $i = DB::table('envoi_inscriptions')->first();
    expect($i?->contact_id)->toBe($general)->and($i->repli_generique)->toBeTrue();

    if ($apres !== null) {
        dagPersonne($this->ws, $e, 'julie.martin@societe-dag.example.test', $apres === 'corbeille' ? ['deleted_at' => now()] : []);
    }
    expect(dagTraiter($this, (string) $i->id))->toBe($attendu)->and($this->faux->appels)->toBe($attendu === Sequenceur::ENVOYE ? 1 : 0);
})->with(['personne à l’adresse morte' => [null, Sequenceur::ENVOYE], 'personne joignable' => ['joignable', Sequenceur::ARRETEE], 'personne en corbeille' => ['corbeille', Sequenceur::ARRETEE]]);

test('R31 3 : deux fiches inscrites puis fusionnées : un seul message pour l’entreprise', function () {
    $a = dagFiche($this->ws);
    $b = dagFiche($this->ws, adresse: 'info@societe-dag-bis.example.test');
    dagPreparer($this->ws, [$a, $b]);
    $ins = DB::table('envoi_inscriptions')->orderBy('entreprise_id')->pluck('id')->all();
    expect($ins)->toHaveCount(2);
    DB::table('fusions_fiches')->insert(['workspace_id' => $this->ws, 'garde_id' => $a, 'absorbee_id' => $b, 'motif' => 'nom_cp', 'mode' => 'manuel', 'absorbee_supprimee_le' => now()]);

    expect(dagTraiter($this, (string) $ins[0]))->toBe(Sequenceur::ENVOYE)->and(dagTraiter($this, (string) $ins[1]))->toBe(Sequenceur::ARRETEE)->and($this->faux->appels)->toBe(1);
});

test('R31 4 : la relève rattache à l’entreprise ce qui revient du message : STOP ou réponse d’un collègue, rebond', function (ClasseRetour $classe, ?string $auteur, bool $fusionnee) {
    [$e, $ins] = dagInscrite($this);
    expect(dagTraiter($this, $ins))->toBe(Sequenceur::ENVOYE);
    if ($fusionnee) { // la fiche servie a été absorbée depuis
        $garde = dagFiche($this->ws, adresse: 'info@societe-dag-bis.example.test');
        DB::table('fusions_fiches')->insert(['workspace_id' => $this->ws, 'garde_id' => $garde, 'absorbee_id' => $e, 'motif' => 'nom_cp', 'mode' => 'manuel', 'absorbee_supprimee_le' => now()]);
        DB::table('companies')->where('id', $e)->update(['deleted_at' => now()]);
    }

    $m = DB::table('envoi_messages')->where('inscription_id', $ins)->first();
    $origine = app(RegistreMessagesEnvoyes::class)->retrouver($this->ws, [(string) $m->message_id]);
    expect($origine?->adresse)->toBe(DAG_ADRESSE);
    RecepteurRetoursSequence::parDefaut()->recevoir($this->ws, new RetourDetecte($classe, $origine->idInjection, $origine->adresse, $auteur, 'dag-retour'));
    WorkspaceContext::set($this->ws);

    $attendu = match ($classe) {
        ClasseRetour::Desinscription => Evenement::OPPOSITION, ClasseRetour::ReponseHumaine => Evenement::REPONSE, default => Evenement::REBOND_DUR,
    };
    expect(DB::table('envoi_inscriptions_evenements')->where('inscription_id', $ins)->pluck('evenement')->all())->toContain($attendu)
        ->and(DB::table('envoi_oppositions_registre')->where('workspace_id', $this->ws)->where('portee', 'organisation')->count())->toBe($classe === ClasseRetour::Desinscription ? 1 : 0);
})->with([
    'STOP d’un collègue' => [ClasseRetour::Desinscription, 'jean.collegue@societe-dag.example.test', false],
    'STOP après une fusion' => [ClasseRetour::Desinscription, 'jean.collegue@societe-dag.example.test', true],
    'réponse' => [ClasseRetour::ReponseHumaine, null, false],
    'rebond' => [ClasseRetour::RebondDur, null, false],
]);
