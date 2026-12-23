<?php

namespace App\Crm\Sites;

use App\Crm\Claude\AppelClaude;
use App\Crm\Claude\ArretClaude;
use App\Crm\Claude\BudgetClaude;
use App\Crm\Collecte\NumeroOppose;
use App\Crm\Presse\LecturePageAccueil;
use App\Crm\Propositions\Propositions;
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
 * opposé. Champ vide : écrit ; champ vidé à la main : proposition.
 *
 * Le texte est une donnée NON FIABLE : aucun outil, sortie imposée par schéma,
 * adresses nominatives retirées avant l'envoi. Marqueur `metadata.extraction_claude`
 * {le, v} : une page n'est payée qu'une fois.
 */
final class ExtractionClaude
{
    public const MARQUEUR = 'extraction_claude';

    public const VERSION = 1;

    public const PAQUET = 40;

    public const TEXTE_MAX = 8000;

    public const CAS_USAGE = 'extraction_site_claude';

    public const TRAITEMENT = 'entreprises:extraire-site-claude';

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
        'exclues' => 'jamais envoyées (opposée, protégée, personne ou modifiée)',
    ];

    /** @var array<string, int> */
    public array $bilan;

    private int $derniere = 0;

    public function __construct(
        private readonly string $workspaceId,
        private readonly AppelClaude $claude,
        private readonly LecturePageAccueil $lecteur,
        private readonly FicheEnvoyable $fiches,
        private readonly Propositions $propositions,
        private readonly EmailMxValidator $mx,
        private readonly EmailConfidenceService $confiance,
    ) {
        $this->bilan = array_fill_keys(array_keys(self::LIBELLES), 0);
    }

    /** Coût maximal d'une fiche, en micro-dollars. */
    public static function coutMaximal(): int
    {
        return AppelClaude::coutMaximal(BudgetClaude::POSTE_EXTRACTION, 4 * self::TEXTE_MAX + 1500, (string) json_encode(self::SCHEMA));
    }

    public static function compter(string $workspaceId): int
    {
        return (int) DB::selectOne('SELECT count(*) AS n FROM companies c WHERE ' . self::conditionSql(), [$workspaceId, 0])->n;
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
            $ids = $combien <= 0 ? [] : DB::select('SELECT c.id FROM companies c WHERE ' . self::conditionSql() . ' ORDER BY c.id LIMIT ?', [$this->workspaceId, $this->derniere, $combien]);
            if ($ids === []) {
                break;
            }
            try {
                foreach ($ids as $l) {
                    if ($arreter()) {
                        break 2;
                    }
                    $this->fiche((int) $l->id);
                    $this->derniere = (int) $l->id;
                    $parcourues++;
                }
            } finally {
                $this->claude->journaliser(BudgetClaude::POSTE_EXTRACTION, self::CAS_USAGE);
            }
        }

        return $parcourues;
    }

    /**
     * L'adresse rendue par Claude, si elle figure telle quelle dans `$texte` et
     * qu'elle est une générique du site, ni opposée ni sans courrier ; sinon null.
     */
    public function email(string $brut, string $texte, string $site): ?string
    {
        $brut = trim($brut);
        if ($brut === '' || preg_match('/(?<![a-z0-9._%+\-])' . preg_quote($brut, '/') . '(?![a-z0-9\-]|\.[a-z0-9])/i', $texte) !== 1) {
            return null;
        }
        $email = mb_strtolower($brut);

        return EmailSiteVerifie::juger($email, $site)[0] === EmailSiteVerifie::GENERIQUE
            && EligibiliteCampagne::peutRecevoir($email) && $this->mx->isDeliverable($email) ? $email : null;
    }

    /** Le numéro (forme nationale) aux mêmes conditions, règles de `TelephoneSiteVerifie` ; sinon null. */
    public function telephone(string $brut, string $texte, string $html, bool $mentions): ?string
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
            && ! NumeroOppose::parmi($this->workspaceId, [$numero]) ? $numero : null;
    }

    private function fiche(int $id): void
    {
        $f = $this->fiches->lire($this->workspaceId, $id);
        $site = $f === null ? null : LecturePageAccueil::cible((string) $f->website);
        $marqueur = $f === null ? null : (json_decode((string) $f->metadata, true)[SiteFiable::CLE] ?? null);
        if ($f === null || $site === null || ! is_array($marqueur) || EmailSiteVerifie::estPlateforme($site)
            // Le marqueur doit parler de CE site : un site changé depuis n'a pas été prouvé.
            || ! VerificationSite::memeSite((string) ($marqueur['url'] ?? ''), $site)) {
            $this->bilan['exclues']++;

            return;
        }
        $this->bilan['fiches_lues']++;
        $page = $this->page($site, is_string($marqueur['preuve'] ?? null) ? $marqueur['preuve'] : null);
        $texte = $page === null ? '' : TextePage::sansAdressesNominatives(TextePage::lisible($page['corps'], self::TEXTE_MAX));
        $valeurs = [];
        if ($page === null || preg_match('/@|(?:\d[ .\-]*){9}/', str_replace('[adresse]', '', $texte)) !== 1) {
            $this->bilan['sans_appel']++;
        } else {
            $reponse = $this->claude->interroger(
                BudgetClaude::POSTE_EXTRACTION,
                "Relève dans le texte d'un site l'adresse e-mail générique (contact, info, accueil…) et le numéro de téléphone de l'entreprise qui tient le site. "
                    . "Recopie-les exactement comme ils sont écrits. Jamais ceux d'une personne, de l'hébergeur, d'un prestataire, ni un fax. Absent ou douteux : chaîne vide.\n"
                    . TextePage::encadrer($texte),
                self::SCHEMA,
            ) ?? [];
            $rendus = ['email_generic' => $reponse['email'] ?? '', 'phone' => $reponse['telephone'] ?? ''];
            foreach ($rendus as $champ => $brut) {
                if (! is_string($brut) || trim($brut) === '' || trim((string) $f->{$champ}) !== '') {
                    continue;
                }
                $valeur = $champ === 'phone' ? $this->telephone($brut, $texte, $page['corps'], $page['mentions']) : $this->email($brut, $texte, $site);
                $valeur === null ? $this->bilan['rejets']++ : $valeurs[$champ] = $valeur;
            }
        }
        $this->ecrire($f, $valeurs, $page['url'] ?? $site, (string) ($marqueur['preuve'] ?? ''));
    }

    /** @return array{url: string, corps: string, mentions: bool}|null */
    private function page(string $site, ?string $preuve): ?array
    {
        $accueil = $this->lire($site, $site);
        if ($accueil === null) {
            return null;
        }
        $mentions = EmailSiteVerifie::pagePreuve($preuve, VerificationSite::lienMentions($accueil, $site), $site);
        $contact = EmailSiteVerifie::liensContact($accueil, $site, $mentions)[0] ?? null;
        foreach (array_filter([$contact, $mentions]) as $url) {
            if (($corps = $this->lire($url, $site)) !== null) {
                return ['url' => $url, 'corps' => $corps, 'mentions' => $url === $mentions];
            }
        }

        return ['url' => $site, 'corps' => $accueil, 'mentions' => false];
    }

    private function lire(string $url, string $site): ?string
    {
        $lu = $this->lecteur->lire([$url], true)[$url] ?? null;

        return ($lu['statut'] ?? null) === LecturePageAccueil::STATUT_LU && VerificationSite::motifArrivee($site, (string) ($lu['finale'] ?? '')) === null
            ? (string) ($lu['corps'] ?? '') : null;
    }

    /** @param  array<string, string>  $valeurs  champ vide sur la fiche => valeur retenue */
    private function ecrire(stdClass $f, array $valeurs, string $page, string $preuve): void
    {
        $origines = json_decode((string) $f->field_origins, true);
        $aEcrire = array_filter($valeurs, static fn (string $champ): bool => ! in_array($origines[$champ] ?? null, Taxonomy::FIELD_ORIGINS_PROTEGEES, true), ARRAY_FILTER_USE_KEY);
        $jour = Carbon::now(VerificationSite::FUSEAU)->toDateString();
        $ecrit = DB::transaction(function () use ($f, $valeurs, $aEcrire, $page, $preuve, $jour): bool {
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
                $signaux[$champ === 'phone' ? TelephoneSiteVerifie::CLE_SIGNAL : EmailSiteVerifie::CLE_SIGNAL] = ['url' => $page, 'le' => $jour, 'preuve_site' => $preuve, 'par' => 'claude', 'v' => self::VERSION]
                    + ($champ === 'phone' ? [] : ['type' => EmailSiteVerifie::GENERIQUE]);
            }
            if ($aEcrire !== []) {
                $note = isset($aEcrire['email_generic']) ? $this->confiance->score($aEcrire['email_generic'], (string) $f->website) : null;
                $sql .= 'field_origins = ' . $objet('field_origins') . ' || ?::jsonb, signals = ' . $objet('signals') . ' || ?::jsonb, updated_at = now(),
                    best_email_confidence = CASE WHEN ?::char IS NOT NULL AND (best_email_confidence IS NULL OR best_email_confidence > ?::char) THEN ?::char ELSE best_email_confidence END, ';
                array_push(
                    $liaisons,
                    json_encode(array_fill_keys(array_keys($aEcrire), Propositions::ORIGINE_SITE_VERIFIE), JSON_THROW_ON_ERROR),
                    json_encode($signaux, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                    $note,
                    $note,
                    $note,
                );
            }
            $n = DB::update(
                "UPDATE companies AS c SET {$sql}metadata = c.metadata || jsonb_build_object(?::text, ?::jsonb) WHERE " . self::conditionSql() . ' AND c.id = ? AND c.website = ?' . $gardes,
                [...$liaisons, self::MARQUEUR, json_encode(['le' => $jour, 'v' => self::VERSION], JSON_THROW_ON_ERROR), $this->workspaceId, 0, (int) $f->id, (string) $f->website],
            );
            foreach ($n > 0 ? array_diff_key($valeurs, $aEcrire) : [] as $champ => $valeur) {
                $this->propositions->proposerAutomatisme($this->workspaceId, Propositions::ENTREPRISE, (int) $f->id, $champ, $valeur, Propositions::ORIGINE_SITE_VERIFIE, $page);
            }

            return $n > 0;
        });
        if (! $ecrit) {
            $this->bilan['exclues']++;

            return;
        }
        $this->bilan['emails'] += (int) isset($aEcrire['email_generic']);
        $this->bilan['telephones'] += (int) isset($aEcrire['phone']);
        $this->bilan['propositions'] += count($valeurs) - count($aEcrire);
    }

    /** Site PROUVÉ (marqueur vérifié), un champ manquant, page jamais payée. Liaisons : espace, dernière fiche vue. */
    private static function conditionSql(): string
    {
        return "c.workspace_id = ? AND c.id > ? AND c.website IS NOT NULL AND btrim(c.website) <> ''
            AND c.metadata -> '" . SiteFiable::CLE . "' ->> 'statut' IN ('" . implode("', '", SiteFiable::STATUTS_VERIFIES) . "')
            AND (COALESCE(btrim(c.phone), '') = '' OR COALESCE(btrim(c.email_generic), '') = '')
            AND (c.metadata -> '" . self::MARQUEUR . "') IS NULL AND " . FicheEnvoyable::conditionSql();
    }
}
