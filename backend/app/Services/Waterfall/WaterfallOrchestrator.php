<?php

namespace App\Services\Waterfall;

use App\Contracts\AnnuaireEntreprisesClient;
use App\Contracts\BanGeocoder;
use App\Contracts\BodaccClient;
use App\Contracts\InseeClient;
use App\Contracts\LLMClient;
use App\Crm\Campagnes\GardePresse;
use App\Crm\FichesProtegees;
use App\Crm\Insee\FusionFicheInsee;
use App\Crm\Opposition\GardeCoordonnees;
use App\Crm\Taxonomy;
use App\Data\LLM\LLMRequestData;
use App\Data\Sources\GeocodeResult;
use App\Exceptions\OppositionsIllisibles;
use App\Jobs\DispatchScrapeJob;
use App\Models\AudienceMember;
use App\Models\Company;
use App\Services\Audiences\AudienceBuilderService;
use App\Services\Classification\AutoClassifierService;
use App\Services\Dedup\DeduplicationService;
use App\Services\Domain\DomainFinderService;
use App\Services\Email\EmailFinderService;
use App\Services\Http\SsrfGuard;
use App\Services\Legal\MentionsLegalesScraperService;
use App\Services\Scraping\GooglePlacesClient;
use App\Services\Tags\AutoTaggerService;
use App\Services\Triage\TriageAutoService;
use App\Support\WaterfallSentry;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Waterfall enrichment — Sprint Pipeline 360° (16 étapes).
 *
 * Ordre canonique :
 *  1.  INSEE identification              (PHP — HTTP)
 *  2.  annuaire-entreprises légal        (PHP — HTTP)
 *  3.  BODACC signaux                    (PHP — HTTP)
 *  3b. NOUVEAU DomainFinder              (PHP — cascade DDG/PJ)
 *  3c. NOUVEAU MentionsLegales scrape    (PHP — HTTP)
 *  4.  Google Maps / Pages Jaunes / Web  (Node BullMQ, skip si MOCK_SCRAPERS)
 *  7.  Email finder + SMTP cascade       (PHP)
 *  8.  Géocodage BAN                     (PHP — HTTP)
 *  9.  France Travail signaux            (PHP — HTTP, stub)
 *  10. Classification LLM                (PHP — LLMRouter)
 *  10b. NOUVEAU AutoClassifier           (denormalize geo+size+sector)
 *  10c. NOUVEAU AutoTagger               (tags structurés auto+llm)
 *  11. NOUVEAU TriageAuto                (prospection_status final)
 *  12. NOUVEAU AutoSegment audiences     (add to matching audiences)
 */
class WaterfallOrchestrator
{
    public function __construct(
        private readonly InseeClient $insee,
        private readonly AnnuaireEntreprisesClient $annuaire,
        private readonly BodaccClient $bodacc,
        private readonly BanGeocoder $ban,
        private readonly LLMClient $llm,
        private readonly DeduplicationService $dedup,
        private readonly EmailFinderService $emailFinder,
        // Sprint Pipeline 360° — nouveaux services injectés
        private readonly DomainFinderService $domainFinder,
        private readonly MentionsLegalesScraperService $mentionsLegales,
        private readonly AutoClassifierService $autoClassifier,
        private readonly AutoTaggerService $autoTagger,
        private readonly TriageAutoService $triage,
        private readonly AudienceBuilderService $audienceBuilder,
        // Sprint H9 — Google Places API (server-side, remplace scrape Google Maps Node)
        private readonly ?GooglePlacesClient $googlePlaces = null,
    ) {}

    /**
     * true pendant `enrichSansPayant()` : mode AJOUT SEULEMENT. Saute Google
     * Places (3d), la classification LLM (10), l'e-mail finder / Hunter (7), le
     * triage (11) et l'auto-segment (12) ; Brave a un plafond 0 ; l'étape INSEE
     * (1) ne réécrit ni dénomination, NAF, forme juridique ni effectif ; le
     * géocodage (8) ne remplit que lat/lon/insee encore NULL ; l'AutoTagger ne
     * retire aucune étiquette.
     */
    private bool $sansPayant = false;

    /**
     * PR 0 : true quand `crm.enrichissement.payant_actif` est faux (défaut).
     * Coupe SEULEMENT les étapes qui peuvent coûter (Google Places 3d, Hunter 7,
     * LLM 10, Brave dans la recherche de domaine) ; le reste du mode normal
     * (INSEE qui archive les radiées, triage, auto-segment) est gardé.
     */
    private bool $coupePayant = false;

    /**
     * true quand la fiche en cours est opposée (SIREN ou adresse connue) : aucune coordonnée cherchée ni écrite (étapes 3b, 3c, 3d, 4, 7,
     * dirigeants de l'étape 2), aucun appel payé (10 comprise), aucune audience (12). Le reste de la cascade est fait.
     */
    private bool $coordonneesInterdites = false;

    /** true quand le site de la fiche en cours portait une adresse qu'on n'a pas le droit d'écrire (étape 3c) : cf. étape 3d. */
    private bool $adresseEcartee = false;

    /** Relit les oppositions : à appeler juste avant d'écrire ou de payer, un refus a pu arriver pendant la lecture d'une source. */
    private function relireOpposition(Company $company): bool
    {
        return $this->coordonneesInterdites = $this->coordonneesInterdites
            || GardeCoordonnees::ficheOpposee((string) $company->workspace_id, $company->siren, $company->email_generic);
    }

