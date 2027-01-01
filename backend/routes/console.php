<?php

use App\Console\Commands\AuditVerifyChain;
use App\Console\Commands\CanauxRequetesVuesNettoyer;
use App\Console\Commands\CoverageRefreshMatrix;
use App\Console\Commands\CrmEntreprisesReprendreVerification;
use App\Console\Commands\CrmFederationsTrouverSites;
use App\Console\Commands\CrmInseeMiseAJourMensuelle;
use App\Console\Commands\CrmOppositionsReprendreNumeros;
use App\Console\Commands\CrmPublicAnnuaireOfficiel;
use App\Console\Commands\CrmSondeCleDePersonne;
use App\Console\Commands\CrmSondeNonDiffusibles;
use App\Console\Commands\CrmSondePersonnes;
use App\Console\Commands\CrmUsinePousserAgregats;
use App\Console\Commands\DisqueSurveiller;
use App\Console\Commands\EmpreintesIpConnexionsOublier;
use App\Console\Commands\EnvoiListesNoiresControler;
use App\Console\Commands\EnvoiRejouerCommandes;
use App\Console\Commands\EnvoiTemoinsReleve;
use App\Console\Commands\PartmanMaintenir;
use App\Console\Commands\RgpdVerificationsEnAttente;
use App\Crm\Annuaire\EnrichissementAnnuaire;
use App\Crm\EspaceProspection;
use App\Crm\Insee\MiseAJourMensuelle;
use App\Envoi\Dns\ControleDnsCommande;
use App\Envoi\Imap\ReleveFourreToutCommande;
use App\Envoi\Imap\ReleveImapCommande;
use App\Jobs\PassageRecetteJob;
use App\Support\BattementPlanificateur;
use App\Support\WorkspaceContext;
use Illuminate\Console\Application as ConsoleApplication;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// --- Scheduled jobs ---------------------------------------------------------
//
// 🔴 B17-002 (S1), mesure le 2026-08-21 — LE TTL DES VERROUS `withoutOverlapping`.
//
// Les 29 taches verrouillees de ce fichier portaient toutes `->withoutOverlapping()`
// SANS argument. Le cadre (Laravel 12.62, mesure dans le vendor du conteneur)
// donne alors a `$expiresAt` sa valeur par defaut :
//
//   Scheduling/ManagesAttributes.php:145   withoutOverlapping($expiresAt = 1440)
//   Scheduling/ManagesAttributes.php:70    public $expiresAt = 1440;
//   Scheduling/CacheEventMutex.php:44      ->lock($event->mutexName(), $event->expiresAt * 60)
//
// 1 440 minutes x 60 = 86 400 secondes : VINGT-QUATRE HEURES.
//
// Ce verrou n'est retire que par `Event::removeMutex()`, appele depuis
// `finish()` — c'est-a-dire seulement si le processus VA AU BOUT. Or :
//   - `docker-compose.yml:245` lance le planificateur par `php artisan
//     schedule:work`, et AUCUN des quatre fichiers Compose du depot ne declare
//     de `stop_grace_period` : Docker applique son defaut, SIGTERM puis SIGKILL
//     au bout de 10 secondes ;
//   - `.github/workflows/deploy-direct-ssh.yml:200` ET
//     `.github/workflows/deploy-staging.yml:189` recreent `scheduler` a CHAQUE
//     deploiement (`up -d --build --force-recreate --no-deps ... scheduler`) ;
//   - `backend/config/cache.php:4` place le verrou dans `redis`, et `redis`
//     n'est PAS recree par ce deploiement (`--no-deps`, services nommes) : le
//     verrou SURVIT au processus qu'on vient de tuer.
//
// Consequence : une tache tuee en plein travail par un redeploiement ne repart
// pas avant 24 heures. Sur `retention:prune-scraper-runs` et les purges RGPD,
// c'est une echeance manquee, et personne ne l'apprend.
//
// CE QUI EST FAIT ICI. Chaque verrou porte desormais un TTL EXPLICITE,
// dimensionne sur la duree plausible de SA tache et jamais au-dela de
// 360 minutes. La perte maximale d'un verrou orphelin passe de 24 h a 6 h — et
// a 10 minutes pour les taches infra-horaires (`campaigns:start-scheduled`,
// `crm:flush-outbound`). Le plafond de 6 h laisse passer la tache quotidienne
// suivante, qui est a 24 h d'ecart.
//
// CE QUI EST FAIT AILLEURS. `infra/docker/entrypoint-prod.sh` joue
// `php artisan schedule:clear-cache` quand la commande du conteneur est
// `schedule:work` — c'est-a-dire au redemarrage du planificateur, le seul
// instant ou l'on sait qu'aucune tache planifiee ne tourne. Le TTL est le
// filet ; cette liberation est la porte de sortie normale. Les deux
// deploiements (production et preproduction) construisent leur `scheduler` sur
// la cible `prod`, donc sur CET entrypoint : un seul geste couvre les deux.
//
// CE QUI N'EST PAS FAIT. Les sept taches planifiees SANS `withoutOverlapping`
// (`coverage:refresh-matrix`, `blacklists:check` [retirée depuis, remplacée par K13], `audit:verify-chain`,
// `retention:purge`, `rgpd:anonymize-ips`, `anomaly:detect`,
// `signals:nightly-scan`) ne sont pas concernees par ce constat : sans verrou,
// il n'y a pas de verrou orphelin. Leur absence de verrou est un autre sujet.
//
// Garde : `backend/tests/Feature/Console/VerrousDuPlanificateurTest.php`
// (plafond 360 min, plancher 5 min, temoin de couverture chiffre a 25 taches,
// et la mecanique mesuree : a 1440 le verrou tient encore 30 minutes apres la
// mort de son porteur, a 10 il est tombe).
//
// 🔴 A08-001 (S1), mesure le 2026-08-20. Cette ligne etait
// `Schedule::command('coverage:refresh-matrix')->hourly();` — rien d'autre.
// La commande echouait a CHAQUE passage depuis l'armement du role applicatif
// (`must be owner of materialized view coverage_matrix_cells` : REFRESH est
// reserve au proprietaire, aucun GRANT ne l'accorde), et le planificateur de
// Laravel N'INTERPRETE PAS le code de sortie d'une commande planifiee : 71
// passages, 71 echecs, zero alerte, une matrice de couverture figee.
// Le geste lui-meme est repare cote commande (fonction SECURITY DEFINER) ;
// `onFailure()` est le seul crochet du planificateur qui lise le code de
// sortie — il couvre le cas ou la commande meurt AVANT d'avoir pu journaliser.
Schedule::command('coverage:refresh-matrix --concurrent') // C12 : l'écran Couverture reste lisible pendant le calcul
    ->hourly()
    ->onFailure(function (): void {
        Log::critical(
            CoverageRefreshMatrix::PREFIXE_ALERTE . ' : la tache planifiee horaire s\'est '
            . 'terminee en echec. La matrice de couverture est figee — voir les lignes '
            . 'precedentes du journal.',
        );
    });
