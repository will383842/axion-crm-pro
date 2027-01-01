<?php

namespace App\Envoi\Gardes;

use App\Crm\Campagnes\EligibiliteAdresse;
use App\Crm\Campagnes\GardeApporteurs;
use App\Crm\Campagnes\Segments;
use App\Crm\Opposition\StatutOpposition;
use App\Crm\Personnes\NatureEmail;
use App\Envoi\Campagnes\RepliGenerique;
use App\Envoi\Campagnes\SelectionApporteurs;
use App\Envoi\Conformite\RegistreOppositionManuel;
use App\Envoi\Information\EligibiliteInformation;
use App\Envoi\ListesNoires\GardeListes;
use App\Http\Controllers\Internal\ReseauApporteurSynchroController;
use App\Socle\Espace\FonctionsEspace;
use App\Support\EligibiliteCampagne;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * PORTE UNIQUE D'ENVOI (envoi P0, lot L3).
 *
 * Tout envoi passe ici : au FIGEMENT de la liste, puis à nouveau MOINS DE 15
 * MINUTES avant l'injection (`AGE_MAX_INJECTION_MINUTES`). Une liste est une
 * photo ; la porte se repose au dernier moment. `verifier()` reçoit l'heure
 * courante pour rester testable. Elle ne fait que LIRE : aucune écriture,
 * aucun effacement, aucune mesure d'ouverture.
 *
 * Elle enveloppe `EligibiliteCampagne::peutRecevoir` et
 * `EligibiliteAdresse::motif` (appelés, jamais modifiés) et ajoute, dans cet
 * ordre, les gardes ci-dessous. Premier refus rencontré = motif rendu.
 */
final class EnvoiAutorise
{
    public const AGE_MAX_INJECTION_MINUTES = 15;

    public const VERDICT_MAX_JOURS = 30;      // < 30 jours : 29 passe, 30 et 31 refusent

    public const DOMAINE_AGE_MIN_JOURS = 21;  // ≥ 21 jours

    public const ART14_ALERTE_JOURS = 21;

    public const ART14_LIMITE_JOURS = 30;

    /** Informée en retard, une personne n'est prospectée qu'après ce nombre de jours PLEINS (le jour de l'information ne compte pas). */
    public const ART14_DELAI_JOURS = 15;

    public const PAYS_HORS_FRANCE = 'pays_hors_france';

    public const PAYS_INCONNU = 'pays_inconnu';

    public const WEBMAIL_PREMIER_CONTACT = 'webmail_premier_contact';

    public const VERDICT_ABSENT = 'verdict_adresse_absent_ou_perime';

    public const DOMAINE_INCONNU = 'domaine_envoi_inconnu';

    public const DOMAINE_TROP_JEUNE = 'domaine_envoi_trop_jeune';

    public const DOMAINE_DNS_NON_VERIFIE = 'domaine_envoi_dns_non_verifie_ce_jour';

    public const ART14_DEPASSE = 'art14_information_non_donnee_j30';

    public const ART14_ALERTE = 'art14_alerte_j21';

    public const ART14_DATE_INCONNUE = 'art14_date_de_collecte_inconnue';

    public const ART14_DELAI = 'art14_information_moins_de_15_jours';

    public const ART14_TIERS_NON_INFORME = 'art14_contact_transmis_non_informe';

    public const INFORMATION_DEJA_DONNEE = 'information_deja_donnee';

    public const ENTITE_ABSENTE = 'entite_legale_expeditrice_absente';

    public const SEGMENT_FERME = 'segment_ferme';

    public const SEGMENT_INCONNU = 'segment_inconnu';

    public const SEGMENT_SENSIBLE = 'segment_sensible_refuse';

    public const DOMAINE_LISTE_NOIRE = 'domaine_envoi_sur_liste_noire';

    public const IP_LISTE_NOIRE = 'ip_envoi_sur_liste_noire';

    public const OPPOSITION_REGISTRE = 'opposition_registre_manuel';

    public const OPPOSITION_ART21 = 'opposition_art21';

    public const OPPOSITION_STOP = 'opposition_stop';

    public const OPPOSITION_LISTE_REFUS = 'opposition_liste_refus';

    public const DATE_FUTURE = 'date_de_collecte_dans_le_futur';