    /**
     * @param  list<string>  $adresses
     * @param  list<string>  $numeros
     * @return array{opposee: bool, adresses: list<string>, numeros: list<string>}
     */
    private function filtrer(Company $company, array $adresses, array $numeros): array
    {
        $permis = GardeCoordonnees::filtrer((string) $company->workspace_id, $adresses, $numeros, $company->siren, $company->email_generic, (int) $company->id);
        $this->coordonneesInterdites = $this->coordonneesInterdites || $permis['opposee'];

        return $permis;
    }

    private function payantCoupe(): bool
    {
        return $this->sansPayant || $this->coupePayant;
    }

    /**
     * Même waterfall, sans les étapes qui peuvent coûter de l'argent. La
     * signature d'`enrich()` reste inchangée (des doublures de test la surchargent).
     */
    public function enrichSansPayant(Company $company): void
    {
        $precedent = $this->sansPayant;
        $this->sansPayant = true;
        try {
            $this->enrich($company);
        } finally {
            $this->sansPayant = $precedent;
        }
    }

    public function enrich(Company $company): void
    {
        // Garde UNIQUE pour tous les chemins d'enrichissement (commande,
        // EnrichCompanyJob, bulk-enrich, coverage, re-scrape, Google Places) :
        // une fiche protégée n'est ni enrichie, ni retaguée, ni triée, ni
        // rattachée à une audience. Cf. FichesProtegees.
        if (FichesProtegees::estProtegee((int) $company->id)) {
            Log::info('Waterfall ignore : fiche protegee', ['company_id' => $company->id]);

            return;
        }

        // PR 0 : interrupteur fermé (défaut) = jamais d'étape payante, même par
        // les chemins qui appellent `enrich()` en mode normal.
        $payantActif = (bool) config('crm.enrichissement.payant_actif', false);
        // En TÊTE, avant toute recherche, toute écriture et toute dépense : sans la clé d'empreinte, le premier numéro trouvé arrêterait la
        // cascade à mi-chemin, une fois la recherche payée. Une fiche qui ne paierait rien n'est pas arrêtée ICI : les oppositions et la clé
        // sont relues avant chaque écriture, et la clé avant l'appel payé.
        if ($payantActif && ! $this->sansPayant && $this->peutPayerUnNumero($company)) {
            try {
                GardeCoordonnees::exigerCle();
            } catch (OppositionsIllisibles $e) {
                Log::error('Waterfall arrêté avant toute recherche : clé d\'empreinte des numéros absente. Rien cherché, rien payé, rien écrit.', ['company_id' => $company->id]);
                throw $e;
            }
        }
        $precedentCoupe = $this->coupePayant;
        $this->coupePayant = ! $payantActif;
        $precedentInterdites = $this->coordonneesInterdites;
        $this->coordonneesInterdites = $this->adresseEcartee = false;
        try {
            $this->enrichirEtapes($company);
        } finally {
            $this->coupePayant = $precedentCoupe;
            $this->coordonneesInterdites = $precedentInterdites;
        }
    }

    /** Un appel payé qui mène à un numéro peut-il partir : Google Places, ou Brave (dont le site trouvé est lu ensuite) ? */
    private function peutPayerUnNumero(Company $company): bool
    {
        return ($this->googlePlaces !== null && ! $this->placesDejaFait($company) && ! $this->placesSuperflu($company) && $this->googlePlaces->appelPayant($this->requetePlaces($company)))
            || (! $company->website && filled(config('services.brave.api_key')) && (int) config('crm.brave.quotas.enrichissement', 0) > 0);
    }

    /** L'étape Google Places n'a rien à demander : pas de nom à chercher, ou fiche déjà complétée par elle. */
    private function placesDejaFait(Company $company): bool
    {
        return ! $company->denomination || ! empty(($company->signals ?? [])['google_places']['enriched_at']);
    }

    /** L'étape Google Places est économisée : la fiche a déjà une adresse exploitable (Sprint H14). */
    private function placesSuperflu(Company $company): bool
    {
        return config('services.google.places.smart_skip', true) && $this->hasEssentialData($company);
    }

    private function requetePlaces(Company $company): string
    {
        return trim($company->denomination . ' ' . ($company->city_name ?? $company->city ?? ''));
    }