// `blacklists:check` n'est plus planifiée : REMPLACÉE par `envoi:listes-noires:controler` (K13, plus bas).
// L'ancienne commande ne faisait rien et affichait « all IPs assumed clean » : un faux vert.
// 🔴 B16-006 / F39-006 / B17-003 (S1), mesure le 2026-08-20. Cette ligne etait
// `Schedule::command('audit:verify-chain')->dailyAt('03:00');` — rien d'autre.
// Le planificateur de Laravel N'INTERPRETE PAS le code de sortie d'une commande
// planifiee : le `return self::FAILURE` de `AuditVerifyChain` disparaissait, et
// sa sortie `$this->error(...)` partait sur un flux sans lecteur (ni
// `sendOutputTo`, ni `emailOutputOnFailure` ici). Resultat mesure : une chaine
// d'audit rompue restait rompue en silence jusqu'a ce que quelqu'un ouvre la
// route de verification a la main. Une preuve dont la rupture n'alerte personne
// n'est pas une preuve.
//
// `onFailure()` est le seul crochet du planificateur qui lise le code de sortie.
// Il double l'alerte que la commande emet deja : la commande couvre l'appel
// manuel, ce rappel couvre le cas ou elle meurt avant d'alerter (fatale, OOM,
// conteneur tue) — dans ce cas elle n'a rien journalise, mais le planificateur
// voit tout de meme un code de sortie non nul.
Schedule::command('audit:verify-chain')
    ->dailyAt('03:00')
    ->onFailure(function (): void {
        Log::critical(
            AuditVerifyChain::PREFIXE_ALERTE . ' : la tache planifiee de 03:00 '
            . "s'est terminee en echec. La chaine d'audit est rompue ou "
            . 'inverifiable — voir les lignes precedentes du journal.',
        );
    });
// 🔴 B11-003 (S1) — la portee de `retention:purge` est desormais OBLIGATOIRE :
// sans `--workspace=` ni `--all-workspaces`, la commande REFUSE (un `artisan`
// lance sans y penser purgeait auparavant tous les locataires a la fois). La
// tache PLANIFIEE, elle, veut bel et bien tous les espaces : on l'ecrit.
// `--force` est requis par le trait `RefuseUneSuppressionMassive` en contexte
// non interactif — c'est le meme aveu ecrit que pour les purges prospection.
Schedule::command('retention:purge --all-workspaces --force')->dailyAt('04:00');
// 🔴 B10-003 (S1), mesure le 2026-08-20 — « le partitionnement d'audit_logs
// n'est entretenu par personne ». `Dockerfile.postgres:49-51` compile pg_partman
// en `NO_BGW=1` et designe explicitement « le cron de partition mgmt sera
// Laravel scheduler » : CETTE LIGNE-CI est ce remplacant, qui n'avait jamais ete
// ecrit. Avant elle, `run_maintenance` n'apparaissait qu'a UN endroit du depot :
// un runbook d'incident MANUEL (infra/runbooks/02-disk-full.md).
// Mesure : les partitions s'arretaient a `audit_logs_p20270201` (fevrier 2027),
// et la retention de 24 mois — que pg_partman n'applique QUE dans
// `run_maintenance` — n'etait declenchee par rien.
// 01:30 : aucun autre travail planifie a cette heure, et la maintenance passe
// avant `audit:verify-chain` (03:00) et `retention:purge` (04:00).
// `onFailure()` : le planificateur de Laravel N'INTERPRETE PAS le code de sortie
// d'une commande planifiee (patron A08-001 / B16-006 ci-dessus). Sans ce
// crochet, une maintenance de partitions qui echoue reproduirait exactement le
// defaut qu'on repare : une piece qui ne tourne plus, et personne pour le voir.
Schedule::command(PartmanMaintenir::SIGNATURE_PLANIFIEE)
    ->dailyAt('01:30')
    ->withoutOverlapping(60)
    ->onOneServer()
    ->onFailure(function (): void {
        Log::critical(
            PartmanMaintenir::PREFIXE_ALERTE . " : la tache planifiee de 01:30 s'est terminee en "
            . "echec. Les partitions a venir d'audit_logs ne sont peut-etre plus creees, et la "
            . "retention de 24 mois n'est plus appliquee — voir les lignes precedentes du journal.",
        );
    });
// ── SONDE A05-001 : la fiche 360 est-elle atteignable ? ─────────────────────
//
// 🔴 LE DEFAUT QU'ELLE FERME N'EST PAS L'ABSENCE DU SECRET, C'EST LE SILENCE.
//
// `contacts.person_key` se calcule avec un secret venu du site
// (`CRM_PERSON_KEY_SECRET`), dont le defaut est la chaine VIDE. Sans lui, la
// fiche 360 n'est offerte pour AUCUNE personne. Mesure du 2026-08-21 :
//
//   - la migration de remplissage s'AJOURNE proprement, en le journalisant UNE
//     fois, au milieu d'un deploiement ;
//   - `crm:remplir-cle-personne` n'etait PLANIFIEE NULLE PART ;
//   - aucune sonde ne verifiait ce secret.
//
// Le produit tournait donc sans erreur, et une fonctionnalite entiere n'existait
// pas. C'est le patron A08-001 / B16-006 : une piece qui ne tourne plus, et
// personne pour le voir. La sonde ne POSE pas le secret — un secret de
// production ne se pose pas depuis le depot — elle rend son absence AUDIBLE et
// dit le geste qui la fait taire.
Schedule::command(CrmSondeCleDePersonne::SIGNATURE_PLANIFIEE)
    ->dailyAt('06:10')
    ->withoutOverlapping(30)
    ->onOneServer()
    ->onFailure(function (): void {
        Log::critical(
            CrmSondeCleDePersonne::PREFIXE_ALERTE . ' : la sonde de 06:10 est sortie en echec. '
            . 'Soit `CRM_PERSON_KEY_SECRET` est absent, soit des fiches attendent encore leur cle, soit rien n a pu etre lu '
            . '— voir la ligne precedente du journal, qui nomme le cas et le geste.',
        );
    });

