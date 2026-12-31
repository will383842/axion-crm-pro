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
use App\Support\ListeSuppression;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * LA PREUVE GARDÉE qu'une adresse générale d'origine inconnue vient du site de l'entreprise : la lecture des mentions légales a créé,
 * le même jour, un contact à cette adresse. LECTURE SEULE, sans réseau ; à appeler dans le contexte de l'espace.
 *
 * `admissible` exige TOUT : mot de la liste blanche ; origine vide ou « collected » ; SIREN à 9 chiffres ; site prouvé ({@see self::siteProuve()}) ;
 * adresse sur son domaine ; contact vivant de la même fiche, à la même adresse, trouvé dans les mentions légales, dont l'adresse n'a été
 * ni remplie par une autre source, ni construite, ni retouchée à la main, et dont la lecture n'est pas datée du futur ; ni opposée, ni à ne
 * pas démarcher, ni protégée, ni OpenStreetMap, ni messagerie grand public. Au doute : non. Un annuaire public n'est jamais déduit.
 */
final class PreuveOrigineAdresse
{
    /** `signals.email_site_verifie.mode` d'une origine posée d'après une lecture antérieure (pas une adresse gagnée). */
    public const MODE_ANTERIEUR = 'releve-anterieur';

    /** La page exacte de la lecture n'a pas été gardée. */
    public const PAGE_NON_NOTEE = 'non notée';

    private const SOURCE_PREUVE = 'mentions-legales';

    private const PREUVES_SIREN = [VerificationSite::PREUVE_ACCUEIL, VerificationSite::PREUVE_MENTIONS];

    /** `signals.adresse_lue` : la page et l'empreinte de l'adresse, quand un collecteur les a notées à la lecture. */
    private const CLE_LECTURE = 'adresse_lue';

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

    /**
     * Un collecteur a-t-il noté la lecture de CETTE adresse ?
     *
     * @param  array<mixed>  $signals
     */
    public static function noteeALaLecture(array $signals, string $email): bool
    {
        $lecture = $signals[self::CLE_LECTURE] ?? null;

        return is_array($lecture) && ($lecture['empreinte'] ?? null) === ListeSuppression::empreinte($email);
    }

    private static function surLeSite(mixed $url, string $cible): bool
    {
        $url = is_string($url) ? LecturePageAccueil::cible($url) : null;

        return $url !== null && VerificationSite::memeSite($url, $cible);
    }

