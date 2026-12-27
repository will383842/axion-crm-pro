<?php

namespace App\Services\Dedup;

use App\Crm\Joignabilite\RecalculCible;
use App\Crm\Opposition\EcartTelephone;
use App\Crm\Opposition\PersonneDuRefus;
use App\Crm\Rgpd\MiseAEcart;
use App\Crm\Telephone\NumerosDuChamp;
use App\Models\Company;
use App\Models\Contact;
use App\Models\ScraperRun;
use App\Support\ListeSuppression;
use Illuminate\Support\Facades\DB;

/**
 * Anti-doublon strict 6 niveaux — cf. spec/12_coverage_matrix_deduplication.md.
 *
 * 1. Entreprise par SIREN (unique composite workspace_id, siren) — DB constraint
 * 2. Contact par hash normalisé prenom+nom+company_id — DB constraint (normalized_hash GENERATED)
 * 3. Scraping jobs par TTL configurable par source (`scraper_runs.dedup_key`)
 * 4. Coverage cells cooldown 24h (`coverage_zones.cooldown_until`)
 * 5. Validation email TTL 30j (`email_validations.expires_at`)
 * 6. Opt-out cross-workspace (`opt_out` global)
 *
 * Performance cible : p95 < 50 ms sur 10M scraper_runs (POC #5 validé 35.94 ms).
 */
class DeduplicationService
{
    /**
     * Les DEUX univers d'opposition, dans l'ordre où `opt_out.scope` les
     * autorise — mesure : `\d opt_out` →
     * `CHECK (scope = ANY (ARRAY['business'::text, 'vivier'::text]))`.
     *
     * Un effacement demandé par une personne ne connaît pas nos univers : il
     * doit fermer les deux portes. C'est le constat B15-001 (S0) de l'audit 360.
     *
     * @var list<string>
     */
    public const UNIVERS_OPPOSITION = ['business', 'vivier'];

    /** TTL revalidation par source (en jours). */
    public const SOURCE_TTL_DAYS = [
        'insee' => 90,
        'annuaire-entreprises' => 30,
        'bodacc' => 30,
        'google-maps' => 60,
        'pages-jaunes' => 90,
        'website' => 60,
        'google-search' => 30,
        'direction-finder' => 90,
        'france-travail' => 7,
        'mesri' => 365,
        'crunchbase' => 90,
        'infogreffe' => 180,
        'societe-com' => 180,
        'social-light' => 90,
    ];

    /** Niveau 1 : entreprise existe-t-elle déjà dans le workspace ? */
    public function findCompanyBySiren(string $workspaceId, string $siren): ?Company
    {
        return Company::query()
            ->where('workspace_id', $workspaceId)
            ->where('siren', $siren)
            ->first();
    }

    /** Niveau 2 : contact existe-t-il déjà ? (hash dedup GENERATED côté DB) */
    public function findContactByNormalizedHash(string $workspaceId, int $companyId, ?string $firstName, string $lastName): ?Contact
    {
        // normalized_hash GENERATED côté Postgres = encode(digest(normalize_name(first || '_' || last) || '_' || company_id, 'sha256'), 'hex')
        $hash = $this->computeContactHash($firstName, $lastName, $companyId);

        return Contact::query()
            ->where('workspace_id', $workspaceId)
            ->where('normalized_hash', $hash)
            ->first();
    }

    public function computeContactHash(?string $firstName, string $lastName, int $companyId): string
    {
        // Doit matcher exactement la GENERATED COLUMN côté Postgres (migration 000003).
        // On utilise une approximation côté PHP — la source de vérité reste la DB.
        $normFirst = $this->normalize($firstName ?? '');
        $normLast = $this->normalize($lastName);

        return hash('sha256', "{$normFirst}_{$normLast}_{$companyId}");
    }

    /** Niveau 3 : un scraping de cette source pour ce target est-il encore "frais" ? */
    public function isScrapeFresh(string $workspaceId, string $source, string $dedupKey): bool
    {
        $ttlDays = $this->ttlDays($source);
        $cutoff = now()->subDays($ttlDays);

        return ScraperRun::query()
            ->where('workspace_id', $workspaceId)
            ->where('source', $source)
            ->where('dedup_key', $dedupKey)
            ->where('status', 'success')
            ->where('finished_at', '>', $cutoff)
            ->exists();
    }

