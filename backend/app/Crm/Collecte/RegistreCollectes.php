<?php

namespace App\Crm\Collecte;

use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;

/**
 * V1-22 — REGISTRE FERMÉ DE TOUS LES SYSTÈMES DE COLLECTE.
 *
 * Une clé de ce registre est la valeur de `collecte_passages.systeme` (V1-20) : la liste fermée est tenue ICI,
 * dans le code, donc une clé de plus ne demande pas de migration. Une clé inconnue est refusée.
 *
 * Ce registre NE REMPLACE PAS `scraping_sources` (table de sources : TTL, kill-switch, argumentaire légal ; elle est
 * lue par `FusionFiches::vientDUneCollecte`). Ici : QUI collecte (commande, exécuteur) et dans quel ÉTAT est l'exécuteur.
 *
 * État de l'exécuteur = dernier contact + version + « en marche » / « arrêté ». Le contact est noté dans le cache
 * (`noterContact`), sans table ni donnée personnelle. Un exécuteur sans contact récent est « arrêté » (le dernier contact reste conservé, sans expiration).
 *
 * Garde : `tests/Feature/Collecte/RegistreCollectesGardeTest.php` — toute commande de collecte est ici, ou dans
 * `HORS_COLLECTE` avec sa raison.
 */
final class RegistreCollectes
{
    public const EXECUTEUR_LARAVEL = 'laravel';

    public const EXECUTEUR_WORKERS = 'workers';

    /** Exécuteur navigateur (Playwright) : il bat au registre par `battement`, il n'a pas de commande Artisan. */
    public const EXECUTEUR_NAVIGATEUR = 'navigateur';

    /** Voie manuelle : aucun automate, une personne agit. */
    public const EXECUTEUR_MANUEL = 'manuel';

    /** Système sorti du plan : gardé au registre pour que son historique reste lisible. */
    public const EXECUTEUR_RETIRE = 'retire';

    public const ETAT_EN_MARCHE = 'en_marche';

    public const ETAT_ARRETE = 'arrete';

    /** Au-delà de ce silence (en secondes) un exécuteur est « arrêté ». */
    public const SILENCE_MAX_S = 900;

