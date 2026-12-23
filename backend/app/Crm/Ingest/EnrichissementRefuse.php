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

    public function __construct(public readonly string $motif)
    {
        parent::__construct('Enrichissement refusé : ' . $motif);
    }
}