    public const FLUX_INCONNU = 'flux_envoi_inconnu';

    public const DOMAINE_AUTRE_FLUX = 'domaine_envoi_autre_flux';

    /** Réglage de l'espace, jamais un fait lié à la personne : attente, sans compteur ni arrêt. */
    public const DOMAINE_RESERVE_CLIENTS = 'domaine_reserve_clients';

    public const PREUVE_SITE_ILLISIBLE = 'preuve_site_illisible';

    /** R1-B : le flux « reseau » ne part que de l'espace du réseau, et cet espace n'émet rien d'autre. Câblage ou réglage, jamais la personne. */
    public const FLUX_HORS_ESPACE = 'flux_hors_espace';

    /** R1-B : aucune inscription « reseau » active de cet apporteur à cette adresse (ou pas d'apporteur désigné). */
    public const APPORTEUR_NON_PROUVE = 'apporteur_non_prouve';

    public const APPORTEUR_HORS_CONTRAT = 'apporteur_hors_contrat';

    /** Un apporteur sans adresse connue : la prospection attend, sans compteur ni arrêt. */
    public const EXCLUSIONS_INCOMPLETES = 'exclusions_incompletes';

    public const FUSEAU = 'Europe/Paris';

    /**
     * Segments sensibles de la spec 26 § 6.4 : refusés EXPLICITEMENT (jamais
     * ouverts par cette porte, quel que soit le réglage). Comparaison par
     * radical, sur le nom en minuscules.
     *
     * @var list<string>
     */
    public const SEGMENTS_SENSIBLES = ['syndicat', 'sante', 'santé', 'insee', 'roumanie'];

    /** Domaines de messagerie grand public, sous-domaines compris (`mail.yahoo.com`). */
    public static function estWebmail(string $email): bool
    {
        if (NatureEmail::de($email) === 'perso') {
            return true;
        }
        $domaine = mb_strtolower(trim(substr($email, (int) strrpos($email, '@') + 1)));
        $libelles = explode('.', $domaine);
        while (count($libelles) > 2) {
            array_shift($libelles);
            if (NatureEmail::estGrandPublic(implode('.', $libelles))) {
                return true;
            }
        }

        return false;
    }

    /** Jours CALENDAIRES (fuseau Paris, indépendant de l'heure d'été) de $depuis à $jusqua. */
    private static function joursCalendaires(DateTimeInterface $depuis, DateTimeInterface $jusqua): int
    {
        $paris = new DateTimeZone(self::FUSEAU);
        $a = DateTimeImmutable::createFromInterface($depuis)->setTimezone($paris)->setTime(0, 0);
        $b = DateTimeImmutable::createFromInterface($jusqua)->setTimezone($paris)->setTime(0, 0);

        return (int) $a->diff($b)->format('%r%a');
    }

    /** SIREN valide = 9 chiffres ET clé de Luhn correcte (et pas « 000000000 »). */
    public static function sirenValide(?string $siren): bool
    {
        $s = $siren === null ? '' : trim($siren);
        if (preg_match('/^\d{9}$/', $s) !== 1 || $s === '000000000') {
            return false;
        }
        $somme = 0;
        for ($i = 0; $i < 9; $i++) {
            $c = (int) $s[8 - $i];
            if ($i % 2 === 1) {
                $c *= 2;
                if ($c > 9) {
                    $c -= 9;
                }
            }
            $somme += $c;
        }

        return $somme % 10 === 0;
    }

    /** Fiche prête à injecter : la photo du figement ne doit pas dater de plus de 15 minutes. */
    public static function photoEncoreValable(DateTimeInterface $figeeLe, DateTimeInterface $maintenant): bool
    {
        return ($maintenant->getTimestamp() - $figeeLe->getTimestamp()) < self::AGE_MAX_INJECTION_MINUTES * 60
            && $maintenant->getTimestamp() >= $figeeLe->getTimestamp();
    }