    /**
     * Systèmes de collecte. Clé : forme `^[a-z][a-z0-9_]{1,49}$` (CHECK de `collecte_passages.systeme`).
     *
     * @var array<string, array{libelle: string, executeur: string, commandes: list<string>}>
     */
    public const SYSTEMES = [
        'sites_entreprises' => [
            'libelle' => 'Sites des entreprises',
            'executeur' => self::EXECUTEUR_LARAVEL,
            'commandes' => [
                'crm:entreprises:chercher-site-prouve',
                'crm:entreprises:chercher-site-sans-site',
                'crm:entreprises:email-site-verifie',
                'crm:entreprises:telephone-site-verifie',
                'crm:entreprises:verifier-sites',
                'prospection:find-websites',
            ],
        ],
        'federations' => [
            'libelle' => 'Fédérations',
            'executeur' => self::EXECUTEUR_LARAVEL,
            'commandes' => ['crm:federations:trouver-sites', 'crm:import-federations'],
        ],
        'presse' => [
            'libelle' => 'Presse et médias',
            'executeur' => self::EXECUTEUR_LARAVEL,
            'commandes' => [
                'crm:presse:importer',
                'crm:presse:harmoniser',
                'crm:presse:classer-medias',
                'crm:presse:verifier-sites',
                'crm:medias:enrichir-region',
                'media:import-arcom',
                'media:import-opendatasoft',
                'media:import-emissions-wikidata',
                'media:tag-emissions-status',
                'media:enrich',
                'media:find-websites',
                'journalists:scrape-ours',
            ],
        ],
        'fichiers' => [
            'libelle' => 'Fichiers importés',
            'executeur' => self::EXECUTEUR_LARAVEL,
            'commandes' => ['scraping:ingest-file'],
        ],
        'insee_sirene' => [
            'libelle' => 'INSEE (familles et mise à jour mensuelle)',
            'executeur' => self::EXECUTEUR_LARAVEL,
            'commandes' => ['crm:insee:importer-familles', 'crm:insee:mise-a-jour-mensuelle'],
        ],
        'annuaire_officiel' => [
            'libelle' => 'Annuaire officiel public',
            'executeur' => self::EXECUTEUR_LARAVEL,
            'commandes' => ['crm:public:annuaire-officiel'],
        ],
        'pharmacies' => [
            'libelle' => 'Pharmacies',
            'executeur' => self::EXECUTEUR_LARAVEL,
            'commandes' => [
                'crm:pharmacies:contacts-osm',
                'crm:pharmacies:enrichir',
                'crm:pharmacies:import-finess',
                'crm:pharmacies:telephones-finess',
            ],
        ],
        'sante_finess' => [
            'libelle' => 'Santé (FINESS)',
            'executeur' => self::EXECUTEUR_LARAVEL,
            'commandes' => ['crm:sante:enrichir-finess'],
        ],
        'contacts_osm' => [
            'libelle' => 'Contacts des entreprises (OpenStreetMap)',
            'executeur' => self::EXECUTEUR_LARAVEL,
            'commandes' => ['crm:entreprises:contacts-osm'],
        ],
        'opco' => [
            'libelle' => 'OPCO',
            'executeur' => self::EXECUTEUR_LARAVEL,
            'commandes' => ['crm:enrichir-opco'],
        ],
        'verification_emails' => [
            'libelle' => 'Vérification des adresses e-mail',
            'executeur' => self::EXECUTEUR_LARAVEL,
            'commandes' => ['crm:emails:verifier'],
        ],
        'signaux' => [
            'libelle' => 'Signaux (balayage de nuit)',
            'executeur' => self::EXECUTEUR_LARAVEL,
            'commandes' => ['signals:nightly-scan'],
        ],
        'evenements' => [
            'libelle' => 'Événements',
            'executeur' => self::EXECUTEUR_LARAVEL,
            'commandes' => ['crm:import-evenements'],
        ],
        'prospection' => [
            'libelle' => 'Prospection (collecte et enrichissement)',
            'executeur' => self::EXECUTEUR_LARAVEL,
            'commandes' => ['prospection:collect', 'prospection:enrich'],
        ],
        'google_places' => [
            'libelle' => 'Google Places (reprise)',
            'executeur' => self::EXECUTEUR_LARAVEL,
            'commandes' => ['companies:retry-google-places'],
        ],
        'archives_web' => [
            'libelle' => 'Archives web (nouvelle lecture)',
            'executeur' => self::EXECUTEUR_LARAVEL,
            'commandes' => ['companies:rescrape-archives'],
        ],
        'navigateur' => [
            'libelle' => 'Exécuteur navigateur (Playwright)',
            'executeur' => self::EXECUTEUR_NAVIGATEUR,
            'commandes' => [],
        ],
        'voie_manuelle' => [
            'libelle' => 'Voie manuelle (sans automate)',
            'executeur' => self::EXECUTEUR_MANUEL,
            'commandes' => [],
        ],
        'retire_du_plan' => [
            'libelle' => 'Systèmes retirés du plan',
            'executeur' => self::EXECUTEUR_RETIRE,
            'commandes' => [],
        ],
        'sources_workers' => [
            'libelle' => 'Sources collectées par les workers',
            'executeur' => self::EXECUTEUR_WORKERS,
            'commandes' => [],
        ],
    ];

