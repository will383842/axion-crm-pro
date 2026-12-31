<?php

namespace App\Crm\Sites;

use App\Crm\Emails\AdresseConstruite;
use App\Crm\Emails\QualificationEmail;
use App\Crm\FichesProtegees;
use App\Crm\NePasDemarcher\NePasDemarcher;
use App\Crm\Opposition\StatutOpposition;
use App\Crm\Presse\LecturePageAccueil;
use App\Crm\Taxonomy;
use App\Envoi\Campagnes\AdresseGeneraleFiche;
use App\Envoi\Campagnes\RepliGenerique;
use App\Envoi\Gardes\EnvoiAutorise;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * LA RÈGLE, la seule : « cette adresse générale vient du site prouvé de l'entreprise ». Le collecteur, le relevé, l'ingestion
 * ({@see TraceLectureAdresse}), la commande de rattrapage et la mesure la demandent tous ici. LECTURE SEULE, sans réseau ; à appeler dans le
 * contexte de l'espace.
 *
 * Elle exige TOUT, et au doute répond non :
 *  - la FICHE : vivante, SIREN à 9 chiffres, ni protégée, ni opposée, ni à ne pas démarcher ;
 *  - le SITE : prouvé par le SIREN et inchangé, ni plateforme, ni annuaire d'entreprises ({@see self::siteProuve()}) ;
 *  - l'ADRESSE : mot de la liste blanche, sur le domaine du site, sans origine (ou `collected`), ni OpenStreetMap, ni messagerie grand public ;
 *  - la LECTURE : une page de ce même site. À la source, celle qui vient d'être lue. Après coup, celle de la trace gardée, ou à défaut un
 *    contact vivant de la fiche, créé à cette adresse par la lecture des mentions légales, ni construit, ni rempli par une autre source, ni
 *    retouché à la main. Jamais datée du futur ; une trace prise ailleurs que sur le site dément tout.
 *
 * Un annuaire public n'est jamais déduit.
 */
final class PreuveOrigineAdresse
{
    private const SOURCE_PREUVE = 'mentions-legales';

    private const PREUVES_SIREN = [VerificationSite::PREUVE_ACCUEIL, VerificationSite::PREUVE_MENTIONS];

    /**
     * Le marqueur du site, seulement s'il prouve PAR LE SIREN ce site-là (même hôte, `www.` ignoré), sans ancien site remplacé, et si ce site
     * peut être celui d'une seule entreprise : ni plateforme partagée, ni annuaire d'entreprises (qui porte le SIREN de tout le monde).
     *
     * @return array<string, mixed>|null
     */
    public static function siteProuve(string $site, mixed $metadata): ?array
    {
        if (is_string($metadata)) {
            $metadata = json_decode($metadata, true);
        }
        $marqueur = is_array($metadata) ? ($metadata[SiteFiable::CLE] ?? null) : null;
        $cible = LecturePageAccueil::cible($site);

        return is_array($marqueur) && $cible !== null
            && in_array($marqueur['statut'] ?? null, SiteFiable::STATUTS_VERIFIES, true)
            && in_array($marqueur['preuve'] ?? null, self::PREUVES_SIREN, true)
            && ! isset($marqueur['ancien'])
            && self::surLeSite($marqueur['url'] ?? null, $cible)
            && ! EmailSiteVerifie::estPlateforme($cible)
            && ! CandidatsSite::estAnnuaire(QuarantaineSite::domaineSite($cible))
            ? $marqueur : null;
    }

    /** Les deux adresses sont-elles sur le même hôte (`www.` ignoré) ? */
    public static function surLeSite(mixed $url, string $site): bool
    {
        $a = is_string($url) ? LecturePageAccueil::cible($url) : null;
        $b = LecturePageAccueil::cible($site);

        return $a !== null && $b !== null && VerificationSite::memeSite($a, $b);
    }

    /** L'adresse en place sur la fiche, lue à l'instant sur `$page`, vient-elle du site prouvé de l'entreprise ? */
    public static function admisePourPage(string $ws, int $entreprise, string $page): bool
    {
        $fiche = self::fiches($ws, [$entreprise])[$entreprise] ?? null;

        return $fiche !== null && $fiche['autorisee'] && $fiche['site_prouve'] && self::surLeSite($page, $fiche['site'])
            && self::libres($ws, [$entreprise => $fiche]) !== [];
    }

