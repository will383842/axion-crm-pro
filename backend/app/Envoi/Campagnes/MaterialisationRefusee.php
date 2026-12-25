<?php

namespace App\Envoi\Campagnes;

/**
 * Matérialisation d'une campagne refusée (lot X1-L4-B). `motif` est un code stable ; `reessayable` dit si le même appel peut réussir plus tard.
 * Jamais de QueryException brute : `erreur_base` garde l'exception d'origine en `getPrevious()`.
 *
 * Motifs : reglage_non_applique, statut_non_materialisable, cible_non_supportee, population_non_ouverte, exclusions_illisibles, campagne_introuvable (non réessayables),
 * segment_incomplet (segment en calcul ou calcul pas allé au bout), plafond_nul, horizon_plein, concurrence, lecture_impossible, construction_a_reessayer, registre_indisponible (registre des envois illisible, ou clé d'empreinte absente : le message le dit) (réessayables), erreur_base.
 * Aucun de ces motifs n'est écrit dans la ligne de matérialisation (la liste fermée de la base ne les connaît pas) : rien n'est écrit.
 */
final class MaterialisationRefusee extends \RuntimeException
{
    public function __construct(public readonly string $motif, public readonly bool $reessayable, string $message, ?\Throwable $prev = null)
    {
        parent::__construct($message, 0, $prev);
    }
}
