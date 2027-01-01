<?php

namespace App\Envoi\Sequence;

use App\Crm\Campagnes\EligibiliteAdresse;
use App\Envoi\Gardes\EnvoiAutorise;

/**
 * Table EXPLICITE refus de la porte `EnvoiAutorise` → REPORTER ou ARRÊTER.
 *
 * Une inscription arrêtée l'est pour toujours (la contrainte UNIQUE workspace/séquence/contact
 * interdit de la recréer) : on n'arrête donc que pour un fait lié à LA PERSONNE ou à sa fiche.
 * Une cause qui disparaît d'elle-même (liste noire levée, domaine qui vieillit, DNS vérifié demain)
 * ou un réglage de l'espace (domaine, entité, segment) REPORTE : l'inscription reste active,
 * l'échéance est repoussée, le message reste en base (« reporte » + motif).
 *
 * Un test de réflexion échoue si un code de refus est ajouté à la porte sans être classé ici.
 * `VERDICT_ABSENT` est classé « définitif » par défaut, avec deux exceptions décidées par le séquenceur : reporté avec
 * plafond si le DERNIER verdict est « valide » mais périmé (`Sequenceur::passager`) ; reporté SANS compteur si aucun verdict
 * n'existe encore ou si le dernier est « inconnu » (B3-B), après contrôle de l'opposition. « invalide » et « risque » restent définitifs.
 */
final class RefusSequenceur
{
    /** @var list<string> reporter */
    public const TEMPORAIRES = [
        EnvoiAutorise::DOMAINE_DNS_NON_VERIFIE,
        EnvoiAutorise::DOMAINE_LISTE_NOIRE,
        EnvoiAutorise::IP_LISTE_NOIRE,
        EnvoiAutorise::DOMAINE_TROP_JEUNE, // attente datée (l'âge ne dépend que du calendrier) : reporté SANS compteur
        EnvoiAutorise::DOMAINE_INCONNU,
        EnvoiAutorise::DOMAINE_AUTRE_FLUX, // V2-36d : réglage de l'espace, jamais un fait lié à la personne
        EnvoiAutorise::FLUX_INCONNU,
        EnvoiAutorise::FLUX_HORS_ESPACE, // R1-B : câblage ou espace, reporté SANS compteur par le séquenceur
        EnvoiAutorise::APPORTEUR_NON_PROUVE, // R1-B : au doute rien ne part ; le plafond des reports finit par arrêter
        EnvoiAutorise::ENTITE_ABSENTE,
        EnvoiAutorise::SEGMENT_FERME,
        EnvoiAutorise::ART14_DEPASSE, // à informer d'abord : attend le message d'information, SANS compteur
        EnvoiAutorise::ART14_DELAI, // attente datée : reporté SANS compteur par le séquenceur, après contrôle de l'opposition
        EnvoiAutorise::DOMAINE_RESERVE_CLIENTS, // réglage de l'espace : reporté SANS compteur lui aussi
        EnvoiAutorise::PREUVE_SITE_ILLISIBLE, // preuve du site non lue : retenue SANS compteur, jamais arrêtée
        EnvoiAutorise::EXCLUSIONS_INCOMPLETES, // liste des apporteurs incomplète : retenue SANS compteur
    ];

    /** @var list<string> parmi les TEMPORAIRES : attendre ne compte pas, sinon le plafond des reports arrêterait l'inscription pour toujours. */
    public const SANS_COMPTEUR = [EnvoiAutorise::ART14_DEPASSE, EnvoiAutorise::ART14_DELAI, EnvoiAutorise::DOMAINE_RESERVE_CLIENTS, EnvoiAutorise::FLUX_HORS_ESPACE, EnvoiAutorise::DOMAINE_TROP_JEUNE, EnvoiAutorise::PREUVE_SITE_ILLISIBLE, EnvoiAutorise::EXCLUSIONS_INCOMPLETES];

    /** @var list<string> arrêter */
    public const DEFINITIFS = [
        EnvoiAutorise::PAYS_HORS_FRANCE,
        EnvoiAutorise::PAYS_INCONNU,
        EnvoiAutorise::APPORTEUR_HORS_CONTRAT, // R1-B : fait lié à la personne
        EnvoiAutorise::WEBMAIL_PREMIER_CONTACT,
        EnvoiAutorise::VERDICT_ABSENT, // sauf verdict « valide » périmé ou absent/« inconnu » : reporté par le séquenceur (B3-B)
        EnvoiAutorise::ART14_DATE_INCONNUE,
        EnvoiAutorise::ART14_TIERS_NON_INFORME,
        EnvoiAutorise::INFORMATION_DEJA_DONNEE,
        EnvoiAutorise::DATE_FUTURE,
        EnvoiAutorise::SEGMENT_INCONNU,
        EnvoiAutorise::SEGMENT_SENSIBLE,
        EligibiliteAdresse::NON_DIFFUSIBLE,
        EligibiliteAdresse::ENTREPRISE_FERMEE,
        EligibiliteAdresse::ENTREPRISE_INDIVIDUELLE,
        EligibiliteAdresse::SITE_NON_VERIFIE,
        EligibiliteAdresse::INFORMATION_TIERS_INSUFFISANTE,
        EligibiliteAdresse::SOURCE_OSM,
        EligibiliteAdresse::INVALIDE,
        EligibiliteAdresse::NON_VERIFIEE,
        EligibiliteAdresse::PERSONNELLE,
        EligibiliteAdresse::DEJA_INFORMEE,
        EligibiliteAdresse::OPPOSITION,
        EnvoiAutorise::OPPOSITION_REGISTRE, // R13 : domaine ou organisation au registre manuel, levée = décision humaine
        EnvoiAutorise::OPPOSITION_ART21, // X7/B10 : demande art. 21 en cours, levée = décision humaine
        EnvoiAutorise::OPPOSITION_STOP,
        EnvoiAutorise::OPPOSITION_LISTE_REFUS,
        EligibiliteAdresse::ADRESSE_PARTAGEE,
        EligibiliteAdresse::FICHE_CONSOLE,
        EligibiliteAdresse::HORS_PROSPECTION, // apporteur du réseau : fait lié à la personne
    ];

    /**
     * Code GARDÉ EN BASE à la place d'un motif qu'un espace n'a pas à lire (voir `ApporteursDuDemandeur::lisibleDepuis`). La porte ne le
     * rend jamais : le séquenceur l'écrit, pour un arrêt définitif et sans effet sur l'adresse ni sur l'entreprise.
     */
    public const ECARTEE = 'adresse_ecartee';

    public static function temporaire(string $motif): bool
    {
        return in_array($motif, self::TEMPORAIRES, true);
    }
}
