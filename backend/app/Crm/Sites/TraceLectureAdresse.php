<?php

namespace App\Crm\Sites;

use App\Crm\Emails\QualificationEmail;
use App\Crm\FichesProtegees;
use App\Crm\NePasDemarcher\NePasDemarcher;
use App\Crm\Presse\LecturePageAccueil;
use App\Crm\Propositions\ValeurOpposee;
use App\Envoi\Campagnes\RepliGenerique;
use App\Support\ListeSuppression;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * OÙ ET QUAND l'adresse générale d'une fiche a été LUE : `companies.signals.adresse_lue`, posé par les collecteurs au moment de la lecture.
 *
 * {site, page, le, source, empreinte, preuve_site?, preuve_site_le?} — l'adresse n'y est jamais en clair. Une trace ne vaut que pour
 * l'adresse de son empreinte ({@see self::lire()}). Seules les adresses de la liste blanche (`RepliGenerique::admise`) sont notées.
 *
 * L'origine « site vérifié » (`field_origins`) n'est posée qu'une fois le site PROUVÉ par son SIREN, sur la page de ce même site, pour une
 * adresse de son domaine, jamais par-dessus une autre origine que `collected`. Aucun appel réseau ; rien n'est effacé.
 */
final class TraceLectureAdresse
{
    public const CLE = 'adresse_lue';

    private const PREUVES_SIREN = [VerificationSite::PREUVE_ACCUEIL, VerificationSite::PREUVE_MENTIONS];

    /**
     * La trace qui prouve la lecture de CETTE adresse, ou null.
     *
     * @return array<string, string>|null
     */
    public static function lire(mixed $signals, string $email): ?array
    {
        $trace = self::decoder($signals)[self::CLE] ?? null;

        return is_array($trace) && ($trace['empreinte'] ?? null) === ListeSuppression::empreinte($email) ? $trace : null;
    }

    /**
     * Les signaux avec la trace de cette lecture. Inchangés si l'adresse n'est pas de la liste blanche, ou si la trace en place a été prise
     * sur le site de l'entreprise et pas la nouvelle.
     *
     * @param  array<string, mixed>  $signals
     * @return array<string, mixed>
     */
    public static function composer(array $signals, string $email, string $page, ?string $site, mixed $metadata, string $source, DateTimeInterface $le): array
    {
        $site = trim((string) $site);
        if ($page === '' || ! RepliGenerique::admise($email)) {
            return $signals;
        }
        $avant = self::lire($signals, $email);
        if ($avant !== null && self::surLeSite((string) ($avant['page'] ?? ''), $site) && ! self::surLeSite($page, $site)) {
            return $signals;
        }
        $trace = [
            'site' => $site,
            'page' => $page,
            'le' => Carbon::instance($le)->setTimezone(VerificationSite::FUSEAU)->toDateString(),
            'source' => $source,
            'empreinte' => ListeSuppression::empreinte($email),
        ];
        $marqueur = self::preuve($site, $metadata);
        if ($marqueur !== null) {
            $trace['preuve_site'] = (string) $marqueur['preuve'];
            $trace['preuve_site_le'] = (string) ($marqueur['le'] ?? '');
        }
        $signals[self::CLE] = $trace;

        return $signals;
    }

    /**
     * L'adresse en place sur la fiche vient d'être lue : la trace est écrite, et l'origine posée si le site est prouvé. À appeler dans le
     * contexte de l'espace. Sans effet si l'adresse de la fiche n'est pas parmi les adresses lues.
     *
     * @param  array<string, string>  $lues  adresse => page où elle a été lue
     * @return bool vrai si l'origine « site vérifié » vient d'être posée
     */
    public static function noter(string $ws, int $companyId, array $lues, string $source, DateTimeInterface $le): bool
    {
        $f = self::fiche($ws, $companyId);
        if ($f === null) {
            return false;
        }
        $email = QualificationEmail::normaliser((string) $f->email_generic);
        $page = '';
        foreach ($lues as $lue => $url) {
            if ($email !== '' && QualificationEmail::normaliser((string) $lue) === $email) {
                $page = (string) $url;
                break;
            }
        }
        $signals = self::composer(self::decoder($f->signals), $email, $page, $f->website, $f->metadata, $source, $le);
        if (self::lire($signals, $email) === null) {
            return false;
        }
        DB::update(
            "UPDATE companies SET signals = COALESCE(signals, '{}'::jsonb) || jsonb_build_object(?::text, ?::jsonb)
              WHERE id = ? AND workspace_id = ? AND deleted_at IS NULL",
            [self::CLE, json_encode($signals[self::CLE], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), $companyId, $ws],
        );

        return self::poserOrigine($ws, $companyId);
    }