    /** Build dedup_key canonique pour un job (source-specific). */
    public function buildDedupKey(string $source, array $context): string
    {
        $canonical = match ($source) {
            'insee', 'annuaire-entreprises', 'bodacc', 'societe-com', 'infogreffe', 'france-travail', 'crunchbase' => $source . ':siren:' . ($context['siren'] ?? ''),
            'google-maps' => $source . ':query:' . md5(($context['query'] ?? '') . '|' . ($context['lat'] ?? '') . ',' . ($context['lon'] ?? '')),
            'pages-jaunes', 'website' => $source . ':url:' . md5((string) ($context['url'] ?? '')),
            'google-search', 'direction-finder' => $source . ':query:' . md5((string) ($context['query'] ?? '')),
            default => $source . ':' . md5(json_encode($context)),
        };

        return substr($canonical, 0, 255);
    }

    /**
     * TTL d'une source : le REGISTRE (`scraping_sources`, lot L3) fait foi —
     * modifiable sans redéploiement ; la constante n'est plus qu'un repli pour
     * les sources pas encore enregistrées (et les suites de tests sans seed).
     */
    public function ttlDays(string $source): int
    {
        try {
            // Pas de cache process : un Horizon vit des heures, un TTL changé
            // au registre doit mordre au prochain job, pas au prochain deploy.
            $ttl = DB::table('scraping_sources')->where('slug', $source)->value('ttl_days');
        } catch (\Throwable) {
            // Table absente (migration pas encore passée) : repli code.
            $ttl = null;
        }

        return (int) ($ttl ?? self::SOURCE_TTL_DAYS[$source] ?? 30);
    }

    /** Niveau 4 : zone (department × naf × size) est-elle en cooldown ? */
    public function isZoneInCooldown(string $workspaceId, string $department, ?string $naf, ?string $size): bool
    {
        return DB::table('coverage_zones')
            ->where('workspace_id', $workspaceId)
            ->where('department', $department)
            ->when($naf !== null, fn ($q) => $q->where('naf', $naf))
            ->when($size !== null, fn ($q) => $q->where('size_category', $size))
            ->where('cooldown_until', '>', now())
            ->exists();
    }

    public function markZoneAttempted(string $workspaceId, string $department, ?string $naf, ?string $size, int $cooldownHours = 24): void
    {
        DB::table('coverage_zones')->updateOrInsert(
            ['workspace_id' => $workspaceId, 'department' => $department, 'naf' => $naf, 'size_category' => $size],
            [
                'attempted_at' => now(),
                'cooldown_until' => now()->addHours($cooldownHours),
                'metadata' => '{}',
                'created_at' => now(),
            ],
        );
    }

    /** Niveau 5 : email validé récemment ? (cache 30j) */
    public function getEmailValidationCache(string $email): ?object
    {
        return DB::table('email_validations')
            ->where('email', strtolower(trim($email)))
            ->where('expires_at', '>', now())
            ->first();
    }

    public function setEmailValidationCache(string $email, string $status, int $score, ?string $mxHost, bool $catchall, bool $disposable, bool $role): void
    {
        DB::table('email_validations')->updateOrInsert(
            ['email' => strtolower(trim($email))],
            [
                'status' => $status,
                'score' => $score,
                'mx_host' => $mxHost,
                'is_catchall' => $catchall,
                'is_disposable' => $disposable,
                'is_role' => $role,
                'checked_at' => now(),
                'expires_at' => now()->addDays(30),
            ],
        );
    }

