<?php

namespace App\Envoi\Sequence;

use App\Crm\Campagnes\EligibiliteAdresse;
use App\Crm\Campagnes\EntrepriseOrdinaire;
use App\Crm\Campagnes\GardeApporteurs;
use App\Crm\Campagnes\GardeConsoleClient;
use App\Crm\Campagnes\GardePresse;
use App\Crm\Campagnes\Segments;
use App\Crm\Emails\AdresseConstruite;
use App\Crm\Emails\QualificationEmail;
use App\Crm\Emails\VerificationEmail;
use App\Crm\Opposition\PorteursAdresse;
use App\Crm\ProvenanceTiers\ProvenanceTiers;
use App\Crm\Sites\EmailSiteVerifie;
use App\Crm\Sites\QuarantaineSite;
use App\Crm\Sites\SiteFiable;
use App\Envoi\Campagnes\AdresseGeneraleFiche;
use App\Socle\Espace\FonctionsEspace;
use DateTimeImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Lecture DEPUIS LA BASE (contacts, companies, tags) : l'appelant ne fournit aucun fait.
 *
 * Mêmes faits que `ResolveurDestinataires::candidats` (qui fait référence) :
 * une occurrence par fiche portant LA MÊME adresse, avec non_diffusible,
 * entreprise_fermee, entreprise_individuelle, site_non_verifie,
 * information_tiers_insuffisante, jamais_lue, email_source, perso, status, verification,
 * deja_informe. `EligibiliteAdresse::motif` applique « une occurrence suffit ».
 *
 * Article 14 RGPD : la date de collecte est celle du CONTACT (`contacts.created_at`)
 * et la première information celle du CONTACT (`contacts.first_info_at`). L'information
 * donnée à l'entreprise ne vaut pas information donnée à une personne ajoutée ensuite.
 *
 * `GardePresse` (par contact et par fiche) et `GardeConsoleClient` s'appliquent ici :
 * elles ne sont pas des motifs d'`EligibiliteAdresse` mais des exclusions de chemin.
 */
final class LecteurFicheDb implements LecteurAdresseGenerale, LecteurFiche
{
    public const EXCLUSION_PRESSE = 'contact_presse';

    public function lire(string $workspaceId, int $contactId): ?Fiche
    {
        $l = DB::table('contacts as c')
            ->join('companies as o', 'o.id', '=', 'c.company_id')
            ->where('c.workspace_id', $workspaceId)
            ->where('o.workspace_id', $workspaceId)
            ->where('c.id', $contactId)
            ->whereNull('c.deleted_at')
            ->selectRaw('c.id, c.company_id, c.email, c.created_at, c.first_info_at, o.country_code, o.siren')
            ->selectRaw(GardePresse::estContactPresseSql('c') . ' AS contact_presse')
            ->selectRaw('NOT ' . GardePresse::conditionSql('o.id') . ' AS fiche_presse')
            ->first();
        if ($l === null || $l->email === null || trim((string) $l->email) === '') {
            return null;
        }
        $adresse = QualificationEmail::normaliser((string) $l->email);

        $segment = $this->etiquetteSegment($workspaceId, (int) $l->company_id);

        // Sans étiquette de segment : une entreprise ordinaire relève du segment « entreprises » (fermé par défaut), sauf celle d'un apporteur.
        if ($segment === null && isset(EntrepriseOrdinaire::parmi($workspaceId, [$contactId])[$contactId]) && ! self::dApporteur($workspaceId, (int) $l->company_id, $adresse)) {
            $segment = Segments::ENTREPRISES;
        }

        $exclusion = null;
        if ((bool) $l->contact_presse || (bool) $l->fiche_presse) {
            $exclusion = self::EXCLUSION_PRESSE;
        } elseif (GardeConsoleClient::exclues($workspaceId, [$adresse]) !== []) {
            $exclusion = EligibiliteAdresse::FICHE_CONSOLE;
        }

        return new Fiche(
            (int) $l->id,
            (int) $l->company_id,
            (string) $l->email,
            $l->country_code === null ? null : (string) $l->country_code,
            $l->siren === null ? null : (string) $l->siren,
            $segment,
            $l->created_at === null ? null : new DateTimeImmutable((string) $l->created_at),
            $l->first_info_at === null ? null : new DateTimeImmutable((string) $l->first_info_at),
            $this->occurrences($workspaceId, $adresse),
            $exclusion,
        );
    }

