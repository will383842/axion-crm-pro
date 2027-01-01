<?php

namespace App\Console\Commands;

use App\Crm\Campagnes\AdressePresseFiable;
use App\Crm\Campagnes\EligibiliteAdresse;
use App\Crm\Campagnes\GardeApporteurs;
use App\Crm\Campagnes\GardeConsoleClient;
use App\Crm\Campagnes\GardePresse;
use App\Crm\Campagnes\Segments;
use App\Crm\Doublons\AdressesPartagees;
use App\Crm\Emails\AdresseConstruite;
use App\Crm\Emails\VerificationEmail;
use App\Crm\Evenements\EvenementAVenir;
use App\Crm\Federations\EtiquettesFederation;
use App\Crm\Opposition\ExportRefuse;
use App\Crm\Opposition\OppositionsExport;
use App\Crm\ProvenanceTiers\ProvenanceTiers;
use App\Crm\Rgpd\ApporteursDuDemandeur;
use App\Crm\Sites\EmailSiteVerifie;
use App\Crm\Sites\QuarantaineSite;
use App\Crm\Sites\SiteFiable;
use App\Crm\Taxonomy;
use App\Support\WorkspaceContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * La LISTE DES DESTINATAIRES d'une campagne, prête à donner à l'outil d'envoi.
 *
 * Le CRM ne fait QUE préparer : il n'envoie rien, ne contacte aucun service,
 * n'écrit rien en base. Il produit un fichier JSONL (hors dépôt, lisible par
 * son seul propriétaire) dont chaque ligne est UNE adresse autorisée.
 *
 * Tout se décide PAR ADRESSE, jamais par fiche : une même boîte peut être
 * portée par plusieurs organisateurs (la même CCI sous plusieurs noms) et par
 * plusieurs contacts. On regroupe d'abord toutes ses occurrences, puis l'adresse
 * est écartée si UNE seule d'entre elles l'exige :
 *
 *  - fiche marquée NON DIFFUSIBLE ou FERMÉE par la mise à jour INSEE
 *    (`ecartees_non_diffusibles`, `ecartees_entreprise_fermee` — décision du
 *    05/10/2026 : une entreprise fermée s'exporte toujours, mais on ne lui
 *    écrit plus), ou d'entrepreneur individuel ;
 *  - syntaxe invalide, `email_status` invalid/disposable, ou vérification
 *    `invalide`/`jetable` (`crm:emails:verifier`) ;
 *  - adresse NON VÉRIFIÉE : seule une adresse que `crm:emails:verifier` a
 *    trouvée `valide` (son domaine reçoit du courrier) part en campagne. Une
 *    adresse jamais vérifiée, ou vérifiée pour une autre valeur, est écartée
 *    (`ecartees_non_verifiees`) — lancer la vérification d'abord ;
 *  - adresse grand public (gmail…) ou marquée personnelle : on n'écrit à une
 *    personne sur son adresse privée qu'à la main, au sujet de son rôle —
 *    jamais dans une campagne (décision D3, plan d'envoi §10) ;
 *  - avec `--non-informes` : l'une de ses fiches a déjà reçu un premier message ;
 *  - opposition ou suppression (`EligibiliteCampagne::peutRecevoir`, portée
 *    business — la porte imposée par la garde B15-009) ;
 *  - adresse de CABINET COMPTABLE ou de DOMICILIATION portée par plusieurs
 *    fiches (`AdressesPartagees`, chantier 5, seuil réglable) : le message
 *    n'atteindrait pas le dirigeant — `--avec-adresses-partagees` pour la
 *    garder.
 *
 * Chaque ligne cite toutes les organisations de l'adresse et l'événement à venir
 * le plus proche, pour personnaliser. Pour le segment `federations`, elle porte
 * aussi la famille, le niveau et la tête de réseau de l'organisme. Chaque
 * ligne dit enfin la NATURE de l'adresse (générique / nominative) et la date à
 * laquelle son domaine a été vérifié, quand on les connaît.
 *
 * Segment `federations` — ce qui en est écarté par défaut, et pourquoi :
 *  - la pertinence FAIBLE (décision du 28/09) : `--avec-pertinence-faible` ;
 *  - les SYNDICATS DE SALARIÉS (décision de Will du 28/09) :
 *    `--avec-syndicats-salaries`. L'appartenance syndicale est une donnée de
 *    l'article 9 du RGPD ; écrire à un syndicat au sujet de son activité
 *    s'appuie sur l'art. 9.2.e (données rendues MANIFESTEMENT PUBLIQUES par
 *    les responsables syndicaux eux-mêmes : annuaires officiels des
 *    confédérations, sites des syndicats). Cette base ne vaut que pour des
 *    coordonnées publiées par la personne ou l'organisation, et pour un
 *    message lié à leur fonction : on ne les vise donc que sur décision
 *    explicite, jamais par défaut ;
 *  - toute fiche dont le classement est INCONNU (pas de ligne `federations`,
 *    pertinence absente) : le filtre REFUSE quand il ne sait pas — il retient
 *    une liste de pertinences, il n'en exclut pas une.
 *
 * Segment `presse` (ouvert le 01/10/2026, `crm.segments_ouverts`) — en plus
 * de tout ce qui précède, une adresse ne part que si sa PROVENANCE est fiable
 * (`AdressePresseFiable`) :
 *  - journaliste : seulement avec la porte `email_redaction`
 *    (`ecartees_journaliste_sans_acces` sinon) ; un journaliste opposé ou à la
 *    corbeille côté `journalists` écarte l'adresse (`ecartees_journaliste_retire`) ;
 *  - seules la boîte générique de la fiche et ses personnes de la PRESSE
 *    sont candidates : jamais un autre contact (GOFAB, organisateur…) ;
 *  - adresse de la fiche : importée d'une liste presse, portée par une ligne
 *    `media` d'une source presse au site non deviné, ou fiche sans site deviné,
 *    ou site VÉRIFIÉ (`companies.metadata.site_media.statut` `verifie` ou
 *    `trouve-verifie`, chantier des sites de médias #273). Une adresse
 *    tirée d'un site deviné non vérifié ne part JAMAIS (`ecartees_site_devine`) ;
 *  - une fiche « média possible » (`media-possible:*`, restée prospect) n'est
 *    jamais traitée comme presse (`ecartees_media_possible`).
 * Chaque ligne dit la `provenance` retenue. Les journalistes ne partent QUE
 * par ce segment : les autres les écartent toujours (`GardePresse`).
 *
 * `crm:campagne:retours` retrouve ensuite
 * TOUTES les fiches de l'adresse : aucune ne reste « non informée ».
 */
class CrmCampagneDestinataires extends Command
{
    protected $signature = 'crm:campagne:destinataires
                            {segment : Segment visé (liste fermée, ouverture par crm.segments_ouverts, cf. App\Crm\Campagnes\Segments)}
                            {sortie : Fichier JSONL à écrire, HORS du dépôt}
                            {--non-informes : Seulement les adresses dont aucune fiche n\'a reçu de premier message (first_info_at)}
                            {--avec-pertinence-faible : Segment federations : réintégrer les organismes de pertinence faible (écartés par défaut)}
                            {--avec-syndicats-salaries : Segment federations : réintégrer les syndicats de salariés (art. 9 RGPD, écartés par défaut)}
                            {--avec-adresses-partagees : Garder les adresses de cabinet comptable / domiciliation portées par plusieurs fiches (écartées par défaut)}';

    protected $description = 'Prépare la liste des destinataires autorisés d\'une campagne (n\'envoie rien).';

    /** Motif d'`EligibiliteAdresse` => compteur du bilan (noms inchangés depuis #253). */
    private const COMPTEURS_MOTIFS = [
        EligibiliteAdresse::NON_DIFFUSIBLE => 'ecartees_non_diffusibles',
        EligibiliteAdresse::ENTREPRISE_FERMEE => 'ecartees_entreprise_fermee',
        EligibiliteAdresse::ENTREPRISE_INDIVIDUELLE => 'ecartees_entreprise_individuelle',
        EligibiliteAdresse::SITE_NON_VERIFIE => 'ecartees_site_non_verifie',
        EligibiliteAdresse::INFORMATION_TIERS_INSUFFISANTE => 'ecartees_information_tiers',
        EligibiliteAdresse::SOURCE_OSM => 'ecartees_source_osm',
        EligibiliteAdresse::INVALIDE => 'ecartees_invalides',
        EligibiliteAdresse::NON_VERIFIEE => 'ecartees_non_verifiees',
        EligibiliteAdresse::PERSONNELLE => 'ecartees_perso',
        EligibiliteAdresse::DEJA_INFORMEE => 'ecartees_deja_informees',
        EligibiliteAdresse::OPPOSITION => 'ecartees_opposition',
        EligibiliteAdresse::ADRESSE_PARTAGEE => 'ecartees_adresse_partagee',
        EligibiliteAdresse::FICHE_CONSOLE => 'ecartees_fiche_console',
        EligibiliteAdresse::HORS_PROSPECTION => 'ecartees_apporteur',
    ];

    public function handle(): int
    {
        $segment = (string) $this->argument('segment');
        if (! Segments::ouvert($segment)) {
            $ouverts = Segments::ouverts();
            $this->error("Segment fermé ou inconnu : « {$segment} ». Ouverts : " . ($ouverts === [] ? 'aucun' : implode(', ', $ouverts)) . '.');

            return self::FAILURE;
        }
        $presse = $segment === Segments::PRESSE;

        $chemin = (string) $this->argument('sortie');
        $dossier = realpath(dirname($chemin));
        $depot = realpath(base_path('..'));
        if ($dossier === false || ($depot !== false && str_starts_with($dossier . DIRECTORY_SEPARATOR, $depot . DIRECTORY_SEPARATOR))) {
            // Des noms et des adresses ne s'écrivent jamais dans le dépôt (public).
            $this->error('Chemin refusé : le fichier doit être écrit HORS du dépôt, dans un dossier existant.');

            return self::FAILURE;
        }

        $slug = (string) config('crm.ingest.business_workspace', 'axion-ia');
        $workspaceId = DB::table('workspaces')->where('slug', $slug)->whereNull('deleted_at')->value('id');
        if ($workspaceId === null) {
            $this->error("Espace business introuvable : « {$slug} ».");

            return self::FAILURE;
        }
        $workspaceId = (string) $workspaceId;

        $avecFaible = (bool) $this->option('avec-pertinence-faible');
        $avecSyndicats = (bool) $this->option('avec-syndicats-salaries');
        if (($avecFaible || $avecSyndicats) && $segment !== Segments::FEDERATIONS) {
            $this->error('--avec-pertinence-faible et --avec-syndicats-salaries ne valent que pour le segment « ' . Segments::FEDERATIONS . ' ».');

            return self::FAILURE;
        }

        // Liste de pertinences RETENUES (et non une exclusion) : une valeur
        // inconnue ou absente n'y est pas, donc la fiche n'est pas visée.
        $pertinences = Taxonomy::FEDERATION_PERTINENCES_EN_CAMPAGNE;
        if ($avecFaible) {
            $pertinences[] = 'faible';
        }
        $famillesExclues = $avecSyndicats ? [] : Taxonomy::FEDERATION_FAMILLES_HORS_CAMPAGNE;

        /** @var array<string, int> $bilan */
        $bilan = array_fill_keys([
            'fiches', 'ecartees_pertinence_faible', 'ecartees_sans_classement', 'ecartees_syndicats_salaries', 'adresses_distinctes', 'destinataires', 'ecartees_non_diffusibles', 'ecartees_entreprise_fermee', 'ecartees_entreprise_individuelle', 'ecartees_site_non_verifie', 'ecartees_information_tiers', 'ecartees_source_osm', 'ecartees_invalides', 'ecartees_non_verifiees', 'ecartees_perso',
            'ecartees_deja_informees', 'ecartees_opposition', 'ecartees_adresse_partagee', 'ecartees_fiche_console', 'ecartees_apporteur', 'adresses_partagees', 'sans_evenement_a_venir',
        ], 0);
        if ($presse) {
            // Compteurs propres au segment presse (`AdressePresseFiable`).
            $bilan += array_fill_keys([
                'ecartees_media_possible', 'ecartees_site_devine', 'ecartees_journaliste_sans_acces', 'ecartees_journaliste_retire',
            ], 0);
        }

        /** @var array<string, list<array<string, mixed>>> $parAdresse */
        $parAdresse = [];
        WorkspaceContext::run($workspaceId, function () use ($workspaceId, $segment, $presse, $pertinences, $famillesExclues, &$parAdresse, &$bilan): void {
            foreach ($this->fiches($workspaceId, $segment) as $org) {
                if ($presse && (bool) $org->media_possible) {
                    // Restée prospect : jamais traitée comme presse.
                    $bilan['ecartees_media_possible']++;

                    continue;
                }
                if ($segment === Segments::FEDERATIONS) {
                    if (! in_array($org->pertinence, $pertinences, true)) {
                        $bilan[$org->pertinence === null ? 'ecartees_sans_classement' : 'ecartees_pertinence_faible']++;

                        continue;
                    }
                    if (in_array($org->famille, $famillesExclues, true)) {
                        $bilan['ecartees_syndicats_salaries']++;

                        continue;
                    }
                }
                $bilan['fiches']++;
                $evenement = $this->prochainEvenement($workspaceId, (int) $org->id);
                $federation = $segment === Segments::FEDERATIONS ? $this->federation($workspaceId, $org) : null;
                foreach ($this->adresses($workspaceId, $org, $presse) as $a) {
                    $a['organisation'] = (string) $org->denomination;
                    $a['organisation_id'] = (int) $org->id;
                    $a['siren'] = $org->siren;
                    $a['evenement'] = $evenement;
                    $a['federation'] = $federation;
                    $parAdresse[mb_strtolower(trim($a['email']))][] = $a;
                }
            }

        });

        // Question oui/non posée à la base, pour les seules adresses de la
        // campagne (le rôle applicatif ne calcule pas d'empreinte).
        $partageesExclues = (bool) $this->option('avec-adresses-partagees') ? [] : WorkspaceContext::run(
            $workspaceId,
            fn (): array => AdressesPartagees::exclues($workspaceId, array_map(static fn (int|string $e): string => (string) $e, array_keys($parAdresse))),
        );

        // Clients de la console du site (25/10/2026) : jamais destinataires,
        // question posée en une fois, DANS le contexte d'espace (RLS).
        $consoleExclues = WorkspaceContext::run(
            $workspaceId,
            fn (): array => GardeConsoleClient::exclues($workspaceId, array_map(static fn (int|string $e): string => (string) $e, array_keys($parAdresse))),
        );

        // Registre (adresse, domaine, SIREN, profil LinkedIn) et « ne pas démarcher », comme l'aperçu d'une audience. Illisibles : aucun fichier.
        $dicible = ApporteursDuDemandeur::lisibleDepuis($workspaceId);
        try {
            $opposees = WorkspaceContext::run($workspaceId, static fn (): array => (new OppositionsExport($workspaceId))
                ->adresses(...array_map(static fn (string $cle): array => array_map(static fn (array $occ): array => array_column($occ, $cle), $parAdresse), ['siren', 'linkedin_url'])));
            // Apporteurs du réseau : jamais destinataires. Liste incomplète : aucun fichier.
            $apporteurs = WorkspaceContext::run($workspaceId, static fn (): array => GardeApporteurs::lire(array_map(static fn (int|string $e): string => (string) $e, array_keys($parAdresse))));
            if ($apporteurs['incomplete']) {
                throw ExportRefuse::listeIncomplete($dicible);
            }
        } catch (ExportRefuse $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $lignes = [];
        foreach ($parAdresse as $email => $occurrences) {
            $bilan['adresses_distinctes']++;
            $email = (string) $email;

            if (isset($consoleExclues[$email])) {
                $bilan['ecartees_fiche_console']++;

                continue;
            }

            if ($presse) {
                // La PROVENANCE d'abord (`AdressePresseFiable`) : aucun
                // journaliste retiré derrière l'adresse, et au moins une
                // occurrence de provenance fiable.
                if (array_filter($occurrences, static fn (array $o): bool => ($o['journaliste_retire'] ?? false) === true) !== []) {
                    $bilan['ecartees_journaliste_retire']++;

                    continue;
                }
                $fiables = array_values(array_filter($occurrences, static fn (array $o): bool => ($o['provenance_fiable'] ?? false) === true));
                if ($fiables === []) {
                    $sansAcces = array_filter($occurrences, static fn (array $o): bool => ($o['provenance'] ?? null) === AdressePresseFiable::JOURNALISTE_SANS_ACCES) !== [];
                    $bilan[$sansAcces ? 'ecartees_journaliste_sans_acces' : 'ecartees_site_devine']++;

                    continue;
                }
            }

            // La règle de #253, écrite UNE fois (`EligibiliteAdresse`) : elle
            // est partagée avec l'aperçu des destinataires d'une audience.
            $motif = EligibiliteAdresse::motif($email, $occurrences, (bool) $this->option('non-informes'));
            if (isset($opposees[$email]) && EligibiliteAdresse::laissePlaceALOpposition($motif, $email, $occurrences)) {
                $motif = EligibiliteAdresse::OPPOSITION;
            }
            // Après l'opposition, qui prime. Un autre espace n'apprend pas qu'une personne est apporteur.
            if ($motif === null && isset($apporteurs['connues'][$email])) {
                $motif = $dicible ? EligibiliteAdresse::HORS_PROSPECTION : EligibiliteAdresse::OPPOSITION;
            }
            if ($motif !== null) {
                $bilan[self::COMPTEURS_MOTIFS[$motif] ?? 'ecartees_invalides']++;

                continue;
            }
            if (isset($partageesExclues[$email])) {
                $bilan['ecartees_adresse_partagee']++;

                continue;
            }

            // Segment presse : seules les occurrences de provenance fiable
            // portent la ligne.
            if ($presse) {
                $occurrences = array_values(array_filter($occurrences, static fn (array $o): bool => ($o['provenance_fiable'] ?? false) === true));
            }

            // La personne nommée d'abord (message plus personnel), sinon la boîte.
            usort($occurrences, fn ($a, $b) => ($a['type'] === 'personne' ? 0 : 1) <=> ($b['type'] === 'personne' ? 0 : 1));
            $premiere = $occurrences[0];
            $evenement = null;
            foreach ($occurrences as $o) {
                if ($o['evenement'] !== null && ($evenement === null || $this->plusProche($o['evenement'], $evenement))) {
                    $evenement = $o['evenement'];
                }
            }
            $organisations = array_values(array_unique(array_map(fn ($o) => $o['organisation'], $occurrences)));
            if (count($organisations) > 1) {
                $bilan['adresses_partagees']++;
            }
            if ($evenement === null) {
                $bilan['sans_evenement_a_venir']++;
            }

            $ligne = [
                'crm_ref' => $premiere['crm_ref'],
                'email' => $email,
                'type' => $premiere['type'],
                'nature_adresse' => $premiere['nature_adresse'],
                'domaine_verifie_le' => $premiere['domaine_verifie_le'],
                'prenom' => $premiere['prenom'],
                'nom' => $premiere['nom'],
                'fonction' => $premiere['fonction'],
                'organisation' => $premiere['organisation'],
                'organisation_id' => $premiere['organisation_id'],
                'organisations' => $organisations,
                'evenement' => $evenement,
            ];
            if ($segment === Segments::FEDERATIONS) {
                $ligne['federation'] = $premiere['federation'];
            }
            if ($presse) {
                $ligne['provenance'] = $premiere['provenance'];
            }
            $lignes[] = $ligne;
        }

        $flux = @fopen($chemin, 'wb');
        if ($flux === false) {
            $this->error("Écriture impossible : {$chemin}");

            return self::FAILURE;
        }
        @chmod($chemin, 0600);
        try {
            foreach ($lignes as $ligne) {
                fwrite($flux, json_encode($ligne, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
                $bilan['destinataires']++;
            }
        } finally {
            fclose($flux);
        }

        $this->info("Liste écrite (rien n'a été envoyé ni modifié) : {$chemin}");
        $this->table(['compteur', 'nombre'], array_map(
            static fn (string $cle, int $n): array => [$cle, $n],
            array_keys($bilan),
            array_values($bilan),
        ));

        return self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     */
    private function plusProche(array $a, array $b): bool
    {
        if ($a['date_debut'] === null) {
            return false;
        }

        return $b['date_debut'] === null || $a['date_debut'] < $b['date_debut'];
    }

    /**
     * Les fiches du segment : celles qui portent SON tag, désigné par son nom
     * (`Segments::tag`), jamais par sa position dans une liste.
     *
     * @return iterable<\stdClass>
     */
    private function fiches(string $workspaceId, string $segment): iterable
    {
        $tag = Segments::tag($segment);
        $presse = $segment === Segments::PRESSE;

        return DB::table('companies')
            ->leftJoin('federations', 'federations.company_id', '=', 'companies.id')
            ->where('companies.workspace_id', $workspaceId)
            ->whereNull('companies.deleted_at')
            ->whereExists(function ($q) use ($tag): void {
                $q->selectRaw('1')
                    ->from('company_tag')
                    ->join('tags', 'tags.id', '=', 'company_tag.tag_id')
                    ->whereColumn('company_tag.company_id', 'companies.id')
                    ->where('tags.slug', $tag);
            })
            // Les podcasts ne partent pas par la presse : contact à la main.
            ->when($presse, static fn ($q) => $q->whereRaw(GardePresse::horsPodcastSql('companies.id')))
            ->orderBy('companies.id')
            ->select([
                'companies.id', 'companies.siren', 'companies.denomination', 'companies.email_generic', 'companies.first_info_at', 'companies.signals',
                'companies.legal_form', 'companies.website', 'companies.insee_non_diffusible_le', 'companies.insee_ferme_le',
                'federations.pertinence', 'federations.famille', 'federations.niveau', 'federations.secteurs',
                'federations.parent_company_id',
            ])
            // Quarantaine (lot N5, `QuarantaineSite`) : une expression de la
            // liste de sélection sur les fiches du segment, pas une condition.
            ->selectRaw('COALESCE(' . SiteFiable::nonVerifieSql('companies') . ', false) AS site_non_verifie')
            // Adresse ajoutée depuis OpenStreetMap (`ContactsOsm`) : jamais envoyée avant validation.
            ->selectRaw("companies.metadata->>'email_source' AS email_source")
            // Site trouvé par candidat : l'ancien site deviné (rien n'en est libéré).
            ->selectRaw(QuarantaineSite::siteAncienSql('companies') . ' AS site_ancien')
            // Segment presse : ce qui juge la provenance des adresses de la
            // fiche (`AdressePresseFiable`), et le « média possible ».
            ->when($presse, static fn ($q) => $q->selectRaw(
                AdressePresseFiable::siteDevineSql('companies.id', 'companies') . ' AS site_devine, '
                . AdressePresseFiable::siteVerifieSql('companies') . ' AS site_verifie, '
                . 'EXISTS (SELECT 1 FROM company_tag mp_ct JOIN tags mp_t ON mp_t.id = mp_ct.tag_id'
                . " WHERE mp_ct.company_id = companies.id AND mp_t.slug LIKE 'media-possible:%') AS media_possible",
            ))
            ->get();
    }

    /**
     * Ce qui personnalise un message à une fédération : sa famille, son
     * niveau, ses secteurs représentés et le nom de sa tête de réseau.
     *
     * @return array{famille: ?string, niveau: ?string, secteurs: list<string>, tete_de_reseau: ?string}
     */
    private function federation(string $workspaceId, \stdClass $org): array
    {
        $tete = null;
        if ($org->parent_company_id !== null) {
            $nom = DB::table('companies')
                ->where('workspace_id', $workspaceId)
                ->where('id', $org->parent_company_id)
                ->whereNull('deleted_at')
                ->value('denomination');
            $tete = is_string($nom) ? $nom : null;
        }

        return [
            'famille' => $org->famille,
            'niveau' => $org->niveau,
            'secteurs' => EtiquettesFederation::tableau($org->secteurs),
            'tete_de_reseau' => $tete,
        ];
    }

    /**
     * Les adresses d'un organisateur : sa boîte générique, puis ses contacts.
     *
     * `nature_adresse` et `domaine_verifie_le` : ce que l'import en a dit
     * (`signals.email_generic_verification`, `contacts.metadata`), null si on
     * ne le sait pas — jamais deviné. `verification` : le statut posé par
     * `crm:emails:verifier` pour CETTE adresse (`VerificationEmail::statutDe`).
     *
     * Segment presse (`$presse`) : chaque adresse porte aussi sa `provenance`
     * (`AdressePresseFiable::juger`), `provenance_fiable` et
     * `journaliste_retire` ; les personnes de la presse y sont lues (tout
     * autre segment les écarte).
     *
     * @return list<array<string, mixed>>
     */
    private function adresses(string $workspaceId, \stdClass $org, bool $presse = false): array
    {
        $adresses = [];
        // Entrepreneur individuel (`EligibiliteAdresse`) : lu sur la fiche
        // déjà chargée, posé sur chacune de ses adresses.
        $ei = EligibiliteAdresse::estEntrepriseIndividuelle($org->legal_form ?? null);
        // Lot N8 : fiche marquée « non diffusible » par la mise à jour INSEE.
        $nd = ($org->insee_non_diffusible_le ?? null) !== null;
        // Fiche marquée FERMÉE par la mise à jour INSEE (05/10/2026).
        $fermee = ($org->insee_ferme_le ?? null) !== null;
        // Quarantaine (lot N5) : hors presse — le segment presse juge déjà la
        // provenance (`AdressePresseFiable`).
        $nonVerifiee = ! $presse && (bool) ($org->site_non_verifie ?? false);
        $site = is_string($org->website ?? null) ? $org->website : null;
        $ancien = ! $presse && is_string($org->site_ancien ?? null) ? $org->site_ancien : null;
        $siteNonVerifie = (bool) ($org->site_non_verifie ?? false);
        $fiche = $presse ? [
            'site_devine' => (bool) $org->site_devine,
            'site_verifie' => (bool) $org->site_verifie,
            'emails_surs' => AdressePresseFiable::emailsSurs((int) $org->id),
        ] : null;
        if (is_string($org->email_generic) && trim($org->email_generic) !== '') {
            $signals = json_decode(is_string($org->signals ?? null) ? $org->signals : '{}', true);
            $verification = is_array($signals) && is_array($signals['email_generic_verification'] ?? null)
                ? $signals['email_generic_verification']
                : [];
            $plus = $fiche !== null ? $this->provenance((string) $org->email_generic, $fiche, false, null, false) : [];
            $adresses[] = $plus + [
                'crm_ref' => 'organisation:' . $org->id,
                'email' => $org->email_generic,
                'type' => 'generique',
                'nature_adresse' => is_string($verification['type'] ?? null) ? $verification['type'] : null,
                'domaine_verifie_le' => is_string($verification['verifie_le'] ?? null) ? $verification['verifie_le'] : null,
                'prenom' => null, 'nom' => null, 'fonction' => null,
                'status' => null,
                'verification' => VerificationEmail::statutDe($verification, (string) $org->email_generic),
                'perso' => false,
                'deja_informe' => $org->first_info_at !== null,
                'entreprise_individuelle' => $ei,
                'non_diffusible' => $nd,
                'entreprise_fermee' => $fermee,
                'site_non_verifie' => QuarantaineSite::adresseFiche($nonVerifiee, (string) $org->email_generic, $site, $ancien),
                // Une boîte d'organisation n'est pas une personne apportée.
                'information_tiers_insuffisante' => false,
                'email_source' => is_string($org->email_source ?? null) ? $org->email_source : null,
                'site_prouve' => EmailSiteVerifie::surLeSiteProuve((string) $org->email_generic, $site, $siteNonVerifie),
            ];
        }

        $contacts = DB::table('contacts')
            ->where('workspace_id', $workspaceId)
            ->where('company_id', $org->id)
            ->whereNull('deleted_at')
            ->whereNotNull('email')
            // Les journalistes ne partent JAMAIS par un autre segment que le
            // leur — même quand la fiche porte aussi le tag de ce segment-ci
            // (`GardePresse`).
            ->when(! $presse, static fn ($q) => $q->whereRaw(GardePresse::conditionContactsSql('contacts')))
            // Segment presse : seules les personnes de la presse — jamais un
            // autre contact de la fiche (GOFAB, organisateur, prospection),
            // même règle que l'audience presse (relecture A09).
            ->when($presse, static fn ($q) => $q->whereRaw(GardePresse::estContactPresseSql('contacts')))
            ->orderBy('id')
            ->select(['id', 'email', 'linkedin_url', 'first_name', 'last_name', 'role', 'email_status', 'metadata', 'first_info_at', 'discovery_source'])
            // Personne apportée par un tiers sans information suffisante
            // (`EligibiliteAdresse`, motif 0 ter).
            ->selectRaw(ProvenanceTiers::informationInsuffisanteSql('contacts') . ' AS information_tiers_insuffisante')
            ->selectRaw(AdresseConstruite::jamaisLueSql('contacts') . ' AS jamais_lue')
            ->when($presse, static fn ($q) => $q->selectRaw(
                GardePresse::estContactPresseSql('contacts') . ' AS est_presse, '
                // Le journaliste source opposé ou à la corbeille : l'adresse ne part pas.
                . "EXISTS (SELECT 1 FROM journalists jr WHERE contacts.external_ref = 'journaliste:' || jr.id"
                . ' AND (jr.opt_out OR jr.deleted_at IS NOT NULL)) AS journaliste_retire',
            ))
            ->get();

        foreach ($contacts as $c) {
            $meta = json_decode(is_string($c->metadata) ? $c->metadata : '{}', true);
            $plus = [];
            if ($fiche !== null) {
                $acces = is_array($meta) && is_string($meta['acces'] ?? null) ? $meta['acces'] : null;
                $plus = $this->provenance((string) $c->email, $fiche, (bool) $c->est_presse, $acces, (bool) $c->journaliste_retire);
            }
            $adresses[] = $plus + [
                'crm_ref' => 'contact:' . $c->id,
                'email' => (string) $c->email,
                'type' => 'personne',
                'nature_adresse' => is_array($meta) && is_string($meta['email_type'] ?? null) ? $meta['email_type'] : null,
                'domaine_verifie_le' => is_array($meta) && is_string($meta['domaine_verifie_le'] ?? null) ? $meta['domaine_verifie_le'] : null,
                'prenom' => $c->first_name,
                'nom' => $c->last_name,
                'fonction' => $c->role,
                'status' => $c->email_status,
                'verification' => VerificationEmail::statutDe(is_array($meta) ? ($meta['email_verification'] ?? null) : null, (string) $c->email),
                'perso' => is_array($meta) && ($meta['email_nature'] ?? null) === 'perso',
                'deja_informe' => $c->first_info_at !== null,
                'linkedin_url' => $c->linkedin_url, // jamais écrit dans le fichier
                'entreprise_individuelle' => $ei,
                'non_diffusible' => $nd,
                'entreprise_fermee' => $fermee,
                'site_non_verifie' => QuarantaineSite::personne(
                    $nonVerifiee,
                    is_string($c->discovery_source ?? null) ? $c->discovery_source : null,
                    (string) $c->email,
                    $site,
                    $ancien,
                ),
                'information_tiers_insuffisante' => (bool) $c->information_tiers_insuffisante,
                'jamais_lue' => (bool) $c->jamais_lue,
                'site_prouve' => EmailSiteVerifie::surLeSiteProuve((string) $c->email, $site, $siteNonVerifie),
            ];
        }

        return $adresses;
    }

    /**
     * @param  array{site_devine: bool, site_verifie: bool, emails_surs: array<string, string>}  $fiche
     * @return array{provenance: string, provenance_fiable: bool, journaliste_retire: bool}
     */
    private function provenance(string $email, array $fiche, bool $estPresse, ?string $acces, bool $retire): array
    {
        [$fiable, $provenance] = AdressePresseFiable::juger($email, $fiche + ['presse' => $estPresse, 'acces' => $acces]);

        return ['provenance' => $provenance, 'provenance_fiable' => $fiable, 'journaliste_retire' => $retire];
    }

    /** @return array{id: int, nom: string, date_debut: ?string, date_fin: ?string, recurrence: ?string, ville: ?string, lien: ?string}|null */
    private function prochainEvenement(string $workspaceId, int $companyId): ?array
    {
        $e = DB::table('events')
            ->join('event_organizers', 'event_organizers.event_id', '=', 'events.id')
            ->where('events.workspace_id', $workspaceId)
            ->where('event_organizers.company_id', $companyId)
            // À venir, ou récurrent sans date (un BNI se tient chaque semaine) :
            // la définition UNIQUE, partagée avec l'onglet Fédérations.
            ->whereRaw(EvenementAVenir::conditionSql('events'))
            ->orderByRaw('events.date_debut IS NULL, events.date_debut ASC, events.id ASC')
            ->first(['events.id', 'events.nom', 'events.date_debut', 'events.date_fin', 'events.recurrence', 'events.ville', 'events.lien_evenement']);

        if ($e === null) {
            return null;
        }

        return [
            'id' => (int) $e->id,
            'nom' => (string) $e->nom,
            'date_debut' => $e->date_debut,
            'date_fin' => $e->date_fin,
            'recurrence' => $e->recurrence,
            'ville' => $e->ville,
            'lien' => $e->lien_evenement,
        ];
    }
}