    private function enrichirEtapes(Company $company): void
    {
        Log::info('Waterfall start', ['company_id' => $company->id, 'siren' => $company->siren]);

        // Sprint H3 — Si étape INSEE détecte entreprise radiée → archive + SKIP tout le waterfall.
        // RÉSILIENCE : un échec INSEE (ex. IP TLS-bloquée) ne doit PAS tuer le waterfall —
        // on a déjà les données INSEE de la collecte, l'enrichissement n'en dépend pas.
        try {
            if ($this->step1_insee($company) === 'archived') {
                $company->enriched_at = now();
                $company->save();
                Log::info('Waterfall short-circuit (entreprise radiée)', [
                    'company_id' => $company->id, 'siren' => $company->siren,
                ]);

                return;
            }
        } catch (\Throwable $e) {
            Log::warning('step1 insee failed (skipped)', ['company_id' => $company->id, 'error' => $e->getMessage()]);
        }

        // Hors de tout `catch` : registre illisible = on s'arrête là, `enriched_at` n'est pas posé et la fiche sera reprise.
        $this->relireOpposition($company);

        $this->safe(fn () => $this->step2_annuaire($company), 'step2_annuaire', $company);
        $this->safe(fn () => $this->step3_bodacc($company), 'step3_bodacc', $company);
        if (! $this->coordonneesInterdites) {
            $this->step3b_find_domain($company);
        }
        if (! $this->coordonneesInterdites) {
            $this->step3c_mentions_legales($company);
        }
        if (! $this->payantCoupe() && ! $this->relireOpposition($company)) {
            $this->step3d_google_places($company);
        }
        if (! $this->relireOpposition($company)) {
            $this->step4_dispatch_node_scrapes($company);
        }
        if (! $this->payantCoupe() && ! $this->coordonneesInterdites) {
            $this->step7_email_finder($company);
        }
        $this->safe(fn () => $this->step8_geocode($company), 'step8_geocode', $company);
        $this->step9_france_travail($company);
        if (! $this->payantCoupe() && ! $this->coordonneesInterdites) {
            $this->step10_classify($company);
        }
        $this->step10b_auto_classify($company);
        $this->step10c_auto_tag($company);
        if (! $this->sansPayant) {
            $this->step11_triage_auto($company);
        }
        $this->step11b_recompute_quality($company);
        if (! $this->sansPayant && ! $this->coordonneesInterdites) {
            $this->step12_auto_segment($company);
        }

        $company->enriched_at = now();
        $company->save();

        Log::info('Waterfall done', ['company_id' => $company->id, 'status' => $company->prospection_status]);
    }

    /**
     * Retourne 'archived' si l'entreprise est radiée (court-circuit waterfall),
     * 'ok' si active ou état inconnu (poursuite normale).
     */
    private function step1_insee(Company $company): string
    {
        if (! $this->dedup->shouldRunScrape((string) $company->workspace_id, 'insee', ['siren' => $company->siren])['should_run']) {
            return 'ok';
        }
        $data = $this->insee->fetchBySiren($company->siren);
        if (! $data) {
            return 'ok';
        }

        // Ajout seulement : l'INSEE ne réécrit rien (ni statut, ni dénomination, ni NAF…).
        if ($this->sansPayant) {
            $this->recordRun($company, 'insee', 'partial');

            return ($data->etatAdministratif !== null && $data->etatAdministratif !== 'A') ? 'archived' : 'ok';
        }

        // Fiche déjà connue : jamais de vide, de retouche ni de fiche protégée écrasés.
        $valeurs = FichesProtegees::estProtegee((int) $company->id) ? [] : FusionFicheInsee::aEcrire($company, [
            'denomination' => $data->denomination,
            'naf' => $data->naf,
            'legal_form' => $data->legalForm,
            'effectif_range' => $data->effectifRange,
        ]);

        // Sprint H3 — Garde-fou état admin : entreprise radiée → archived_no_email + reason
        if ($data->etatAdministratif !== null && $data->etatAdministratif !== 'A') {
            $company->forceFill(array_intersect_key($valeurs, ['denomination' => true]) + [
                'prospection_status' => 'archived_no_email',
                'archive_reason' => 'entreprise_radiee',
            ])->save();
            $this->recordRun($company, 'insee', 'success');

            return 'archived';
        }

        $company->forceFill($valeurs)->save();
        $this->recordRun($company, 'insee', 'success');

        return 'ok';
    }

    private function step2_annuaire(Company $company): void
    {
        $data = $this->annuaire->fetchBySiren($company->siren);
        if (! $data) {
            return;
        }
        // Relue AVANT la première écriture : les noms des dirigeants d'une fiche opposée ne vont ni dans `signals`, ni dans `contacts`.
        $opposee = $this->relireOpposition($company);
        $signals = $company->signals ?: [];
        $dirigeantsConnus = array_intersect_key(is_array($signals['legal'] ?? null) ? $signals['legal'] : [], ['dirigeants' => true]);
        $signals['legal'] = [
            'ca' => $data->chiffreAffaires,
            'resultat_net' => $data->resultatNet,
            'bilans_last_year' => $data->bilansLastYear,
        ] + ($opposee ? $dirigeantsConnus : ['dirigeants' => $data->representatives]);
        $company->signals = $signals;

        // Backfill adresse du siège quand la collecte INSEE n'a rien posé —
        // ne remplace JAMAIS une valeur existante.
        if (empty($company->address) && ! empty($data->address)) {
            $company->address = $data->address;
            if (empty($company->postcode) && ! empty($data->postcode)) {
                $company->postcode = $data->postcode;
            }
            if (empty($company->city) && ! empty($data->city)) {
                $company->city = $data->city;
                if (empty($company->city_name)) {
                    $company->city_name = $data->city;
                }
            }
        }

        $company->save();

        foreach ($opposee ? [] : $data->representatives as $rep) {
            try {
                DB::table('contacts')->insertOrIgnore([[
                    'workspace_id' => $company->workspace_id,
                    'company_id' => $company->id,
                    'first_name' => $rep['first_name'] ?? null,
                    'last_name' => $rep['last_name'],
                    'role' => $rep['role'] ?? 'dirigeant',
                    'discovery_source' => 'annuaire-entreprises',
                    'sources' => json_encode(['annuaire-entreprises']),
                    'metadata' => json_encode($rep),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]]);
            } catch (\Throwable $e) {
                \Log::warning('contact insert failed', ['rep' => $rep, 'error' => $e->getMessage()]);
            }
        }
        $this->recordRun($company, 'annuaire-entreprises', 'success');
    }