// ── C19-010 : GUETTER, PLUTOT QUE RATTRAPER ────────────────────────────────
//
// Comptage sur la production du 2026-08-21, sur 4 295 349 fiches : 0 fiche
// marquee `[ND]`, 0 fiche sans denomination, 0 en corbeille. Il n'y avait RIEN a
// rattraper — et ecrire une commande qui rejoue l'INSEE pour zero ligne aurait
// produit du code jamais exerce, donc du code qu'on decouvre casse le jour ou on
// en a besoin.
//
// Ce qui reste a defendre, c'est la REAPPARITION. Si une seule fiche non
// diffusible revient, c'est que l'ENTREE s'est rouverte, et cela doit s'apprendre
// le jour meme. *On ne repare pas ce qui n'est pas casse ; on installe de quoi
// savoir si ca casse.*
Schedule::command(CrmSondeNonDiffusibles::SIGNATURE_PLANIFIEE)
    ->dailyAt('06:20')
    ->withoutOverlapping(30)
    ->onOneServer()
    ->onFailure(function (): void {
        Log::critical(
            CrmSondeNonDiffusibles::PREFIXE_ALERTE . ' : la sonde de 06:20 est sortie en echec. '
            . 'Des personnes qui ont demande a l INSEE de NE PAS etre publiees sont en base, ou rien n a pu etre lu — '
            . 'voir la ligne precedente du journal, qui compte et dit le geste.',
        );
    });

Schedule::command('rgpd:anonymize-ips')->dailyAt('04:30');

// L8-07 : l'empreinte d'IP des connexions passe à NULL après 12 mois (`crm.journaux.empreinte_ip_mois`).
// Aucune ligne supprimée. La commande écrit elle-même au journal `critical` si la base refuse.
Schedule::command(EmpreintesIpConnexionsOublier::SIGNATURE_PLANIFIEE)->dailyAt('04:35')->withoutOverlapping(60)->onOneServer();

// Mémoire des requêtes signées : retire les lignes techniques expirées depuis plus d'un jour, par lots bornés. Aucune autre table.
Schedule::command(CanauxRequetesVuesNettoyer::SIGNATURE_PLANIFIEE)->dailyAt('04:50')->withoutOverlapping(10)->onOneServer();

// Envoi K1 : rejeu des commandes non acquittées (idempotent par commande_id ; sans effet tant que
// ENVOI_REEL_ACTIF et ENVOI_K1_ACTIF ne sont pas vrais).
Schedule::command(EnvoiRejouerCommandes::SIGNATURE_PLANIFIEE)->everyFiveMinutes()->withoutOverlapping(10)->onOneServer();

// Relecture R7 (PR #255) : un effacement dont la preuve différée n'a pas
// conclu en 24 h est SIGNALÉ (journal `error`), pas seulement affiché.
Schedule::command(RgpdVerificationsEnAttente::SIGNATURE_PLANIFIEE)->dailyAt('07:10')->withoutOverlapping(30)->onOneServer();

// Oppositions générales reçues du site dont rien ne prouve que les numéros ont été fermés (tâche perdue par la file) : relancées, par lot borné.
// 07:20 à Paris, soit 05:20 ou 06:20 UTC : loin de la fenêtre 02:30-03:20 UTC. Ne supprime rien.
Schedule::command(CrmOppositionsReprendreNumeros::SIGNATURE_PLANIFIEE)
    ->dailyAt('07:20')
    ->withoutOverlapping(30)
    ->onOneServer()
    ->onFailure(static fn () => Log::critical('crm:oppositions:reprendre-numeros en échec : des numéros opposés sont peut-être encore ouverts, voir la ligne précédente du journal.'));

Schedule::command('anomaly:detect')->everyFifteenMinutes();
Schedule::command('signals:nightly-scan')->dailyAt('02:00');

// Sprint 19.7 — Campagnes de scraping
// FERMÉ par `COLLECTE_PROGRAMMEES_DEMARRAGE` (faux par défaut) : une collecte démarrée appelle des services externes.
Schedule::command('campaigns:start-scheduled')->everyMinute()->withoutOverlapping(10)
    ->skip(static fn (): bool => config('collecte.programmees_demarrage') !== true);

// Sprint Pipeline 360° — Refresh quotidien des audiences actives
Schedule::command('audiences:full-refresh')
    ->dailyAt('04:00')
    ->withoutOverlapping(120)
    ->onOneServer();

// Rattrapage : la nuit peut être coupée (déploiement, panne). Seulement les segments non rafraîchis depuis plus de 20 h ;
// jamais en même temps que le passage de 04:00 (verrou pris par la commande elle-même). 07:30 : avant les heures de travail.
Schedule::command('audiences:full-refresh --non-rafraichis-depuis=20')
    ->dailyAt('07:30')
    ->withoutOverlapping(120)
    ->onOneServer();

// Sprint Pipeline 360° — Re-scrape mensuel companies archivées sans email
//
// A09-012 / B17-007 (audit 360) : le commentaire qui tenait ici renvoyait la
// commande à un Sprint Hardening (H6) futur et présentait la tâche comme
// inoffensive tant que ce sprint n'aurait pas eu lieu. Mesure du 2026-08-22 : la
// commande est bel et bien déclarée
// (app/Console/Commands/RescrapeArchivesCommand.php:23), donc le `skip()` rendait
// false à chaque passage et la tâche tournait pour de bon. Le commentaire mentait
// sur ce que la prod fait une fois par mois — c'est la raison pour laquelle il a
// été remplacé par la description du travail réel, ci-dessous.
//
// Ce que cette ligne déclenche vraiment : le 1er du mois à 02:00, un essai À
// BLANC, qui compte jusqu'à 200 companies `archived_no_email` inertes depuis 30+
// jours et ne met RIEN en file. La relance réelle exige `--appliquer`, posé ici
// seulement sur décision du responsable du projet.
//
// Le `skip()` est retiré avec le commentaire, et c'est délibéré : si la commande
// venait à disparaître, on VEUT que la tâche échoue visiblement plutôt qu'elle se
// saute en silence pendant des mois — c'est ce silence qui a produit ce constat.
Schedule::command('companies:rescrape-archives --limit=200')
    ->monthlyOn(1, '02:00')
    ->withoutOverlapping(120)
    ->onOneServer();

