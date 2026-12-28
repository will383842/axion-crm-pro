<?php

namespace App\Crm\Campagnes;

use App\Crm\Emails\AdresseConstruite;
use App\Crm\Emails\QualificationEmail;
use App\Crm\Emails\VerificationEmail;
use App\Crm\Personnes\NatureEmail;
use App\Crm\Sites\QuarantaineSite;
use App\Support\EligibiliteCampagne;

/**
 * POURQUOI UNE ADRESSE NE PART PAS — la règle de #253, écrite UNE fois.
 *
 * `crm:campagne:destinataires` (la liste en fichier) et
 * `ResolveurDestinataires` (l'aperçu d'une audience) décident avec CETTE
 * fonction : deux copies de la règle finiraient par diverger, et l'aperçu
 * annoncerait un chiffre que la liste ne donnerait pas.
 *
 * Une adresse est jugée sur TOUTES ses occurrences (une même boîte portée par
 * plusieurs fiches ou personnes) : une seule qui l'exige suffit à l'écarter.
 * Premier motif rencontré, dans cet ordre :
 *
 * -1. `non_diffusible` l'adresse est rattachée à une fiche dont l'unité
 *                     légale s'est opposée à la diffusion INSEE (statut `P`
 *                     ou `N`, marquée `companies.insee_non_diffusible_le`
 *                     par `crm:insee:mise-a-jour-mensuelle`, lot N8) :
 *                     jamais destinataire, quelle que soit l'adresse. Même
 *                     mécanique que le motif suivant : drapeau posé par
 *                     l'appelant sur les fiches DÉJÀ lues ;
 * -1 bis. `entreprise_fermee` l'adresse est rattachée à une fiche que la
 *                     mise à jour INSEE a marquée FERMÉE
 *                     (`companies.insee_ferme_le`, état administratif `C`) :
 *                     jamais destinataire d'une campagne, quelle que soit
 *                     l'adresse (décision du propriétaire, 05/10/2026 : « on
 *                     peut toujours les exporter, mais on ne leur écrit
 *                     plus »). Les EXPORTS, eux, gardent les fermées
 *                     (`App\Support\EntreprisesFermees`). Même mécanique que
 *                     les deux motifs voisins : drapeau posé par l'appelant
 *                     sur les fiches DÉJÀ lues, aucune requête de plus. Placé
 *                     APRÈS `non_diffusible` (une fiche opposée et fermée
 *                     reste comptée comme opposée, motif inchangé) et AVANT
 *                     l'EI (la fermeture est le fait le plus fort : l'entité
 *                     n'existe plus) ;
 *  0. `entreprise_individuelle` l'adresse est rattachée à une fiche
 *                     d'entrepreneur individuel (catégorie juridique INSEE
 *                     commençant par 1, `companies.legal_form`) : jamais
 *                     destinataire d'une campagne, quelle que soit la
 *                     qualité de l'adresse (03/10/2026). Le drapeau est posé
 *                     par l'appelant sur les fiches qu'il a DÉJÀ lues —
 *                     aucune requête de plus, aucun balayage de `companies`.
 *                     Une forme juridique absente, vide ou non codée
 *                     (« SAS » en clair) n'exclut pas : on n'exclut que ce
 *                     qui est su. Segment ou audience PRESSE : le motif de
 *                     PROVENANCE (`AdressePresseFiable` : site deviné,
 *                     journaliste sans accès ou retiré) est jugé et compté
 *                     AVANT celui-ci ; une adresse EI de provenance non
 *                     fiable est donc comptée sous sa provenance — exclue
 *                     de toute façon ;
 *  0 bis. `site_non_verifie` l'adresse vient (ou peut venir) d'un site
 *                     DEVINÉ et non vérifié : quarantaine du lot N5
 *                     (`QuarantaineSite`, 03/10/2026) — jamais envoyée,
 *                     quelle que soit sa vérification. Comme pour l'EI, le
 *                     drapeau est posé par l'appelant sur les fiches et
 *                     personnes qu'il a DÉJÀ lues. Hors segment presse
 *                     seulement : la presse juge déjà la provenance
 *                     (`AdressePresseFiable`, plus fine : une adresse de
 *                     liste presse sur un site deviné y reste fiable) ;
 *  0 ter. `information_tiers_insuffisante` l'adresse est portée par une
 *                     personne apportée par un tiers (canal Axion Partners,
 *                     `contacts_provenances_tiers`) dont la version du texte
 *                     d'information reçu est inconnue ou < 5
 *                     (`ProvenanceTiers`, 03/10/2026). Même patron que le
 *                     motif précédent : le drapeau est posé par l'appelant
 *                     sur les personnes qu'il a DÉJÀ lues (une sous-requête
 *                     indexée par personne, `informationInsuffisanteSql`) ;
 *                     une personne sans provenance tiers n'est pas concernée.
 *                     Ordre convenu avec #311 : EI → `site_non_verifie` →
 *                     ce motif, tous AVANT `invalide` (une adresse exclue
 *                     pour deux raisons est comptée sous un motif visible de
 *                     tous les rôles ; celui-ci n'est servi qu'au owner) ;
 *  1. `invalide`      syntaxe, `email_status` invalid/disposable, ou
 *                     vérification `invalide`/`jetable` ; aussi un domaine
 *                     d'exemple (`estExemple`), sauf s'il est celui du site
 *                     PROUVÉ de sa propre fiche (`site_prouve`) — mais
 *                     l'opposition prime (`laissePlaceALOpposition`) ;
 *  1 bis. `source_osm` l'adresse a été ajoutée depuis OpenStreetMap
 *                     (`metadata.email_source` = `osm`, `ContactsOsm`) : jamais
 *                     envoyée tant qu'elle n'a pas été validée par le propriétaire ;
 *  2. `non_verifiee`  aucune occurrence vérifiée `valide` par
 *                     `crm:emails:verifier` (#261), ou adresse construite à partir
 *                     d'un nom et jamais lue ailleurs (`AdresseConstruite`) ;
 *  3. `personnelle`   messagerie grand public ou adresse marquée personnelle
 *                     (décision D3 : jamais en campagne) ;
 *  4. `deja_informee` seulement si demandé (`--non-informes`) ;
 *  5. `opposition`    `EligibiliteCampagne::peutRecevoir` (opposition ou
 *                     suppression, portée business) — la porte de B15-009.
 *
 * L'exclusion des adresses de cabinet ou de domiciliation partagées
 * (`AdressesPartagees::exclues`, motif `adresse_partagee`) se pose APRÈS,
 * par paquet : c'est une question posée à la base pour toutes les adresses
 * d'un coup.
 *
 * Aucune ligne ici n'envoie quoi que ce soit.
 */