    private function step3_bodacc(Company $company): void
    {
        $items = $this->bodacc->fetchAnnouncementsBySiren($company->siren);
        if (empty($items)) {
            return;
        }
        $signals = $company->signals ?: [];
        $signals['bodacc'] = array_slice(array_map(fn ($a) => $a->toArray(), $items), 0, 20);
        $signals['recent'] = $signals['recent'] ?? [];
        foreach ($items as $a) {
            $signals['recent'][] = ['type' => $a->type, 'at' => $a->publishedAt];
        }
        $company->signals = $signals;
        $company->save();
        $this->recordRun($company, 'bodacc', 'success');
    }

    private function step3b_find_domain(Company $company): void
    {
        if ($company->website) {
            return;  // déjà trouvé en amont
        }
        try {
            // Lot N4 (03/10/2026) — la MÉTHODE est écrite avec le site : un
            // site deviné (`guess`) posé sans méthode passait pour fiable
            // (`SiteFiable`), alors qu'il n'est pas vérifié.
            $trouve = $this->domainFinder->findAvecMethode($company, $this->payantCoupe(), $this->sansPayant);
            if ($trouve !== null && ! $this->relireOpposition($company)) {
                $pose = EcritureSiInchangee::poser($company, ['website' => $trouve['url']], ['website_method' => $trouve['methode']]);
                $this->recordRun($company, 'domain-finder', $pose ? 'success' : 'partial'); // partiel : un site a été saisi entre-temps
            }
        } catch (\Throwable $e) {
            if (GardeCoordonnees::sansReponse($e)) {
                throw $e;
            }
            WaterfallSentry::capture($company, 'domain-finder', $e);
            Log::warning('domain finder failed', ['company_id' => $company->id, 'error' => $e->getMessage()]);
            $this->recordRun($company, 'domain-finder', 'failed');
        }
    }

    private function step3c_mentions_legales(Company $company): void
    {
        if (! $company->website) {
            return;
        }
        try {
            $found = $this->mentionsLegales->scrape($company);
            $this->adresseEcartee = $this->mentionsLegales->adresseEcartee;
            $this->recordRun($company, 'mentions-legales', $found ? 'success' : 'partial');
        } catch (\Throwable $e) {
            if (GardeCoordonnees::sansReponse($e)) {
                throw $e;
            }
            WaterfallSentry::capture($company, 'mentions-legales', $e);
            Log::warning('mentions-legales scrape failed', ['company_id' => $company->id, 'error' => $e->getMessage()]);
            $this->recordRun($company, 'mentions-legales', 'failed');
        }
    }