    /**
     * L'adresse de la FICHE, jugée par la même classe qu'à la préparation ({@see AdresseGeneraleFiche}). Ses occurrences sont les
     * contacts qui portent la même adresse, plus la fiche elle-même. Aucune date de collecte : ce n'est pas une personne.
     * Segment : « entreprises » ordinaire seulement, jamais une fiche étiquetée.
     */
    public function lireEntreprise(string $workspaceId, int $entrepriseId): ?Fiche
    {
        $juge = AdresseGeneraleFiche::juger($workspaceId, [$entrepriseId])[$entrepriseId] ?? null;
        if ($juge === null || $juge['adresse'] === null) {
            return null;
        }
        $o = DB::table('companies as o')->where('o.workspace_id', $workspaceId)->where('o.id', $entrepriseId)->whereNull('o.deleted_at')
            ->selectRaw('o.country_code, o.siren, o.legal_form, o.insee_non_diffusible_le, o.insee_ferme_le, o.website, o.website_method, o.metadata::text AS metadata')
            ->selectRaw("o.field_origins ->> 'email_generic' AS origine, " . QuarantaineSite::generiqueSql('o') . ' AS site_non_verifie')
            ->first();
        if ($o === null) {
            return null;
        }
        $adresse = QualificationEmail::normaliser($juge['adresse']);
        $fiche = [
            'email' => $adresse, 'status' => null, 'verification' => VerificationEmail::VALIDE, // jugée valide ci-dessus
            'perso' => false, 'deja_informe' => false,
            'entreprise_individuelle' => EligibiliteAdresse::estEntrepriseIndividuelle($o->legal_form),
            'non_diffusible' => $o->insee_non_diffusible_le !== null,
            'entreprise_fermee' => $o->insee_ferme_le !== null,
            'site_non_verifie' => (bool) $o->site_non_verifie,
            'site_prouve' => EmailSiteVerifie::surLeSiteProuve(
                $adresse,
                $o->website === null ? null : (string) $o->website,
                SiteFiable::estNonVerifie($o->website_method === null ? null : (string) $o->website_method, json_decode((string) $o->metadata, true) ?: []),
            ),
            'information_tiers_insuffisante' => false, 'transmis_par_un_tiers' => false, 'jamais_lue' => false,
            'email_source' => null, 'linkedin_url' => null,
        ];
        $ordinaire = $this->etiquetteSegment($workspaceId, $entrepriseId) === null && isset(EntrepriseOrdinaire::parmiEntreprises($workspaceId, [$entrepriseId])[$entrepriseId])
            && ! self::dApporteur($workspaceId, $entrepriseId, $adresse);

        return new Fiche(
            null,
            $entrepriseId,
            $juge['adresse'],
            $o->country_code === null ? null : (string) $o->country_code,
            $o->siren === null ? null : (string) $o->siren,
            $ordinaire ? Segments::ENTREPRISES : null,
            null,
            null,
            [$fiche, ...$this->occurrences($workspaceId, $adresse)],
            $juge['presse'] ? self::EXCLUSION_PRESSE : ($juge['client'] || GardeConsoleClient::exclues($workspaceId, [$adresse]) !== [] ? EligibiliteAdresse::FICHE_CONSOLE : null),
            AdresseGeneraleFiche::source($o->origine === null ? null : (string) $o->origine),
        );
    }

    /** Type « entreprises » fermé : rien ne part, l'inscription attend sans être jugée ici ; elle l'est à son départ, une fois le type ouvert. */
    private static function dApporteur(string $workspaceId, int $entrepriseId, string $adresse): bool
    {
        return FonctionsEspace::ouverte($workspaceId, 'segment.' . Segments::ENTREPRISES)
            && GardeApporteurs::liees($workspaceId, [['entreprise_id' => $entrepriseId, 'email' => $adresse]]) !== [];
    }