    /** Pose l'origine « site vérifié » si la trace en base et la fiche le permettent. */
    public static function poserOrigine(string $ws, int $companyId): bool
    {
        $f = self::fiche($ws, $companyId);
        if ($f === null) {
            return false;
        }
        $email = QualificationEmail::normaliser((string) $f->email_generic);
        $trace = self::lire($f->signals, $email);
        if ($trace === null || ! self::origineAdmise($ws, $f, (string) ($trace['page'] ?? ''))) {
            return false;
        }

        return DB::update(
            "UPDATE companies SET field_origins = COALESCE(field_origins, '{}'::jsonb) || jsonb_build_object('email_generic', ?::text), updated_at = now()
              WHERE id = ? AND workspace_id = ? AND deleted_at IS NULL AND website = ? AND email_generic = ?
                AND COALESCE(field_origins ->> 'email_generic', '') IN ('', 'collected')",
            [EmailSiteVerifie::ORIGINE, $companyId, $ws, $f->website, $f->email_generic],
        ) > 0;
    }

    /** L'adresse en place, lue sur `$page`, peut-elle recevoir l'origine « site vérifié » ? Lecture seule. */
    public static function peutRecevoirOrigine(string $ws, int $companyId, string $page): bool
    {
        $f = self::fiche($ws, $companyId);

        return $f !== null && self::origineAdmise($ws, $f, $page);
    }

    private static function origineAdmise(string $ws, stdClass $f, string $page): bool
    {
        $email = QualificationEmail::normaliser((string) $f->email_generic);
        $origine = json_decode((string) ($f->field_origins ?? '{}'), true)['email_generic'] ?? null;
        $site = trim((string) $f->website);
        $cible = LecturePageAccueil::cible($site);

        return RepliGenerique::admise($email)
            && ($origine === null || $origine === 'collected')
            && $cible !== null
            && self::preuve($site, $f->metadata) !== null
            && ! EmailSiteVerifie::estPlateforme($cible)
            && self::surLeSite($page, $site)
            && EmailSiteVerifie::juger($email, $cible)[0] === EmailSiteVerifie::GENERIQUE
            && ! FichesProtegees::estProtegee((int) $f->id)
            && (self::decoder($f->metadata)['email_source'] ?? null) !== 'osm'
            && NePasDemarcher::exclues($ws, [(string) $f->siren]) === []
            && ! ValeurOpposee::organisation($ws, $f->siren)
            && ! ValeurOpposee::email($ws, $email, $f->siren);
    }

    /**
     * Le marqueur du site, seulement s'il prouve PAR LE SIREN ce site-là, sans ancien site remplacé.
     *
     * @return array<string, mixed>|null
     */
    private static function preuve(string $site, mixed $metadata): ?array
    {
        $marqueur = self::decoder($metadata)[SiteFiable::CLE] ?? null;

        return is_array($marqueur)
            && in_array($marqueur['statut'] ?? null, SiteFiable::STATUTS_VERIFIES, true)
            && in_array($marqueur['preuve'] ?? null, self::PREUVES_SIREN, true)
            && ! isset($marqueur['ancien'])
            && self::surLeSite((string) ($marqueur['url'] ?? ''), $site)
            ? $marqueur : null;
    }

    /** Les deux adresses sont-elles sur le même hôte (`www.` ignoré) ? */
    private static function surLeSite(string $url, string $site): bool
    {
        $a = LecturePageAccueil::cible($url);
        $b = LecturePageAccueil::cible($site);

        return $a !== null && $b !== null && VerificationSite::memeSite($a, $b);
    }

    private static function fiche(string $ws, int $companyId): ?stdClass
    {
        return DB::table('companies')->where('workspace_id', $ws)->where('id', $companyId)->whereNull('deleted_at')
            ->first(['id', 'siren', 'website', 'email_generic', 'signals', 'metadata', 'field_origins']);
    }

    /** @return array<string, mixed> */
    private static function decoder(mixed $brut): array
    {
        if (is_string($brut)) {
            $brut = json_decode($brut, true);
        }

        return is_array($brut) ? $brut : [];
    }
}