    /**
     * Sprint H9 + H12 + H14 — Google Places API (server-side, intelligent).
     * Enrichit phone + website + address + lat/lon + horaires + note Google.
     *
     * Logique de skip (économiser le quota gratuit Google) :
     *  1. Déjà enrichi (signals.google_places.enriched_at présent) → skip
     *  2. Smart skip H14 : entreprise a DÉJÀ email+phone+website → skip
     *     (les données vitales sont là, pas besoin de gaspiller un crédit Places
     *     pour récupérer juste la note Google + horaires)
     *  3. Quota mensuel dépassé → marque pending pour retraitement mois suivant
     *
     * Flag de désactivation : services.google.places.smart_skip=false force
     * l'appel Places sur toutes les entreprises (utile pour les workspaces
     * qui veulent enrichir avec note Google + photos systématiquement).
     */
    private function step3d_google_places(Company $company): void
    {
        if ($this->googlePlaces === null || $this->placesDejaFait($company)) {
            return;
        }
        $existingSignals = $company->signals ?? [];
        // Sprint H14 — Smart skip : l'entreprise a-t-elle déjà toutes les données vitales ?
        // Une adresse trouvée mais écartée (opposition, rebond dur) évitait déjà l'appel payé quand elle était écrite : elle l'évite encore.
        $essentiel = $this->placesSuperflu($company);
        if ($essentiel || (config('services.google.places.smart_skip', true) && $this->adresseEcartee)) {
            $signals = $existingSignals;
            $signals['google_places_skipped'] = [
                'reason' => $essentiel ? 'has_essential_data' : 'adresse_ecartee',
                'at' => now()->toIso8601String(),
            ];
            unset($signals['google_places_pending']);
            $company->signals = $signals;
            $company->save();

            return;
        }
        try {
            $query = $this->requetePlaces($company);
            $reason = null;
            if ($this->googlePlaces->appelPayant($query)) {
                GardeCoordonnees::exigerCle(); // déjà contrôlée en tête ; relue car l'INSEE ou l'annuaire ont pu changer la requête, donc le cache
            }
            $place = $this->googlePlaces->searchText($query, 'FR', $reason);

            // Sprint H12 — Quota épuisé → on marque pending pour retraitement plus tard
            if ($place === null && $reason === 'quota_exceeded') {
                $signals = $company->signals ?: [];
                $signals['google_places_pending'] = [
                    'reason' => 'monthly_quota_exceeded',
                    'queued_at' => now()->toIso8601String(),
                ];
                $company->signals = $signals;
                $company->save();
                $this->recordRun($company, 'google-places', 'partial');

                return;
            }

            if ($place === null) {
                // 'not_found' / 'http_error' / 'no_api_key' / 'exception'
                // On marque "skipped" avec la raison pour traçabilité — pas de retry mensuel,
                // c'est sémantiquement différent du quota.
                if ($reason !== null && $reason !== 'no_api_key') {
                    $signals = $company->signals ?: [];
                    $signals['google_places_skipped'] = [
                        'reason' => $reason,
                        'at' => now()->toIso8601String(),
                    ];
                    $company->signals = $signals;
                    $company->save();
                }

                return;
            }
            $data = $this->googlePlaces->flatten($place);
            $permis = $this->filtrer($company, [], array_filter([$data['phone']]));
            if ($permis['opposee']) {
                return;
            }
            $data['phone'] = $permis['numeros'][0] ?? null;

            // Backfill UNIQUEMENT les champs vides (on n'écrase pas l'existant)
            $touched = false;
            $trouves = [];
            if (! $company->phone && $data['phone']) {
                $trouves['phone'] = $data['phone'];
            }
            if (! $company->website && $data['website']) {
                // ── C19-001 — SITE JUMEAU NON PORTE (mesure du 2026-08-20) ──
                // `$data['website']` est le champ `places.websiteUri` rendu par
                // l'API Google Places : une valeur fournie par un TIERS, donc de
                // la donnee, exactement au meme titre que le resultat de l'API
                // Brave et que le `href` extrait de Pages Jaunes. Ces deux-la
                // ont ete gardes le meme jour dans `DomainFinderService`
                // (lignes 475 et 526) ; celui-ci ne l'avait pas ete —
                // `grep -n SsrfGuard` sur ce fichier rendait 0 resultat.
                //
                // Ce qu'on empeche, precisement : qu'une adresse interne soit
                // PERSISTEE dans `companies.website`. Le fetch aval la refuse
                // deja (MentionsLegales, passe 3), donc ce n'est pas la lecture
                // de l'infrastructure qu'on ferme ici, c'est sa PROPAGATION :
                // une fois en base, la valeur est affichee dans la fiche,
                // exportee en CSV, et renvoyee au worker Playwright comme
                // `target_url` (etape 4, ligne ~418). Un seul champ empoisonne
                // se propage a toute la chaine, et chaque garde aval devient un
                // point unique de defaillance.
                //
                // On ne refuse QUE ce champ : le telephone, l'adresse et les
                // coordonnees du meme `place` restent ecrits. Un refus qui fait
                // sauter toute l'etape ne serait pas un correctif, ce serait une
                // panne.
                if (SsrfGuard::check((string) $data['website'])['ok']) {
                    $trouves['website'] = $data['website'];
                } else {
                    Log::warning('google-places: websiteUri refuse par la garde SSRF', [
                        'company_id' => $company->id,
                        'website' => $data['website'],
                    ]);
                }
            }
            EcritureSiInchangee::poser($company, $trouves);
            if (! $company->address && $data['address']) {
                $company->address = $data['address'];
                $touched = true;
            }
            if ($company->lat === null && $data['lat'] !== null) {
                $company->lat = $data['lat'];
                $company->lon = $data['lon'];
                $touched = true;
                // Peuple aussi geo_point (PostGIS) comme le fait step8_geocode() —
                // uniquement quand lat/lon viennent d'être posés depuis Google Places.
                DB::statement(
                    'UPDATE companies SET geo_point = ST_SetSRID(ST_MakePoint(?, ?), 4326) WHERE id = ?',
                    [$data['lon'], $data['lat'], $company->id],
                );
            }

            // Stocke le payload complet dans signals.google_places + timestamp d'enrichissement
            // (Sprint H12 : enriched_at sert au skip ré-enrichissement + traçabilité)
            $signals = $company->signals ?: [];
            $signals['google_places'] = [
                'place_id' => $data['google_place_id'],
                'display_name' => $data['display_name'],
                'rating' => $data['rating'],
                'user_rating_count' => $data['user_rating_count'],
                'business_status' => $data['business_status'],
                'primary_type' => $data['primary_type'],
                'types' => $data['types'],
                'opening_hours' => $data['opening_hours'],
                'enriched_at' => now()->toIso8601String(),
            ];
            unset($signals['google_places_pending'], $signals['google_places_skipped']);
            $company->signals = $signals;

            if ($touched || ! empty($signals['google_places'])) {
                $company->save();
            }
            $this->recordRun($company, 'google-places', 'success');
        } catch (\Throwable $e) {
            if (GardeCoordonnees::sansReponse($e)) {
                throw $e;
            }
            WaterfallSentry::capture($company, 'google-places', $e);
            Log::warning('google-places failed', [
                'company_id' => $company->id,
                'error' => $e->getMessage(),
            ]);
            $this->recordRun($company, 'google-places', 'failed');
        }
    }