    /**
     * @param  array{connues: array<string, true>, incomplete: bool}|null  $apporteursDejaLus  {@see GardeApporteurs::lire()} d'un lot qui
     *                                                                                         contient l'adresse demandée : la mise en file seule.
     */
    public static function verifier(DemandeEnvoi $d, ?DateTimeInterface $maintenant = null, ?array $apporteursDejaLus = null): VerdictEnvoi
    {
        $maintenant = DateTimeImmutable::createFromInterface($maintenant ?? new DateTimeImmutable);
        $alertes = [];
        if (! in_array($d->flux, DemandeEnvoi::FLUX, true)) {
            return new VerdictEnvoi(self::FLUX_INCONNU);
        }
        $reseau = $d->flux === DemandeEnvoi::FLUX_RESEAU;

        if (($m = self::garderPays($d)) !== null) {
            return new VerdictEnvoi($m);
        }
        if (! $reseau && $d->premierContact && self::estWebmail($d->email)) {
            return new VerdictEnvoi(self::WEBMAIL_PREMIER_CONTACT);
        }
        // Flux réseau : seul le motif « personnelle » est levé. `motif` l'examine APRÈS toutes les exclusions de fiche ; l'opposition, qu'il
        // lirait ensuite, est relue juste dessous, et `nonInformes` n'a pas de sens pour un apporteur.
        $m = EligibiliteAdresse::motif(mb_strtolower(trim($d->email)), $d->occurrences, $d->nonInformes);
        if ($m !== null && ! ($reseau && $m === EligibiliteAdresse::PERSONNELLE)) {
            // Preuve du site non lue : retenue (passager), jamais un refus définitif. L'opposition prime.
            if ($m === EligibiliteAdresse::INVALIDE && EligibiliteAdresse::preuveSiteIllisible($d->email, $d->occurrences)) {
                return new VerdictEnvoi(self::oppositionSeule($d) ?? self::PREUVE_SITE_ILLISIBLE);
            }

            // Adresse d'exemple ou construite : une opposition du registre garde son motif (et arrête aussi les collègues).
            return new VerdictEnvoi(EligibiliteAdresse::laissePlaceALOpposition($m, $d->email, $d->occurrences) ? self::oppositionSeule($d) ?? $m : $m);
        }
        if (EligibiliteCampagne::peutRecevoir($d->email, 'business') === false) {
            return new VerdictEnvoi(EligibiliteAdresse::OPPOSITION);
        }
        if (self::verdictRecent($d, $maintenant) === false) {
            return new VerdictEnvoi(self::VERDICT_ABSENT);
        }
        if (($m = self::garderDomaine($d, $maintenant)) !== null) {
            return new VerdictEnvoi($m);
        }
        if (($m = self::garderListesNoires($d)) !== null) {
            return new VerdictEnvoi($m);
        }
        // R1-B : avant toute règle propre à la personne, pour qu'un mauvais espace n'arrête aucune inscription.
        if (($m = self::garderEspace($d)) !== null) {
            return new VerdictEnvoi($m);
        }
        if (! $reseau && ! ($d->sansContact && $d->repliGenerique) && ($m = self::garderArt14($d, $maintenant, $alertes)) !== null) {
            return new VerdictEnvoi($m, $alertes);
        }
        // Le délai vaut pour l'ADRESSE : `garderArt14` ne connaît que la fiche visée. Fermée en cas d'erreur : aucune exception attrapée.
        if (! $reseau && ! $d->information && app(EligibiliteInformation::class)->informationRecente($d->email, $maintenant)) {
            return new VerdictEnvoi(self::ART14_DELAI, $alertes);
        }
        if ($d->entiteLegaleExpeditrice === null || trim($d->entiteLegaleExpeditrice) === '') {
            return new VerdictEnvoi(self::ENTITE_ABSENTE, $alertes);
        }
        // R1-B : un apporteur n'a pas de segment ; un segment FOURNI reste jugé comme partout.
        if (! ($reseau && trim((string) $d->segment) === '') && ($m = self::garderSegment($d)) !== null) {
            return new VerdictEnvoi($m, $alertes);
        }
        // R13 : domaine ou organisation inscrits au registre d'opposition manuel (durcissement seul).
        if (RegistreOppositionManuel::refuse($d->workspaceId, $d->email, $d->siren)) {
            return new VerdictEnvoi(self::OPPOSITION_REGISTRE, $alertes);
        }
        // X7/B10, DERNIER contrôle de la personne : oppositions art. 21 (`rgpd_requests`), STOP et liste de refus. Placée après R13 pour que
        // les motifs rendus jusqu'ici restent identiques. Fermée en cas d'erreur : aucune exception n'est attrapée.
        if (($m = self::garderOppositions($d)) !== null) {
            return new VerdictEnvoi($m, $alertes);
        }
        // Un apporteur n'est jamais démarché. Après les oppositions, qui priment.
        if (! $reseau) {
            $apporteurs = $apporteursDejaLus ?? GardeApporteurs::lire([$d->email]);
            $m = isset($apporteurs['connues'][$d->email]) ? EligibiliteAdresse::HORS_PROSPECTION : ($apporteurs['incomplete'] ? self::EXCLUSIONS_INCOMPLETES : null);
            if ($m !== null) {
                return new VerdictEnvoi($m, $alertes);
            }
        }
        // R1-B : l'étiquette « reseau » ne suffit pas, l'apporteur est relu en base. Après les oppositions, pour ne pas les masquer.
        if ($reseau && ($m = self::garderApporteur($d)) !== null) {
            return new VerdictEnvoi($m, $alertes);
        }
        // Après TOUT le reste : ce refus passager ne masque jamais une opposition. Pas dans `garderDomaine` : les réponses aux clients y passent.
        if (DomainesReserves::contient($d->domaineExpediteur)) {
            return new VerdictEnvoi(self::DOMAINE_RESERVE_CLIENTS, $alertes);
        }

        return new VerdictEnvoi(null, $alertes);
    }