    /**
     * TOUTES les autres commandes Artisan de l'application, avec la raison pour laquelle ce n'est pas une collecte
     * (liste fermée). Une commande nouvelle doit entrer ici ou dans `SYSTEMES`, sinon le test de garde échoue.
     *
     * @var array<string, string>
     */
    public const HORS_COLLECTE = [
        'canaux:requetes-vues-nettoyer' => 'conformité, rétention ou entretien de la base : aucune lecture de source tierce',
        'crm:suivi-boites-relever' => 'boîte e-mail reliée par son propre titulaire : lit ses messages envoyés à des contacts déjà connus, ne collecte personne',
        'crm:collecte:verifier-avant-allumage' => 'contrôle en lecture seule des interrupteurs de collecte : ne lit aucune source tierce, n’écrit rien',
        'crm:volume-fictif' => 'calcul, contrôle ou rapport sur des données déjà en base : aucune lecture de source tierce',
        'crm:volume-mesurer' => 'calcul, contrôle ou rapport sur des données déjà en base : aucune lecture de source tierce',
        'anomaly:detect' => 'calcul, contrôle ou rapport sur des données déjà en base : aucune lecture de source tierce',
        'app:pentest-self-check' => 'auto-contrôle de sécurité de l\'application',
        'audiences:full-refresh' => 'calcul, contrôle ou rapport sur des données déjà en base : aucune lecture de source tierce',
        'audit:diagnostic' => 'conformité, rétention ou entretien de la base : aucune lecture de source tierce',
        'audit:poser-repere' => 'conformité, rétention ou entretien de la base : aucune lecture de source tierce',
        'audit:verify-chain' => 'conformité, rétention ou entretien de la base : aucune lecture de source tierce',
        'base:operation-longue' => 'conformité, rétention ou entretien de la base : aucune lecture de source tierce',
        'blacklists:check' => 'envoi, campagne ou produit : sortant ou pilotage, pas une collecte',
        'campaigns:start-scheduled' => 'envoi, campagne ou produit : sortant ou pilotage, pas une collecte',
        'coverage:refresh-matrix' => 'calcul, contrôle ou rapport sur des données déjà en base : aucune lecture de source tierce',
        'crm:campagne:destinataires' => 'envoi, campagne ou produit : sortant ou pilotage, pas une collecte',
        'crm:campagne:retours' => 'envoi, campagne ou produit : sortant ou pilotage, pas une collecte',
        'crm:candidats-rapprocher' => 'calcul, contrôle ou rapport sur des données déjà en base : aucune lecture de source tierce',
        'crm:canaux:etat' => 'calcul, contrôle ou rapport sur des données déjà en base : aucune lecture de source tierce',
        'crm:claude:cles' => 'calcul, contrôle ou rapport sur des données déjà en base : aucune lecture de source tierce',
        'crm:collecte:recettes-importer' => 'import de recettes (réglages) depuis un fichier privé : aucune donnée de prospect collectée, la collecte reste aux exécuteurs',
        'crm:conservation:liste-trois-ans' => 'conformité, rétention ou entretien de la base : aucune lecture de source tierce',
        'crm:compte:double-auth' => 'calcul, contrôle ou rapport sur des données déjà en base : aucune lecture de source tierce',
        'crm:secours-double-auth' => 'accès au compte du propriétaire : aucune lecture de source tierce',
        'crm:mesure:couverture-contacts' => 'calcul, contrôle ou rapport sur des données déjà en base : aucune lecture de source tierce',
        'crm:doublons-personnes' => 'calcul, contrôle ou rapport sur des données déjà en base : aucune lecture de source tierce',
        'crm:cache:vider-au-deploiement' => 'entretien du cache au déploiement : aucune lecture de source tierce',
        'crm:doublons:detecter' => 'calcul, contrôle ou rapport sur des données déjà en base : aucune lecture de source tierce',
        'crm:doublons:fusionner' => 'calcul, contrôle ou rapport sur des données déjà en base : aucune lecture de source tierce',
        'crm:droits:verifier' => 'calcul, contrôle ou rapport sur des données déjà en base : aucune lecture de source tierce',
        'crm:enrichissement:avancer' => 'chef d\'orchestre : enchaîne les commandes de sites déjà au registre, lancement à la main',
        'crm:enrichissement:perimetre' => 'calcul, contrôle ou rapport sur des données déjà en base : aucune lecture de source tierce',
        'crm:enrichissement:rapport' => 'calcul, contrôle ou rapport sur des données déjà en base : aucune lecture de source tierce',
        'crm:entreprises:origine-adresse' => 'calcul, contrôle ou rapport sur des données déjà en base : aucune lecture de source tierce',
        'crm:entreprises:arbitrer-site-claude' => 'arbitrage et extraction par Claude (V3-17), éteints par défaut, lancement à la main : pas un passage de collecte',
        'crm:entreprises:chercher-site-claude' => 'recherche de site par Claude (V3-17), éteinte par défaut, lancement à la main : pas un passage de collecte',
        'crm:listes:poser-index' => 'conformité, rétention ou entretien de la base : aucune lecture de source tierce',
        'crm:entreprises:rechauffer-cache' => 'calcul, contrôle ou rapport sur des données déjà en base : aucune lecture de source tierce',
        'crm:etiquettes:inventaire' => 'calcul, contrôle ou rapport sur des données déjà en base : aucune lecture de source tierce',
        'crm:etiquettes:renommer' => 'renomme des libellés du référentiel déjà en base : aucune lecture de source tierce',
        'crm:entreprises:verification-continue-reprendre' => 'relance la vérification continue demandée ; c’est cette vérification qui note son passage',
        'crm:flush-outbound' => 'envoi sortant, pas une collecte',
        'crm:joignabilite:calculer' => 'calcul, contrôle ou rapport sur des données déjà en base : aucune lecture de source tierce',
        'crm:mesure-base-legale' => 'calcul, contrôle ou rapport sur des données déjà en base : aucune lecture de source tierce',
        'crm:oppositions:reprendre-numeros' => 'conformité, rétention ou entretien de la base : aucune lecture de source tierce',
        'crm:outbound-rattraper' => 'envoi, campagne ou produit : sortant ou pilotage, pas une collecte',
        'crm:personnes-depuis-arbitrage' => 'calcul, contrôle ou rapport sur des données déjà en base : aucune lecture de source tierce',
        'crm:personnes-depuis-demandes' => 'calcul, contrôle ou rapport sur des données déjà en base : aucune lecture de source tierce',
        'crm:personnes-rattacher-depuis-dossiers' => 'calcul, contrôle ou rapport sur des données déjà en base : aucune lecture de source tierce',
        'crm:pharmacies:classer-taille' => 'calcul, contrôle ou rapport sur des données déjà en base : aucune lecture de source tierce',
        'crm:pharmacies:ecarter-fermees' => 'calcul, contrôle ou rapport sur des données déjà en base : aucune lecture de source tierce',
        'crm:pharmacies:rapport-enrichissement' => 'calcul, contrôle ou rapport sur des données déjà en base : aucune lecture de source tierce',
        'crm:presse:doublons' => 'calcul, contrôle ou rapport sur des données déjà en base : aucune lecture de source tierce',
        'crm:presse:rattraper-podcasts' => 'calcul, contrôle ou rapport sur des données déjà en base : aucune lecture de source tierce',
        'crm:presse:reparer-media-incertain' => 'calcul, contrôle ou rapport sur des données déjà en base : aucune lecture de source tierce',
        'crm:recalculer-quality-score' => 'calcul, contrôle ou rapport sur des données déjà en base : aucune lecture de source tierce',
        'crm:communes:charger' => 'référentiel public versionné dans le dépôt : lu sur place, aucune lecture de source tierce ni donnée de personne',
        'crm:communes:etat' => 'lecture seule du référentiel public des communes (nombre et date de chargement), aucune source tierce ni donnée de personne',
        'crm:referentiels:charger-naf' => 'calcul, contrôle ou rapport sur des données déjà en base : aucune lecture de source tierce',
        'crm:referentiels:combler-trous' => 'calcul, contrôle ou rapport sur des données déjà en base : aucune lecture de source tierce',
        'crm:referentiels:generer-front' => 'calcul, contrôle ou rapport sur des données déjà en base : aucune lecture de source tierce',
        'crm:referentiels:reclasser' => 'calcul, contrôle ou rapport sur des données déjà en base : aucune lecture de source tierce',
        'crm:mesure:adresses-generales' => 'calcul, contrôle ou rapport sur des données déjà en base : aucune lecture de source tierce',
        'crm:ne-pas-demarcher:compter' => 'calcul, contrôle ou rapport sur des données déjà en base : aucune lecture de source tierce',
        'crm:relations:importer' => 'calcul, contrôle ou rapport sur des données déjà en base : aucune lecture de source tierce',
        'crm:remplir-cle-personne' => 'calcul, contrôle ou rapport sur des données déjà en base : aucune lecture de source tierce',
        'crm:role-applicatif:diagnostic' => 'calcul, contrôle ou rapport sur des données déjà en base : aucune lecture de source tierce',
        'crm:sonde-cle-personne' => 'calcul, contrôle ou rapport sur des données déjà en base : aucune lecture de source tierce',
        'crm:sonde-non-diffusibles' => 'calcul, contrôle ou rapport sur des données déjà en base : aucune lecture de source tierce',
        'crm:sonde-personnes' => 'calcul, contrôle ou rapport sur des données déjà en base : aucune lecture de source tierce',
        'crm:transmissions:durees' => 'conformité, rétention ou entretien de la base : aucune lecture de source tierce',
        'crm:usine:pousser-agregats' => 'calcul, contrôle ou rapport sur des données déjà en base : aucune lecture de source tierce',
        'db:partman-maintenir' => 'conformité, rétention ou entretien de la base : aucune lecture de source tierce',
        'db:partman-relocaliser' => 'conformité, rétention ou entretien de la base : aucune lecture de source tierce',
        'envoi:alerte-essai' => 'envoi, campagne ou produit : sortant ou pilotage, pas une collecte',
        'envoi:boite-creer' => 'envoi, campagne ou produit : sortant ou pilotage, pas une collecte',
        'envoi:boite-lever-pause' => 'envoi, campagne ou produit : sortant ou pilotage, pas une collecte',
        'envoi:boite-reprendre' => 'envoi, campagne ou produit : sortant ou pilotage, pas une collecte',
        'envoi:boite-secret' => 'envoi, campagne ou produit : sortant ou pilotage, pas une collecte',
        'envoi:campagnes:materialiser' => 'envoi, campagne ou produit : sortant ou pilotage, pas une collecte',
        'envoi:config-appliquer' => 'envoi, campagne ou produit : sortant ou pilotage, pas une collecte',
        'envoi:controle-dns' => 'envoi, campagne ou produit : sortant ou pilotage, pas une collecte',
        'envoi:cycle' => 'envoi, campagne ou produit : sortant ou pilotage, pas une collecte',
        'envoi:domaine-adaptateur' => 'envoi, campagne ou produit : sortant ou pilotage, pas une collecte',
        'envoi:domaine-ecart' => 'envoi, campagne ou produit : sortant ou pilotage, pas une collecte',
        'envoi:domaine-ip' => 'envoi, campagne ou produit : sortant ou pilotage, pas une collecte',
        'envoi:domaine-lever-pause' => 'envoi, campagne ou produit : sortant ou pilotage, pas une collecte',
        'envoi:essai-a-blanc' => 'envoi, campagne ou produit : sortant ou pilotage, pas une collecte',
        'envoi:evaluer-freins' => 'envoi, campagne ou produit : sortant ou pilotage, pas une collecte',
        'envoi:information' => 'envoi, campagne ou produit : sortant ou pilotage, pas une collecte',
        'envoi:ip-inventaire' => 'envoi, campagne ou produit : sortant ou pilotage, pas une collecte',
        'envoi:lever-pause' => 'envoi, campagne ou produit : sortant ou pilotage, pas une collecte',
        'envoi:liens:listes' => 'envoi, campagne ou produit : sortant ou pilotage, pas une collecte',
        'envoi:liens:sonde' => 'envoi, campagne ou produit : sortant ou pilotage, pas une collecte',
        'envoi:listes-noires:controler' => 'envoi, campagne ou produit : sortant ou pilotage, pas une collecte',
        'envoi:segment-entreprises' => 'envoi, campagne ou produit : sortant ou pilotage, pas une collecte',
        'envoi:perimer-reservations' => 'envoi, campagne ou produit : sortant ou pilotage, pas une collecte',
        'envoi:rebonds-observes' => 'envoi, campagne ou produit : sortant ou pilotage, pas une collecte',
        'envoi:registre-rattraper' => 'envoi, campagne ou produit : sortant ou pilotage, pas une collecte',
        'envoi:rejouer-commandes' => 'envoi, campagne ou produit : sortant ou pilotage, pas une collecte',
        'envoi:relancer-effets-opposition' => 'envoi, campagne ou produit : sortant ou pilotage, pas une collecte',
        'envoi:releve-imap' => 'envoi, campagne ou produit : sortant ou pilotage, pas une collecte',
        'envoi:releve-fourre-tout' => 'envoi, campagne ou produit : sortant ou pilotage, pas une collecte',
        'envoi:reprendre' => 'envoi, campagne ou produit : sortant ou pilotage, pas une collecte',
        'envoi:restauration-declarer' => 'envoi, campagne ou produit : sortant ou pilotage, pas une collecte',
        'envoi:restauration-file-vide' => 'envoi, campagne ou produit : sortant ou pilotage, pas une collecte',
        'envoi:restauration-rattraper' => 'envoi, campagne ou produit : sortant ou pilotage, pas une collecte',
        'envoi:retraits:envoyer' => 'envoi, campagne ou produit : sortant ou pilotage, pas une collecte',
        'envoi:sante' => 'envoi, campagne ou produit : sortant ou pilotage, pas une collecte',
        'envoi:serveur' => 'envoi, campagne ou produit : sortant ou pilotage, pas une collecte',
        'envoi:serveur-reel-attester' => 'envoi, campagne ou produit : sortant ou pilotage, pas une collecte',
        'envoi:supervision-sante' => 'envoi, campagne ou produit : sortant ou pilotage, pas une collecte',
        'envoi:temoin-ajouter' => 'envoi, campagne ou produit : sortant ou pilotage, pas une collecte',
        'envoi:temoin-indesirable' => 'envoi, campagne ou produit : sortant ou pilotage, pas une collecte',
        'envoi:temoins-acces' => 'envoi, campagne ou produit : sortant ou pilotage, pas une collecte',
        'envoi:temoins-envoyer' => 'envoi, campagne ou produit : sortant ou pilotage, pas une collecte',
        'envoi:temoins-journee' => 'envoi, campagne ou produit : sortant ou pilotage, pas une collecte',
        'envoi:temoins-lister' => 'envoi, campagne ou produit : sortant ou pilotage, pas une collecte',
        'envoi:temoins-off' => 'envoi, campagne ou produit : sortant ou pilotage, pas une collecte',
        'envoi:temoins-on' => 'envoi, campagne ou produit : sortant ou pilotage, pas une collecte',
        'envoi:temoins-releve' => 'envoi, campagne ou produit : sortant ou pilotage, pas une collecte',
        'envoi:temoins-remplacer' => 'envoi, campagne ou produit : sortant ou pilotage, pas une collecte',
        'envoi:tentatives-archiver' => 'envoi, campagne ou produit : sortant ou pilotage, pas une collecte',
        'envoi:tirer-evenements' => 'envoi, campagne ou produit : sortant ou pilotage, pas une collecte',
        'envoi:tout-arreter' => 'envoi, campagne ou produit : sortant ou pilotage, pas une collecte',
        'envoi:transition:constat' => 'envoi, campagne ou produit : sortant ou pilotage, pas une collecte',
        'envoi:valider-tableau' => 'envoi, campagne ou produit : sortant ou pilotage, pas une collecte',
        'envoi:verdicts:rafraichir' => 'envoi, campagne ou produit : sortant ou pilotage, pas une collecte',
        'horodatages:corriger' => 'conformité, rétention ou entretien de la base : aucune lecture de source tierce',
        'ign:import-admin-express' => 'travail interne sur des données déjà en base, ou import de référentiel public hors passage journalisé V1-21 (à reclasser en V1-23)',
        'media:backfill-periodicity' => 'travail interne sur des données déjà en base, ou import de référentiel public hors passage journalisé V1-21 (à reclasser en V1-23)',
        'media:clean-emails' => 'travail interne sur des données déjà en base, ou import de référentiel public hors passage journalisé V1-21 (à reclasser en V1-23)',
        'media:extract-from-companies' => 'travail interne sur des données déjà en base, ou import de référentiel public hors passage journalisé V1-21 (à reclasser en V1-23)',
        'media:generate-redaction-emails' => 'travail interne sur des données déjà en base, ou import de référentiel public hors passage journalisé V1-21 (à reclasser en V1-23)',
        'media:import-blogs' => 'travail interne sur des données déjà en base, ou import de référentiel public hors passage journalisé V1-21 (à reclasser en V1-23)',
        'media:import-press-kit' => 'travail interne sur des données déjà en base, ou import de référentiel public hors passage journalisé V1-21 (à reclasser en V1-23)',
        'media:link-emissions-to-channels' => 'travail interne sur des données déjà en base, ou import de référentiel public hors passage journalisé V1-21 (à reclasser en V1-23)',
        'media:link-to-companies' => 'travail interne sur des données déjà en base, ou import de référentiel public hors passage journalisé V1-21 (à reclasser en V1-23)',
        'media:score-confidence' => 'travail interne sur des données déjà en base, ou import de référentiel public hors passage journalisé V1-21 (à reclasser en V1-23)',
        'media:sync-emissions-from-parent' => 'travail interne sur des données déjà en base, ou import de référentiel public hors passage journalisé V1-21 (à reclasser en V1-23)',
        'media:sync-from-companies' => 'travail interne sur des données déjà en base, ou import de référentiel public hors passage journalisé V1-21 (à reclasser en V1-23)',
        'naf:import' => 'travail interne sur des données déjà en base, ou import de référentiel public hors passage journalisé V1-21 (à reclasser en V1-23)',
        'origines:masquer-commentaire-ref' => 'conformité, rétention ou entretien de la base : aucune lecture de source tierce',
        'origines:releve-allumage' => 'conformité, rétention ou entretien de la base : aucune lecture de source tierce',
        'produits:activer' => 'envoi, campagne ou produit : sortant ou pilotage, pas une collecte',
        'produits:envoi' => 'envoi, campagne ou produit : sortant ou pilotage, pas une collecte',
        'produits:suspendre' => 'envoi, campagne ou produit : sortant ou pilotage, pas une collecte',
        'prospection-linkedin:releve' => 'travail interne sur des données déjà en base, ou import de référentiel public hors passage journalisé V1-21 (à reclasser en V1-23)',
        'prospection:purge-non-commercial' => 'travail interne sur des données déjà en base, ou import de référentiel public hors passage journalisé V1-21 (à reclasser en V1-23)',
        'prospection:purge-non-diffusible' => 'travail interne sur des données déjà en base, ou import de référentiel public hors passage journalisé V1-21 (à reclasser en V1-23)',
        'prospection:score-email-confidence' => 'travail interne sur des données déjà en base, ou import de référentiel public hors passage journalisé V1-21 (à reclasser en V1-23)',
        'prospection:stats' => 'travail interne sur des données déjà en base, ou import de référentiel public hors passage journalisé V1-21 (à reclasser en V1-23)',
        'reseau:alerter-ecarts' => 'calcul, contrôle ou rapport sur des données déjà en base : aucune lecture de source tierce',
        'retention:prune-scraper-runs' => 'conformité, rétention ou entretien de la base : aucune lecture de source tierce',
        'retention:purge' => 'conformité, rétention ou entretien de la base : aucune lecture de source tierce',
        'rgpd:anonymize-ips' => 'conformité, rétention ou entretien de la base : aucune lecture de source tierce',
        'rgpd:empreintes-ip-connexions' => 'conformité, rétention ou entretien de la base : aucune lecture de source tierce',
        'rgpd:purge-business-prospects' => 'conformité, rétention ou entretien de la base : aucune lecture de source tierce',
        'rgpd:purge-personnes' => 'conformité, rétention ou entretien de la base : aucune lecture de source tierce',
        'rgpd:purge-vivier' => 'conformité, rétention ou entretien de la base : aucune lecture de source tierce',
        'rgpd:verifications-en-attente' => 'conformité, rétention ou entretien de la base : aucune lecture de source tierce',
        'rpps:import' => 'travail interne sur des données déjà en base, ou import de référentiel public hors passage journalisé V1-21 (à reclasser en V1-23)',
        'scraping:backfill-src-tags' => 'travail interne sur des données déjà en base, ou import de référentiel public hors passage journalisé V1-21 (à reclasser en V1-23)',
        'socle:disque-surveiller' => 'mesure de la place du disque du serveur : aucune lecture de source tierce',
    ];