final class EligibiliteAdresse
{
    public const NON_DIFFUSIBLE = 'non_diffusible';

    public const ENTREPRISE_FERMEE = 'entreprise_fermee';

    public const ENTREPRISE_INDIVIDUELLE = 'entreprise_individuelle';

    public const SITE_NON_VERIFIE = QuarantaineSite::MOTIF;

    public const INFORMATION_TIERS_INSUFFISANTE = 'information_tiers_insuffisante';

    public const SOURCE_OSM = 'source_osm';

    public const INVALIDE = 'invalide';

    public const NON_VERIFIEE = 'non_verifiee';

    public const PERSONNELLE = 'personnelle';

    public const DEJA_INFORMEE = 'deja_informee';

    public const OPPOSITION = 'opposition';

    public const ADRESSE_PARTAGEE = 'adresse_partagee';

    /**
     * Adresse portée par un client de la console du site (`GardeConsoleClient`,
     * 25/10/2026) : JAMAIS destinataire d'une campagne. Comme `ADRESSE_PARTAGEE`,
     * posé APRÈS `motif()`, par paquet et dans le contexte d'espace.
     */
    public const FICHE_CONSOLE = 'fiche_console';

    /** Apporteur du réseau (`GardeApporteurs`) : jamais démarché. Posé APRÈS `motif()`, comme les deux précédents. */
    public const HORS_PROSPECTION = 'adresse_hors_prospection';