// Sprint H12 — Retry Google Places pour les companies pending (quota mensuel atteint)
// Tourne le 1er de chaque mois à 03:00 (1h après rescrape-archives), À BLANC : elle
// compte jusqu'à 500 companies portant `signals.google_places_pending`, sans rien
// mettre en file (la relance réelle exige `--appliquer`, jamais posé ici).
//
// A09-012 / B17-007 : la même fermeture `skip()` morte a été retirée ici. La
// commande existe (app/Console/Commands/RetryGooglePlacesCommand.php:25) ; le test
// d'existence rendait donc toujours false, et il masquait la disparition éventuelle
// de la commande au lieu de la signaler.
Schedule::command('companies:retry-google-places --limit=500')
    ->monthlyOn(1, '03:00')
    ->withoutOverlapping(120)
    ->onOneServer();

// --- Chantier base médias : rafraîchissement automatique (« set & forget ») ---
// Extraction des nouveaux médias (par NAF) depuis companies — idempotent, quotidien.
Schedule::command('media:extract-from-companies')
    ->dailyAt('05:00')
    ->withoutOverlapping(120)
    ->onOneServer();

// Anti-divergence : les médias liés à une entreprise héritent de son site/email/tél
// (l'entreprise = source de vérité). Tourne après l'extraction.
Schedule::command('media:sync-from-companies')
    ->dailyAt('05:15')
    ->withoutOverlapping(120)
    ->onOneServer();

// Héritage émission→chaîne : les émissions TV/radio héritent site/email/tél de leur
// chaîne parente. Tourne APRÈS media:sync-from-companies (05:15) pour que les chaînes
// aient déjà hérité de leur entreprise avant que les émissions n'héritent d'elles.
Schedule::command('media:sync-emissions-from-parent')
    ->dailyAt('05:20')
    ->withoutOverlapping(60)
    ->onOneServer();

// Rattachement SÛR des médias autonomes à leur entreprise éditrice (SIREN/nom exact
// unique). Hebdo (dimanche tôt) : opération ensembliste sur ~4,3M companies.
// `--limit` (par espace et par étape) borne le premier passage ; le reste suit les semaines suivantes.
Schedule::command('media:link-to-companies --limit=2000')
    ->weeklyOn(0, '04:00')
    ->withoutOverlapping(360)
    ->onOneServer();

// Statut actuel/disparu des émissions Wikidata (date de fin P582). Hebdo, borné en
// mémoire (--limit) + reprenable : les runs successifs balaient tout le stock.
Schedule::command('media:tag-emissions-status --limit=20000')
    ->weeklyOn(0, '04:15')
    ->withoutOverlapping(180)
    ->runInBackground();

// media:find-websites — Coupé le 04/10/2026 (décision du propriétaire) : devinette non vérifiée. Lançable à la main.

// Rafraîchissement hebdomadaire des registres officiels CPPAP (lundi tôt).
Schedule::command('media:import-opendatasoft cppap')->weeklyOn(1, '02:15')->withoutOverlapping(120)->onOneServer();
Schedule::command('media:import-opendatasoft spel')->weeklyOn(1, '02:30')->withoutOverlapping(120)->onOneServer();
Schedule::command('media:import-opendatasoft agences')->weeklyOn(1, '02:45')->withoutOverlapping(120)->onOneServer();

// Émissions TV/radio FR + présentateurs via Wikidata SPARQL (hebdo, dimanche tôt).
Schedule::command('media:import-emissions-wikidata')->weekly()->sundays()->at('03:00')->withoutOverlapping(180)->runInBackground();

// Radios FM + chaînes TV autorisées par l'ARCOM (niveau station, zone géo) — hebdo.
Schedule::command('media:import-arcom')->weekly()->sundays()->at('03:30')->withoutOverlapping(180)->runInBackground();

// media:generate-redaction-emails — Coupé le 04/10/2026 (décision du propriétaire) : devinette non vérifiée. Lançable à la main.

// ── Correctifs audit 2026-07-14 ────────────────────────────────────────────────

// Acquisition des JOURNALISTES (extraction LLM Mistral des pages ours/mentions légales).
// Ciblé sur la presse ÉDITORIALE (pas les boîtes de prod). Gaté par MEDIA_JOURNALISTS_ENABLED.
Schedule::command('journalists:scrape-ours --editorial --limit=300')->dailyAt('05:40')->withoutOverlapping(180)->runInBackground();

// Confiance email A/B/C des médias (même barème que les contacts) — quotidien.
Schedule::command('media:score-confidence')->dailyAt('05:25')->withoutOverlapping(60)->onOneServer();

// Rattachement des émissions TV orphelines à leur chaîne (fallback nom normalisé) — hebdo.
Schedule::command('media:link-emissions-to-channels')->weeklyOn(0, '04:30')->withoutOverlapping(120)->runInBackground();

// Backfill périodicité médias (no-op tant qu'aucune source fiable n'est branchée) — hebdo.
Schedule::command('media:backfill-periodicity')->weeklyOn(1, '03:15')->withoutOverlapping(60)->onOneServer();

// Blogs curés (media_type=blog) — hebdo.
Schedule::command('media:import-blogs')->weeklyOn(1, '03:30')->withoutOverlapping(60)->onOneServer();

// Scoring de confiance email A/B/C (déterministe, sans SMTP) — quotidien. `--limit` (par espace : contacts, puis
// sociétés) borne le premier passage ; le reste suit les nuits suivantes.
Schedule::command('prospection:score-email-confidence --limit=20000')->dailyAt('04:45')->withoutOverlapping(60)->onOneServer();

// Rétention : purge des scraper_runs de plus de 90 jours — quotidien.
Schedule::command('retention:prune-scraper-runs --days=90')->dailyAt('04:20')->withoutOverlapping(120)->onOneServer();