    private function etiquetteSegment(string $workspaceId, int $entrepriseId): ?string
    {
        $noms = DB::table('company_tag as ct')
            ->join('tags as t', 't.id', '=', 'ct.tag_id')
            ->where('ct.company_id', $entrepriseId)
            ->where('t.workspace_id', $workspaceId)
            ->pluck('t.slug')->map(fn ($n): string => mb_strtolower(trim((string) $n)))->all();
        foreach (Segments::CONNUS as $s) {
            if (in_array(mb_strtolower(Segments::tag($s)), $noms, true)) {
                return $s;
            }
        }

        return null;
    }

    /**
     * Pour un lot : contacts dont l'adresse ne partirait pas faute de vérification, selon les MÊMES faits qu'au départ (toutes les fiches
     * qui portent l'adresse). `invalide` si l'une d'elles la dit invalide, sinon `a_verifier` si aucune ne la dit valide ou si elle est construite et jamais lue ; absent = vérifiée.
     *
     * @param  list<int>  $contactIds
     * @return array<int, string>
     */
    public function sansVerification(string $workspaceId, array $contactIds): array
    {
        $adresses = DB::table('contacts')->where('workspace_id', $workspaceId)->whereNull('deleted_at')->whereIn('id', $contactIds)->whereNotNull('email')
            ->pluck('email', 'id')->map(static fn (mixed $e): string => QualificationEmail::normaliser((string) $e))->all();
        $lignes = DB::table('contacts as c')
            ->join('companies as o', 'o.id', '=', 'c.company_id')
            ->where('c.workspace_id', $workspaceId)->where('o.workspace_id', $workspaceId)->whereNull('c.deleted_at')
            ->whereIn('c.email', array_values(array_unique($adresses)))
            ->selectRaw("c.email, c.email_status, c.metadata->'email_verification' AS fiche")
            ->selectRaw(AdresseConstruite::jamaisLueSql('c') . ' AS jamais_lue')
            ->get();
        $vus = [];
        foreach ($lignes as $l) {
            $adresse = QualificationEmail::normaliser((string) $l->email);
            $v = self::verification(['email_verification' => json_decode((string) $l->fiche, true)], $l->email_status, $adresse);
            // Comme la porte (`EligibiliteAdresse::motif`) : le statut de la fiche ferme l'adresse même si une vérification la dit valide.
            $invalide = in_array($l->email_status, ['invalid', 'disposable'], true) || in_array($v, [VerificationEmail::INVALIDE, VerificationEmail::JETABLE], true);
            $vus[$adresse][$invalide ? 'invalide' : (string) $v] = true;
            if ($l->jamais_lue) {
                $vus[$adresse]['jamais_lue'] = true;
            }
        }
        $sortie = [];
        foreach ($adresses as $contact => $adresse) {
            if (isset($vus[$adresse]['invalide']) || filter_var($adresse, FILTER_VALIDATE_EMAIL) === false) {
                $sortie[(int) $contact] = 'invalide';
            } elseif (isset($vus[$adresse]['jamais_lue']) || ! isset($vus[$adresse][VerificationEmail::VALIDE])) {
                $sortie[(int) $contact] = 'a_verifier';
            }
        }

        return $sortie;
    }

    /** @param  array<mixed>  $meta */
    private static function verification(array $meta, mixed $emailStatus, string $adresse): ?string
    {
        return VerificationEmail::statutDe($meta['email_verification'] ?? null, $adresse)
            ?? match ((string) $emailStatus) {
                'valid' => VerificationEmail::VALIDE,
                'invalid' => VerificationEmail::INVALIDE,
                'disposable' => VerificationEmail::JETABLE,
                default => null,
            };
    }