    /**
     * Sprint H14 + H16 (2026-05-18) — Vérifie si l'entreprise a déjà l'essentiel
     * pour une campagne email : un email exploitable (contact valid|catchall|
     * unknown OU email_generic). Si oui, on n'a pas besoin de Google Places.
     *
     * Politique Will H16 : l'email est ROI. Phone/website/horaires/note Google
     * sont des bonus utiles mais pas critiques pour outreach email →
     * on économise drastiquement le quota Google Places en skippant dès qu'on
     * a au moins un canal de contact email.
     *
     * Conséquence : Google Places n'est appelé QUE pour les entreprises sans
     * email (typiquement celles dont MentionsLégales H10 n'a pas trouvé de
     * mail public sur les 18 URLs scrapées). Ces entreprises bénéficient
     * d'un dernier essai d'enrichissement Google qui peut leur apporter
     * un téléphone vérifié + un site web officiel manqué par Annuaire.
     */
    private function hasEssentialData(Company $company): bool
    {
        if (! empty($company->email_generic)) {
            return true;
        }
        $hasContact = DB::table('contacts')
            ->where('company_id', $company->id)
            ->whereIn('email_status', TriageAutoService::CONTACTABLE_EMAIL_STATUSES)
            ->exists();

        return $hasContact;
    }

    private function step4_dispatch_node_scrapes(Company $company): void
    {
        // PR 0 : sans l'interrupteur, ni Pages Jaunes, ni google-search, ni site.
        if (! $this->sansPayant && ! config('crm.enrichissement.annuaires_actifs', false)) {
            return;
        }
        if (env('MOCK_MODE', true) || env('MOCK_SCRAPERS', true)) {
            return;
        }
        $context = [
            'siren' => $company->siren,
            'denomination' => $company->denomination,
            'naf' => $company->naf,
        ];
        // Sprint H9 — google-maps retiré : remplacé par GooglePlaces API server-side (step3d).
        // Reste pour les workers Node : pages-jaunes (Webshare proxy requis si activé),
        // website scrape, google-search (fallback URL discovery).
        foreach (['pages-jaunes', 'website', 'google-search'] as $src) {
            DispatchScrapeJob::dispatch($company->id, $src, $context, $company->website);
        }
    }

    /**
     * Les personnes dont l'étape 7 peut CHERCHER (et donc écrire) l'adresse.
     *
     * 🔴 Relecture E2 (vérification des e-mails, 2026-09-29). L'étape réécrit
     * `contacts.email`. Avant, elle visait toute personne dont le statut
     * n'était ni `valid` ni `catchall` : une adresse que `crm:emails:verifier`
     * vient de marquer `invalid` aurait été REMPLACÉE — perdue, alors que la
     * vérification promet qu'une adresse invalide reste lisible pour audit.
     * Une adresse EXISTANTE n'est donc plus jamais remplacée :
     *  - si elle a une fiche de vérification (`metadata.email_verification`) ;
     *  - ou si la fiche d'organisation est PROTÉGÉE (organisateurs,
     *    fédérations, GOFAB : des coordonnées importées, que Will a demandé de
     *    ne jamais perdre).
     * Une personne SANS adresse reste cherchée partout, sauf si le champ a été
     * vidé ou saisi à la main (`field_origins`). L'écriture repasse par ici.
     */
    public static function contactsARechercher(int $companyId): Builder
    {
        return DB::table('contacts')
            ->where('company_id', $companyId)
            ->where(function ($q) {
                $q->whereNull('email')->orWhere(function ($q2) {
                    $q2->whereNotIn('email_status', ['valid', 'catchall'])
                        ->whereRaw("NOT jsonb_exists(coalesce(metadata, '{}'::jsonb), 'email_verification')")
                        ->whereRaw(FichesProtegees::conditionSql('contacts.company_id'));
                });
            })
            ->whereRaw("COALESCE(field_origins ->> 'email', '') NOT IN ('" . implode("', '", Taxonomy::FIELD_ORIGINS_PROTEGEES) . "')")
            ->whereNotNull('last_name');
    }

    private function step7_email_finder(Company $company): void
    {
        $domain = $company->website ? parse_url($company->website, PHP_URL_HOST) : null;
        if (! $domain) {
            return;
        }
        $domain = preg_replace('/^www\./', '', (string) $domain);

        $contacts = self::contactsARechercher((int) $company->id)->limit(20)->get();

        $trouves = $lues = [];
        foreach ($contacts as $c) {
            try {
                $results = $this->emailFinder->find(
                    (string) ($c->first_name ?? ''),
                    (string) $c->last_name,
                    (string) $domain,
                );
                if (! empty($results)) {
                    $trouves[(int) $c->id] = $results[0];
                    $lues[(int) $c->id] = $c->email;
                }
            } catch (\Throwable $e) {
                WaterfallSentry::capture($company, 'email-finder', $e);
                Log::warning('email finder failed', ['contact_id' => $c->id, 'error' => $e->getMessage()]);
            }
        }
        $permises = $trouves === [] ? [] : $this->filtrer($company, array_values(array_map(static fn ($r): string => $r->email, $trouves)), [])['adresses'];
        foreach ($trouves as $contactId => $best) {
            if (! in_array($best->email, $permises, true)) {
                continue;
            }
            try {
                // Seulement si la personne est ENCORE à chercher et son adresse inchangée : une saisie a pu arriver pendant l'appel.
                self::contactsARechercher((int) $company->id)->where('id', $contactId)->whereRaw('email IS NOT DISTINCT FROM ?::citext', [$lues[$contactId]])->update([
                    'email' => $best->email,
                    'email_status' => $best->status,
                    'email_score' => $best->score,
                    'email_pattern' => str_replace([$company->id . '@'], '@', $best->email),
                    'last_verified_at' => now(),
                    'updated_at' => now(),
                ]);
            } catch (\Throwable $e) {
                WaterfallSentry::capture($company, 'email-finder', $e);
                Log::warning('email finder failed', ['contact_id' => $contactId, 'error' => $e->getMessage()]);
            }
        }
        $this->recordRun($company, 'email-finder', 'success');
    }