    /** @var list<string> */
    public const MOTIFS = [
        self::NON_DIFFUSIBLE, self::ENTREPRISE_FERMEE, self::ENTREPRISE_INDIVIDUELLE, self::SITE_NON_VERIFIE, self::INFORMATION_TIERS_INSUFFISANTE, self::INVALIDE, self::SOURCE_OSM, self::NON_VERIFIEE, self::PERSONNELLE,
        self::DEJA_INFORMEE, self::OPPOSITION, self::ADRESSE_PARTAGEE, self::FICHE_CONSOLE, self::HORS_PROSPECTION,
    ];

    /**
     * Vrai pour un entrepreneur individuel : catégorie juridique INSEE dont
     * le premier chiffre est 1 (1000 entrepreneur individuel, etc.). Une
     * valeur absente, vide ou qui ne commence pas par 1 (5710 SAS, « SAS »
     * en clair…) n'est PAS une entreprise individuelle : on n'exclut que ce
     * qui est su.
     */
    public static function estEntrepriseIndividuelle(mixed $formeJuridique): bool
    {
        return is_string($formeJuridique) && preg_match('/^1/', trim($formeJuridique)) === 1;
    }

    /**
     * @param  string  $email  adresse NORMALISÉE (minuscules, sans espaces)
     * @param  list<array<string, mixed>>  $occurrences  clés lues : non_diffusible, entreprise_fermee, entreprise_individuelle, site_non_verifie, site_prouve, information_tiers_insuffisante, email_source, status, verification, jamais_lue, perso, deja_informe
     */
    public static function motif(string $email, array $occurrences, bool $nonInformes = false): ?string
    {
        // Une personne qui a dit non à l'INSEE : aucune boîte ne part « par »
        // sa fiche, quelle que soit sa qualité.
        if (self::une($occurrences, static fn (array $o): bool => ($o['non_diffusible'] ?? false) === true)) {
            return self::NON_DIFFUSIBLE;
        }
        // Une entreprise fermée selon l'INSEE : on ne lui écrit plus, par
        // aucune de ses boîtes (décision du 05/10/2026).
        if (self::une($occurrences, static fn (array $o): bool => ($o['entreprise_fermee'] ?? false) === true)) {
            return self::ENTREPRISE_FERMEE;
        }
        // Une seule occurrence rattachée à un entrepreneur individuel suffit :
        // la même boîte ne part pas « par » une autre fiche.
        if (self::une($occurrences, static fn (array $o): bool => ($o['entreprise_individuelle'] ?? false) === true)) {
            return self::ENTREPRISE_INDIVIDUELLE;
        }
        // Quarantaine (lot N5) : une seule occurrence venue d'un site deviné
        // non vérifié suffit — on ne sait pas à qui est cette boîte.
        if (self::une($occurrences, static fn (array $o): bool => ($o['site_non_verifie'] ?? false) === true)) {
            return self::SITE_NON_VERIFIE;
        }
        // Une personne apportée par un tiers sans information suffisante : la
        // même boîte ne part pas non plus par une autre fiche.
        if (self::une($occurrences, static fn (array $o): bool => ($o['information_tiers_insuffisante'] ?? false) === true)) {
            return self::INFORMATION_TIERS_INSUFFISANTE;
        }
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false
            || self::une($occurrences, static fn (array $o): bool => in_array($o['status'] ?? null, ['invalid', 'disposable'], true))
            || self::une($occurrences, static fn (array $o): bool => in_array($o['verification'] ?? null, [VerificationEmail::INVALIDE, VerificationEmail::JETABLE], true))) {
            return self::INVALIDE;
        }
        // Adresse d'exemple (« contact@entreprise.fr ») : personne ne la lit.
        // L'opposition garde sa priorité.
        if (self::estExemple($email, $occurrences)) {
            return EligibiliteCampagne::peutRecevoir($email, 'business') ? self::INVALIDE : self::OPPOSITION;
        }
        // Adresse issue d'OpenStreetMap : jamais en campagne tant que le propriétaire ne l'a pas validée.
        if (self::une($occurrences, static fn (array $o): bool => ($o['email_source'] ?? null) === 'osm')) {
            return self::SOURCE_OSM;
        }
        // Seule une adresse VÉRIFIÉE valide part : jamais une adresse dont on
        // ne sait pas si son domaine reçoit du courrier.
        if (! self::une($occurrences, static fn (array $o): bool => ($o['verification'] ?? null) === VerificationEmail::VALIDE)) {
            return self::NON_VERIFIEE;
        }
        // Construite à partir d'un nom, jamais lue ailleurs : seul son domaine est prouvé. L'opposition garde sa priorité.
        if (AdresseConstruite::jamaisLue($occurrences)) {
            return EligibiliteCampagne::peutRecevoir($email, 'business') ? self::NON_VERIFIEE : self::OPPOSITION;
        }
        if (NatureEmail::de($email) === 'perso' || self::une($occurrences, static fn (array $o): bool => ($o['perso'] ?? false) === true)) {
            return self::PERSONNELLE;
        }
        if ($nonInformes && self::une($occurrences, static fn (array $o): bool => ($o['deja_informe'] ?? false) === true)) {
            return self::DEJA_INFORMEE;
        }
        if (! EligibiliteCampagne::peutRecevoir($email, 'business')) {
            return self::OPPOSITION;
        }

