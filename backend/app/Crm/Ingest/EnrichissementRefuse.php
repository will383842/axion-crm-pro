<?php

namespace App\Crm\Ingest;

use RuntimeException;

/**
 * MC-04 — une validation d'apporteur est refusée ; aucune fiche n'a été touchée (transaction annulée).
 * `motif` est une valeur fermée que MC-06 traduira en réponse (409 / 422), sans jamais citer d'apporteur.
 */
final class EnrichissementRefuse extends RuntimeException
{
    /** Drapeau fermé, ou colonne `charge` hors-portée (`ReseauEnrichissementIngest::ouverte()`) : rien n'est lu ni écrit. */
    public const FERME = 'canal_ferme';

    public const INTROUVABLE = 'introuvable';

    public const DEJA_DECIDEE = 'deja_decidee';

    /** Opposition trouvée au moment de valider : la charge est vidée, l'état est définitif (409 « opposee »). */
    public const OPPOSEE = 'opposee';

    /** Type média, ou candidat journaliste / apporteur : hors périmètre v1 (refus seulement). */
    public const HORS_PERIMETRE = 'hors_perimetre';

    /** Plusieurs candidats, ou clés contradictoires : un humain doit choisir une cible (ou confirmer une création). */
    public const ARBITRAGE_REQUIS = 'arbitrage_requis';

    public const CIBLE_INCONNUE = 'cible_inconnue';

    /** « Mettre à jour » alors qu'aucune fiche ne correspond : jamais une création à la place. */
    public const AUCUNE_CANDIDATE = 'aucune_candidate';

    /** Cible à la corbeille : jamais restaurée automatiquement. */
    public const FICHE_A_LA_CORBEILLE = 'fiche_a_la_corbeille';

    /** « Créer » est interdit quand un candidat certain existe. */
    public const CREATION_INTERDITE = 'creation_interdite';

    /** Entreprise à créer sans SIREN ni SIRET : une fiche a toujours une ancre. La ligne reste en file ; la rattacher à une fiche reste possible. */
    public const SIREN_REQUIS = 'siren_requis';

    /** SIREN/SIRET ou e-mail différent de celui de la fiche, ou déjà porté ailleurs ; ou personne de même nom déjà dans l'entreprise. */
    public const CONFLIT_IDENTIFIANT = 'conflit_identifiant';

    /** Le champ n'est plus vide au moment d'écrire : rien n'est écrit, à revoir. */
    public const SITUATION_CHANGEE = 'situation_changee';

    /** Rattacher sans personne transmise : rien à rattacher. */
    public const PERSONNE_ABSENTE = 'personne_absente';

    /** Champ « accepté » alors qu'il n'y a rien à trancher dessus. */
    public const CHAMP_SANS_CONFLIT = 'champ_sans_conflit';

    /** Une personne effacée est connue dans le même carnet, sous un autre nom : l'humain doit confirmer que ce n'est pas elle. La ligne reste en file. */
    public const EFFACEMENT_DANS_LE_CARNET = 'effacement_dans_le_carnet';

    /** Lot de la sélection multiple : inconnu, d'un autre compte, déjà annulé ou commencé depuis trop longtemps. */
    public const LOT_INVALIDE = 'lot_invalide';

    /** MC-05 : ce lot est déjà annulé (409). */
    public const LOT_DEJA_ANNULE = 'lot_deja_annule';

    /** MC-05 : plus de 90 jours (410). */
    public const LOT_TROP_ANCIEN = 'lot_trop_ancien';

    /** Précision : ce qui bloque est à la corbeille (fiche proche, ou qui porte déjà l'identifiant). La restaurer est un geste humain. */
    public const A_LA_CORBEILLE = 'fiche_a_la_corbeille';

    /** Précision : une entreprise proche refuse toute prospection. */
    public const ENTREPRISE_OPPOSEE = 'entreprise_opposee';

    /** @param  self::A_LA_CORBEILLE|self::ENTREPRISE_OPPOSEE|null  $precision  pour que le message dise la vraie raison */
    public function __construct(public readonly string $motif, public readonly ?string $precision = null)
    {
        parent::__construct('Enrichissement refusé : ' . $motif);
    }
}