    /**
     * Pour un lot : parmi ces adresses NORMALISÉES, celles que le départ refuse pour site deviné non vérifié. Mêmes fiches porteuses et même
     * règle que `occurrences()`. Une seule requête ; une panne LÈVE une erreur, jamais « saine ».
     *
     * @param  list<string>  $adresses
     * @return array<string, true>
     */
    public function adressesEnQuarantaine(string $workspaceId, array $adresses): array
    {
        if ($adresses === []) {
            return [];
        }
        $lues = $this->porteurs($workspaceId)
            ->whereRaw(PorteursAdresse::SQL, PorteursAdresse::liaisons($workspaceId, $adresses))
            ->whereRaw(QuarantaineSite::personneSql('c', 'o'))
            ->pluck('c.email');
        $sortie = [];
        foreach ($lues as $adresse) {
            $sortie[QualificationEmail::normaliser((string) $adresse)] = true;
        }

        return $sortie;
    }

    /** Les contacts non supprimés de l'espace, avec leur fiche : la base des faits lus sur une adresse. */
    private function porteurs(string $workspaceId): Builder
    {
        return DB::table('contacts as c')
            ->join('companies as o', 'o.id', '=', 'c.company_id')
            ->where('c.workspace_id', $workspaceId)
            ->where('o.workspace_id', $workspaceId)
            ->whereNull('c.deleted_at');
    }

    /**
     * Toutes les fiches (contacts non supprimés de l'espace) qui portent cette adresse.
     *
     * @return list<array<string, mixed>>
     */
    private function occurrences(string $workspaceId, string $adresse): array
    {
        $lignes = $this->porteurs($workspaceId)
            ->where('c.email', $adresse) // CITEXT : insensible à la casse, servi par idx_contacts_email
            ->selectRaw('c.id, c.email, c.email_status, c.linkedin_url, c.metadata, c.first_info_at, o.legal_form, o.insee_non_diffusible_le, o.insee_ferme_le')
            ->selectRaw('o.website, o.website_method, o.metadata AS fiche_metadata, o.deleted_at AS fiche_retiree_le')
            ->selectRaw("o.metadata->>'email_source' AS email_source")
            ->selectRaw(QuarantaineSite::personneSql('c', 'o') . ' AS site_non_verifie')
            ->selectRaw(ProvenanceTiers::informationInsuffisanteSql('c') . ' AS information_tiers_insuffisante')
            ->selectRaw(ProvenanceTiers::transmisSql('c') . ' AS transmis_par_un_tiers')
            ->selectRaw(AdresseConstruite::jamaisLueSql('c') . ' AS jamais_lue')
            ->get();

        $occurrences = [];
        foreach ($lignes as $l) {
            $meta = json_decode(is_string($l->metadata ?? null) ? $l->metadata : '{}', true);
            $meta = is_array($meta) ? $meta : [];
            $verification = self::verification($meta, $l->email_status, $adresse);
            $occurrences[] = [
                'email' => $adresse,
                'status' => $l->email_status === null ? null : (string) $l->email_status,
                'verification' => $verification,
                'perso' => ($meta['email_nature'] ?? null) === 'perso',
                'deja_informe' => $l->first_info_at !== null,
                'entreprise_individuelle' => EligibiliteAdresse::estEntrepriseIndividuelle($l->legal_form),
                'non_diffusible' => $l->insee_non_diffusible_le !== null,
                'entreprise_fermee' => $l->insee_ferme_le !== null,
                'site_non_verifie' => (bool) $l->site_non_verifie,
                'site_prouve' => $l->fiche_retiree_le === null && EmailSiteVerifie::surLeSiteProuve(
                    $adresse,
                    $l->website === null ? null : (string) $l->website,
                    SiteFiable::estNonVerifie($l->website_method === null ? null : (string) $l->website_method, $l->fiche_metadata),
                ),
                'information_tiers_insuffisante' => (bool) $l->information_tiers_insuffisante,
                'transmis_par_un_tiers' => (bool) $l->transmis_par_un_tiers,
                'jamais_lue' => (bool) $l->jamais_lue,
                'email_source' => is_string($l->email_source ?? null) ? $l->email_source : null,
                'linkedin_url' => $l->linkedin_url, // jugé par la porte : un profil opposé ferme l'envoi
            ];
        }

        return $occurrences;
    }
}