    private function step8_geocode(Company $company): void
    {
        if (! $company->address && ! $company->postcode) {
            return;
        }
        $result = $this->ban->geocode((string) $company->address, $company->postcode);
        if (! $result) {
            $this->step8_lambert_fallback($company);

            return;
        }
        if ($this->sansPayant) {
            $this->step8_geocode_ajout($company, $result);

            return;
        }
        $company->lat = $result->lat;
        $company->lon = $result->lon;
        $company->insee = $result->insee ?? $company->insee;

        // Backfill BAN signals pour AutoClassifier (step10b)
        $signals = $company->signals ?: [];
        $signals['ban'] = [
            'city' => $result->city ?? null,
            'insee_commune' => $result->insee ?? null,
            'postcode' => $result->postcode ?? null,
        ];
        $company->signals = $signals;

        DB::statement(
            'UPDATE companies SET geo_point = ST_SetSRID(ST_MakePoint(?, ?), 4326) WHERE id = ?',
            [$result->lon, $result->lat, $company->id],
        );
        $company->save();
        $this->recordRun($company, 'ban', 'success');
    }

    /** Ajout seulement : lat/lon/insee posés uniquement s'ils sont encore NULL. */
    private function step8_geocode_ajout(Company $company, GeocodeResult $result): void
    {
        if ($company->lat === null && $company->lon === null) {
            $company->lat = $result->lat;
            $company->lon = $result->lon;
            DB::statement(
                'UPDATE companies SET geo_point = ST_SetSRID(ST_MakePoint(?, ?), 4326) WHERE id = ? AND geo_point IS NULL',
                [$result->lon, $result->lat, $company->id],
            );
        }
        if (empty($company->insee) && ! empty($result->insee)) {
            $company->insee = $result->insee;
        }
        $company->save();
        $this->recordRun($company, 'ban', 'success');
    }