    /**
     * B3-B : les SEULS contrôles d'opposition (registre manuel R13, puis art. 21 / STOP / liste de refus), dans l'ordre de
     * `verifier`, sans les autres gardes. Sert au séquenceur à arrêter une personne opposée AVANT de reporter faute de
     * verdict d'adresse. Fermée en cas d'erreur : aucune exception attrapée.
     */
    public static function oppositionSeule(DemandeEnvoi $d): ?string
    {
        if (RegistreOppositionManuel::refuse($d->workspaceId, $d->email, $d->siren)) {
            return self::OPPOSITION_REGISTRE;
        }

        return self::garderOppositions($d);
    }

    /**
     * Les SEULS contrôles de l'expéditeur (domaine, listes noires), dans l'ordre de `verifier`. Sert à une réponse écrite par une personne à
     * quelqu'un qui nous a écrit : les règles de choix des personnes à démarcher n'y ont pas d'objet, les refus sont lus par `RefusDeRepondre`.
     */
    public static function expediteurSeul(DemandeEnvoi $d, DateTimeInterface $maintenant): ?string
    {
        return self::garderDomaine($d, DateTimeImmutable::createFromInterface($maintenant)) ?? self::garderListesNoires($d);
    }

    /** Mêmes contrôles d'opposition pour une adresse seule, sans fiche ni entreprise (essai aux témoins). Fermée en cas d'erreur. */
    public static function adresseOpposee(string $ws, string $adresse): bool
    {
        return self::oppositionSeule(new DemandeEnvoi($ws, $adresse, [], null, null, '', null, null, null)) !== null;
    }

    /**
     * Relit, AU DÉPART, ce que le filtre de création de campagne lit déjà (`StatutOpposition`, lecture seule) : demande
     * d'opposition art. 21 en cours, STOP, liste de refus. Le contexte d'espace est posé ICI : sous le rôle applicatif, la
     * RLS cache `rgpd_requests` et le reste sans lui. Aucune exception attrapée : une erreur de lecture fait échouer
     * `verifier`, donc rien ne part.
     */
    private static function garderOppositions(DemandeEnvoi $d): ?string
    {
        $statut = WorkspaceContext::run($d->workspaceId, fn () => app(StatutOpposition::class)->pourLignes(
            $d->workspaceId,
            [0 => ['email' => $d->email, 'siren' => $d->siren]],
        ));
        $motifs = $statut[0]['motifs'] ?? [];

        return match (true) {
            in_array('art21', $motifs, true) => self::OPPOSITION_ART21,
            in_array('stop', $motifs, true) => self::OPPOSITION_STOP,
            in_array('liste_refus', $motifs, true) => self::OPPOSITION_LISTE_REFUS,
            // Un refus donné par le profil LinkedIn vaut partout : une seule personne portant cette adresse suffit.
            WorkspaceContext::run($d->workspaceId, fn (): array => app(StatutOpposition::class)->liensRefuses($d->workspaceId, array_column($d->occurrences, 'linkedin_url'))) !== [] => self::OPPOSITION_REGISTRE,
            default => null,
        };
    }