    /**
     * Niveau 6 : opt-out cross-workspace (RGPD).
     *
     * 🔴 INTERROGE LES DEUX FORMES, ET C'EST INDISPENSABLE.
     *
     * `opt_out` porte deux écritures de nature différente :
     *   · l'email EN CLAIR, pour une opposition ordinaire ;
     *   · l'`email_hash` SEUL, pour une opposition née d'un EFFACEMENT — c'est
     *     tout l'intérêt : opposer sans conserver l'adresse
     *     (`SiteGdprService::optOut()` écrit délibérément `'email' => null`).
     *
     * Cette méthode ne regardait que la colonne en clair. **Toute opposition
     * née du site était donc invisible** ici — et `isOptedOut()` est consultée
     * en amont de l'enrichissement (`EmailFinderService::find()`) et de la
     * décision de scraper (`shouldRunScrape()`). Constaté le 2026-08-16.
     *
     * 🔴 DEPUIS LE 2026-08-18 : L'EMPREINTE SEULE, ET CALCULÉE PAR LE SSOT.
     *
     * Deux changements, et le second n'est pas cosmétique :
     *
     *  1. la colonne en clair n'est plus interrogée — elle disparaît au temps 2
     *     (cf. migration `2026_08_18_000001`), et toute ligne porte désormais
     *     son empreinte, garantie par une contrainte de table ;
     *  2. l'empreinte est celle de `ListeSuppression::empreinte()`, c'est-à-dire
     *     `mb_strtolower`, **et non `strtolower`** comme ici jusqu'à ce jour.
     *     Les oppositions nées du site sont écrites avec
     *     `SiteSyncEvent::emailHash()`, qui emploie `mb_strtolower` : sur une
     *     adresse portant une majuscule accentuée, les deux empreintes
     *     différaient, et cette garde ne voyait PAS l'opposition. Le repli sur
     *     la colonne en clair ne rattrapait rien — `citext` se compare lui
     *     aussi par `lower()`. Resserrer la garde sans aligner la normalisation
     *     l'aurait rendue plus aveugle, pas moins.
     */
    public function isOptedOut(?string $email = null, ?string $phone = null): bool
    {
        if (! $email && ! $phone) {
            return false;
        }

        // On calcule l'empreinte ICI plutôt que dans la fermeture : à
        // l'intérieur d'un `when()`, l'analyse statique ne sait pas que
        // `$email` est non-nul.
        $empreinte = $email !== null ? ListeSuppression::empreinte($email) : null;

        // Même comparaison que l'ingestion : les CHIFFRES de la colonne contre
        // toutes les écritures du numéro (« 06… » = « +33 6… »).
        $variantes = $phone !== null ? ListeSuppression::variantesTelephone($phone) : [];

        return DB::table('opt_out')
            ->when($empreinte !== null, fn ($q) => $q->orWhere('email_hash', $empreinte))
            ->when($variantes !== [], fn ($q) => $q->orWhereRaw(
                "regexp_replace(phone, '[^0-9]', '', 'g') IN (" . implode(', ', array_fill(0, count($variantes), '?')) . ')',
                $variantes,
            ))
            ->exists();
    }

