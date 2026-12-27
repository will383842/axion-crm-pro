<?php

namespace App\Providers;

use App\Envoi\Chauffe\CompteurRetours;
use App\Envoi\Chauffe\DepotChauffe;
use App\Envoi\Chauffe\GardeChauffe;
use App\Envoi\Chauffe\LecteurReports;
use App\Envoi\Chauffe\LecteurReportsDb;
use App\Envoi\Chauffe\PlafondsChauffe;
use App\Envoi\Chauffe\ResolveurFournisseur;
use App\Envoi\Chauffe\ResolveurMx;
use App\Envoi\Chauffe\ToutArreter;
use App\Envoi\Configuration\DepotVersions;
use App\Envoi\Configuration\DepotVersionsDb;
use App\Envoi\Contrat\ServeurEnvoi;
use App\Envoi\Depot\DepotSocle;
use App\Envoi\Depot\DepotSocleDb;
use App\Envoi\Depot\DepotTentatives;
use App\Envoi\Desinscription\ArretParEntreprise;
use App\Envoi\Desinscription\ArretParEntrepriseL1;
use App\Envoi\Desinscription\EffetsOpposition;
use App\Envoi\Desinscription\JetonDesinscription;
use App\Envoi\Desinscription\OppositionEnregistree;
use App\Envoi\Desinscription\RetraitEnvoisEnFile;
use App\Envoi\Desinscription\RetraitEnvoisEnFileAbsent;
use App\Envoi\Dns\DepotControlesDns;
use App\Envoi\Dns\DepotControlesDnsDb;
use App\Envoi\Dns\ResolveurDnsSysteme;
use App\Envoi\FeuVert\ListeFeuVert;
use App\Envoi\Imap\AdresseParEmpreinteCrm;
use App\Envoi\Imap\FabriqueLecteurs;
use App\Envoi\Imap\FabriqueLecteursNonFournie;
use App\Envoi\Imap\RecepteurRetours;
use App\Envoi\Imap\RecepteurRetoursCrm;
use App\Envoi\Imap\RecepteurRetoursEnChaine;
use App\Envoi\Imap\RecepteurRetoursFreins;
use App\Envoi\Imap\RecepteurRetoursInformation;
use App\Envoi\Imap\RecepteurRetoursReponses;
use App\Envoi\Imap\RecepteurRetoursSequence;
use App\Envoi\Imap\RegistreMessagesEnvoyes;
use App\Envoi\Imap\RegistreMessagesEnvoyesDb;
use App\Envoi\Imap\ReleveImap;
use App\Envoi\ListesNoires\AlerteurJournal;
use App\Envoi\ListesNoires\DepotControles;
use App\Envoi\ListesNoires\DepotControlesDb;
use App\Envoi\ListesNoires\ResolveurDedie;
use App\Envoi\ListesNoires\SourceRessources;
use App\Envoi\ListesNoires\SourceRessourcesDb;
use App\Envoi\ListesNoires\SurveillanceListes;
use App\Envoi\Orchestration\PorteEnvoiReelle;
use App\Envoi\PasserelleLocale;
use App\Envoi\Retours\AppliquerRetour;
use App\Envoi\Sante\CouplageSante;
use App\Envoi\Sante\DepotSante;
use App\Envoi\Sante\DepotSanteDb;
use App\Envoi\Sante\EmetteurAlerteSante;
use App\Envoi\Sante\EmetteurAlerteSocle;
use App\Envoi\Sante\SondeSante;
use App\Envoi\Sante\SondeSanteK1;
use App\Envoi\Sante\SuperviseurSante;
use App\Envoi\Serveur\ClientServeurEnvoiHmac;
use App\Envoi\Serveur\Contrat\CommandeurServeur;
use App\Envoi\Serveur\Contrat\TireurEvenements;
use App\Envoi\Simulateur\FauxServeurEnvoi;
use App\Envoi\Smtp\ResolveurDns;
use App\Envoi\Smtp\ResolveurHote;
use App\Envoi\Temoins\LecteurIndesirables;
use App\Envoi\Temoins\LecteurIndesirablesWebklex;
use App\Envoi\Temoins\MesureFamilles;
use App\Envoi\Temoins\PorteTemoins;
use App\Providers\Envoi\AiguillageServiceProvider;
use App\Providers\Envoi\FeuVertDecisionServiceProvider;
use App\Providers\Envoi\MaterialisationServiceProvider;
use App\Providers\Envoi\OppositionsImportServiceProvider;
use App\Providers\Envoi\OrchestrationServiceProvider;
use App\Providers\Envoi\ReactionsServiceProvider;
use App\Providers\Envoi\ReleveRetoursServiceProvider;
use App\Providers\Envoi\RetentionServiceProvider;
use App\Providers\Envoi\TransportServiceProvider;
use App\Providers\Envoi\VerdictsAdresseServiceProvider;
use App\Socle\Alertes\Alerte;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/** Palier 0 : le seul transport branché est le simulateur. */
class EnvoiServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(DepotSocle::class, DepotSocleDb::class);
        // K1 — client signé HMAC : tirage par curseur et commandes (interfaces NOUVELLES ;
        // `ServeurEnvoi` n'a reçu aucune méthode).
        $this->app->bind(ResolveurHote::class, ResolveurDns::class);
        // R15 : résolveur DNS local (lecture seule) du contrôle de domaine ; les tests le remplacent par un faux.
        $this->app->bind(\App\Envoi\Dns\ResolveurDns::class, ResolveurDnsSysteme::class);
        $this->app->bind(DepotControlesDns::class, DepotControlesDnsDb::class);
        $this->app->bind(DepotVersions::class, DepotVersionsDb::class);
        $this->app->bind(ClientServeurEnvoiHmac::class);
        $this->app->bind(TireurEvenements::class, ClientServeurEnvoiHmac::class);
        $this->app->bind(CommandeurServeur::class, ClientServeurEnvoiHmac::class);
        $this->app->singleton(DepotChauffe::class);
        $this->app->singleton(ResolveurFournisseur::class, ResolveurMx::class);
        $this->app->singleton(AppliquerRetour::class, fn ($app) => new CompteurRetours($app->make(DepotChauffe::class), $app->make(ResolveurFournisseur::class)));
        // R06 : source réelle des reports (table vide au palier 0 ; frein NON actif avant T2). `AucunReportConnu` reste pour les tests.
        $this->app->singleton(LecteurReports::class, LecteurReportsDb::class);
        $this->app->singleton(DepotTentatives::class);
        $this->app->singleton(GardeChauffe::class, fn ($app) => new GardeChauffe($app->make(DepotChauffe::class), $app->make(DepotSocle::class), $app->make(ResolveurFournisseur::class), $app->make(Alerte::class), $app->make(LecteurReports::class), PlafondsChauffe::palierMax(), mesure: new MesureFamilles));
        $this->app->singleton(FauxServeurEnvoi::class);
        $this->app->singleton(ToutArreter::class, fn ($app) => new ToutArreter($app->make(DepotSocle::class), $app->make(ServeurEnvoi::class), $app->make(Alerte::class)));
        // K15 supervision : sonde K1, alerte par le Socle (jamais une boîte de prospection).
        $this->app->bind(SondeSante::class, SondeSanteK1::class);
        $this->app->bind(DepotSante::class, DepotSanteDb::class);
        $this->app->bind(EmetteurAlerteSante::class, fn ($app) => new EmetteurAlerteSocle($app->make(Alerte::class)));
        $this->app->bind(SuperviseurSante::class, fn ($app) => new SuperviseurSante(
            $app->make(SondeSante::class),
            $app->make(DepotSante::class),
            $app->make(EmetteurAlerteSante::class),
            $app->make(DepotChauffe::class),
            $app->make(CommandeurServeur::class),
            (array) config('envoi.sante'),
            $app->make(ListeFeuVert::class),
        ));
        $this->app->bind(\App\Envoi\ListesNoires\ResolveurDns::class, static fn (): ResolveurDedie => new ResolveurDedie((string) config('envoi.listes_noires.resolveur')));
        $this->app->singleton(DepotControles::class, DepotControlesDb::class);
        $this->app->singleton(SourceRessources::class, SourceRessourcesDb::class);
        $this->app->singleton(SurveillanceListes::class, fn ($app) => new SurveillanceListes(
            $app->make(\App\Envoi\ListesNoires\ResolveurDns::class),
            $app->make(DepotControles::class),
            new AlerteurJournal($app->make(DepotSocle::class)),
            array_values(array_map('strval', (array) config('envoi.listes_noires.zones_ip'))),
            array_values(array_map('strval', (array) config('envoi.listes_noires.zones_domaine'))),
            static fn (): \DateTimeImmutable => new \DateTimeImmutable,
        ));
        // Serveur interne de la passerelle : le faux serveur par défaut (K17-AIG ne relie que ce service). `bind`, jamais `new`.
        $this->app->bind('envoi.serveur_interne', fn ($app) => $app->make(FauxServeurEnvoi::class));
        $this->app->singleton(ServeurEnvoi::class, fn ($app) => new PasserelleLocale(
            $app->make('envoi.serveur_interne'),
            $app->make(DepotSocle::class),
            // Garde M2 (retrait des envois en file et arrêt par entreprise branchés) : voir PorteEnvoiReelle.
            fn (): bool => $app->make(PorteEnvoiReelle::class)->ouverte(),
            fn (): int => (int) config('envoi.plafond_jour'),
            null,
            '',
            fn (): int => (int) config('envoi.plafond_global_jour'),
            fn (): ?string => WorkspaceContext::current(),
            $app->make(GardeChauffe::class),
            $app->make(DepotTentatives::class),
            null,
            (int) config('envoi.plafond_global_borne'),
            arretPossible: fn (): bool => $app->make(PorteEnvoiReelle::class)->arretPossible(),
            porteTemoins: $app->make(PorteTemoins::class),
            motifFermeture: fn (): ?string => $app->make(PorteEnvoiReelle::class)->motifFermeture(),
        ));

        // M3 — relève IMAP branchée. Ordre de la chaîne (docs/envoi/rebonds-plaintes-k11.md) : 1. CRM (arrêts permanents,
        // `crm:campagne:retours`), 2. freins L7, 3. état des séquences (réponse humaine => arrêt). Le journal
        // (`envoi_evenements`) est écrit par `ReleveImap` lui-même, dans la même transaction que les trois récepteurs.
        // Aucune écriture dans `envoi_drapeaux`. Tout reste derrière ENVOI_RELEVE_ACTIF (faux) et ENVOI_REEL_ACTIF (faux).
        $this->app->bind(RecepteurRetours::class, fn ($app) => new RecepteurRetoursEnChaine(
            new RecepteurRetoursCrm,
            new RecepteurRetoursInformation, // art. 14 ; avant les freins : même ordre de verrous que `TirageEvenements`
            new RecepteurRetoursFreins($app->make(AppliquerRetour::class)),
            RecepteurRetoursSequence::parDefaut(),
            $app->make(RecepteurRetoursReponses::class),
        ));
        $this->app->bind(RegistreMessagesEnvoyes::class, fn () => new RegistreMessagesEnvoyesDb(
            static fn (string $espace, string $empreinte): ?string => AdresseParEmpreinteCrm::trouver($espace, $empreinte),
        ));
        // La fabrique RÉELLE de lecteurs (boîtes, secrets) n'est pas livrée : par défaut, échec visible et propre, sans réseau.
        $this->app->bind(FabriqueLecteurs::class, FabriqueLecteursNonFournie::class);
        $this->app->bind(ReleveImap::class, fn ($app) => new ReleveImap(
            $app->make(FabriqueLecteurs::class),
            $app->make(RegistreMessagesEnvoyes::class),
            $app->make(RecepteurRetours::class),
            $app->make(Alerte::class),
        ));

        // R16 — relève des indésirables des témoins : lecteur réel (Webklex, hôtes en liste fermée), résolu seulement derrière les deux interrupteurs.
        $this->app->bind(LecteurIndesirables::class, LecteurIndesirablesWebklex::class);

        // L5 désinscription : liaisons par défaut, remplacées par la file (retrait) et par L1 (arrêt par entreprise).
        $this->app->bind(RetraitEnvoisEnFile::class, RetraitEnvoisEnFileAbsent::class);
        $this->app->bind(ArretParEntreprise::class, ArretParEntrepriseL1::class);

        // S0 : sous-fournisseurs vides, un par PR ultérieure (liste fermée, dans cet ordre).
        $this->app->register(OrchestrationServiceProvider::class);
        $this->app->register(AiguillageServiceProvider::class);
        $this->app->register(OppositionsImportServiceProvider::class);
        $this->app->register(RetentionServiceProvider::class);
        $this->app->register(FeuVertDecisionServiceProvider::class);
        // V0 : points d'entrée vides des lots parallèles (un fournisseur par lot).
        $this->app->register(MaterialisationServiceProvider::class);
        $this->app->register(VerdictsAdresseServiceProvider::class);
        $this->app->register(TransportServiceProvider::class);
        $this->app->register(ReleveRetoursServiceProvider::class);
        $this->app->register(ReactionsServiceProvider::class);
    }

    public function boot(): void
    {
        Event::listen(OppositionEnregistree::class, EffetsOpposition::class);
        JetonDesinscription::garderAuDemarrage($this->app->environment());
        // K15 / ADR K0 : envoi réel + K1 sans supervision = signalé au démarrage (journal critique), pas passé sous silence.
        $this->app->booted(static fn () => CouplageSante::signaler());
    }
}