    /** Espace ↔ flux. Une base illisible fait échouer `verifier` : rien ne part. */
    private static function garderEspace(DemandeEnvoi $d): ?string
    {
        $espace = DB::table('workspaces')->where('id', $d->workspaceId)->first(['slug', 'deleted_at']);
        $duReseau = $espace !== null && $espace->slug === ReseauApporteurSynchroController::ESPACE_SLUG;
        $admis = $d->flux === DemandeEnvoi::FLUX_RESEAU ? $duReseau && $espace->deleted_at === null : ! $duReseau;

        return $admis ? null : self::FLUX_HORS_ESPACE;
    }

    /**
     * L'apporteur désigné est AU CONTRAT et porte une inscription « reseau » active à CETTE adresse. Sans contexte d'espace, la
     * RLS ne rend aucune ligne : refus.
     */
    private static function garderApporteur(DemandeEnvoi $d): ?string
    {
        if ($d->apporteurId === null || ! Str::isUuid($d->apporteurId)) {
            return self::APPORTEUR_NON_PROUVE;
        }
        $lu = WorkspaceContext::run($d->workspaceId, static fn (): ?\stdClass => DB::selectOne(
            'SELECT ' . SelectionApporteurs::AU_CONTRAT . " AS au_contrat,
                    EXISTS (SELECT 1 FROM envoi_inscriptions i WHERE i.workspace_id = a.workspace_id AND i.reseau_apporteur_id = a.id
                             AND i.population = 'reseau' AND i.statut = 'active' AND i.empreinte_adresse = ?) AS inscrit
               FROM reseau_apporteurs a WHERE a.workspace_id = ? AND a.id = ?",
            [ListeSuppression::empreinte(mb_strtolower(trim($d->email))), $d->workspaceId, $d->apporteurId],
        ));
        if ($lu === null) {
            return self::APPORTEUR_NON_PROUVE;
        }
        if (! filter_var($lu->au_contrat, FILTER_VALIDATE_BOOLEAN)) {
            return self::APPORTEUR_HORS_CONTRAT;
        }

        return filter_var($lu->inscrit, FILTER_VALIDATE_BOOLEAN) ? null : self::APPORTEUR_NON_PROUVE;
    }

    /**
     * FAIL CLOSED (spec 26 § 6.4) : segment absent/vide = refus ; segment
     * sensible = refus explicite ; segment non listé = refus ; segment connu =
     * ouvert SEULEMENT si le réglage PAR ESPACE (`fonctions_espace`) l'ouvre.
     * Ni `crm.segments_ouverts` ni `Segments::OUVERTS_PAR_DEFAUT` ne comptent ici.
     */
    private static function garderSegment(DemandeEnvoi $d): ?string
    {
        $segment = $d->segment === null ? '' : mb_strtolower(trim($d->segment));
        if ($segment === '') {
            return self::SEGMENT_INCONNU;
        }
        foreach (self::SEGMENTS_SENSIBLES as $radical) {
            if (str_contains($segment, $radical)) {
                return self::SEGMENT_SENSIBLE;
            }
        }
        if (in_array($segment, [...Segments::CONNUS, Segments::ENTREPRISES], true) === false) {
            return self::SEGMENT_INCONNU;
        }

        return in_array($segment, FonctionsEspace::segmentsOuverts($d->workspaceId), true) ? null : self::SEGMENT_FERME;
    }

    private static function garderPays(DemandeEnvoi $d): ?string
    {
        $pays = $d->paysOrganisation === null ? '' : strtoupper(trim($d->paysOrganisation));
        if ($pays !== '') {
            return $pays === 'FR' ? null : self::PAYS_HORS_FRANCE;
        }

        // Pays non renseigné : seul un SIREN valide (9 chiffres + clé de Luhn) prouve la France.
        return self::sirenValide($d->siren) ? null : self::PAYS_INCONNU;
    }