    /**
     * 🔴 ÉCRIT L'EMPREINTE, PAS SEULEMENT L'ADRESSE.
     *
     * Sans `email_hash`, la garde anti-réinsertion du funnel de collecte
     * (`ScrapedRecordIngestService`, qui interroge UNIQUEMENT `email_hash`) ne
     * voyait pas les oppositions écrites ici — c'est-à-dire **toutes celles
     * nées d'un effacement depuis la console** (`GdprErasureService`).
     *
     * Conséquence mesurée le 2026-08-16 : une personne effacée était
     * RÉ-INSÉRÉE au prochain re-scrape. Le commentaire de la garde promettait
     * que « le hash survit à l'effacement » ; l'écriture ne produisait pas ce
     * hash. La promesse et le code se contredisaient depuis l'origine.
     *
     * 🔴 ET ELLE ÉCRIT LES **DEUX** UNIVERS (2026-08-20, audit 360 B15-001, S0).
     *
     * `scope` était laissé au DEFAULT SQL. Mesure sur `axion_crm_test_lot1` :
     * `\d opt_out` → `scope | text | not null | 'business'::text`. Une
     * opposition née d'un effacement CONSOLE n'existait donc QUE dans l'univers
     * business.
     *
     * Or la garde du VIVIER interroge l'autre :
     * `SiteSyncIngestService::hasOpposed()` filtre `where('scope', 'vivier')`
     * pour une `application_submitted` (classée `vivier` par
     * `SiteSyncClassifier::universe()`). Les deux ne se rencontraient jamais —
     * **la personne effacée revenait au vivier à la candidature suivante**,
     * avec nom, prénom, adresse et téléphone. Reproduit en test avant
     * correctif : le funnel répondait `created` là où il doit répondre
     * `opted_out` (`EffacementConsoleAntiReinsertionTest`).
     *
     * Le voisin le faisait DÉJÀ bien (patron A-011, le défaut caractéristique
     * de ce dépôt) : `SiteGdprService::erase()` appelle `optOut(…, 'business')`
     * ET `optOut(…, 'vivier')` quand la portée vaut `both`. Le correctif
     * existait à côté et n'avait pas été porté ici.
     *
     * Pourquoi « les deux » est le défaut correct, et non une sur-correction :
     * l'unique appelant de production est `GdprErasureService::erase()`, un
     * effacement TOTAL — il supprime contacts, candidats, journalistes,
     * praticiens et médias sans distinction d'univers. Son propre en-tête
     * l'annonçait déjà (« un opt-out cross-workspace est créé pour bloquer
     * toute future collecte ») ; le code ne tenait pas cette promesse. Un
     * appelant qui ne voudrait qu'un univers le nomme explicitement.
     *
     * L'écriture est IDEMPOTENTE par `(scope, empreinte)` — comme celle du
     * voisin. Une demande d'effacement se rejoue (reprise de file, double clic
     * dans la console) et `opt_out` ne porte AUCUNE contrainte d'unicité pour
     * l'en empêcher : mesure `\d opt_out`, seul `opt_out_pkey` est unique,
     * `idx_opt_out_scope_email_hash` est un simple btree.
     *
     * 🔴 ET ELLE N'ÉCRIT PLUS L'ADRESSE EN CLAIR (2026-08-17, E2E n°2).
     *
     * Son unique appelant en production est `GdprErasureService` : les lignes
     * nées ici sont donc celles de personnes qui ont demandé leur EFFACEMENT.
     * Garder leur adresse en clair dans la table qui enregistre leur
     * opposition, c'est conserver précisément ce qu'on vient de leur promettre
     * d'effacer — et le hachage à côté ne protégeait alors plus rien.
     *
     * Le voisin le faisait déjà bien : `SiteGdprService::optOut()` écrit
     * `'email' => null` avec ce commentaire — « le hash suffit à
     * l'anti-réinsertion, c'est tout l'intérêt ». Deux chemins d'effacement,
     * deux comportements opposés ; celui-ci s'aligne sur l'autre.
     *
     * Sans effet sur la garde : `isOptedOut()` interroge `email` **OU**
     * `email_hash`. Les nouvelles lignes sont trouvées par l'empreinte, les
     * anciennes (antérieures à `email_hash`) restent trouvées par l'adresse.
     *
     * ⚠️ `phone` reste en clair : il n'existe pas de colonne d'empreinte pour
     * lui, et `isOptedOut()` le compare directement. Le corriger demande une
     * migration — consigné, non traité ici.
     *
     * @param  list<string>  $scopes  Univers d'opposition. Les DEUX par défaut :
     *                                un effacement console est total.
     * @param  bool  $marquer  faux : l'appelant marque lui-même les fiches de la personne, une seule fois pour tous ses numéros
     */
    public function addOptOut(
        ?string $email,
        ?string $phone,
        string $source,
        ?string $reason = null,
        array $scopes = self::UNIVERS_OPPOSITION,
        bool $marquer = true,
    ): void {
        // `ListeSuppression::empreinte()` et non `hash('sha256', strtolower(…))` :
        // le SSOT emploie `mb_strtolower`, comme `SiteSyncEvent::emailHash()`
        // côté site. Deux normalisations pour une même adresse, ce sont deux
        // empreintes — donc une opposition écrite ici que la garde du site ne
        // heurterait jamais, et réciproquement.
        $empreinte = $email !== null && trim($email) !== '' ? ListeSuppression::empreinte($email) : null;
        $this->addOptOutParEmpreinte($empreinte, $phone, $source, $reason, $scopes, PersonneDuRefus::parAdresse($email), $marquer);
        RecalculCible::adresses([(string) $email]);
    }