// Enrichissement direct des médias (scrape site → emails/tél) — rattrapage continu borné.
// Le gros run initial se lance en systemd shardé ; ici on rattrape les nouveaux médias.
Schedule::command('media:enrich --limit=5000')->everyThreeHours()->withoutOverlapping(180)->runInBackground();

// Purge des emails médias parasites/sur-partagés (plateformes/parking) — quotidien.
Schedule::command('media:clean-emails --threshold=10')->dailyAt('05:05')->withoutOverlapping(60)->onOneServer();

// Le planificateur ne lit pas le code de sortie : sans `onFailure`, une tâche médias en échec (oppositions illisibles, un espace en
// erreur) n'alertait personne. Posé ici sur toutes les tâches `media:*` déclarées ci-dessus ; l'alerte ne nomme que la commande.
foreach (Schedule::events() as $tache) {
    if (preg_match('/ (media:[a-z-]+)/', (string) $tache->command, $nom) === 1) {
        $tache->onFailure(static function () use ($nom): void {
            Log::critical("[MEDIAS] {$nom[1]} : la tâche planifiée est sortie en échec. Voir les lignes précédentes du journal.");
        });
    }
}

// L3c-0 (ADR contrat v3 § 6, « AUCUNE PURGE ») — les trois purges mensuelles
// `rgpd:purge-vivier`, `rgpd:purge-business-prospects` et `rgpd:purge-personnes`
// ne sont PLUS planifiées. Leurs commandes refusent aussi toute exécution à la main,
// même avec `--force`. Aucune tâche planifiée ne supprime de personne, de contact
// ni de candidat (gardé par `AucuneSuppressionDePersonneTest`).

// Lot L4-C — SENTINELLE du flux personnes : des inscriptions ou des demandes du
// guide reçues en 24 h, et aucune rattachée à une personne, drapeau ouvert.
// Le patron des sondes de 06:10 et 06:20 : `onFailure()` est le seul crochet
// qui lise le code de sortie d'une tâche planifiée.
Schedule::command(CrmSondePersonnes::SIGNATURE_PLANIFIEE)
    ->dailyAt('06:30')
    ->withoutOverlapping(30)
    ->onOneServer()
    ->onFailure(function (): void {
        Log::critical(
            CrmSondePersonnes::PREFIXE_ALERTE . ' : la sonde de 06:30 est sortie en echec. '
            . 'Des evenements lettre/guide arrivent sans produire de personne — voir la ligne '
            . 'precedente du journal, qui compte et dit le geste.',
        );
    });

// Lot L5 (2026-08-14) — mini-outbox CRM → site : les oppositions nées dans la
// console convergent vers le site (sinon les deux systèmes se réécrivent à des
// opposés). Construite INERTE : le skip() saute le run tant que
// CRM_OUTBOUND_ENABLED n'est pas à true, et la commande elle-même refuse
// (double verrou, comme les purges). withoutOverlapping : deux passages
// concurrents rejoueraient les mêmes lignes dues.
Schedule::command('crm:flush-outbound')
    ->everyFiveMinutes()
    ->withoutOverlapping(10)
    ->onOneServer()
    ->skip(fn (): bool => ! filter_var(config('crm.outbound_enabled', false), FILTER_VALIDATE_BOOLEAN));

// Chantier 3 (2026-09-29) — le SITE WEB des fédérations sans contact, par
// Brave, avec le SEUL crédit gratuit du mois (budget de Will : zéro euro).
// FERMÉE par défaut : le skip() saute le passage tant que
// CRM_BRAVE_FEDERATIONS_PLANIFIEE n'est pas à true. Ouverte, elle consomme le
// sous-quota du mois (CRM_BRAVE_QUOTA_FEDERATIONS, sous CRM_BRAVE_QUOTA_MENSUEL,
// compté en base) et s'arrête d'elle-même au plafond. Une requête par seconde : ~900 requêtes, et jusqu'à trois
// pages d'accueil vérifiées par fiche, tiennent dans le verrou de 4 h ; en
// arrière-plan, pour ne pas retenir les autres tâches du planificateur.
Schedule::command(CrmFederationsTrouverSites::SIGNATURE_PLANIFIEE)
    ->monthlyOn(3, '05:30')
    ->withoutOverlapping(240)
    ->onOneServer()
    ->runInBackground()
    ->skip(fn (): bool => ! filter_var(config('crm.brave.federations_planifiee', false), FILTER_VALIDATE_BOOLEAN));

// Vérification des e-mails (2026-09-29) — `crm:emails:verifier`, chaque
// DIMANCHE à 05:00 : les adresses nouvelles, et les domaines résolus il y a
// plus de `revalider_apres_jours` jours. Aucun sondage SMTP, aucune adresse
// supprimée ; une fiche dont la vérification n'a pas bougé n'est pas réécrite.
//
// FERMÉE PAR DÉFAUT : le skip() saute le passage tant que
// CRM_EMAILS_VERIFICATION_PLANIFIEE n'est pas à true (config
// crm.emails_verification.planifiee), et le saut se JOURNALISE — une tâche
// retenue sans trace est indistinguable d'une tâche qui tourne. L'ouvrir
// APRÈS une première exécution manuelle réussie (procédure dans la PR).
// withoutOverlapping(360) : la plus longue borne admise (B17-002) ; un passage
// hebdomadaire ne revérifie que ce qui a changé, bien en deçà.
Schedule::command('crm:emails:verifier')
    ->weeklyOn(0, '05:00')
    ->withoutOverlapping(360)
    ->onOneServer()
    ->skip(function (): bool {
        $ferme = ! filter_var(config('crm.emails_verification.planifiee', false), FILTER_VALIDATE_BOOLEAN);
        if ($ferme) {
            Log::info('[EMAILS] Vérification hebdomadaire SAUTÉE : CRM_EMAILS_VERIFICATION_PLANIFIEE n\'est pas à true.');
        }

        return $ferme;
    })
    ->onFailure(function (): void {
        Log::error('[EMAILS] crm:emails:verifier (dimanche 05:00) est sortie en échec — le journal dit le lot annulé et la reprise (--source, --depuis-id).');
    });