    private static function verdictRecent(DemandeEnvoi $d, DateTimeImmutable $maintenant): bool
    {
        $ligne = DB::table('envoi_verdicts_adresse')
            ->where('workspace_id', $d->workspaceId)
            ->where('empreinte_adresse', ListeSuppression::empreinte(mb_strtolower(trim($d->email))))
            ->orderByDesc('verifie_le')
            ->first();

        // Le DERNIER verdict fait foi : un « invalide » récent annule un « valide » plus ancien.
        if ($ligne === null) {
            return false;
        }
        // R6 (repli sur l'adresse générale) : `risque/generique` n'est admis QUE pour une demande de repli ET si l'interrupteur de l'espace
        // est relu à « true » (échec fermé : absent, illisible ou en erreur = refus). Tout autre verdict non « valide » reste refusé.
        $repliAdmis = $ligne->verdict === 'risque' && ($ligne->motif ?? null) === 'generique'
            && $d->repliGenerique && RepliGenerique::ouvert($d->workspaceId);
        if ($ligne->verdict !== 'valide' && ! $repliAdmis) {
            return false;
        }

        // Jours CALENDAIRES de Paris : ni décalage d'heure d'été, ni fuseau de l'appelant.
        // Un verdict daté du FUTUR n'est pas une preuve : refusé.
        $verifieLe = new DateTimeImmutable((string) $ligne->verifie_le);
        if ($verifieLe->getTimestamp() > $maintenant->getTimestamp()) {
            return false;
        }

        return self::joursCalendaires($verifieLe, $maintenant) < self::VERDICT_MAX_JOURS;
    }

    private static function garderDomaine(DemandeEnvoi $d, DateTimeImmutable $maintenant): ?string
    {
        $dom = DB::table('envoi_domaines')
            ->where('workspace_id', $d->workspaceId)
            ->where('nom', mb_strtolower(trim($d->domaineExpediteur)))
            ->first();
        if ($dom === null) {
            return self::DOMAINE_INCONNU;
        }
        // V2-36d : le domaine du réseau et lui seul pour le réseau, jamais pour la prospection (flux NULL ou « lettre » : inchangé).
        if (($d->flux === DemandeEnvoi::FLUX_RESEAU) !== ($dom->flux === DemandeEnvoi::FLUX_RESEAU)) {
            return self::DOMAINE_AUTRE_FLUX;
        }

        if (filter_var($dom->liste_noire ?? false, FILTER_VALIDATE_BOOLEAN)) {
            return self::DOMAINE_LISTE_NOIRE;
        }
        // K13 : pause posée par la surveillance (listé, ou « non fiable » au-delà du délai).
        if (app(GardeListes::class)->domaineEnPause($d->workspaceId, (string) $dom->nom)) {
            return self::DOMAINE_LISTE_NOIRE;
        }

        $age = self::joursCalendaires(new DateTimeImmutable((string) $dom->achete_le, new DateTimeZone(self::FUSEAU)), $maintenant);
        if ($age < self::DOMAINE_AGE_MIN_JOURS) {
            return self::DOMAINE_TROP_JEUNE;
        }

        $paris = new DateTimeZone(self::FUSEAU);
        $jour = $maintenant->setTimezone($paris)->format('Y-m-d');
        foreach (['dmarc_verifie_le', 'spf_verifie_le', 'dkim_verifie_le'] as $col) {
            if ($dom->{$col} === null
                || (new DateTimeImmutable((string) $dom->{$col}))->setTimezone($paris)->format('Y-m-d') !== $jour) {
                return self::DOMAINE_DNS_NON_VERIFIE;
            }
        }

        return null;
    }

    /**
     * K13 : une IP d'envoi déclarée de l'espace est en pause (listée, ou « non fiable » au-delà du
     * délai). Voir `GardeListes` : le CRM ne connaît pas l'IP qui enverra, d'où la règle prudente.
     */
    private static function garderListesNoires(DemandeEnvoi $d): ?string
    {
        return app(GardeListes::class)->ipEnPause($d->workspaceId) ? self::IP_LISTE_NOIRE : null;
    }

    /** À cet instant, la personne est-elle gardée depuis 30 jours ou plus ? */
    public static function informationTardive(DateTimeInterface $collectee, DateTimeImmutable $instant): bool
    {
        return self::joursDepuisCollecte($collectee, $instant) >= self::ART14_LIMITE_JOURS;
    }