    /**
     * Les fiches vivantes dont l'adresse générale n'a pas d'origine que l'on sache dire, jugées d'après la lecture GARDÉE.
     *
     * @param  list<int>  $entreprises
     * @return array<int, array{preuve: bool, site_prouve: bool, admissible: bool, email: string, brut: string, site: string, metadata: string, marqueur: ?string, lecture: array{page: string, le: string, source: string}|null}>
     */
    public static function lire(string $ws, array $entreprises): array
    {
        $fiches = self::fiches($ws, $entreprises);
        if ($fiches === []) {
            return [];
        }
        $lues = self::contacts($ws, array_keys($fiches));
        $candidates = [];
        foreach ($fiches as $id => $f) {
            $lecture = $lues[$id] ?? null;
            $trace = $f['trace'];
            $ailleurs = false;
            if ($trace !== null) {
                $surLeSite = self::surLeSite($trace['page'] ?? null, $f['site']);
                // Celle du rattrapage n'a pas toujours sa page : elle ne prouve ni ne dément rien par elle-même.
                $ailleurs = ! $surLeSite && ! TraceLectureAdresse::duRattrapage($trace);
                $le = $surLeSite ? TraceLectureAdresse::jour($trace) : null;
                if ($le !== null && $le >= ($lecture['le'] ?? '')) {
                    $lecture = ['page' => (string) $trace['page'], 'le' => $le, 'source' => is_string($trace['source'] ?? null) ? $trace['source'] : self::SOURCE_PREUVE];
                }
            }
            $fiches[$id]['lecture'] = $lecture;
            if ($f['autorisee'] && $f['site_prouve'] && $lecture !== null && ! $ailleurs) {
                $candidates[$id] = $f;
            }
        }
        $libres = self::libres($ws, $candidates);
        $sortie = [];
        foreach ($fiches as $id => $f) {
            $sortie[$id] = ['preuve' => $f['lecture'] !== null, 'site_prouve' => $f['site_prouve'], 'admissible' => isset($libres[$id]), 'email' => $f['email'], 'brut' => $f['brut'],
                'site' => $f['site'], 'metadata' => $f['metadata'], 'marqueur' => $f['marqueur'], 'lecture' => $f['lecture']];
        }

        return $sortie;
    }

    /**
     * @param  list<int>  $entreprises
     * @return array<int, true> celles dont l'origine « site de l'entreprise » peut être notée
     */
    public static function admissibles(string $ws, array $entreprises): array
    {
        return array_fill_keys(array_keys(array_filter(self::lire($ws, $entreprises), static fn (array $p): bool => $p['admissible'])), true);
    }

    /**
     * Ce qui tient à la fiche, au site et à l'adresse. `autorisee` ne dit rien du site ni des oppositions ({@see self::libres()}).
     *
     * @param  list<int>  $entreprises
     * @return array<int, array{email: string, brut: string, site: string, siren: string, metadata: string, marqueur: ?string, site_prouve: bool, autorisee: bool, trace: array<string, mixed>|null, lecture: array{page: string, le: string, source: string}|null}>
     */
    private static function fiches(string $ws, array $entreprises): array
    {
        if ($entreprises === []) {
            return [];
        }
        $sortie = [];
        foreach (DB::select(
            "SELECT o.id, o.siren, o.website, o.metadata::text AS metadata, (o.metadata -> '" . SiteFiable::CLE . "')::text AS marqueur, jsonb_build_object('" . TraceLectureAdresse::CLE . "', o.signals -> '" . TraceLectureAdresse::CLE . "')::text AS signals,
                    o.email_generic::text AS brut, o.field_origins ->> 'email_generic' AS origine, o.metadata ->> 'email_source' AS source, " . FichesProtegees::conditionSql('o.id') . " AS libre
               FROM companies o WHERE o.workspace_id = ? AND o.deleted_at IS NULL AND o.id = ANY(?::bigint[]) AND btrim(COALESCE(o.email_generic, '')::text) <> ''
              ORDER BY o.id",
            [$ws, '{' . implode(',', array_map(intval(...), $entreprises)) . '}'],
        ) as $f) {
            if (AdresseGeneraleFiche::source($f->origine) !== null) {
                continue;
            }
            $email = QualificationEmail::normaliser((string) $f->brut);
            $site = (string) $f->website;
            $sortie[(int) $f->id] = [
                'email' => $email, 'brut' => (string) $f->brut, 'site' => $site, 'siren' => (string) $f->siren, 'metadata' => (string) $f->metadata,
                'marqueur' => $f->marqueur === null ? null : (string) $f->marqueur,
                'site_prouve' => self::siteProuve($site, $f->metadata) !== null
                    && EmailSiteVerifie::juger($email, (string) LecturePageAccueil::cible($site))[0] === EmailSiteVerifie::GENERIQUE,
                'autorisee' => self::autorisee($f, $email),
                'trace' => TraceLectureAdresse::lire($f->signals, $email),
                'lecture' => null,
            ];
        }

        return $sortie;
    }