// Lot N8 (2026-10-03) — MISE À JOUR MENSUELLE INSEE : les modifications Sirene
// depuis la dernière exécution réussie (créations du périmètre, fermetures et
// non diffusibles MARQUÉS, champs INSEE). Rien n'est jamais supprimé.
//
// Une fois par mois : le 4, à 09:30 heure de Paris, QUEL QUE SOIT le jour de
// la semaine — dimanche et lundi compris (décision du 04/10/2026 : les tâches
// lourdes planifiées tournent la nuit, 02:00-05:30 ; la journée est libre).
// `MiseAJourMensuelle::estJourPlanifie` le redit et borne la fenêtre
// 08:00-19:00.
//
// Serveur à 2 CPU : traitement séquentiel, ≈ 30 requêtes Sirene par minute, en
// arrière-plan. `--duree-max=300` (5 h) rend la main avant 15:00 et sous le
// verrou de 360 min (B17-002) ; un passage coupé reprend au curseur mémorisé.
Schedule::command(CrmInseeMiseAJourMensuelle::SIGNATURE_PLANIFIEE . ' --duree-max=300')
    ->cron('30 9 4 * *')
    ->timezone(MiseAJourMensuelle::FUSEAU)
    ->between('08:00', '19:00')
    ->when(fn (): bool => MiseAJourMensuelle::estJourPlanifie(now()))
    ->withoutOverlapping(360)
    ->createMutexNameUsing(MiseAJourMensuelle::VERROU)
    ->onOneServer()
    ->runInBackground()
    ->onFailure(function (): void {
        Log::error('[INSEE] crm:insee:mise-a-jour-mensuelle est sortie en échec — le passage reste « echouee » dans insee_mises_a_jour, avec son curseur : relancer la commande le reprend.');
    });

// Avis exactitude #313, R6 — REPRISE LES JOURS SUIVANTS. Un passage coupé
// (`--duree-max`, plafond d'écritures, 429 persistant, réseau) ne doit pas
// attendre un mois : TOUS LES JOURS, dimanche et lundi compris, à 09:30 heure
// de Paris, 08:00-19:00 — UNIQUEMENT s'il existe un passage `en_cours` ou
// `echouee` (`MiseAJourMensuelle::repriseEnAttente`), donc tant que le
// rattrapage n'est pas fini, et jamais le jour de la mensuelle elle-même. Sans `--depuis` : la commande reprend le
// passage inachevé, à son curseur. Même verrou que la mensuelle.
Schedule::command(CrmInseeMiseAJourMensuelle::SIGNATURE_PLANIFIEE . ' --duree-max=300')
    ->cron('30 9 * * *')
    ->timezone(MiseAJourMensuelle::FUSEAU)
    ->between('08:00', '19:00')
    ->when(fn (): bool => MiseAJourMensuelle::estJourDeReprise(now()) && MiseAJourMensuelle::repriseEnAttente())
    ->withoutOverlapping(360)
    ->createMutexNameUsing(MiseAJourMensuelle::VERROU)
    ->onOneServer()
    ->runInBackground()
    ->onFailure(function (): void {
        Log::error('[INSEE] reprise de crm:insee:mise-a-jour-mensuelle sortie en échec — le passage reste « echouee », avec son curseur.');
    });

// ANNUAIRE OFFICIEL DE L'ADMINISTRATION (décision du 04/10/2026) — e-mail,
// téléphone et site officiels des fiches du secteur public, rapprochement
// CERTAIN, rien d'écrasé (conflit → proposition), rien de supprimé.
//
// MENSUELLE, APRÈS la mise à jour INSEE (le 4, reprise le 5) : à partir du 6,
// tous les jours à 15:00 heure de Paris, TANT QUE le passage du mois n'est
// pas fini (`EnrichissementAnnuaire::moisTermine`) et qu'aucun passage INSEE
// ne reste à finir. 15:00 : la mise à jour INSEE (09:30, `--duree-max=300`)
// a rendu la main ; la commande s'arrête d'elle-même à 19:00 (fin de
// fenêtre) et reprend le lendemain au curseur. Sans chevauchement : verrou
// du planificateur, et verrou « un seul traitement lourd à la fois » pris
// par la commande (`TraitementsLourds`).
Schedule::command(CrmPublicAnnuaireOfficiel::SIGNATURE_PLANIFIEE)
    ->cron('0 15 * * *')
    ->timezone(EnrichissementAnnuaire::FUSEAU)
    ->between('08:00', '19:00')
    ->when(function (): bool {
        $espace = EspaceProspection::resoudre(null);

        return $espace !== null
            && EnrichissementAnnuaire::estJourPlanifie(now())
            && ! EnrichissementAnnuaire::moisTermine($espace, now())
            && ! MiseAJourMensuelle::repriseEnAttente($espace);
    })
    ->withoutOverlapping(300)
    ->createMutexNameUsing(EnrichissementAnnuaire::VERROU_PLANIFICATEUR)
    ->onOneServer()
    ->runInBackground()
    ->onFailure(function (): void {
        Log::error('[ANNUAIRE] crm:public:annuaire-officiel est sortie en échec (ou a refusé de partir) — le curseur du mois est gardé : le passage reprendra au prochain lancement.');
    });

// VÉRIFICATION DES SITES EN CONTINU — la REPRISE seulement : sans demande
// faite à la main (atelier, confirmation « OUI »), cette ligne ne fait rien.
// Une mise en ligne recrée les conteneurs et coupe le passage : il repart ici,
// au curseur, dans les 5 minutes. En arrière-plan : le passage dure des jours
// et ne retient aucune autre tâche ; le verrou de la commande interdit deux
// passages à la fois, au-delà même des 360 minutes du verrou du planificateur.
Schedule::command(CrmEntreprisesReprendreVerification::SIGNATURE_PLANIFIEE)
    ->everyFiveMinutes()
    ->withoutOverlapping(360)
    ->onOneServer()
    ->runInBackground();

// Avis #308, réserve 5 — BATTEMENT DU PLANIFICATEUR. Chaque minute, un
// horodatage posé en cache (en processus : ni sous-processus artisan, ni
// requête SQL, ni verrou) ; `crm:canaux:etat` lève `planificateur_arrete`
// s'il a plus de 15 minutes. Sans lui, un conteneur `scheduler` mort fait
// taire toutes les tâches planifiées sans qu'aucune ne le dise.
Schedule::call(static fn () => BattementPlanificateur::battre())
    ->name(BattementPlanificateur::NOM_TACHE)
    ->everyMinute();