    /** @var (callable(string): ?array{contact: string, version: ?string})|null */
    private $lecteur;

    /** @param (callable(string): ?array{contact: string, version: ?string})|null $lecteur lecture du dernier contact (défaut : cache) */
    public function __construct(?callable $lecteur = null)
    {
        $this->lecteur = $lecteur;
    }

    /** @return list<string> */
    public static function cles(): array
    {
        return array_keys(self::SYSTEMES);
    }

    public static function existe(string $systeme): bool
    {
        return isset(self::SYSTEMES[$systeme]);
    }

    public static function exiger(string $systeme): void
    {
        if (! self::existe($systeme)) {
            throw new InvalidArgumentException("Système de collecte inconnu : {$systeme}");
        }
    }

    /**
     * Toutes les commandes de collecte du registre.
     *
     * @return list<string>
     */
    public static function commandes(): array
    {
        $toutes = [];
        foreach (self::SYSTEMES as $systeme) {
            array_push($toutes, ...$systeme['commandes']);
        }

        return $toutes;
    }

    public static function systemeDeLaCommande(string $commande): ?string
    {
        foreach (self::SYSTEMES as $cle => $systeme) {
            if (in_array($commande, $systeme['commandes'], true)) {
                return $cle;
            }
        }

        return null;
    }