    private static function autorisee(stdClass $f, string $email): bool
    {
        return RepliGenerique::admise($email) && in_array((string) $f->origine, ['', 'collected'], true)
            && ($f->libre === true || $f->libre === 't' || $f->libre === 1)
            && preg_match('/^[0-9]{9}$/D', (string) $f->siren) === 1 && $f->source !== 'osm' && ! EnvoiAutorise::estWebmail($email);
    }

    /**
     * Celles de ces fiches qui ne sont ni opposées (adresse, domaine, organisation), ni à ne pas démarcher. Un nombre fixe de lectures.
     *
     * @param  array<int, array{email: string, siren: string}>  $fiches
     * @return array<int, true>
     */
    private static function libres(string $ws, array $fiches): array
    {
        if ($fiches === []) {
            return [];
        }
        $oppositions = (new StatutOpposition)->pourLignes($ws, array_map(static fn (array $f): array => ['email' => $f['email'], 'siren' => $f['siren']], $fiches));
        $nePas = NePasDemarcher::exclues($ws, array_column($fiches, 'siren'));

        return array_fill_keys(array_keys(array_filter(
            $fiches,
            static fn (array $f, int $id): bool => ! ($oppositions[$id]['opposee'] ?? true) && ! isset($nePas[$f['siren']]),
            ARRAY_FILTER_USE_BOTH,
        )), true);
    }

    /**
     * La dernière lecture des mentions légales qui a créé un contact à l'adresse de la fiche ; sa page n'avait pas été gardée.
     *
     * @param  list<int>  $entreprises
     * @return array<int, array{page: string, le: string, source: string}>
     */
    private static function contacts(string $ws, array $entreprises): array
    {
        $sortie = [];
        foreach (DB::select(
            'SELECT c.company_id, c.created_at, c.field_origins::text AS origines FROM contacts c JOIN companies o ON o.id = c.company_id AND o.workspace_id = c.workspace_id
              WHERE c.workspace_id = ? AND c.company_id = ANY(?::bigint[]) AND c.deleted_at IS NULL AND c.discovery_source = ?
                AND lower(btrim(c.email::text)) = lower(btrim(o.email_generic::text)) AND c.created_at <= ?::timestamptz AND NOT ' . AdresseConstruite::sql('c') . ' ORDER BY c.created_at DESC, c.id',
            [$ws, '{' . implode(',', $entreprises) . '}', self::SOURCE_PREUVE, now()->addMinutes(5)->toIso8601String()],
        ) as $c) {
            $origines = (array) json_decode((string) $c->origines, true);
            // La lecture des mentions légales n'écrit aucune origine : une adresse qui en porte une vient d'ailleurs.
            if (isset($origines['email']) || array_intersect(array_filter($origines, is_string(...)), Taxonomy::FIELD_ORIGINS_PROTEGEES) !== []) {
                continue; // ou retouché à la main : ce contact ne prouve plus rien
            }
            $sortie[(int) $c->company_id] ??= ['page' => TraceLectureAdresse::PAGE_NON_NOTEE,
                'le' => CarbonImmutable::parse((string) $c->created_at)->setTimezone(VerificationSite::FUSEAU)->toDateString(), 'source' => self::SOURCE_PREUVE];
        }

        return $sortie;
    }
}
