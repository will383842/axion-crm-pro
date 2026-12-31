<?php

namespace App\Crm\Sites;

use App\Crm\Emails\QualificationEmail;
use App\Crm\Presse\LecturePageAccueil;
use App\Crm\Propositions\Propositions;
use App\Envoi\Campagnes\RepliGenerique;
use App\Support\ListeSuppression;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * OÙ ET QUAND l'adresse générale d'une fiche a été LUE : `companies.signals.adresse_lue`, la seule trace, au même format pour tous (collecteurs,
 * relevé, ingestion, rattrapage).
 *
 * {site, page, le, source, empreinte, preuve_site?, preuve_site_le?} — l'adresse n'y est jamais en clair. Une trace ne vaut que pour
 * l'adresse de son empreinte ({@see self::lire()}). Seules les adresses de la liste blanche (`RepliGenerique::admise`) sont notées.
 * Le rattrapage y ajoute `mode` et `avant` (ce qu'il a remplacé), pour pouvoir être défait ; une lecture suivante de la même adresse les garde.
 *
 * L'origine « site vérifié » (`field_origins`) n'est posée que si LA RÈGLE l'admet ({@see PreuveOrigineAdresse}). Aucun appel réseau ; rien
 * n'est effacé.
 */
final class TraceLectureAdresse
{
    public const CLE = 'adresse_lue';

    /** `mode` d'une trace posée après coup, d'après une lecture antérieure (`crm:entreprises:origine-adresse`). */
    public const MODE_ANTERIEUR = 'releve-anterieur';

    /** La page exacte de la lecture n'a pas été gardée. */
    public const PAGE_NON_NOTEE = 'non notée';

    /** Les origines que le message sait dire : elles ne valent que pour l'adresse avec laquelle elles ont été notées. */
    private const ORIGINES_DITES = [EmailSiteVerifie::ORIGINE, Propositions::ORIGINE_ANNUAIRE];

    /**
     * La trace qui prouve la lecture de CETTE adresse, ou null.
     *
     * @return array<string, mixed>|null
     */
    public static function lire(mixed $signals, string $email): ?array
    {
        $trace = self::decoder($signals)[self::CLE] ?? null;

        return is_array($trace) && ($trace['empreinte'] ?? null) === ListeSuppression::empreinte($email) ? $trace : null;
    }

    /** @param  array<string, mixed>  $trace */
    public static function duRattrapage(array $trace): bool
    {
        return ($trace['mode'] ?? null) === self::MODE_ANTERIEUR;
    }

    /**
     * Le jour de lecture d'une trace, ou null s'il est absent, illisible ou futur.
     *
     * @param  array<string, mixed>  $trace
     */
    public static function jour(array $trace): ?string
    {
        $le = $trace['le'] ?? null;

        return is_string($le) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $le, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1])
            && $le <= now()->addMinutes(5)->setTimezone(VerificationSite::FUSEAU)->toDateString() ? $le : null;
    }

    /**
     * Les signaux avec la trace de cette lecture. Inchangés si l'adresse n'est pas de la liste blanche, si la lecture est datée du futur, ou
     * si la trace en place vaut mieux : prise sur le site de l'entreprise et pas la nouvelle, ou plus récente.
     *
     * @param  array<string, mixed>  $signals
     * @return array<string, mixed>
     */
    public static function composer(array $signals, string $email, string $page, ?string $site, mixed $metadata, string $source, DateTimeInterface $le): array
    {
        $page = self::sansAdresse($page);
        $jour = Carbon::instance($le)->setTimezone(VerificationSite::FUSEAU)->toDateString();
        if ($page === '' || ! RepliGenerique::admise($email) || $le > now()->addMinutes(5)) {
            return $signals;
        }
        $avant = self::lire($signals, $email);
        if ($avant !== null) {
            $site = (string) $site;
            // Le rattrapage n'a retenu qu'une lecture faite sur le site, même quand sa page n'avait pas été gardée.
            $rang = [self::duRattrapage($avant) || PreuveOrigineAdresse::surLeSite($avant['page'] ?? null, $site), (string) self::jour($avant)];
            if ($rang > [PreuveOrigineAdresse::surLeSite($page, $site), $jour]) {
                return $signals;
            }
        }
        $trace = self::trace($email, $page, $site, $metadata, $source, $jour);
        // L'origine en place vient du rattrapage : la marque suit la nouvelle lecture, sinon `--defaire` ne la retrouverait plus.
        $signals[self::CLE] = $trace + ($avant === null || ! self::duRattrapage($avant) ? []
            : ['mode' => self::MODE_ANTERIEUR, 'avant' => ['origine' => $avant['avant']['origine'] ?? null, 'trace' => $trace]]);

        return $signals;
    }

    /**
     * LE format de la trace.
     *
     * @return array<string, string>
     */
    public static function trace(string $email, string $page, ?string $site, mixed $metadata, string $source, string $jour): array
    {
        $marqueur = PreuveOrigineAdresse::siteProuve((string) $site, $metadata);

        return [
            'site' => self::sansAdresse((string) $site),
            'page' => $page,
            'le' => $jour,
            'source' => $source,
            'empreinte' => ListeSuppression::empreinte($email),
        ] + ($marqueur === null ? [] : ['preuve_site' => (string) $marqueur['preuve'], 'preuve_site_le' => (string) ($marqueur['le'] ?? '')]);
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

    /** Pose l'origine « site vérifié » si la trace en base et la fiche le permettent, et si la preuve du site n'a pas bougé entre-temps. */
    public static function poserOrigine(string $ws, int $companyId): bool
    {
        $f = self::fiche($ws, $companyId);
        if ($f === null) {
            return false;
        }
        $email = QualificationEmail::normaliser((string) $f->email_generic);
        $trace = self::lire($f->signals, $email);
        if ($trace === null || self::jour($trace) === null || ! PreuveOrigineAdresse::admisePourPage($ws, $companyId, (string) ($trace['page'] ?? ''))) {
            return false;
        }

        // Posée ici, elle n'est plus celle d'un rattrapage passé : sa marque s'en va, `--defaire` la laisse.
        return DB::update(
            "UPDATE companies SET field_origins = COALESCE(field_origins, '{}'::jsonb) || jsonb_build_object('email_generic', ?::text), updated_at = now(),
                    signals = jsonb_set(signals, ARRAY[?::text], (signals -> ?::text) - 'mode' - 'avant')
              WHERE id = ? AND workspace_id = ? AND deleted_at IS NULL AND website = ? AND email_generic = ? AND metadata -> ?::text = ?::jsonb
                AND COALESCE(field_origins ->> 'email_generic', '') IN ('', 'collected')",
            [EmailSiteVerifie::ORIGINE, self::CLE, self::CLE, $companyId, $ws, $f->website, $f->email_generic, SiteFiable::CLE, $f->marqueur],
        ) > 0;
    }

    /** L'adresse de la fiche vient d'être remplie par une autre : la marque restée de l'ancienne ne vaut pas pour elle. */
    public static function oublierOrigine(string $ws, int $companyId): void
    {
        DB::update(
            "UPDATE companies SET field_origins = field_origins - 'email_generic'
              WHERE id = ? AND workspace_id = ? AND field_origins ->> 'email_generic' IN (?, ?)",
            [$companyId, $ws, ...self::ORIGINES_DITES],
        );
    }

    /** L'URL à garder : ni identifiant ni fragment, et sans la partie qui porterait une adresse électronique. Vide si elle est illisible. */
    public static function sansAdresse(string $url): string
    {
        $url = (string) LecturePageAccueil::cible($url);
        $porte = static function (string $u): bool {
            for ($i = 0; $i < 4; $i++) {
                $u = rawurldecode($u);
            }

            return str_contains($u, '@');
        };
        if ($porte($url)) {
            $url = (string) strtok($url, '?');
        }

        return $porte($url) ? LecturePageAccueil::origine($url) . '/' : $url;
    }

    private static function fiche(string $ws, int $companyId): ?stdClass
    {
        return DB::table('companies')->where('workspace_id', $ws)->where('id', $companyId)->whereNull('deleted_at')
            ->first(['id', 'website', 'email_generic', 'signals', 'metadata', DB::raw("(metadata -> '" . SiteFiable::CLE . "')::text AS marqueur")]);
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
