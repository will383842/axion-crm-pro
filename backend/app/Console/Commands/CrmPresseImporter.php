<?php

namespace App\Console\Commands;

use App\Crm\Campagnes\AdressePresseFiable;
use App\Crm\Collecte\JournaliseLaCommande;
use App\Crm\Doublons\FusionFiches;
use App\Crm\Identite\CleDePersonne;
use App\Crm\Opposition\EcartTelephone;
use App\Crm\Opposition\GardeCoordonnees;
use App\Crm\Personnes\NatureEmail;
use App\Crm\Presse\ContactsPodcast;
use App\Crm\Presse\EtiquettesMedia;
use App\Crm\Presse\JournalisteImporte;
use App\Crm\Presse\LigneJournaliste;
use App\Crm\Presse\PodcastsPresse;
use App\Crm\Presse\QualificationPresse;
use App\Crm\Referentiels\Classement;
use App\Crm\Scraping\ScrapedRecord;
use App\Crm\Scraping\ScrapedRecordIngestService;
use App\Crm\Scraping\ScrapeIngestOutcome;
use App\Crm\Scraping\ScrapeIngestRejection;
use App\Crm\Taxonomy;
use App\Crm\Telephone\NormaliseurTelephone;
use App\Services\Audit\AuditHashChain;
use App\Support\EligibiliteCampagne;
use App\Support\WorkspaceContext;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * IMPORTE UNE LISTE DE DIFFUSION PRESSE (2026-09-30) — même contrat que
 * `crm:import-federations` : `--dry-run`, paquets de 500, idempotente, rejets
 * comptés par motif, aucune valeur de ligne dans la sortie ni le journal.
 *
 * Le fichier vit HORS DU DÉPÔT (dépôt public : aucune donnée nominative n'y
 * entre). Une ligne JSON par média, avec au plus un journaliste :
 *
 *   {"identifiant": "presse:<source>:<code>",        (ou "siren": "<9 chiffres>")
 *    "nom": "…", "type": "presse_quotidien",          (valeur de media.media_type)
 *    "zone": "regional",                              (national|regional|departemental|local, facultatif)
 *    "departement": "69", "ville": "…", "code_postal": "69001",
 *    "site": "https://…", "email_redaction": "redaction@…", "telephone": "…",
 *    "theme": "économie",
 *    "journaliste": {"prenom": "…", "nom": "…", "fonction": "…", "rubrique": "…",
 *                    "email": "<adresse professionnelle publiée>", "acces": "email_redaction",
 *                    "telephone": "<numéro publié>", "fonction_confirmee": true,
 *                    "linkedin": "https://…"}}
 *
 * ── Mode d'emploi du téléphone et de la fonction confirmée ──────────────
 * Essayer avec `--dry-run` (rien n'est écrit), lire les compteurs, relancer
 * sans. `journaliste.telephone` (facultatif) suit la porte de l'adresse
 * (`acces` = `email_redaction`), passe par les mêmes oppositions et retraits,
 * ne remplace jamais un numéro présent ; sur un podcast, la ligne est rejetée.
 * `journaliste.fonction_confirmee` (booléen) remplace une fonction qui finit
 * par « (à vérifier) », venue de cet import et jamais modifiée depuis.
 * Compteurs (des nombres seuls) : `telephones_journalistes_*`,
 * `fonctions_confirmees`, `fonctions_gardees` (doute : rien n'est changé).
 *
 * ── La porte d'accès du journaliste (relecture sécurité de #264) ────────
 * `acces` prend une valeur de `Taxonomy::ACCES_PRESSE`. L'adresse n'est
 * posée sur le contact QUE si elle vaut `email_redaction` ; absente, ou
 * toute autre valeur : le contact est créé SANS adresse (compteur
 * `emails_journalistes_retenus_par_acces`), comme à l'harmonisation. Choix :
 * garder la personne (nom, fonction, LinkedIn servent aux relations presse
 * faites à la main) sans jamais rendre son adresse diffusable par défaut —
 * rejeter la ligne perdrait le média et la personne pour une adresse.
 *
 * ── Un journaliste opposé dans la console ne revient jamais ────────────
 * Avant d'entrer, le journaliste est cherché dans `journalists` parmi les
 * lignes OPPOSÉES ou EFFACÉES (`opt_out`, corbeille) : même nom sur le même
 * média (média de la fiche, ou de même nom), ou même adresse. Trouvé : il
 * n'est ni créé, ni complété, ni réactivé (`journalistes_opposes`).
 *
 * Plusieurs lignes d'un même média (un journaliste par ligne) visent la même
 * fiche par la même ancre.
 *
 * ── Le SIREN ne vient QUE des registres officiels (décision de Will) ────
 * Une ligne `{"siren": …}` ne peut que REJOINDRE une fiche existante qui
 * porte déjà ce SIREN (posé par le registre), ou un titre existant par
 * rapprochement. Si elle ne rejoint rien, elle est rejetée
 * (`siren_sans_fiche_existante`) : jamais de fiche créée avec le SIREN d'une
 * liste. Une ligne qui doit créer un titre porte un `identifiant`.
 *
 * ── Une source DÉCLARATIVE (veto de la relecture sécurité de #265) ──────
 * Une ligne visant une fiche EXISTANTE (par SIREN ou par rapprochement) qui
 * n'est pas déjà de la presse est rejetée (`fiche_existante_hors_presse`) :
 * la rattacher la protégerait et la sortirait de la prospection. Sur une
 * fiche existante de presse, la relation suit
 * `PromotionRelation::relationDeclarative` (jamais un type hors prospection
 * imposé) ; aucune étape n'est jamais demandée. Seule une fiche CRÉÉE par la
 * ligne reçoit `presse_media`.
 *
 * Un titre DÉJÀ en base sans SIREN (fiche `media:<id>` née de l'harmonisation)
 * est REJOINT (même nom normalisé, même type, département compatible), jamais
 * doublé d'une fiche parallèle ; en cas de doute la ligne est rejetée.
 *
 * ── Objet `podcast` (facultatif, `type` = `podcast`) ──────────────────
 * Clés fermées, seul `releve_le` obligatoire : voir `PodcastsPresse`. Le
 * podcast est aussi reconnu par son flux ; `deja_connu` sans rapprochement
 * possible mais avec un média ressemblant rejette la ligne. Les contacts
 * publiés restent dans `media_podcasts` (`ContactsPodcast`).
 * Motifs propres : `podcast_*`, `media_a_la_corbeille`.
 *
 * ── Un podcast ne devient jamais destinataire ─────────────────────────
 * Ligne `type` = `podcast` : ni adresse générique sur la fiche, ni adresse sur
 * le contact, ni provenance « liste presse » ; et le segment presse l'écarte
 * (`GardePresse::horsPodcastSql`). Contact à la main seulement.
 *
 * Motifs de rejet : `json_invalide`, `cle_inconnue`, `type_de_valeur_invalide`,
 * `siren_invalide`, `siren_ou_identifiant_manquant`, `identifiant_invalide`,
 * `champ_obligatoire_manquant`, `type_inconnu`, `zone_inconnue`,
 * `theme_trop_long`, `journaliste_invalide`, `journaliste_sans_nom`,
 * `acces_inconnu`, `titre_existant_non_harmonise`, `rapprochement_ambigu`,
 * `rapprochement_siren_contradictoire`, `siren_sans_fiche_existante`,
 * `fiche_existante_hors_presse`,
 * `fiche_a_la_corbeille`, `pivot_<code>`, `erreur_base`.
 *
 * ── Ce que fait une ligne ────────────────────────────────────────────────
 *  - la fiche entre par la PORTE COMMUNE (funnel, source `presse-2026`) :
 *    ancre SIREN (fiche existante seulement) ou (FR, identifiant), backfill-only, opposition (e-mail ET
 *    téléphone), validation MX, dédup des personnes, tag de provenance
 *    VERROUILLÉ `src:scraping-presse-2026` qui PROTÈGE la fiche. Le
 *    journaliste devient un contact, `legitimate_interest_b2b` ;
 *  - nature `media` et relation `presse_media` selon `QualificationPresse`
 *    (jamais une relation posée à la main) ;
 *  - une ligne `media` rattachée à la fiche (retrouvée par son nom, sinon
 *    créée — source `liste-presse`) : l'écran « Médias & Presse » la voit, et
 *    ses étiquettes `media-type:`/`media-zone:`/`media-theme:` en dérivent.
 *    BACKFILL-ONLY : une valeur déjà présente n'est jamais remplacée ;
 *  - rubrique et type d'adresse dans `metadata` du contact ;
 *  - pour un journaliste nommé (hors podcast), une ligne `journalists` reliée au contact (`LigneJournaliste`), vue à l'écran
 *    Journalistes ; rejouer le fichier crée celles qui manquent. Compteurs `journalistes_lignes_*`.
 *
 * ── Ce qui ne revient jamais ─────────────────────────────────────────────
 *  - une fiche à la CORBEILLE : la ligne est rejetée (`fiche_a_la_corbeille`) ;
 *  - une personne RETIRÉE (registre `contacts_retires`, par l'ancre de la
 *    ligne et celles des fiches absorbées) ou à la corbeille sur la fiche.
 *
 * Une adresse de journaliste GRAND PUBLIC (gmail…) n'est pas refusée : le
 * funnel la marque `email_nature = perso`, et la liste de campagne l'écarte.
 * L'adresse de rédaction, elle, n'entre que professionnelle.
 */
class CrmPresseImporter extends Command
{
    use JournaliseLaCommande;

    protected $signature = 'crm:presse:importer
                            {file : Fichier JSONL, une ligne par média (hors dépôt)}
                            {--dry-run : Tout parcourir paquet par paquet, annuler chaque paquet, et afficher le bilan}
                            {--limite= : Ne traiter que les N premières lignes (import par étapes)}
                            {--paquet=500 : Lignes validées par transaction : borne les verrous tenus}
                            {--compteurs-seulement : N\'afficher que des nombres (journaux publics des workflows)}
                            {--provenance-seulement : Rattrapage : sur des lignes DÉJÀ importées, ne poser QUE la provenance « liste presse » des adresses de rédaction (rien d\'autre n\'est écrit)}';

    protected $description = 'Importe une liste de diffusion presse (médias et journalistes) dans les fiches et contacts.';

    public const SOURCE_MEDIA = 'liste-presse';

    private const CLES = [
        'siren', 'identifiant', 'nom', 'type', 'zone', 'departement', 'ville', 'code_postal',
        'site', 'email_redaction', 'telephone', 'theme', 'journaliste', 'podcast',
    ];

    private const CLES_JOURNALISTE = ['prenom', 'nom', 'fonction', 'rubrique', 'email', 'acces', 'linkedin', 'telephone', 'fonction_confirmee'];

    /** Une chaîne YouTube garde ses tirets bas. */
    private const MOTIF_IDENTIFIANT_YOUTUBE = '/^presse:youtube:[A-Za-z0-9_-]+$/';

    /** Identifiant d'un média sans SIREN : l'espace de noms `presse:` SEULEMENT. */
    public const MOTIF_IDENTIFIANT = '/^presse(:[A-Za-z0-9-]+)+$/';

    public const IDENTIFIANT_MAX = 120;

    private const PAYS = 'FR';

    private const MOTIF_DEPARTEMENT = '/^(0[1-9]|1\d|2[1-9AB]|[3-8]\d|9[0-5]|97[1-6])$/';

    /** Types acceptés : ceux de `media.media_type`, sauf la production (hors presse). */
    private const TYPES_EXCLUS = ['production_audiovisuelle'];

    /** @var array<string, int> */
    private array $bilan = [];

    /** @var array<string, int> */
    private array $rejets = [];

    /** @var array<string, int> */
    private array $enCours = [];

    private string $workspaceId = '';

    private ScrapedRecordIngestService $funnel;

    public function handle(AuditHashChain $audit, ScrapedRecordIngestService $funnel): int
    {
        $this->funnel = $funnel;
        $discret = (bool) $this->option('compteurs-seulement');
        $dryRun = (bool) $this->option('dry-run');

        $chemin = (string) $this->argument('file');
        if (! is_file($chemin) || ! is_readable($chemin)) {
            $this->error('Fichier illisible.');

            return self::FAILURE;
        }

        $limite = $this->option('limite');
        if ($limite !== null && (filter_var($limite, FILTER_VALIDATE_INT) === false || (int) $limite < 1)) {
            $this->error('--limite doit être un entier positif.');

            return self::FAILURE;
        }
        $limite = $limite === null ? null : (int) $limite;
        $paquet = $this->option('paquet');
        if (filter_var($paquet, FILTER_VALIDATE_INT) === false || (int) $paquet < 1) {
            $this->error('--paquet doit être un entier positif.');

            return self::FAILURE;
        }
        $paquet = (int) $paquet;

        $slug = (string) config('crm.ingest.business_workspace', 'axion-ia');
        $workspaceId = DB::table('workspaces')->where('slug', $slug)->whereNull('deleted_at')->value('id');
        if ($workspaceId === null) {
            $this->error($discret ? 'Espace business introuvable.' : "Espace business introuvable : « {$slug} ».");

            return self::FAILURE;
        }
        $this->workspaceId = (string) $workspaceId;

        $source = DB::table('scraping_sources')->where('slug', QualificationPresse::SOURCE)->first();
        if ($source === null || ! (bool) $source->enabled) {
            $this->error('Source `' . QualificationPresse::SOURCE . '` absente du registre ou coupée : migrer d\'abord (2026_10_01_000010).');

            return self::FAILURE;
        }

        $this->bilan = array_fill_keys([
            'lignes', 'rejetees', 'paquets',
            'fiches_creees', 'fiches_rattachees', 'titres_rapproches', 'medias_crees', 'medias_completes', 'medias_inchanges',
            'natures_posees', 'natures_conservees', 'relations_posees', 'relations_conservees',
            'emails_redaction_non_poses', 'provenances_liste_retenues',
            'journalistes_lus', 'journalistes_opposes', 'journalistes_homonymes_autre_adresse', 'journalistes_sur_fiche_d_un_segment_ouvert', 'emails_journalistes_retenus_par_acces', 'contacts_crees', 'contacts_completes', 'personnes_sans_changement',
            'personnes_ecartees', 'personnes_opposees', 'personnes_retirees_ignorees', 'emails_refuses_mx',
            'chaines_de_fusion_tronquees',
            'podcasts_ajoutes', 'podcasts_mis_a_jour', 'podcasts_inchanges', 'podcasts_releves_anciens',
            'podcast_valeurs_ignorees', 'podcast_adresses_postales_jetees', 'podcast_contacts_opposes', 'emails_redaction_grand_public',
            'podcast_animateurs_sans_nom', 'podcast_redactions_gardees_a_part',
            'telephones_journalistes_poses', 'telephones_journalistes_deja_presents', 'telephones_journalistes_retenus_par_acces',
            'telephones_journalistes_illisibles', 'telephones_journalistes_non_poses_homonyme', 'telephones_journalistes_non_poses_refus_appel', 'fonctions_confirmees', 'fonctions_gardees',
            LigneJournaliste::CREEE, LigneJournaliste::COMPLETEE, LigneJournaliste::ECARTEE,
        ], 0);
        $this->rejets = [];
        $this->enCours = [];

        $interruption = null;
        try {
            WorkspaceContext::run($this->workspaceId, function () use ($chemin, $limite, $paquet, $dryRun, $discret): void {
                $this->parcourir($chemin, $limite, $paquet, $dryRun, $discret);
            });
        } catch (Throwable $e) {
            $interruption = $e;
        }

        if (! $dryRun && ($interruption === null || $this->bilan['paquets'] > 0)) {
            $audit->record([
                'workspace_id' => $this->workspaceId,
                'user_id' => null,
                'method' => 'IMPORT_PRESSE',
                'path' => 'artisan crm:presse:importer',
                'status' => 200,
                'ip' => null,
                'user_agent' => null,
                'payload_hash' => hash('sha256', json_encode($this->bilan, JSON_THROW_ON_ERROR)),
            ]);
        }

        if ($interruption !== null) {
            $this->error(
                "INTERROMPU après {$this->bilan['paquets']} paquet(s) validé(s)"
                . ($dryRun ? ' (à blanc : rien n\'a été écrit).' : ' : ils restent en base. Relancer le même fichier REPREND (import idempotent).'),
            );

            if ($this->option('compteurs-seulement')) {
                // Journaux publics : jamais le message d'une exception (il peut
                // citer une valeur). Le détail va au journal du serveur.
                Log::error('crm:presse:importer interrompu', ['exception' => $interruption]);

                throw new RuntimeException('crm:presse:importer interrompu (détail masqué : --compteurs-seulement, voir le journal du serveur).');
            }

            throw $interruption;
        }

        $echec = ($this->rejets['erreur_base'] ?? 0) > 0
            || ($this->bilan['lignes'] > 0 && $this->bilan['rejetees'] === $this->bilan['lignes']);
        if ($echec) {
            $this->error('ÉCHEC : la base a refusé des lignes, ou toutes les lignes ont été rejetées.');
        } else {
            $this->info($dryRun ? '[À BLANC] rien n\'a été écrit.' : 'Import appliqué.');
        }
        $this->table(['compteur', 'nombre'], array_map(
            static fn (string $cle, int $n): array => [$cle, $n],
            array_keys($this->bilan),
            array_values($this->bilan),
        ));
        $this->direSiAucunJournaliste();
        if ($dryRun) {
            $this->line('MESURÉ paquet par paquet, chaque paquet annulé : une ligne ne voit pas ce qu\'un paquet PRÉCÉDENT aurait créé (un même média réparti sur deux paquets y est compté deux fois).');
        }
        if ($this->rejets !== []) {
            ksort($this->rejets);
            $this->warn('Lignes rejetées, par motif :');
            foreach ($this->rejets as $motif => $n) {
                $this->line("  {$motif} : {$n}");
            }
        }

        return $echec ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Recette U6 : des journalistes lus et AUCUN créé, complété ou déjà présent ne passe plus sous silence. Des nombres et des motifs seuls,
     * jamais une valeur du fichier.
     */
    private function direSiAucunJournaliste(): void
    {
        if ($this->bilan['journalistes_lus'] === 0 || $this->bilan['contacts_crees'] + $this->bilan['contacts_completes'] + $this->bilan['personnes_sans_changement'] > 0) {
            return;
        }
        $motifs = array_filter([
            'adresse refusée (son domaine ne reçoit pas de courriel, ou la vérification n’a pas pu se faire) et pas de téléphone' => $this->bilan['emails_refuses_mx'],
            'opposition' => $this->bilan['journalistes_opposes'] + $this->bilan['personnes_opposees'],
            'personne retirée auparavant' => $this->bilan['personnes_retirees_ignorees'],
            'homonyme de la fiche avec une autre adresse' => $this->bilan['journalistes_homonymes_autre_adresse'],
            'personne écartée (nom de famille manquant, par exemple)' => $this->bilan['personnes_ecartees'],
        ]);
        $this->warn("AUCUN journaliste créé, alors que {$this->bilan['journalistes_lus']} ont été lus."
            . ($motifs === [] ? ' Voir les lignes rejetées.' : ' Motifs : ' . implode(' ; ', array_map(
                static fn (string $motif, int $n): string => "{$motif} ({$n})",
                array_keys($motifs),
                array_values($motifs),
            )) . '.'));
    }

    private function parcourir(string $chemin, ?int $limite, int $paquet, bool $dryRun, bool $discret): void
    {
        $flux = fopen($chemin, 'rb');
        if ($flux === false) {
            throw new RuntimeException('Ouverture impossible du fichier.');
        }

        $dansLePaquet = 0;
        $rejetsDuPaquet = [];
        try {
            $numero = 0;
            while (($ligne = fgets($flux)) !== false) {
                $numero++;
                if (trim($ligne) === '') {
                    continue;
                }
                if ($limite !== null && $limite <= $this->bilan['lignes'] + $dansLePaquet) {
                    break;
                }
                if ($dansLePaquet === 0) {
                    DB::beginTransaction();
                    DB::statement("SET LOCAL app.conserver_updated_at = 'on'");
                }
                $dansLePaquet++;

                try {
                    $delta = [];
                    DB::transaction(function () use ($ligne, &$delta): void {
                        $delta = $this->importerLigne($ligne);
                    });
                    foreach ($delta as $cle => $n) {
                        $this->enCours[$cle] = ($this->enCours[$cle] ?? 0) + $n;
                    }
                } catch (InvalidArgumentException $e) {
                    $rejetsDuPaquet[] = [$e->getMessage(), $numero];
                } catch (ScrapeIngestRejection $e) {
                    $rejetsDuPaquet[] = ['pivot_' . $e->errorCode, $numero];
                } catch (QueryException $e) {
                    $rejetsDuPaquet[] = ['erreur_base', $numero];
                    Log::warning('crm:presse:importer : ligne refusee par la base', ['ligne' => $numero, 'sqlstate' => $e->getCode()]);
                }

                if ($dansLePaquet >= $paquet) {
                    $this->fermer($dryRun, $dansLePaquet, $rejetsDuPaquet, $discret);
                    $dansLePaquet = 0;
                    $rejetsDuPaquet = [];
                }
            }
            if ($dansLePaquet > 0) {
                $this->fermer($dryRun, $dansLePaquet, $rejetsDuPaquet, $discret);
            }
        } catch (Throwable $e) {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            $this->enCours = [];

            throw $e;
        } finally {
            fclose($flux);
        }
    }

    /** @param  list<array{0: string, 1: int}>  $rejets */
    private function fermer(bool $dryRun, int $lignes, array $rejets, bool $discret): void
    {
        if ($dryRun) {
            DB::rollBack();
        } else {
            DB::commit();
        }
        $this->bilan['lignes'] += $lignes;
        foreach ($this->enCours as $cle => $n) {
            $this->bilan[$cle] = ($this->bilan[$cle] ?? 0) + $n;
        }
        foreach ($rejets as [$motif, $numero]) {
            $this->bilan['rejetees']++;
            $this->rejets[$motif] = ($this->rejets[$motif] ?? 0) + 1;
            if (! $discret && $this->output->isVerbose()) {
                $this->line("  ligne {$numero} : {$motif}");
            }
        }
        $this->enCours = [];
        $this->bilan['paquets']++;
    }

    /** @return array<string, int> */
    private function importerLigne(string $ligne): array
    {
        $l = $this->lire($ligne);
        if ((bool) $this->option('provenance-seulement')) {
            return $this->provenanceSeulement($l);
        }
        $delta = [];

        $trouvee = $this->parAncre($l, corbeilleComprise: true)->first(['id', 'deleted_at']);
        $ancreMessage = $l['siren'] !== null
            ? ['siren' => $l['siren'], 'country' => self::PAYS]
            : ['foreign_id' => $l['identifiant'], 'country' => self::PAYS];
        $ancreRegistre = $this->ancreRegistre($l);
        $ficheRapprochee = null;
        $mediaId = null;
        $podcast = $l['podcast'];
        $flux = $podcast['colonnes']['flux_rss'] ?? null;
        $duFlux = $flux === null ? null : PodcastsPresse::mediaDuFlux($this->workspaceId, $flux);
        if ($duFlux !== null) {
            if ($duFlux->deleted_at !== null) {
                throw new InvalidArgumentException('media_a_la_corbeille');
            }
            if ($trouvee !== null && (int) $trouvee->id !== (int) $duFlux->company_id) {
                throw new InvalidArgumentException('podcast_flux_en_conflit');
            }
            $mediaId = (int) $duFlux->id;
        }
        if ($trouvee === null) {
            // Un titre DÉJÀ en base (fiche `media:<id>` de l'harmonisation,
            // ou fiche d'éditeur) : on le rejoint, jamais de fiche parallèle —
            // que la ligne porte un SIREN ou un identifiant.
            if ($duFlux === null) {
                $ficheRapprochee = $this->rapprocher($l);
                // Même nom mais AUTRE flux (ou autre numéro) : deux podcasts homonymes, pas un.
                if ($ficheRapprochee !== null && $podcast !== null
                    && PodcastsPresse::autrePodcast($this->workspaceId, (int) $ficheRapprochee->id, $flux, $podcast['colonnes']['pi_id'] ?? null)) {
                    throw new InvalidArgumentException('podcast_flux_different');
                }
            } else {
                $ficheRapprochee = DB::table('companies')->where('workspace_id', $this->workspaceId)
                    ->where('id', (int) $duFlux->company_id)->first(['id', 'siren', 'deleted_at']);
                if (! $ficheRapprochee instanceof \stdClass) {
                    throw new InvalidArgumentException('titre_existant_non_harmonise');
                }
            }
            if ($ficheRapprochee !== null) {
                $trouvee = $ficheRapprochee;
                $ancreRegistre = FusionFiches::ancreDe($this->workspaceId, (int) $ficheRapprochee->id);
                $ancreMessage = $ancreRegistre['siren'] !== null
                    ? ['siren' => $ancreRegistre['siren'], 'country' => self::PAYS]
                    : ['foreign_id' => (string) $ancreRegistre['foreign_id'], 'country' => (string) $ancreRegistre['pays']];
                $delta['titres_rapproches'] = 1;
            }
        }
        if ($trouvee === null && $podcast !== null && PodcastsPresse::alaCorbeille($this->workspaceId, $l['nom'], $flux)) {
            throw new InvalidArgumentException('media_a_la_corbeille');
        }
        if ($trouvee === null && isset($podcast['colonnes']['deja_connu'])
            && PodcastsPresse::ressembleAUnMedia($this->workspaceId, $l['nom'], $l['site'], $l['email_redaction'])) {
            throw new InvalidArgumentException('podcast_deja_connu_en_doute');
        }
        if ($trouvee === null && $l['siren'] !== null) {
            // Décision de Will : le SIREN d'un journal ne vient QUE des
            // registres officiels. Une ligne qui porte un SIREN peut REJOINDRE
            // une fiche qui l'a déjà (posé par le registre) ou un titre en
            // base ; elle ne CRÉE jamais une fiche avec ce SIREN — une liste
            // qui attribue par erreur le SIREN d'une PME absente du CRM
            // protégerait la PME à son entrée par le registre.
            throw new InvalidArgumentException('siren_sans_fiche_existante');
        }
        if ($trouvee !== null && $trouvee->deleted_at !== null) {
            // À la corbeille (Will, ou fusion) : un import ne la ressuscite pas.
            throw new InvalidArgumentException('fiche_a_la_corbeille');
        }
        if ($podcast !== null && $trouvee !== null) {
            $mediaId ??= $ficheRapprochee === null ? PodcastsPresse::seulMediaDeLaFiche($this->workspaceId, (int) $trouvee->id) : null;
            // Un podcast mis à la corbeille ne renaît pas sous le même nom.
            if ($mediaId === null
                && DB::table('media')->where('workspace_id', $this->workspaceId)->where('company_id', $trouvee->id)->whereNotNull('deleted_at')
                    ->whereRaw('normalize_name(name) = normalize_name(?)', [$l['nom']])->exists()
                && ! DB::table('media')->where('workspace_id', $this->workspaceId)->where('company_id', $trouvee->id)->whereNull('deleted_at')
                    ->whereRaw('normalize_name(name) = normalize_name(?)', [$l['nom']])->exists()) {
                throw new InvalidArgumentException('media_a_la_corbeille');
            }
        }
        // Une liste de diffusion est une source DÉCLARATIVE (ses lignes ne
        // sont confirmées par personne) : elle ne sort JAMAIS de la
        // prospection une fiche existante qui n'est pas déjà de la presse —
        // ni par la relation, ni par la protection (veto de #265).
        $ficheExistante = $trouvee !== null;
        if ($ficheExistante && ! QualificationPresse::estFichePresse((int) $trouvee->id)) {
            throw new InvalidArgumentException('fiche_existante_hors_presse');
        }

        // Le journaliste : retiré, ou à la corbeille sur la fiche, il ne revient pas.
        $personnes = [];
        $estPodcast = $l['type'] === 'podcast';
        $refusContacts = $podcast !== null && ContactsPodcast::refuses(
            $this->workspaceId,
            $podcast['colonnes'],
            [$l['journaliste']['email'] ?? $l['animateur_sans_nom']['email'] ?? null],
            [$l['journaliste']['linkedin'] ?? $l['animateur_sans_nom']['linkedin'] ?? null],
        );
        if ($l['animateur_sans_nom'] !== null) {
            $delta['podcast_animateurs_sans_nom'] = 1;
        }
        $j = $l['journaliste'];
        if ($j !== null) {
            $delta['journalistes_lus'] = 1;
            $ancres = [$ancreRegistre];
            if ($trouvee !== null) {
                $tronquee = false;
                $ancres = array_merge($ancres, FusionFiches::ancresAbsorbees($this->workspaceId, (int) $trouvee->id, $tronquee));
                if ($tronquee) {
                    $delta['chaines_de_fusion_tronquees'] = 1;
                }
            }
            if ($this->opposeEnConsole($l, $j, $trouvee === null ? null : (int) $trouvee->id)) {
                $delta['journalistes_opposes'] = 1;
                $j = null;
            } elseif (FusionFiches::personneRetiree($this->workspaceId, $ancres, $j['prenom'], $j['nom'])
                || ($trouvee !== null && QualificationPresse::personneALaCorbeille((int) $trouvee->id, $j['prenom'], $j['nom']))) {
                $delta['personnes_retirees_ignorees'] = 1;
                $j = null;
            } else {
                // La porte d'accès : SEULE `email_redaction` laisse l'adresse
                // partir sur le contact. Sans porte, c'est non.
                // Un podcast : jamais d'adresse sur le contact, quel que soit l'accès.
                if ($j['email'] !== null && ($estPodcast || $j['acces'] !== 'email_redaction')) {
                    $j['email'] = null;
                    $delta['emails_journalistes_retenus_par_acces'] = 1;
                }
                // Le numéro : même porte que l'adresse, même écriture que les autres numéros collectés.
                if ($j['telephone'] !== null) {
                    $ouvert = $j['acces'] === 'email_redaction';
                    $numero = $ouvert ? NormaliseurTelephone::internationale($j['telephone']) : null;
                    if ($numero === null) {
                        $delta[$ouvert ? 'telephones_journalistes_illisibles' : 'telephones_journalistes_retenus_par_acces'] = 1;
                    }
                    $j['telephone'] = $numero;
                }
            }
            if ($j !== null && $trouvee !== null
                && QualificationPresse::homonymeAutreAdresse((int) $trouvee->id, $j['prenom'], $j['nom'], $j['email'])) {
                // Un homonyme de la fiche porte une AUTRE adresse : ce n'est pas
                // réputé être cette personne — ni fusion, ni rattachement.
                $delta['journalistes_homonymes_autre_adresse'] = 1;
                $j = null;
            }
            if ($j !== null && $j['telephone'] !== null && $trouvee !== null
                && JournalisteImporte::porteParUnAutre((int) $trouvee->id, $j['prenom'], $j['nom'], $j['email'])) {
                $j['telephone'] = null;
                $delta['telephones_journalistes_non_poses_homonyme'] = 1;
            }
            // Qui a refusé d'être appelé ne reçoit aucun nouveau numéro : écrit, il entrerait au registre, même partagé.
            if ($j !== null && $j['telephone'] !== null && EcartTelephone::marquee(
                $this->workspaceId,
                $trouvee === null ? 0 : (int) QualificationPresse::contactDe((int) $trouvee->id, $j['prenom'], $j['nom'], $j['email']),
                [CleDePersonne::pour($j['email'])],
            )) {
                $j['telephone'] = null;
                $delta['telephones_journalistes_non_poses_refus_appel'] = 1;
            }
            // Opposé ou retiré : ses contacts publiés ne sont pas gardés non plus.
            $refusContacts = $refusContacts || $j === null;
            if ($j !== null && $estPodcast && $refusContacts) {
                $j['linkedin'] = null;
            }
            if ($j !== null) {
                $personnes[] = array_filter([
                    'kind' => 'person',
                    'first_name' => $j['prenom'],
                    'last_name' => $j['nom'],
                    'role' => $j['fonction'],
                    'email' => $j['email'],
                    'phone' => $j['telephone'],
                    'linkedin_url' => $j['linkedin'],
                ], static fn ($v): bool => $v !== null);
            }
        }

        $emailRedaction = $l['email_redaction'];
        if ($emailRedaction !== null && $podcast !== null
            && in_array($emailRedaction, [$podcast['colonnes']['email'] ?? null, ...explode(' ', (string) ($podcast['colonnes']['autres_emails'] ?? ''))], true)) {
            // Aussi « contact publié du podcast » : gardée là, et là seulement.
            $emailRedaction = null;
            $delta['podcast_redactions_gardees_a_part'] = 1;
        }
        if ($emailRedaction !== null && NatureEmail::de($emailRedaction) !== 'pro') {
            $delta['emails_redaction_grand_public'] = 1;
        }
        if ($emailRedaction !== null && (NatureEmail::de($emailRedaction) !== 'pro' || ! EligibiliteCampagne::peutRecevoir($emailRedaction))) {
            // Boîte grand public (celle d'une personne), opposée ou supprimée :
            // elle ne devient ni l'adresse de la fiche, ni celle du média.
            $emailRedaction = null;
            $delta['emails_redaction_non_poses'] = 1;
        }

        $message = [
            'schema_version' => ScrapedRecord::SCHEMA_VERSION,
            'source' => QualificationPresse::SOURCE,
            'status' => 'success',
            'company' => $ancreMessage + [
                'nature' => QualificationPresse::NATURE,
                'fields' => array_filter([
                    'denomination' => $l['nom'],
                    'website' => $l['site'],
                    'phone' => $l['telephone'],
                    'email_generic' => $estPodcast ? null : $emailRedaction,
                    'city' => $l['ville'],
                    'postcode' => $l['code_postal'],
                    'department_code' => $l['departement'],
                ], static fn ($v): bool => $v !== null),
            ],
            'persons' => $personnes,
        ];
        $message['run_id'] = QualificationPresse::SOURCE . ':liste:' . ($l['siren'] ?? $l['identifiant']) . ':'
            . substr(hash('sha256', json_encode($message, JSON_THROW_ON_ERROR)), 0, 16);

        // Le numéro que la fiche de cette personne porte AVANT la ligne : pour dire s'il a été posé ou s'il y était.
        $numeroAvant = '';
        if ($j !== null && $trouvee !== null) {
            $connu = QualificationPresse::contactDe((int) $trouvee->id, $j['prenom'], $j['nom'], $j['email']);
            $numeroAvant = $connu === null ? '' : trim((string) DB::table('contacts')->where('id', $connu)->whereNull('deleted_at')->value('phone'));
        }

        $outcome = $this->funnel->ingest(ScrapedRecord::fromArray($message), false);
        if (! in_array($outcome->status, [ScrapeIngestOutcome::CREATED, ScrapeIngestOutcome::UPDATED, ScrapeIngestOutcome::IDEMPOTENT], true)) {
            throw new InvalidArgumentException('pivot_statut_inattendu');
        }
        $delta['contacts_crees'] = $outcome->contactsCreated;
        $delta['contacts_completes'] = $outcome->contactsUpdated;
        $delta['personnes_opposees'] = $outcome->personsSkippedOptOut;
        $delta['emails_refuses_mx'] = $outcome->emailsRejectedMx;
        $delta['personnes_sans_changement'] = $outcome->personsSkipped['skipped_no_change'] ?? 0;
        $delta['personnes_ecartees'] = (int) array_sum($outcome->personsSkipped) - $delta['personnes_sans_changement'];
        if ($outcome->chainesFusionTronquees > 0) {
            $delta['chaines_de_fusion_tronquees'] = 1;
        }

        $companyId = $ficheRapprochee !== null ? (int) $ficheRapprochee->id : ($this->parAncre($l)->value('id') ?? $outcome->companyId);
        if ($companyId === null) {
            throw new RuntimeException('fiche_introuvable_apres_ingestion');
        }
        $companyId = (int) $companyId;
        $delta[$trouvee === null ? 'fiches_creees' : 'fiches_rattachees'] = 1;

        foreach (QualificationPresse::qualifier($companyId, declaratif: $ficheExistante) as $cle => $n) {
            $delta[$cle] = ($delta[$cle] ?? 0) + $n;
        }
        // La ligne `media` et la provenance sont écrites hors du funnel : mêmes oppositions que lui.
        $f = DB::table('companies')->where('id', $companyId)->whereNull('deleted_at')->first(['siren', 'email_generic']);
        $permis = GardeCoordonnees::filtrer($this->workspaceId, array_filter([$emailRedaction]), array_filter([$l['telephone']]), $f?->siren, $f?->email_generic, $companyId);
        [$emailRedaction, $l['telephone'], $l['site']] = [$permis['adresses'][0] ?? null, $permis['numeros'][0] ?? null, $permis['opposee'] ? null : $l['site']];
        $delta[$this->ecrireMedia($companyId, $l, $emailRedaction, $mediaId)] = 1;
        if ($podcast !== null) {
            $colonnes = $podcast['colonnes'];
            if ($permis['opposee']) {
                unset($colonnes['flux_rss'], $colonnes['source_url']);
            }
            $refus = $refusContacts || $permis['opposee'];
            $delta[PodcastsPresse::ecrire($this->workspaceId, $mediaId, $colonnes, $refus)] = 1;
            $delta['podcast_valeurs_ignorees'] = $podcast['ignorees'];
            $delta['podcast_adresses_postales_jetees'] = (int) $podcast['adresse_jetee'];
            $delta['podcast_contacts_opposes'] = (int) $refus;
        }
        if ($emailRedaction !== null && ! $estPodcast) {
            // La PROVENANCE de l'adresse de rédaction : une liste presse. Le
            // segment presse ne fait partir que des adresses de provenance
            // fiable (`AdressePresseFiable`) ; celle-ci l'est même si la fiche
            // porte par ailleurs un site deviné.
            // Un rejeu ORDINAIRE la pose aussi, mais il rejoue toute la
            // ligne : il peut compléter un champ vide de la ligne `media`,
            // requalifier la fiche ou ses étiquettes si elles ont changé
            // depuis. Pour ne poser QUE la provenance, sans rien toucher
            // d'autre : `--provenance-seulement` (`provenanceSeulement()`).
            if (AdressePresseFiable::retenirEmailListe($companyId, $emailRedaction) > 0) {
                $delta['provenances_liste_retenues'] = 1;
            }
        }

        // Le journaliste nommé a aussi sa ligne à l'écran Journalistes (jamais pour un podcast).
        $ligneEcran = $l['journaliste'] !== null && ! $estPodcast ? LigneJournaliste::ECARTEE : null;
        if ($j !== null) {
            $contactId = QualificationPresse::contactDe($companyId, $j['prenom'], $j['nom'], $j['email']);
            if ($contactId !== null) {
                QualificationPresse::completerContact($contactId, null, [
                    'rubrique' => $j['rubrique'],
                    'acces' => $j['acces'],
                    'email_type' => $j['email'] === null ? null : 'nominatif',
                ]);
                // Ni numéro ni fonction pour une personne que les oppositions viennent d'écarter.
                if ($outcome->personsSkippedOptOut === 0 && ! $this->funnel->estOppose($j['email'], $j['telephone'])) {
                    if ($j['telephone'] !== null && $numeroAvant !== '') {
                        $delta['telephones_journalistes_deja_presents'] = 1;
                    } elseif ($j['telephone'] !== null && DB::table('contacts')->where('id', $contactId)->whereNull('deleted_at')->value('phone') === $j['telephone']) {
                        $delta['telephones_journalistes_poses'] = 1;
                        JournalisteImporte::reporterNumero($contactId, $j['telephone']);
                    }
                    $cle = $j['fonction_confirmee'] && $j['fonction'] !== null ? JournalisteImporte::confirmerFonction($contactId, $j['fonction']) : null;
                    if ($cle !== null) {
                        $delta[$cle] = 1;
                    }
                }
                if (QualificationPresse::porteUnSegmentOuvert($companyId)) {
                    // Exclu des envois de ce segment (`GardePresse`) : compté.
                    $delta['journalistes_sur_fiche_d_un_segment_ouvert'] = 1;
                }
                if ($ligneEcran !== null && $outcome->personsSkippedOptOut === 0) {
                    $ligneEcran = (new LigneJournaliste($this->funnel))->rattacher($this->workspaceId, $contactId, (int) $mediaId, $j['rubrique'], $j['acces']);
                }
            }
        }

        if ($ligneEcran !== null) {
            $delta[$ligneEcran] = 1;
        }

        QualificationPresse::etiqueter($companyId);

        return $delta;
    }

    /**
     * RATTRAPAGE de la provenance (`--provenance-seulement`, relecture A09) :
     * une ligne DÉJÀ importée — sa fiche retrouvée par son ancre, ou par le
     * même rapprochement que l'import — ne reçoit QUE la trace « liste presse »
     * de son adresse de rédaction (`companies.metadata.emails_liste_presse`).
     * Ni ingestion, ni ligne `media`, ni contact, ni qualification, ni
     * étiquette : rien d'autre n'est lu en écriture. Une ligne sans fiche est
     * rejetée (`fiche_non_importee`) — ce rattrapage ne crée rien. L'adresse
     * passe les mêmes filtres qu'à l'import (boîte pro, ni opposée ni
     * supprimée).
     *
     * @param  array<string, mixed>  $l
     * @return array<string, int>
     */
    private function provenanceSeulement(array $l): array
    {
        // Comme l'import ordinaire : une ancre qui désigne une fiche À LA
        // CORBEILLE rejette la ligne — jamais de repli sur le rapprochement.
        $parAncre = $this->parAncre($l, corbeilleComprise: true)->first(['id', 'deleted_at']);
        if ($parAncre !== null && $parAncre->deleted_at !== null) {
            throw new InvalidArgumentException('fiche_a_la_corbeille');
        }
        $fiche = $parAncre !== null ? $parAncre->id : $this->rapprocher($l)?->id;
        if ($fiche === null) {
            throw new InvalidArgumentException('fiche_non_importee');
        }
        $fiche = (int) $fiche;
        if (! QualificationPresse::estFichePresse($fiche)) {
            throw new InvalidArgumentException('fiche_existante_hors_presse');
        }
        $email = is_string($l['email_redaction'] ?? null) ? $l['email_redaction'] : null;
        // Un podcast n'a jamais de provenance « liste presse ».
        if ($email === null || $l['type'] === 'podcast') {
            return [];
        }
        if (NatureEmail::de($email) !== 'pro' || ! EligibiliteCampagne::peutRecevoir($email)) {
            return ['emails_redaction_non_poses' => 1];
        }
        $f = DB::table('companies')->where('id', $fiche)->whereNull('deleted_at')->first(['siren', 'email_generic']);
        if (GardeCoordonnees::filtrer($this->workspaceId, [$email], [], $f?->siren, $f?->email_generic, $fiche)['adresses'] === []) {
            return ['emails_redaction_non_poses' => 1];
        }

        return AdressePresseFiable::retenirEmailListe($fiche, $email) > 0 ? ['provenances_liste_retenues' => 1] : [];
    }

    /**
     * Le titre de cette ligne existe-t-il déjà en base, sans SIREN ? Même nom
     * normalisé, même type, département compatible (égal, ou inconnu d'un
     * côté). Une seule fiche : on la rejoint. Plusieurs fiches dont UNE seule
     * au même département exactement, fiche de presse SANS SIREN : celle-là. Sinon plusieurs fiches, ou
     * un titre pas encore harmonisé (sans fiche) : DOUTE — la ligne est
     * rejetée et comptée, jamais une fiche parallèle (`crm:presse:doublons`
     * réduit ces doutes en fusionnant les vrais doublons).
     *
     * @param  array<string, mixed>  $l
     */
    private function rapprocher(array $l): ?\stdClass
    {
        $candidats = DB::table('media')->where('workspace_id', $this->workspaceId)->whereNull('deleted_at')
            ->whereRaw('normalize_name(name) = normalize_name(?)', [$l['nom']])
            ->where('media_type', $l['type'])
            ->when($l['departement'] !== null, static fn ($q) => $q->where(
                static fn ($d) => $d->whereNull('department_code')->orWhere('department_code', $l['departement']),
            ))
            ->get(['id', 'company_id', 'department_code']);
        if ($candidats->isEmpty()) {
            return null;
        }
        if ($candidats->contains(static fn (\stdClass $c): bool => $c->company_id === null)) {
            throw new InvalidArgumentException('titre_existant_non_harmonise');
        }
        $fiches = $candidats->pluck('company_id')->map(static fn ($v): int => (int) $v)->unique()->values();
        if ($fiches->count() > 1 && $l['departement'] !== null) {
            // Plusieurs fiches, dont UNE seule porte le titre dans le MÊME
            // département (l'édition de la ligne) : c'est elle. Les autres
            // n'ont pas de département sur ce titre — un doute qui ne pèse pas
            // face à une correspondance exacte (doublons de la presse, 01/10).
            $exactes = $candidats
                ->filter(static fn (\stdClass $c): bool => strtoupper(trim((string) $c->department_code)) === $l['departement'])
                ->pluck('company_id')->map(static fn ($v): int => (int) $v)->unique()->values();
            // Seulement une fiche de presse SANS SIREN : une fiche à SIREN
            // (éditeur) n'est jamais choisie ainsi — le doute reste (A09 #276).
            $exactes = $exactes->isEmpty() ? $exactes : DB::table('companies')->where('workspace_id', $this->workspaceId)
                ->whereIn('id', $exactes->all())->whereNull('deleted_at')->whereNull('siren')
                ->where('relation_type', QualificationPresse::RELATION)
                ->pluck('id')->map(static fn ($v): int => (int) $v)->values();
            if ($exactes->count() === 1) {
                $fiches = $exactes;
            }
        }
        if ($fiches->count() > 1) {
            throw new InvalidArgumentException('rapprochement_ambigu');
        }
        $fiche = DB::table('companies')->where('workspace_id', $this->workspaceId)->where('id', $fiches->first())
            ->first(['id', 'siren', 'deleted_at']);
        if (! $fiche instanceof \stdClass) {
            return null;
        }
        // La ligne porte un SIREN, et le titre trouvé est sur une fiche d'un
        // AUTRE SIREN (aucune fiche ne porte celui de la ligne) : doute.
        if ($l['siren'] !== null && $fiche->siren !== null && $fiche->siren !== $l['siren']) {
            throw new InvalidArgumentException('rapprochement_siren_contradictoire');
        }

        return $fiche;
    }

    /**
     * Ce journaliste a-t-il été OPPOSÉ ou EFFACÉ dans la console presse ?
     * Même nom (normalisé comme la base) sur le même média — celui de la
     * fiche, ou un média de même nom —, ou même adresse.
     *
     * @param  array<string, mixed>  $l
     * @param  array<string, mixed>  $j
     */
    private function opposeEnConsole(array $l, array $j, ?int $ficheId): bool
    {
        return DB::table('journalists as jo')
            ->where('jo.workspace_id', $this->workspaceId)
            ->whereRaw('(jo.opt_out = true OR jo.deleted_at IS NOT NULL)')
            ->where(function ($q) use ($l, $j, $ficheId): void {
                $q->where(function ($parNom) use ($l, $j, $ficheId): void {
                    $parNom->whereRaw(
                        "normalize_name(coalesce(jo.first_name, '') || '_' || coalesce(jo.last_name, '')) = normalize_name(coalesce(?, '') || '_' || ?)",
                        [$j['prenom'], $j['nom']],
                    )->where(function ($media) use ($l, $ficheId): void {
                        $media->whereExists(function ($m) use ($l, $ficheId): void {
                            $m->selectRaw('1')->from('media as me')->whereColumn('me.id', 'jo.media_id')
                                ->where(function ($mm) use ($l, $ficheId): void {
                                    $mm->whereRaw('lower(me.name) = lower(?)', [$l['nom']]);
                                    if ($ficheId !== null) {
                                        $mm->orWhere('me.company_id', $ficheId);
                                    }
                                });
                        });
                        if ($ficheId !== null) {
                            $media->orWhere('jo.company_id', $ficheId);
                        }
                    });
                });
                if ($j['email'] !== null) {
                    $q->orWhere('jo.email', $j['email']);
                }
            })
            ->exists();
    }

    /**
     * La ligne `media` de la fiche : retrouvée par son nom (sans casse), sinon
     * créée. BACKFILL-ONLY.
     *
     * @param  array<string, mixed>  $l
     * @param  ?int  $mediaId  ligne déjà désignée (flux d'un podcast) ; rend la ligne écrite
     *
     * @param-out  int  $mediaId
     *
     * @return string le compteur à incrémenter
     */
    private function ecrireMedia(int $companyId, array $l, ?string $email, ?int &$mediaId): string
    {
        $valeurs = [
            'media_type' => $l['type'],
            // PAS de `siren` : une liste de diffusion est DÉCLARATIVE. Le SIREN
            // d'un titre (`media.siren`, qui déclenche un rapprochement avec la
            // fiche de l'éditeur) ne vient que d'un registre officiel (CPPAP,
            // SPEL, agences, Sirene) — relecture de #264, constat 3.
            'diffusion_zone' => $l['zone'] === null ? null : EtiquettesMedia::zoneStockee($l['zone']),
            'editorial_theme' => $l['theme'],
            'department_code' => $l['departement'],
            'region_code' => Classement::regionDuDepartement($l['departement']),
            'city' => $l['ville'],
            'postcode' => $l['code_postal'],
            'website' => $l['site'],
            'email' => $email,
            'phone' => $l['telephone'],
        ];

        $media = DB::table('media')->where('workspace_id', $this->workspaceId)->where('company_id', $companyId)
            ->whereNull('deleted_at')
            ->when(
                $mediaId !== null,
                static fn ($q) => $q->where('id', $mediaId),
                static fn ($q) => $q->whereRaw('normalize_name(name) = normalize_name(?)', [$l['nom']]),
            )->orderBy('id')->first();

        if ($media === null) {
            $mediaId = (int) DB::table('media')->insertGetId(array_filter($valeurs, static fn ($v): bool => $v !== null) + [
                'workspace_id' => $this->workspaceId,
                'company_id' => $companyId,
                'name' => $l['nom'],
                'media_family' => 'editorial',
                'website_status' => $l['site'] !== null ? 'found' : 'pending',
                'enrich_status' => 'pending',
                'source' => self::SOURCE_MEDIA,
                'harmonise_le' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return 'medias_crees';
        }
        $mediaId = (int) $media->id;

        $maj = [];
        foreach ($valeurs as $colonne => $valeur) {
            // Le type d'un média déjà connu reste le sien : ce n'est jamais un trou.
            if ($valeur === null || $colonne === 'media_type') {
                continue;
            }
            $actuel = $media->{$colonne} ?? null;
            if ($actuel === null || trim((string) $actuel) === '') {
                $maj[$colonne] = $valeur;
            }
        }
        if ($media->harmonise_le === null) {
            $maj['harmonise_le'] = now();
        }
        if ($maj === []) {
            return 'medias_inchanges';
        }
        DB::table('media')->where('id', $media->id)->update($maj + ['updated_at' => now()]);

        return array_keys($maj) === ['harmonise_le'] ? 'medias_inchanges' : 'medias_completes';
    }

    /**
     * @param  array<string, mixed>  $l
     */
    private function parAncre(array $l, bool $corbeilleComprise = false): Builder
    {
        $q = DB::table('companies')->where('workspace_id', $this->workspaceId)
            ->when(! $corbeilleComprise, static fn ($q) => $q->whereNull('deleted_at'));

        return $l['siren'] !== null
            ? $q->where('siren', $l['siren'])
            : $q->where('country_code', self::PAYS)->where('foreign_id', $l['identifiant']);
    }

    /**
     * @param  array<string, mixed>  $l
     * @return array{siren: ?string, pays: ?string, foreign_id: ?string}
     */
    private function ancreRegistre(array $l): array
    {
        return $l['siren'] !== null
            ? ['siren' => $l['siren'], 'pays' => null, 'foreign_id' => null]
            : ['siren' => null, 'pays' => self::PAYS, 'foreign_id' => $l['identifiant']];
    }

    // ── Lecture et validation d'une ligne ───────────────────────────────────

    /** @return array<string, mixed> */
    private function lire(string $ligne): array
    {
        try {
            $brut = json_decode($ligne, true, 16, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            throw new InvalidArgumentException('json_invalide');
        }
        if (! is_array($brut) || array_is_list($brut)) {
            throw new InvalidArgumentException('json_invalide');
        }
        if (array_diff(array_keys($brut), self::CLES) !== []) {
            throw new InvalidArgumentException('cle_inconnue');
        }

        $siren = $this->texte($brut, 'siren');
        $identifiant = $this->texte($brut, 'identifiant');
        if ($siren !== null) {
            if (preg_match('/^\d{9}$/', $siren) !== 1) {
                throw new InvalidArgumentException('siren_invalide');
            }
            $identifiant = null;
        } elseif ($identifiant === null) {
            throw new InvalidArgumentException('siren_ou_identifiant_manquant');
        } elseif (! self::identifiantValide($identifiant)) {
            throw new InvalidArgumentException('identifiant_invalide');
        }

        $nom = $this->texte($brut, 'nom');
        if ($nom === null) {
            throw new InvalidArgumentException('champ_obligatoire_manquant');
        }
        $type = $this->texte($brut, 'type');
        if ($type === null || ! array_key_exists($type, Taxonomy::MEDIA_TYPE_VERS_ETIQUETTE) || in_array($type, self::TYPES_EXCLUS, true)) {
            throw new InvalidArgumentException('type_inconnu');
        }
        $zone = $this->texte($brut, 'zone');
        if ($zone !== null && (! array_key_exists($zone, Taxonomy::MEDIA_ZONES) || $zone === 'inconnue')) {
            throw new InvalidArgumentException('zone_inconnue');
        }

        $departement = $this->texte($brut, 'departement');
        $departement = $departement === null ? null : strtoupper($departement);
        if ($departement !== null && preg_match(self::MOTIF_DEPARTEMENT, $departement) !== 1) {
            $departement = null;
        }
        $codePostal = $this->texte($brut, 'code_postal');
        if ($codePostal !== null && preg_match('/^\d{5}$/', $codePostal) !== 1) {
            $codePostal = null;
        }
        $theme = $this->texte($brut, 'theme');
        $avecPodcast = $type === 'podcast' && isset($brut['podcast']);
        if ($theme !== null && $avecPodcast) {
            $theme = mb_substr($theme, 0, 120);
        }
        if ($theme !== null && mb_strlen($theme) > 120) {
            throw new InvalidArgumentException('theme_trop_long');
        }

        $journaliste = null;
        $animateurSansNom = null;
        if (array_key_exists('journaliste', $brut) && $brut['journaliste'] !== null) {
            $j = $brut['journaliste'];
            if (! is_array($j) || array_is_list($j) || array_diff(array_keys($j), self::CLES_JOURNALISTE) !== []
                // Sur un podcast, un numéro d'animateur est refusé ; la clé vide ne dit rien.
                || ($type === 'podcast' && ! in_array($j['telephone'] ?? null, [null, ''], true))) {
                throw new InvalidArgumentException('journaliste_invalide');
            }
            $nomJ = $this->texte($j, 'nom');
            if ($nomJ === null && ! $avecPodcast) {
                throw new InvalidArgumentException('journaliste_sans_nom');
            }
            $acces = $this->texte($j, 'acces');
            if ($acces !== null && ! in_array($acces, Taxonomy::ACCES_PRESSE, true)) {
                throw new InvalidArgumentException('acces_inconnu');
            }
            $confirmee = $j['fonction_confirmee'] ?? false;
            if (! is_bool($confirmee)) {
                throw new InvalidArgumentException('type_de_valeur_invalide');
            }
            // L'animateur est facultatif : sans nom, il n'entre pas, mais le podcast reste.
            // Ses liens servent encore à reconnaître une opposition.
            if ($nomJ === null) {
                $animateurSansNom = ['email' => $this->email($this->texte($j, 'email')), 'linkedin' => $this->lien($this->texte($j, 'linkedin'))];
            }
            $journaliste = $nomJ === null ? null : [
                'acces' => $acces,
                'prenom' => $this->texte($j, 'prenom'),
                'nom' => $nomJ,
                'fonction' => $this->texte($j, 'fonction'),
                'rubrique' => $this->texte($j, 'rubrique'),
                'email' => $this->email($this->texte($j, 'email')),
                'linkedin' => $this->lien($this->texte($j, 'linkedin')),
                'telephone' => $this->texte($j, 'telephone'),
                'fonction_confirmee' => $confirmee,
            ];
        }

        $podcast = isset($brut['podcast']) ? PodcastsPresse::lire($brut['podcast'], $type, $identifiant) : null;

        return [
            'siren' => $siren,
            'identifiant' => $identifiant,
            'nom' => mb_substr($nom, 0, 240),
            'type' => $type,
            'zone' => $zone,
            'departement' => $departement,
            'ville' => $this->texte($brut, 'ville'),
            'code_postal' => $codePostal,
            'site' => $this->lien($this->texte($brut, 'site')),
            'email_redaction' => $this->email($this->texte($brut, 'email_redaction')),
            'telephone' => $this->texte($brut, 'telephone'),
            'theme' => $theme,
            'journaliste' => $journaliste,
            'animateur_sans_nom' => $animateurSansNom,
            'podcast' => $podcast,
        ];
    }

    public static function identifiantValide(string $identifiant): bool
    {
        return strlen($identifiant) <= self::IDENTIFIANT_MAX
            && (preg_match(self::MOTIF_IDENTIFIANT, $identifiant) === 1 || preg_match(self::MOTIF_IDENTIFIANT_YOUTUBE, $identifiant) === 1);
    }

    /** @param  array<mixed>  $brut */
    private function texte(array $brut, string $champ): ?string
    {
        $valeur = $brut[$champ] ?? null;
        if ($valeur === null) {
            return null;
        }
        if (! is_string($valeur)) {
            throw new InvalidArgumentException('type_de_valeur_invalide');
        }
        $valeur = trim($valeur);

        return $valeur === '' ? null : $valeur;
    }

    /** Une adresse sans « @ » n'est pas une adresse : écartée, pas rejetée. */
    private function email(?string $valeur): ?string
    {
        return $valeur === null || filter_var($valeur, FILTER_VALIDATE_EMAIL) === false ? null : mb_strtolower($valeur);
    }

    /** Seul un lien http(s) entre en base. */
    private function lien(?string $valeur): ?string
    {
        return $valeur !== null && preg_match('#^https?://#i', $valeur) === 1 ? $valeur : null;
    }
}