// Le disque du serveur : alerte à 80 %, puis à 90 % (cloche et courriel), avant que la base ne puisse plus écrire. Lecture seule.
Schedule::command(DisqueSurveiller::SIGNATURE_PLANIFIEE)
    ->everyFifteenMinutes()
    ->withoutOverlapping(10)
    ->onOneServer()
    ->onFailure(static fn () => Log::critical('socle:disque-surveiller en échec : la place du disque n’est plus surveillée.'));

// Contrat v3 de l'origine (ADR § 7, I5) — met `commentaire_ref` à l'écart (marqueur `masque_le`,
// valeur conservée) au bout de 12 mois. Ne supprime RIEN ; inerte tant que son interrupteur propre
// `ORIGINES_MASQUAGE_COMMENTAIRE_REF_ENABLED` (et `ORIGINES_V3_ENABLED`) est éteint.
Schedule::command('origines:masquer-commentaire-ref')
    ->dailyAt('03:40')
    ->withoutOverlapping(60)
    ->onOneServer();

// L7 — push AGRÉGÉ CRM → Usine (comptages seulement, aucune donnée de personne). Sort
// aussitôt tant que `USINE_AGREGATS_CRM_ENABLED` est éteint. Ne supprime RIEN.
Schedule::command(CrmUsinePousserAgregats::SIGNATURE_PLANIFIEE)
    ->dailyAt('05:30')
    ->withoutOverlapping(60)
    ->onOneServer();

// ENV-L1-EVT — tire les événements du serveur d'envoi (rebonds, livrés, reports). Inerte tant que ENVOI_REEL_ACTIF et
// ENVOI_K1_ACTIF ne sont pas tous deux vrais ; n'envoie aucun message, ne supprime rien.
// E8-B : déclarée AVANT les freins et le cycle (l'ordre de déclaration est l'ordre d'exécution dans la minute), au premier
// plan, et COUPÉE au bout de 45 s : un serveur lent ou en panne ne retient ni les freins ni le cycle. Chaque événement est
// écrit avec ses effets dans sa propre transaction : après une coupure, le passage suivant reprend au premier non traité.
$tirage = Schedule::command('envoi:tirer-evenements')
    ->everyMinute()
    ->withoutOverlapping(10)
    ->onOneServer();
$tirage->command = 'timeout -k 5 45 ' . $tirage->command;

// Envoi P0 L7 — freins automatiques : évalue tous les espaces (rebonds, plaintes, réponses, humain)
// et ouvre les pauses. Lecture de compteurs + écriture de pauses ; n'envoie rien, ne supprime rien.
Schedule::command('envoi:evaluer-freins')
    ->everyFiveMinutes()
    ->withoutOverlapping(10)
    ->onOneServer();

// Envoi P0 L7 — battement de l'homme mort (INF-025) : appelle sante() ; sans appel pendant 15 minutes
// en fenêtre d'envoi, toutes les files passent en pause. Inerte tant que ENVOI_REEL_ACTIF est éteint.
Schedule::command('envoi:sante')
    ->everyFiveMinutes()
    ->withoutOverlapping(10)
    ->onOneServer();

// K15 — supervision des envois : sante() du serveur (file, disque, mémoire, certificats, tunnel, horloge) + derniers
// contrôles K12/K13, alertes dédoublonnées, pause sur critique (jamais levée seule). Inerte tant que
// ENVOI_REEL_ACTIF, ENVOI_K1_ACTIF et ENVOI_SANTE_ACTIF ne sont pas tous vrais ; n'envoie rien.
Schedule::command('envoi:supervision-sante')
    ->everyFiveMinutes()
    ->withoutOverlapping(10)
    ->onOneServer();

// K12 — contrôle DNS quotidien des domaines d'envoi (PTR/SPF/DKIM/DMARC). Lecture du DNS et
// ajouts seulement ; n'envoie rien. Un domaine pas prêt n'est pas marqué vérifié ce jour.
ConsoleApplication::starting(static function (ConsoleApplication $artisan): void {
    $artisan->resolve(ControleDnsCommande::class);
});
Schedule::command(ControleDnsCommande::SIGNATURE_PLANIFIEE)
    ->dailyAt('05:45')
    ->withoutOverlapping(60)
    ->onOneServer();

// Envoi K13 — surveillance des listes noires (IP/domaines d'envoi), résolveur DNS LOCAL.
// Chaque minute : un « listé » met la ressource en pause au même passage (< 5 min) + alerte.
Schedule::command(EnvoiListesNoiresControler::SIGNATURE_PLANIFIEE)
    ->everyMinute()
    ->withoutOverlapping(5)
    ->onOneServer()
    // Code de sortie non nul (au moins un « non fiable ») : le planificateur ne le lit que par onFailure.
    // Critique, sauf l'attente prévue avant mise en service (envoi éteint, résolveur pas encore réglé) : un rappel par jour.
    ->onFailure(EnvoiListesNoiresControler::signalerEchec(...));

// Envoi P0 L5 — relance, chaque minute et sans nouveau clic, les effets (retrait de la file,
// arrêt par entreprise) des oppositions de désinscription restés inachevés. Idempotent ; ne supprime RIEN.
Schedule::command('envoi:relancer-effets-opposition')
    ->everyMinute()
    ->withoutOverlapping(5)
    ->onOneServer();

// Envoi L8-F12 — relève IMAP des retours (rebonds, plaintes, réponses), chaque minute. Sans elle, la supervision K15
// (`retours_muets`) passerait en critique et mettrait tout en pause 2 h après le premier envoi réel.
// DERRIÈRE `ENVOI_RELEVE_ACTIF` (faux par défaut) ET `ENVOI_REEL_ACTIF` : la commande se garde aussi elle-même.
// Lecture seule de la boîte ; n'écrit que des ajouts (curseur, événements). Aucune migration touchée.
ConsoleApplication::starting(static function (ConsoleApplication $artisan): void {
    $artisan->resolve(ReleveImapCommande::class);
    $artisan->resolve(ReleveFourreToutCommande::class);
});
// E8-B : les deux relèves tournent en arrière-plan, elles ne retiennent plus les tâches déclarées après elles.
Schedule::command(ReleveImapCommande::SIGNATURE_PLANIFIEE)
    ->everyMinute()
    ->withoutOverlapping(5)
    ->onOneServer()
    ->runInBackground()
    ->when(fn (): bool => config('envoi.reel_actif') === true && config('envoi.releve_actif') === true);

