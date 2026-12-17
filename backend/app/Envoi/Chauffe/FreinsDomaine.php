<?php

namespace App\Envoi\Chauffe;

/**
 * ENV-FREINS — freins PAR DOMAINE d'envoi et EN TAUX : fonctions PURES (ni base ni horloge), testables aux bornes.
 * Un domaine fautif est mis en pause SEUL ; le frein global ({@see Freins}) reste actif, inchangé, en plus. Une seule
 * décision par domaine (la plus sévère d'abord). Aucune ouverture mesurée.
 */
final class FreinsDomaine
{
    /**
     * @param  array{envoyes7j: int, plaintes7j: int, rebonds7j: int, rebondsJour: int, refus57x24h: int, stop7j: int, temoin: bool}  $m
     * @return string|null motif {@see DecisionFrein} (DOMAINE_*), ou null
     */
    public static function decider(array $m): ?string
    {
        if ($m['temoin']) {
            return DecisionFrein::DOMAINE_TEMOIN;
        }
        if ($m['envoyes7j'] >= Seuils::DOMAINE_PLAINTES_ENVOIS_MIN && $m['plaintes7j'] / $m['envoyes7j'] > Seuils::DOMAINE_PLAINTES_TAUX_MAX) {
            return DecisionFrein::DOMAINE_PLAINTES;
        }
        if (Freins::rebondsDurs($m['envoyes7j'], $m['rebonds7j'], $m['rebondsJour']) !== null) {
            return DecisionFrein::DOMAINE_REBONDS; // mêmes seuils que le frein global (2 % dès 100 envois ; 3 dans la journée), par domaine
        }
        if ($m['refus57x24h'] >= Seuils::DOMAINE_REFUS_57X_MAX) {
            return DecisionFrein::DOMAINE_REFUS_57X;
        }
        if ($m['envoyes7j'] >= Seuils::DOMAINE_STOP_ENVOIS_MIN && $m['stop7j'] / $m['envoyes7j'] > Seuils::DOMAINE_STOP_TAUX_MAX) {
            return DecisionFrein::DOMAINE_STOP;
        }

        return null;
    }
}