    /** Minuit (Paris) du 30e jour : à partir de cet instant, une personne jamais informée doit l'être avant toute prospection. */
    public static function informerAvant(DateTimeInterface $collectee): DateTimeImmutable
    {
        return DateTimeImmutable::createFromInterface($collectee)->setTimezone(new DateTimeZone(self::FUSEAU))->setTime(0, 0)->modify('+' . self::ART14_LIMITE_JOURS . ' days');
    }

    private static function joursDepuisCollecte(DateTimeInterface $collectee, DateTimeImmutable $instant): int
    {
        $debut = DateTimeImmutable::createFromInterface($collectee)->setTimezone($instant->getTimezone())->setTime(0, 0);

        return (int) $debut->diff($instant->setTime(0, 0))->format('%r%a');
    }

    /** @param  list<string>  $alertes */
    private static function garderArt14(DemandeEnvoi $d, DateTimeImmutable $maintenant, array &$alertes): ?string
    {
        if ($d->donneesCollecteesLe !== null && $d->donneesCollecteesLe->getTimestamp() > $maintenant->getTimestamp()) {
            return self::DATE_FUTURE;
        }
        if ($d->information) {
            // Le message d'information : le retard est sa raison d'être, rien d'autre n'est levé.
            return $d->premiereInfoLe !== null ? self::INFORMATION_DEJA_DONNEE : ($d->donneesCollecteesLe === null ? self::ART14_DATE_INCONNUE : null);
        }
        $tiersNonInforme = false;
        foreach ($d->occurrences as $o) {
            $tiersNonInforme = $tiersNonInforme || (($o['transmis_par_un_tiers'] ?? false) === true && ($o['deja_informe'] ?? false) !== true);
        }
        if (($m = self::attenteArt14($d->donneesCollecteesLe, $d->premiereInfoLe, $tiersNonInforme, $maintenant)) !== null) {
            return $m;
        }
        if (! self::informee($d->premiereInfoLe, $maintenant) && $d->donneesCollecteesLe !== null
            && self::joursDepuisCollecte($d->donneesCollecteesLe, $maintenant) >= self::ART14_ALERTE_JOURS) {
            $alertes[] = self::ART14_ALERTE;
        }

        return null;
    }

    /**
     * Art. 14 : ce qui ferme la prospection tant qu'une information reste due ou trop récente, ou null. Partagé par la porte et par
     * la sélection des destinataires (à la date du départ). `ART14_DEPASSE` et `ART14_DELAI` sont des ATTENTES : la personne n'est jamais arrêtée
     * pour cela, elle part une fois informée depuis 15 jours. Le délai propre à l'ADRESSE (`EligibiliteInformation::informationRecente`) s'y ajoute.
     */
    public static function attenteArt14(?DateTimeInterface $collectee, ?DateTimeInterface $premiereInfo, bool $tiersNonInforme, DateTimeImmutable $maintenant): ?string
    {
        if ($premiereInfo !== null && self::informee($premiereInfo, $maintenant)) {
            $info = DateTimeImmutable::createFromInterface($premiereInfo)->setTimezone($maintenant->getTimezone());
            $tardive = $collectee === null || self::informationTardive($collectee, $info);

            return $tardive && self::joursCalendaires($info, $maintenant) <= self::ART14_DELAI_JOURS ? self::ART14_DELAI : null;
        }
        // Contact transmis par un tiers : hors campagnes tant que NOTRE message ne lui a pas été livré, même avant 30 jours.
        if ($tiersNonInforme) {
            return self::ART14_TIERS_NON_INFORME;
        }
        if ($collectee === null) {
            return self::ART14_DATE_INCONNUE;
        }

        return self::informationTardive($collectee, $maintenant) ? self::ART14_DEPASSE : null;
    }

    /** Une « première information » datée du FUTUR n'a pas eu lieu : elle ne vaut pas information donnée. */
    private static function informee(?DateTimeInterface $premiereInfo, DateTimeImmutable $maintenant): bool
    {
        return $premiereInfo !== null && $premiereInfo->getTimestamp() <= $maintenant->getTimestamp();
    }
}