    /**
     * BATTEMENT : l'exécuteur signale qu'il vit, appelable À TOUT MOMENT, y compris pendant un passage long
     * (sans quoi un passage de plus de 15 minutes ferait passer l'exécuteur pour « arrêté »).
     */
    public static function battement(string $systeme, ?string $version = null, ?DateTimeInterface $maintenant = null): void
    {
        self::noterContact($systeme, $version, $maintenant);
    }

    /** L'exécuteur du système signale qu'il vit (début et fin d'un passage, battement, ou battement des workers). */
    public static function noterContact(string $systeme, ?string $version = null, ?DateTimeInterface $maintenant = null): void
    {
        self::exiger($systeme);
        $version = $version !== null ? substr(preg_replace('/[^A-Za-z0-9._+-]/', '', $version) ?? '', 0, 40) : null;
        // Sans expiration : le « dernier contact » reste lisible après un long arrêt (c'est `SILENCE_MAX_S` qui
        // décide de l'état, pas la durée de vie de la note).
        Cache::forever(self::clefCache($systeme), [
            'contact' => ($maintenant ?? new DateTimeImmutable)->format(DATE_ATOM),
            'version' => $version === '' ? null : $version,
        ]);
    }

    /**
     * État de l'exécuteur d'un système.
     *
     * @return array{systeme: string, libelle: string, executeur: string, dernier_contact: ?string, version: ?string, etat: string}
     */
    public function etat(string $systeme, ?DateTimeInterface $maintenant = null): array
    {
        self::exiger($systeme);
        $maintenant ??= new DateTimeImmutable;
        $lu = $this->lecteur !== null ? ($this->lecteur)($systeme) : Cache::get(self::clefCache($systeme));
        $contact = null;
        $version = null;
        if (is_array($lu) && isset($lu['contact']) && is_string($lu['contact'])) {
            $contact = DateTimeImmutable::createFromFormat(DATE_ATOM, $lu['contact']) ?: null;
            $version = isset($lu['version']) && is_string($lu['version']) ? $lu['version'] : null;
        }
        $enMarche = $contact !== null
            && $contact <= $maintenant
            && ($maintenant->getTimestamp() - $contact->getTimestamp()) <= self::SILENCE_MAX_S;

        return [
            'systeme' => $systeme,
            'libelle' => self::SYSTEMES[$systeme]['libelle'],
            'executeur' => self::SYSTEMES[$systeme]['executeur'],
            'dernier_contact' => $contact?->format(DATE_ATOM),
            'version' => $version,
            'etat' => $enMarche ? self::ETAT_EN_MARCHE : self::ETAT_ARRETE,
        ];
    }

    /** @return list<array{systeme: string, libelle: string, executeur: string, dernier_contact: ?string, version: ?string, etat: string}> */
    public function etats(?DateTimeInterface $maintenant = null): array
    {
        return array_map(fn (string $cle): array => $this->etat($cle, $maintenant), self::cles());
    }

    private static function clefCache(string $systeme): string
    {
        return 'collecte:executeur:' . $systeme;
    }
}