        return null;
    }

    /**
     * Adresse d'exemple à refuser : domaine de la liste, et soit réservé, soit
     * sur le site prouvé d'AUCUNE des fiches qui la portent.
     *
     * @param  list<array<string, mixed>>  $occurrences
     */
    public static function estExemple(string $email, array $occurrences): bool
    {
        return QualificationEmail::estDomaineExemple($email) && (QualificationEmail::estDomaineReserve($email)
            || ! self::une($occurrences, static fn (array $o): bool => ($o['site_prouve'] ?? null) === true));
    }

    /**
     * Le refus « exemple » repose-t-il sur une preuve que l'appelant n'a pas
     * lue ? Alors on retient, on ne refuse pas pour de bon.
     *
     * @param  list<array<string, mixed>>  $occurrences
     */
    public static function preuveSiteIllisible(string $email, array $occurrences): bool
    {
        return self::estExemple($email, $occurrences) && ! QualificationEmail::estDomaineReserve($email)
            && self::une($occurrences, static fn (array $o): bool => ! is_bool($o['site_prouve'] ?? null));
    }

    /**
     * Après `motif()`, l'appelant interroge-t-il encore le registre des
     * oppositions ? Oui si rien ne refuse, ou si le refus est celui d'une
     * adresse d'exemple ou construite : une opposition se compte comme opposition.
     *
     * @param  list<array<string, mixed>>  $occurrences
     */
    public static function laissePlaceALOpposition(?string $motif, string $email, array $occurrences): bool
    {
        return $motif === null || ($motif === self::INVALIDE && QualificationEmail::estDomaineExemple($email))
            || ($motif === self::NON_VERIFIEE && AdresseConstruite::jamaisLue($occurrences));
    }

    /**
     * @param  list<array<string, mixed>>  $occurrences  clés lues : status, verification, perso, deja_informe
     * @param  callable(array<string, mixed>): bool  $test
     */
    private static function une(array $occurrences, callable $test): bool
    {
        foreach ($occurrences as $o) {
            if ($test($o)) {
                return true;
            }
        }

        return false;
    }
}