    /**
     * Les fiches vivantes dont l'adresse générale n'a pas d'origine que l'on sache dire.
     *
     * @param  list<int>  $entreprises
     * @return array<int, array{preuve: bool, site_prouve: bool, admissible: bool, email: string, site: string, marqueur: ?string, lue_le: ?string, preuve_site: ?string, preuve_le: ?string}>
     */
    public static function lire(string $ws, array $entreprises): array
    {
        if ($entreprises === []) {
            return [];
        }
        $ids = '{' . implode(',', array_map(intval(...), $entreprises)) . '}';
        $sortie = [];
        $autorisees = []; // tout ce qui ne tient ni à la preuve ni au site
        $sirens = [];
        foreach (DB::select(
            "SELECT o.id, o.siren, o.website, o.website_method, o.metadata::text AS metadata, (o.metadata -> '" . SiteFiable::CLE . "')::text AS marqueur, o.signals -> '" . self::CLE_LECTURE . "' AS lecture, btrim(o.email_generic::text) AS email,
                    o.field_origins ->> 'email_generic' AS origine, o.metadata ->> 'email_source' AS source, " . FichesProtegees::conditionSql('o.id') . " AS libre
               FROM companies o WHERE o.workspace_id = ? AND o.deleted_at IS NULL AND o.id = ANY(?::bigint[]) AND btrim(COALESCE(o.email_generic, '')::text) <> ''
              ORDER BY o.id",
            [$ws, $ids],
        ) as $f) {
            if (AdresseGeneraleFiche::source($f->origine) !== null) {
                continue;
            }
            $id = (int) $f->id;
            $email = QualificationEmail::normaliser((string) $f->email);
            $site = (string) $f->website;
            $marqueur = self::siteProuve($site, $f->metadata);
            $cible = (string) LecturePageAccueil::cible($site);
            // La page de cette lecture, quand elle est connue : ailleurs que sur le site, elle dément la preuve.
            $signals = [self::CLE_LECTURE => json_decode((string) $f->lecture, true)];
            $luAilleurs = self::noteeALaLecture($signals, $email) && ! self::surLeSite($signals[self::CLE_LECTURE]['page'] ?? null, $cible);
            $sortie[$id] = ['preuve' => false, 'site_prouve' => $marqueur !== null && EmailSiteVerifie::juger($email, $cible)[0] === EmailSiteVerifie::GENERIQUE,
                'admissible' => false, 'email' => $email, 'site' => $site, 'marqueur' => $f->marqueur === null ? null : (string) $f->marqueur, 'lue_le' => null,
                'preuve_site' => is_string($marqueur['preuve'] ?? null) ? $marqueur['preuve'] : null,
                'preuve_le' => is_string($marqueur['le'] ?? null) ? $marqueur['le'] : null];
            $libre = $f->libre === true || $f->libre === 't' || $f->libre === 1;
            if (RepliGenerique::admise($email) && in_array((string) $f->origine, ['', 'collected'], true) && $libre && ! $luAilleurs
                && preg_match('/^[0-9]{9}$/D', (string) $f->siren) === 1 && $f->source !== 'osm' && ! EnvoiAutorise::estWebmail($email)) {
                $autorisees[$id] = true;
                $sirens[$id] = (string) $f->siren;
            }
        }
        if ($sortie === []) {
            return [];
        }
        foreach (DB::select(
            'SELECT c.company_id, c.created_at, c.field_origins::text AS origines FROM contacts c JOIN companies o ON o.id = c.company_id AND o.workspace_id = c.workspace_id
              WHERE c.workspace_id = ? AND c.company_id = ANY(?::bigint[]) AND c.deleted_at IS NULL AND c.discovery_source = ?
                AND lower(btrim(c.email::text)) = lower(btrim(o.email_generic::text)) AND c.created_at <= ?::timestamptz AND NOT ' . AdresseConstruite::sql('c') . ' ORDER BY c.created_at DESC, c.id',
            [$ws, '{' . implode(',', array_keys($sortie)) . '}', self::SOURCE_PREUVE, now()->addMinutes(5)->toIso8601String()],
        ) as $c) {
            $id = (int) $c->company_id;
            $origines = (array) json_decode((string) $c->origines, true);
            // La lecture des mentions légales n'écrit aucune origine : une adresse qui en porte une vient d'ailleurs.
            if (! isset($sortie[$id]) || isset($origines['email']) || array_intersect(array_filter($origines, is_string(...)), Taxonomy::FIELD_ORIGINS_PROTEGEES) !== []) {
                continue; // ou retouché à la main : ce contact ne prouve plus rien
            }
            $sortie[$id]['preuve'] = true;
            $sortie[$id]['lue_le'] ??= CarbonImmutable::parse((string) $c->created_at)->setTimezone(VerificationSite::FUSEAU)->toDateString();
        }
        $lignes = [];
        foreach ($sortie as $id => $p) {
            if (isset($autorisees[$id]) && $p['preuve'] && $p['site_prouve']) {
                $lignes[$id] = ['email' => $p['email'], 'siren' => $sirens[$id]];
            }
        }
        if ($lignes === []) {
            return $sortie;
        }
        $oppositions = (new StatutOpposition)->pourLignes($ws, $lignes);
        $nePas = NePasDemarcher::exclues($ws, array_column($lignes, 'siren'));
        foreach ($sortie as $id => $p) {
            if (isset($lignes[$id])) {
                $sortie[$id] = ['admissible' => ! ($oppositions[$id]['opposee'] ?? true) && ! isset($nePas[$sirens[$id]])] + $p;
            }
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
}