// ENV-RELEVE-N — boîtes fourre-tout, chaque minute, mêmes conditions que la relève ci-dessus ET un espace fourre-tout
// renseigné : sans ce réglage, rien ne tourne. Lecture seule de la boîte ; n'écrit que des ajouts.
Schedule::command(ReleveFourreToutCommande::SIGNATURE)
    ->everyMinute()
    ->withoutOverlapping(5)
    ->onOneServer()
    ->runInBackground()
    ->when(fn (): bool => config('envoi.reel_actif') === true && config('envoi.releve_actif') === true
        && (string) config('envoi.fourre_tout.espace') !== '');

// Envoi R16 — relève automatique des indésirables des témoins (frein « message en indésirables chez un témoin »), toutes les 15 minutes.
// DERRIÈRE `ENVOI_TEMOINS_RELEVE_ACTIF` (faux par défaut) ET `ENVOI_REEL_ACTIF` : la commande se garde aussi elle-même.
// Lecture seule des boîtes ; n'écrit que des ajouts (journée `releve_auto`, pause). Un constat freine, il ne libère jamais.
Schedule::command(EnvoiTemoinsReleve::SIGNATURE_PLANIFIEE)
    ->everyFifteenMinutes()
    ->withoutOverlapping(10)
    ->onOneServer()
    ->when(fn (): bool => config('envoi.reel_actif') === true && config('envoi.temoins_releve_actif') === true);

// PONT-LINKEDIN LI-E — veille quotidienne de la voie S (rappels, arrêt si acceptation basse, relevé du lundi).
// DERRIÈRE `PROSPECTION_LINKEDIN_ACTIVE` (faux par défaut) : `skip` ici, et la commande se garde aussi elle-même.
// Alertes au fondateur seul ; n'écrit que des ajouts ; aucun envoi, aucun appel vers LinkedIn.
Schedule::command('prospection-linkedin:releve')
    ->dailyAt('07:00')
    ->withoutOverlapping(30)
    ->onOneServer()
    ->skip(static fn (): bool => config('prospection_linkedin.active') !== true);

// V2-32 — écarts site ↔ CRM sur les apporteurs du réseau : une alerte groupée par jour, silence s'il n'y a rien de nouveau.
// Lit `audit_logs` et n'y ajoute que la trace de l'alerte ; canal : l'alerte du socle.
Schedule::command('reseau:alerter-ecarts')
    ->dailyAt('07:40')
    ->withoutOverlapping(30)
    ->onOneServer();

// Conservation : le 1er du mois, prépare la liste des personnes sans contact depuis plus de 3 ans. LECTURE SEULE sur les
// personnes. FERMÉ par `CRM_LISTE_TROIS_ANS_ENABLED` (faux par défaut) : `skip` ici, et la commande se garde aussi.
Schedule::command('crm:conservation:liste-trois-ans')
    ->monthlyOn(1, '06:40') // après les sondes quotidiennes de 06:10, 06:20 et 06:30
    ->withoutOverlapping(360)
    ->onOneServer()
    ->runInBackground()
    ->skip(static fn (): bool => config('crm.liste_trois_ans.enabled') !== true);

// Envoi S0 : planifications d'envoi rangées par fichier (vides tant que L8-ORCH et R06-ARCH ne les remplissent pas).
require __DIR__ . '/console/envoi-orchestration.php';
require __DIR__ . '/console/envoi-retention.php';
require __DIR__ . '/console/envoi-materialisation.php';
require __DIR__ . '/console/envoi-campagnes.php';
require __DIR__ . '/console/envoi-verdicts.php';
require __DIR__ . '/console/envoi-transport.php';
require __DIR__ . '/console/envoi-releve.php';
require __DIR__ . '/console/envoi-reactions.php';
require __DIR__ . '/console/envoi-liens.php';

// V2-15 — passage réel quotidien des sites actifs (un job par site). FERMÉ par `COLLECTE_SITES_PLANIFIEE` (faux par défaut) :
// `skip` ici, et le job refuse lui-même (interrupteur réel, notice, registre). La clé du jour empêche un second passage planifié.
// Chaque heure, on ne lance que les sites OUVERTS à cet instant et pas encore servis aujourd'hui : chacun passe à sa première heure ouverte.
// File `scrape:sites` (un seul processus) : des passages de neuf minutes n'occupent jamais les exécuteurs des autres tâches.
Schedule::call(static function (): void {
    foreach (DB::table('workspaces')->whereNull('deleted_at')->where('is_active', true)->pluck('id') as $espace) {
        WorkspaceContext::run((string) $espace, static function () use ($espace): void {
            // D'abord les passages coupés par un arrêt du serveur ; leur site n'en ouvre pas un second.
            $relances = PassageRecetteJob::reprendreApresArret((string) $espace);
            foreach (array_diff(PassageRecetteJob::aServir((string) $espace), $relances) as $site) {
                dispatch((new PassageRecetteJob($site))->pourEspace((string) $espace)->onQueue('scrape:sites'));
            }
        });
    }
})->name('collecte-sites-passages')->hourly()->withoutOverlapping(60)->onOneServer()
    ->skip(static fn (): bool => config('collecte.sites_planifiee') !== true);

// V3-10 — re-passage hebdomadaire des sites DÉJÀ collectés (dernière vue, « plus sur le site »). ÉTEINT par
// `COLLECTE_REPASSAGE_PLANIFIE` (faux par défaut). Même job et même clé du jour que le passage ci-dessus.
// Chaque heure aussi, mais seulement les sites ouverts et sans passage planifié depuis lundi : un par semaine, au premier jour ouvert.
Schedule::call(static function (): void {
    foreach (DB::table('workspaces')->whereNull('deleted_at')->where('is_active', true)->pluck('id') as $espace) {
        WorkspaceContext::run((string) $espace, static function () use ($espace): void {
            foreach (PassageRecetteJob::aServir((string) $espace, true) as $site) {
                dispatch((new PassageRecetteJob($site))->commeRepassage()->pourEspace((string) $espace)->onQueue('scrape:sites'));
            }
        });
    }
})->name('collecte-sites-repassage')->hourly()->withoutOverlapping(60)->onOneServer()
    ->skip(static fn (): bool => config('collecte.repassage_planifie') !== true);