    /**
     * Fallback géocodage quand la BAN ne renvoie aucun résultat : on tente de
     * reconstruire lat/lon depuis les coordonnées Lambert-93 INSEE stockées en
     * `companies.metadata` (clés `gps_lambert_x` / `gps_lambert_y`, écrites en
     * ProspectionCollect::extraInseeFields()). PostGIS convertit Lambert-93
     * (SRID 2154) → WGS84 (SRID 4326). Ne casse jamais le waterfall.
     */
    private function step8_lambert_fallback(Company $company): void
    {
        $meta = $company->metadata ?: [];
        $x = $meta['gps_lambert_x'] ?? null;
        $y = $meta['gps_lambert_y'] ?? null;
        if (! is_numeric($x) || ! is_numeric($y)) {
            return;
        }
        if ($this->sansPayant && $company->lat !== null) {
            return;
        }
        try {
            DB::statement(
                'UPDATE companies SET lat = ST_Y(g), lon = ST_X(g), geo_point = g '
                . 'FROM (SELECT ST_Transform(ST_SetSRID(ST_MakePoint(?, ?), 2154), 4326) AS g) t '
                . 'WHERE companies.id = ?' . ($this->sansPayant ? ' AND companies.lat IS NULL' : ''),
                [(float) $x, (float) $y, $company->id],
            );
            $company->refresh();
            $this->recordRun($company, 'lambert-fallback', 'success');
        } catch (\Throwable $e) {
            Log::warning('lambert-fallback failed', [
                'company_id' => $company->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function step9_france_travail(Company $company): void
    {
        $this->recordRun($company, 'france-travail', 'success');
    }

    private function step10_classify(Company $company): void
    {
        try {
            $req = new LLMRequestData(
                useCaseSlug: 'classify_company_axion',
                variables: [
                    'denomination' => $company->denomination,
                    'naf' => $company->naf,
                    'effectif_range' => $company->effectif_range,
                    'ext_website_text' => '',
                ],
            );
            $resp = $this->llm->complete($req);
            $decoded = $resp->asJson();
            if ($decoded) {
                $company->priority = $decoded['priority'] ?? $company->priority;
                $signals = $company->signals ?: [];
                $signals['llm_classification'] = $decoded;
                $company->signals = $signals;
                $company->save();
            }
            $this->recordRun($company, 'llm-classify', 'success');
        } catch (\Throwable $e) {
            WaterfallSentry::capture($company, 'llm-classify', $e);
            Log::warning('llm classify failed', ['company_id' => $company->id, 'error' => $e->getMessage()]);
            $this->recordRun($company, 'llm-classify', 'failed');
        }
    }

    private function step10b_auto_classify(Company $company): void
    {
        try {
            $changed = $this->autoClassifier->classify($company);
            $this->recordRun($company, 'auto-classify', $changed ? 'success' : 'partial');
        } catch (\Throwable $e) {
            WaterfallSentry::capture($company, 'auto-classify', $e);
            Log::warning('auto-classify failed', ['company_id' => $company->id, 'error' => $e->getMessage()]);
            $this->recordRun($company, 'auto-classify', 'failed');
        }
    }

    private function step10c_auto_tag(Company $company): void
    {
        try {
            $delta = $this->autoTagger->syncTags($company, $this->sansPayant);
            Log::debug('auto-tag delta', ['company_id' => $company->id, 'delta' => $delta]);
            $this->recordRun($company, 'auto-tag', 'success');
        } catch (\Throwable $e) {
            WaterfallSentry::capture($company, 'auto-tag', $e);
            Log::warning('auto-tag failed', ['company_id' => $company->id, 'error' => $e->getMessage()]);
            $this->recordRun($company, 'auto-tag', 'failed');
        }
    }

    private function step11_triage_auto(Company $company): void
    {
        try {
            $result = $this->triage->triage($company);
            Log::debug('triage result', ['company_id' => $company->id, 'result' => $result]);
            $this->recordRun($company, 'triage-auto', 'success');
        } catch (\Throwable $e) {
            WaterfallSentry::capture($company, 'triage-auto', $e);
            Log::warning('triage failed', ['company_id' => $company->id, 'error' => $e->getMessage()]);
            $this->recordRun($company, 'triage-auto', 'failed');
        }
    }

    /**
     * Recalcule TOUJOURS le quality_score après le triage final — indépendant
     * de l'étape LLM (step10) qui peut throw (pas de crédit/timeout) et dont le
     * catch avalait auparavant le recompute → score bloqué à 0 → badge
     * « basique » même pour une fiche parfaite. Recalculé ici, APRÈS que le
     * statut/contacts finaux soient posés, il reflète l'état réel de la fiche.
     * Ne casse JAMAIS le waterfall.
     */
    private function step11b_recompute_quality(Company $company): void
    {
        try {
            DB::statement('SELECT recompute_company_quality_score(?)', [$company->id]);
        } catch (\Throwable $e) {
            Log::warning('recompute quality score failed', [
                'company_id' => $company->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function step12_auto_segment(Company $company): void
    {
        // Skip si company archivée (pas de point d'ajouter aux audiences)
        if ($company->prospection_status === 'archived_no_email') {
            return;
        }
        try {
            $audienceIds = $this->audienceBuilder->evaluateForCompany($company);
            foreach ($audienceIds as $audienceId) {
                // Sprint H8 — élargi contactable (valid|catchall|unknown).
                // Récupère contacts contactables + insère 1 row par contact
                // (ou company-only si aucun mais email_generic présent).
                $contactIds = DB::table('contacts')
                    ->where('company_id', $company->id)
                    ->whereIn('email_status', TriageAutoService::CONTACTABLE_EMAIL_STATUSES)
                    // Défense en profondeur : jamais un journaliste (`GardePresse`).
                    ->whereRaw(GardePresse::conditionContactsSql('contacts'))
                    ->pluck('id')
                    ->all();

                if (empty($contactIds)) {
                    AudienceMember::firstOrCreate([
                        'audience_id' => $audienceId,
                        'company_id' => $company->id,
                        'contact_id' => null,
                    ], [
                        'workspace_id' => $company->workspace_id,
                        'added_at' => now(),
                    ]);
                } else {
                    foreach ($contactIds as $contactId) {
                        AudienceMember::firstOrCreate([
                            'audience_id' => $audienceId,
                            'company_id' => $company->id,
                            'contact_id' => $contactId,
                        ], [
                            'workspace_id' => $company->workspace_id,
                            'added_at' => now(),
                        ]);
                    }
                }
                // Update member_count (approx — refresh complet via cron daily)
                DB::table('email_audiences')
                    ->where('id', $audienceId)
                    ->update([
                        'member_count' => DB::raw('(SELECT COUNT(*) FROM audience_members WHERE audience_id = email_audiences.id)'),
                        'updated_at' => now(),
                    ]);
            }
            $this->recordRun($company, 'auto-segment', 'success');
        } catch (\Throwable $e) {
            WaterfallSentry::capture($company, 'auto-segment', $e);
            Log::warning('auto-segment failed', ['company_id' => $company->id, 'error' => $e->getMessage()]);
            $this->recordRun($company, 'auto-segment', 'failed');
        }
    }

    /** Exécute une étape en isolant ses erreurs — ne casse JAMAIS le waterfall. */
    private function safe(callable $fn, string $step, Company $company): void
    {
        try {
            $fn();
        } catch (\Throwable $e) {
            if (GardeCoordonnees::sansReponse($e)) {
                throw $e;
            }
            Log::warning("{$step} failed (skipped)", [
                'company_id' => $company->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function recordRun(Company $company, string $source, string $status): void
    {
        try {
            DB::table('scraper_runs')->insert([
                'workspace_id' => $company->workspace_id,
                'company_id' => $company->id,
                'source' => $source,
                'status' => $status,
                'started_at' => now(),
                'finished_at' => now(),
                'dedup_key' => $this->dedup->buildDedupKey($source, ['siren' => $company->siren, 't' => time()]),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('scraper_runs insert failed', ['source' => $source, 'error' => $e->getMessage()]);
        }
    }
}
