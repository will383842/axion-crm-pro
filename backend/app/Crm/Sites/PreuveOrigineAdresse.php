<?php

namespace App\Crm\Sites;

use App\Crm\Emails\QualificationEmail;
use App\Crm\FichesProtegees;
use App\Crm\NePasDemarcher\NePasDemarcher;
use App\Crm\Opposition\StatutOpposition;
use App\Crm\Taxonomy;
use App\Envoi\Campagnes\AdresseGeneraleFiche;
use App\Envoi\Campagnes\RepliGenerique;
use App\Envoi\Gardes\EnvoiAutorise;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * LA PREUVE GARDÉE qu'une adresse générale d'origine inconnue vient du site de l'entreprise : la lecture des mentions légales a créé,
 * le même jour, un contact à cette adresse. LECTURE SEULE, sans réseau ; à appeler dans le contexte de l'espace.
 *
 * `admissible` exige TOUT : mot de la liste blanche ; origine vide ou « collected » ; site prouvé par SIREN et inchangé (aucun ancien
 * site remplacé) ; adresse sur son domaine ; contact vivant de la même fiche, à la même adresse, trouvé dans les mentions légales et
 * jamais retouché à la main ; ni opposée, ni à ne pas démarcher, ni protégée, ni OpenStreetMap, ni messagerie grand public. Au doute : non.
 * Un annuaire public n'est jamais déduit.
 */
final class PreuveOrigineAdresse
{
    /** `signals.email_site_verifie.mode` d'une origine posée d'après une lecture antérieure (pas une adresse gagnée). */
    public const MODE_ANTERIEUR = 'releve-anterieur';

    /** La page exacte de la lecture n'a pas été gardée. */
    public const PAGE_NON_NOTEE = 'non notée';

    private const SOURCE_PREUVE = 'mentions-legales';

    private const PREUVES_SIREN = [VerificationSite::PREUVE_ACCUEIL, VerificationSite::PREUVE_MENTIONS];

    /**
     * Les fiches vivantes dont l'adresse générale n'a pas d'origine que l'on sache dire.
     *
     * @param  list<int>  $entreprises
     * @return array<int, array{preuve: bool, site_prouve: bool, admissible: bool, email: string, site: string, lue_le: ?string, preuve_site: ?string, preuve_le: ?string}>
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
            "SELECT o.id, o.siren, o.website, o.website_method, o.metadata::text AS metadata, btrim(o.email_generic::text) AS email,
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
            $metadata = json_decode((string) $f->metadata, true);
            $marqueur = is_array($metadata) && is_array($metadata[SiteFiable::CLE] ?? null) ? $metadata[SiteFiable::CLE] : [];
            $site = (string) $f->website;
            $siteProuve = in_array($marqueur['statut'] ?? null, SiteFiable::STATUTS_VERIFIES, true)
                && in_array($marqueur['preuve'] ?? null, self::PREUVES_SIREN, true)
                && ! isset($marqueur['ancien']) && QuarantaineSite::siteAncien($metadata) === null
                && QuarantaineSite::memeSite(is_string($marqueur['url'] ?? null) ? $marqueur['url'] : null, $site)
                && EmailSiteVerifie::surLeSite((string) QualificationEmail::domaine($email), $site);
            $sortie[$id] = ['preuve' => false, 'site_prouve' => $siteProuve, 'admissible' => false, 'email' => $email, 'site' => $site, 'lue_le' => null,
                'preuve_site' => is_string($marqueur['preuve'] ?? null) ? $marqueur['preuve'] : null,
                'preuve_le' => is_string($marqueur['le'] ?? null) ? $marqueur['le'] : null];
            $libre = $f->libre === true || $f->libre === 't' || $f->libre === 1;
            if (RepliGenerique::admise($email) && in_array((string) $f->origine, ['', 'collected'], true) && $libre
                && $f->source !== 'osm' && ! EnvoiAutorise::estWebmail($email)) {
                $autorisees[$id] = true;
                $sirens[$id] = $f->siren === null ? null : (string) $f->siren;
            }
        }
        if ($sortie === []) {
            return [];
        }
        foreach (DB::select(
            'SELECT c.company_id, c.created_at, c.field_origins::text AS origines FROM contacts c JOIN companies o ON o.id = c.company_id AND o.workspace_id = c.workspace_id
              WHERE c.workspace_id = ? AND c.company_id = ANY(?::bigint[]) AND c.deleted_at IS NULL AND c.discovery_source = ?
                AND lower(btrim(c.email::text)) = lower(btrim(o.email_generic::text)) ORDER BY c.id',
            [$ws, '{' . implode(',', array_keys($sortie)) . '}', self::SOURCE_PREUVE],
        ) as $c) {
            $id = (int) $c->company_id;
            $origines = json_decode((string) $c->origines, true);
            if (! isset($sortie[$id]) || array_intersect(array_filter((array) $origines, is_string(...)), Taxonomy::FIELD_ORIGINS_PROTEGEES) !== []) {
                continue; // retouché à la main : ce contact ne prouve plus rien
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
        $nePas = NePasDemarcher::exclues($ws, array_values(array_filter(array_column($lignes, 'siren'))));
        foreach ($sortie as $id => $p) {
            if (isset($lignes[$id])) {
                $sortie[$id] = ['admissible' => ! ($oppositions[$id]['opposee'] ?? true) && ! isset($nePas[trim((string) $sirens[$id])])] + $p;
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
