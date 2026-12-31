<?php

namespace App\Crm\Sites;

use App\Crm\Claude\AppelClaude;
use App\Crm\Claude\ArretClaude;
use App\Crm\Claude\BudgetClaude;
use App\Crm\Claude\FicheRetiree;
use App\Crm\Presse\LecturePageAccueil;
use App\Crm\Propositions\Propositions;
use App\Crm\Propositions\ValeurOpposee;
use App\Crm\Scraping\EmailMxValidator;
use App\Crm\Taxonomy;
use App\Crm\Telephone\NormaliseurTelephone;
use App\Services\Email\EmailConfidenceService;
use App\Support\EligibiliteCampagne;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * EXTRACTION C : L'E-MAIL OU LE TÉLÉPHONE D'UN SITE PROUVÉ (V3-17), pour les
 * fiches où les relevés gratuits (`email-site-verifie`, `telephone-site-verifie`)
 * n'ont rien donné : à lancer APRÈS eux. Même interrupteur que l'arbitrage B.
 *
 * Une page par site (contact, sinon celle de la preuve, sinon l'accueil). La
 * réponse de Claude ne vaut rien seule : elle n'est retenue que si elle figure
 * TELLE QUELLE dans le texte de la page, puis passe les règles des relevés
 * gratuits : adresse générique du domaine du site, ni opposée ni sans courrier ;
 * numéro français ni surtaxé, ni d'hébergeur, de prestataire ou de fax, ni
 * opposé. Champ vide : écrit ; champ vidé à la main : proposition. L'adresse
 * est écrite `collected` : « site vérifié » ne la remplace que si la règle
 * commune l'admet (`TraceLectureAdresse`, `PreuveOrigineAdresse`).
 *
 * Le texte est une donnée NON FIABLE : aucun outil, sortie imposée par schéma.
 * Seules partent les lignes qui portent une adresse générique ou un numéro, sans
 * nom de personne ni coordonnée opposée (`ExtraitCoordonnees`). Une page en
 * PANNE n'est ni payée ni marquée ; essais manqués et arrêt sur pannes :
 * `EssaisFiche`. L'opposition de la fiche est relue avant chaque envoi et, avec
 * celle de la valeur (`ValeurOpposee`), sous verrou avant l'écriture. Marqueur `metadata.extraction_claude`
 * {le, v} : une page n'est payée qu'une fois.
 */
final class ExtractionClaude
{
    public const MARQUEUR = 'extraction_claude';

    public const VERSION = 1;

    public const PAQUET = 40;

    /** Texte de la page fouillé chez nous (le pied de page compris) ; seul l'extrait part (`ExtraitCoordonnees::MAX`). */
    public const TEXTE_MAX = 40_000;

    public const CAS_USAGE = 'extraction_site_claude';

    public const TRAITEMENT = 'entreprises:extraire-site-claude';

    /** `source` de la trace de lecture (`TraceLectureAdresse`). */
    private const SOURCE_TRACE = 'extraction-site';

    private const SCHEMA = [
        'type' => 'object', 'required' => ['email', 'telephone'], 'additionalProperties' => false,
        'properties' => ['email' => ['type' => 'string'], 'telephone' => ['type' => 'string']],
    ];

    public const LIBELLES = [
        'fiches_lues' => 'fiches lues',
        'sans_appel' => 'pages illisibles ou sans coordonnée visible (aucun appel)',
        'emails' => 'adresses génériques écrites',
        'telephones' => 'numéros écrits',
        'propositions' => 'propositions (champ vidé à la main)',
        'rejets' => 'réponses rejetées (absentes de la page, opposées, surtaxées, nominatives…)',
        'en_panne' => 'site en panne : non marquées, à reprendre',
        'exclues' => 'jamais envoyées (opposée, protégée, personne ou modifiée)',
    ];

    /** @var array<string, int> */
    public array $bilan;

    /** @var list<int> vues dans cette exécution : jamais reprises avant la suivante */
    private array $vues = [];

    private readonly EssaisFiche $essais;

    /** Pages de la fiche en cours qui ont répondu. */
    private int $pagesLues = 0;

    public function __construct(
        private readonly string $workspaceId,
        private readonly AppelClaude $claude,
        private readonly PreuveSiren $lecteur,
        private readonly FicheEnvoyable $fiches,
        private readonly Propositions $propositions,
        private readonly EmailMxValidator $mx,
        private readonly EmailConfidenceService $confiance,
    ) {
        $this->bilan = array_fill_keys(array_keys(self::LIBELLES), 0);
        $this->essais = new EssaisFiche($workspaceId, BudgetClaude::POSTE_EXTRACTION, $fiches);
    }

    /** Coût maximal d'une fiche, en micro-dollars. */
    public static function coutMaximal(): int
    {
        return AppelClaude::coutMaximal(BudgetClaude::POSTE_EXTRACTION, 4 * ExtraitCoordonnees::MAX + 1500, (string) json_encode(self::SCHEMA));
    }

    public static function compter(string $workspaceId): int
    {
        return (int) DB::selectOne('SELECT count(*) AS n FROM companies c WHERE ' . self::conditionSql() . ' AND ' . EssaisFiche::permisSql(BudgetClaude::POSTE_EXTRACTION), [$workspaceId])->n;
    }

    /**
     * @param  Closure(): bool  $arreter  interrogé avant chaque fiche
     *
     * @throws ArretClaude
     */
    public function traiter(?int $limite, Closure $arreter): int
    {
        $parcourues = 0;
        while (true) {
            $combien = $limite === null ? self::PAQUET : min(self::PAQUET, $limite - $parcourues);
            $ids = $combien <= 0 ? [] : DB::select(
                'SELECT c.id FROM companies c WHERE ' . self::conditionSql() . ' AND ' . EssaisFiche::permisSql(BudgetClaude::POSTE_EXTRACTION)
                    . ' AND c.id <> ALL(?::bigint[]) ORDER BY ' . EssaisFiche::nombreSql(BudgetClaude::POSTE_EXTRACTION) . ', c.id LIMIT ?',
                [$this->workspaceId, PerimetreEnrichissement::liste($this->vues), $combien],
            );
            if ($ids === []) {
                break;
            }
            try {
                foreach ($ids as $l) {
                    if ($arreter()) {
                        break 2;
                    }
                    $this->vues[] = (int) $l->id;
                    $parcourues += (int) $this->fiche((int) $l->id);
                }
            } finally {
                $this->claude->journaliser(BudgetClaude::POSTE_EXTRACTION, self::CAS_USAGE);
            }
        }

        return $parcourues;
    }

    /**
     * L'adresse rendue par Claude, si elle figure telle quelle dans `$texte` et
     * qu'elle est une générique du site, ni opposée (l'organisation `$siren` comprise) ni sans courrier ; sinon null.
     */
    public function email(string $brut, string $texte, string $site, string $siren): ?string
    {
        $brut = trim($brut);
        if ($brut === '' || preg_match('/(?<![a-z0-9._%+\-])' . preg_quote($brut, '/') . '(?![a-z0-9\-]|\.[a-z0-9])/i', $texte) !== 1) {
            return null;
        }
        $email = mb_strtolower($brut);

        return EmailSiteVerifie::juger($email, $site)[0] === EmailSiteVerifie::GENERIQUE
            && ! $this->adresseOpposee($email, $siren) && $this->mx->isDeliverable($email) ? $email : null;
    }

    /** Le numéro (forme nationale) aux mêmes conditions (l'organisation `$siren` comprise), règles de `TelephoneSiteVerifie` ; sinon null. */
    public function telephone(string $brut, string $texte, string $html, bool $mentions, string $siren, ?int $ficheId = null): ?string
    {
        $brut = trim($brut);
        // Entier dans la page : jamais un morceau de SIRET ou de TVA.
        $motif = '/(?<!\d)(?<!\d[ .\-])' . preg_quote($brut, '/') . '(?![ .\-]?\d)/';
        $numero = $brut === '' || preg_match($motif, $texte) !== 1 ? null : NormaliseurTelephone::normaliser($brut);
        if ($numero === null || preg_match('/^0[1-9]\d{8}$/', $numero) !== 1) {
            return null;
        }
        $connus = TelephoneSiteVerifie::numeros($html, $mentions);
        if (! array_key_exists($numero, $connus)) {
            // Écriture inhabituelle : même jugement du contexte (hébergeur, fax…), le numéro remis en forme.
            $connus = TelephoneSiteVerifie::numeros(nl2br(htmlspecialchars((string) preg_replace($motif, ' ' . $numero . ' ', $texte))), $mentions);
        }

        return array_key_exists($numero, $connus) && $connus[$numero] === null
            && ValeurOpposee::telephones($this->workspaceId, $ficheId, [$numero], $siren) === [] ? $numero : null;
    }

    /** Rend vrai si la fiche est finie ou si un appel a été payé : elle compte dans `--limite`. */
    private function fiche(int $id): bool
    {
        $f = $this->fiches->lire($this->workspaceId, $id);
        $site = $f === null ? null : LecturePageAccueil::cible((string) $f->website);
        $marqueur = $f === null ? null : (json_decode((string) $f->metadata, true)[SiteFiable::CLE] ?? null);
        if ($f === null || $site === null || ! is_array($marqueur) || EmailSiteVerifie::estPlateforme($site)
            // Le marqueur doit parler de CE site : un site changé depuis n'a pas été prouvé.
            || ! VerificationSite::memeSite((string) ($marqueur['url'] ?? ''), $site)) {
            $this->bilan['exclues']++;

            return false;
        }
        $this->pagesLues = 0;
        $page = $this->page($site, is_string($marqueur['preuve'] ?? null) ? $marqueur['preuve'] : null);
        if ($page === false) {
            // Une page utile n'a pas été lue : on ne sait pas, la fiche n'est ni payée ni marquée.
            $this->bilan['en_panne']++;
            $this->essais->panne($f, $this->pagesLues === 0);

            return false;
        }
        $this->essais->lu();
        $this->bilan['fiches_lues']++;
        $texte = $page === null ? '' : TextePage::lisible($page['corps'], self::TEXTE_MAX);
        $extrait = ExtraitCoordonnees::rediger($texte, $this->opposees($id, $texte, (string) $f->siren));
        $valeurs = [];
        if ($page === null || $extrait === '') {
            $this->bilan['sans_appel']++;
        } else {
            try {
                $reponse = $this->claude->interroger(
                    BudgetClaude::POSTE_EXTRACTION,
                    "Voici les lignes d'un site qui portent une adresse e-mail ou un numéro ; « […] » remplace des mots retirés. Relève l'adresse e-mail générique (contact, info, accueil…) et le numéro de téléphone de l'entreprise qui tient le site. "
                        . "Recopie-les exactement comme ils sont écrits. Jamais ceux d'une personne, de l'hébergeur, d'un prestataire, ni un fax. Absent ou douteux : chaîne vide.\n"
                        . TextePage::encadrer($extrait),
                    self::SCHEMA,
                    $this->essais->avantEnvoi($f),
                ) ?? [];
            } catch (FicheRetiree) {
                $this->bilan['exclues']++;

                return false;
            } catch (ArretClaude $e) {
                $e->ficheEnCause || $this->essais->rendre($f);

                throw $e;
            }
            $rendus = ['email_generic' => $reponse['email'] ?? '', 'phone' => $reponse['telephone'] ?? ''];
            foreach ($rendus as $champ => $brut) {
                if (! is_string($brut) || trim($brut) === '' || trim((string) $f->{$champ}) !== '') {
                    continue;
                }
                $valeur = match (true) {
                    ! str_contains($extrait, trim($brut)) => null, // jamais envoyée : inventée, retirée ou d'une personne
                    $champ === 'phone' => $this->telephone($brut, $texte, $page['corps'], $page['mentions'], (string) $f->siren, $id),
                    default => $this->email($brut, $texte, $site, (string) $f->siren),
                };
                $valeur === null ? $this->bilan['rejets']++ : $valeurs[$champ] = $valeur;
            }
        }
        $this->ecrire($f, $valeurs, $page['url'] ?? $site, (string) ($marqueur['preuve'] ?? ''));

        return true;
    }

    /**
     * Les coordonnées de la page qui ne doivent pas partir, telles qu'écrites : opposées, ou sur une liste de refus.
     *
     * @return list<string>
     */
    private function opposees(int $id, string $texte, string $siren): array
    {
        $valeurs = ExtraitCoordonnees::valeurs($texte);
        $adresses = array_filter($valeurs['adresses'], fn (string $a): bool => $this->adresseOpposee(mb_strtolower($a), $siren));

        return [...array_values($adresses), ...ValeurOpposee::telephones($this->workspaceId, $id, $valeurs['numeros'], $siren)];
    }

    private function adresseOpposee(string $email, string $siren): bool
    {
        return ! EligibiliteCampagne::peutRecevoir($email) || ValeurOpposee::email($this->workspaceId, $email, $siren);
    }

    /**
     * @return array{url: string, corps: string, mentions: bool}|false|null null : accueil jugé illisible ; false : une page est en panne
     *
     * @phpstan-impure
     */
    private function page(string $site, ?string $preuve): array|false|null
    {
        $accueil = $this->lire($site, $site);
        if (! is_string($accueil)) {
            return $accueil;
        }
        $mentions = EmailSiteVerifie::pagePreuve($preuve, VerificationSite::lienMentions($accueil, $site), $site);
        $contact = EmailSiteVerifie::liensContact($accueil, $site, $mentions)[0] ?? null;
        foreach (array_filter([$contact, $mentions]) as $url) {
            $corps = $this->lire($url, $site);
            if ($corps === false) {
                return false;
            }
            if ($corps !== null) {
                return ['url' => $url, 'corps' => $corps, 'mentions' => $url === $mentions];
            }
        }

        return ['url' => $site, 'corps' => $accueil, 'mentions' => false];
    }

    /** Le corps de la page ; null : jugée (404, interdite, autre site) ; false : en panne. */
    private function lire(string $url, string $site): string|false|null
    {
        $lu = $this->lecteur->page($url);
        if ($lu === null) {
            return $this->lecteur->pasLu() ? false : null;
        }
        $this->pagesLues++;

        return VerificationSite::motifArrivee($site, $lu['finale']) === null ? $lu['corps'] : null;
    }

    /** @param  array<string, string>  $valeurs  champ vide sur la fiche => valeur retenue */
    private function ecrire(stdClass $f, array $valeurs, string $page, string $preuve): void
    {
        $origines = json_decode((string) $f->field_origins, true);
        $aEcrire = [];
        $jour = Carbon::now(VerificationSite::FUSEAU)->toDateString();
        $ecrit = $this->fiches->sousVerrou($this->workspaceId, (int) $f->id, function () use ($f, &$valeurs, &$aEcrire, $origines, $page, $preuve, $jour): int {
            // La valeur elle-même : son opposition a pu arriver pendant l'appel.
            foreach ($valeurs as $champ => $valeur) {
                if ($champ === 'phone' ? ValeurOpposee::telephones($this->workspaceId, (int) $f->id, [$valeur], (string) $f->siren) !== [] : $this->adresseOpposee($valeur, (string) $f->siren)) {
                    unset($valeurs[$champ]);
                    $this->bilan['rejets']++;
                }
            }
            $aEcrire = array_filter($valeurs, static fn (string $champ): bool => ! in_array($origines[$champ] ?? null, Taxonomy::FIELD_ORIGINS_PROTEGEES, true), ARRAY_FILTER_USE_KEY);
            CurseurTraitement::ecrire($this->workspaceId, self::TRAITEMENT, (int) $f->id);
            if ($aEcrire === []) {
                DB::statement("SET LOCAL app.conserver_updated_at = 'on'");
            }
            $objet = static fn (string $c): string => "CASE WHEN jsonb_typeof({$c}) = 'object' THEN {$c} ELSE '{}'::jsonb END";
            $sql = $gardes = '';
            $liaisons = $signaux = [];
            foreach ($aEcrire as $champ => $valeur) { // `$champ` : « phone » ou « email_generic », jamais une donnée
                $sql .= "{$champ} = ?, ";
                $gardes .= " AND ({$champ} IS NULL OR btrim({$champ}) = '') AND COALESCE(field_origins ->> '{$champ}', '') NOT IN ('declared', 'manual')";
                $liaisons[] = $valeur;
                $signaux[$champ === 'phone' ? TelephoneSiteVerifie::CLE_SIGNAL : EmailSiteVerifie::CLE_SIGNAL] = ['url' => $champ === 'phone' ? $page : TraceLectureAdresse::sansAdresse($page), 'le' => $jour,
                    'preuve_site' => $preuve, 'par' => 'claude', 'v' => self::VERSION] + ($champ === 'phone' ? [] : ['type' => EmailSiteVerifie::GENERIQUE]);
            }
            if ($aEcrire !== []) {
                $note = isset($aEcrire['email_generic']) ? $this->confiance->score($aEcrire['email_generic'], (string) $f->website) : null;
                $sql .= 'field_origins = ' . $objet('field_origins') . ' || ?::jsonb, field_origins_at = ' . $objet('field_origins_at') . ' || ?::jsonb, signals = ' . $objet('signals') . ' || ?::jsonb, updated_at = now(),
                    best_email_confidence = CASE WHEN ?::char IS NOT NULL AND (best_email_confidence IS NULL OR best_email_confidence > ?::char) THEN ?::char ELSE best_email_confidence END, ';
                array_push(
                    $liaisons,
                    json_encode(array_replace(array_fill_keys(array_keys($aEcrire), Propositions::ORIGINE_SITE_VERIFIE), array_intersect_key(['email_generic' => 'collected'], $aEcrire)), JSON_THROW_ON_ERROR),
                    json_encode(array_fill_keys(array_keys($aEcrire), Carbon::now('UTC')->toIso8601String()), JSON_THROW_ON_ERROR),
                    json_encode($signaux, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                    $note,
                    $note,
                    $note,
                );
            }
            $n = DB::update(
                "UPDATE companies AS c SET {$sql}metadata = (c.metadata - ?::text) || jsonb_build_object(?::text, ?::jsonb) WHERE " . self::conditionSql() . ' AND c.id = ? AND c.website = ?' . $gardes,
                [...$liaisons, EssaisFiche::cle(BudgetClaude::POSTE_EXTRACTION), self::MARQUEUR, json_encode(['le' => $jour, 'v' => self::VERSION], JSON_THROW_ON_ERROR), $this->workspaceId, (int) $f->id, (string) $f->website],
            );
            if ($n > 0 && isset($aEcrire['email_generic'])) {
                TraceLectureAdresse::noter($this->workspaceId, (int) $f->id, [$aEcrire['email_generic'] => $page], self::SOURCE_TRACE, Carbon::now());
            }
            foreach ($n > 0 ? array_diff_key($valeurs, $aEcrire) : [] as $champ => $valeur) {
                $this->propositions->proposerAutomatisme($this->workspaceId, Propositions::ENTREPRISE, (int) $f->id, $champ, $valeur, Propositions::ORIGINE_SITE_VERIFIE, $page);
            }

            return $n;
        });
        if ($ecrit === 0) {
            $this->bilan['exclues']++;

            return;
        }
        $this->bilan['emails'] += (int) isset($aEcrire['email_generic']);
        $this->bilan['telephones'] += (int) isset($aEcrire['phone']);
        $this->bilan['propositions'] += count($valeurs) - count($aEcrire);
    }

    /** Site PROUVÉ (marqueur vérifié), un champ manquant, page jamais payée. Liaison : espace. */
    private static function conditionSql(): string
    {
        return "c.workspace_id = ? AND c.website IS NOT NULL AND btrim(c.website) <> ''
            AND c.metadata -> '" . SiteFiable::CLE . "' ->> 'statut' IN ('" . implode("', '", SiteFiable::STATUTS_VERIFIES) . "')
            AND (COALESCE(btrim(c.phone), '') = '' OR COALESCE(btrim(c.email_generic), '') = '')
            AND (c.metadata -> '" . self::MARQUEUR . "') IS NULL AND " . FicheEnvoyable::conditionSql();
    }
}