    /**
     * Variante par EMPREINTE, pour qui ne détient plus l'adresse en clair (lien de
     * désinscription). Même écriture, même idempotence ; `null` = rien à opposer.
     *
     * @param  list<string>  $scopes
     */
    public function addOptOutParEmpreinte(
        ?string $empreinte,
        ?string $phone,
        string $source,
        ?string $reason = null,
        array $scopes = self::UNIVERS_OPPOSITION,
        ?PersonneDuRefus $personne = null,
        bool $marquer = true,
    ): void {
        if ($empreinte !== null && preg_match('/^[0-9a-f]{64}$/', $empreinte) !== 1) {
            throw new \InvalidArgumentException('Empreinte invalide : 64 caractères hexadécimaux minuscules attendus.');
        }
        // Un champ peut porter plusieurs numéros : séparés AVANT d'ôter espaces et tirets, qui les colleraient.
        $telephones = $phone ? array_map(static fn (string $n): string => (string) preg_replace('/[\s.-]/', '', $n), NumerosDuChamp::separes($phone)) : [];
        $telephone = $telephones[0] ?? null;

        if ($empreinte === null && $telephone === null) {
            // Rien à opposer : une ligne sans empreinte ni téléphone ne
            // heurterait jamais personne et polluerait la table.
            return;
        }

        $dejaRefusee = false; // en `business`, avant ce geste
        foreach ($scopes as $scope) {
            // Idempotence par (univers, identifiant) — l'écriture du voisin
            // (`SiteGdprService::optOut`) fait exactement ce contrôle, faute de
            // contrainte d'unicité en base.
            $inscrit = static fn (string $colonne, string $valeur): bool => DB::table('opt_out')->where('scope', $scope)->where($colonne, $valeur)->exists();
            $lignes = [];
            if ($empreinte !== null && ! $inscrit('email_hash', $empreinte)) {
                $lignes[] = [$empreinte, $telephone];
            } elseif ($empreinte !== null && $scope === 'business') {
                $dejaRefusee = true;
            }
            // Un numéro n'est jamais perdu parce que l'adresse était déjà opposée, ni parce qu'il est le second du champ.
            foreach ($lignes === [] ? $telephones : array_slice($telephones, 1) as $numero) {
                if (! $inscrit('phone', $numero)) {
                    $lignes[] = [null, $numero];
                }
            }

            foreach ($lignes as [$hash, $numero]) {
                DB::table('opt_out')->insert([
                    'email' => null,
                    'email_hash' => $hash,
                    'phone' => $numero,
                    'scope' => $scope,
                    'source' => $source,
                    'reason' => $reason,
                    'created_at' => now(),
                ]);
            }
        }
        // Art. 21 alors que l'adresse était déjà là : si c'est un effacement qui l'y a mise, rien ici ne dirait le refus. Sinon, la ligne neuve suffit : aucune lecture.
        if ($dejaRefusee && $reason === 'gdpr_art21') {
            MiseAEcart::retenirOppositionPartout((string) $empreinte);
        }
        if ($marquer && $telephones !== []) { // un refus d'e-mail seul n'est pas un refus d'appel
            EcartTelephone::marquerPorteurs($telephones, null, $personne ?? PersonneDuRefus::parEmpreinte($empreinte));
        }
    }

    /**
     * Décide si un job de scraping doit être créé / skippé pour respecter les 6 niveaux.
     *
     * @return array{should_run: bool, reason: ?string}
     */
    public function shouldRunScrape(string $workspaceId, string $source, array $context): array
    {
        $dedupKey = $this->buildDedupKey($source, $context);

        if ($this->isScrapeFresh($workspaceId, $source, $dedupKey)) {
            return ['should_run' => false, 'reason' => "fresh_within_ttl_{$source}"];
        }
        if (isset($context['email']) && $this->isOptedOut($context['email'])) {
            return ['should_run' => false, 'reason' => 'subject_opted_out'];
        }
        if (isset($context['department'])
            && $this->isZoneInCooldown(
                $workspaceId,
                (string) $context['department'],
                $context['naf'] ?? null,
                $context['size_category'] ?? null,
            )) {
            return ['should_run' => false, 'reason' => 'zone_in_cooldown'];
        }

        return ['should_run' => true, 'reason' => null];
    }

    private function normalize(string $input): string
    {
        $input = mb_strtolower($input);
        $input = preg_replace('/\s+/u', ' ', $input);
        // Approximation unaccent côté PHP (la vraie référence reste Postgres unaccent extension).
        $input = preg_replace('/\\b(de|du|la|le|les|d|l)\\b\\s+/iu', '', $input);

        return trim((string) $input);
    }
}
