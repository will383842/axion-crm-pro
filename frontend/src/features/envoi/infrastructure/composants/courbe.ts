import type { Chauffe } from './api';

/** Jours d'envoi effectifs comptés par semaine (jours ouvrés) : hypothèse d'affichage, la table des paliers reste la vérité. */
export const JOURS_PAR_SEMAINE = 5;
export const NB_SEMAINES = 12;

export interface LigneSemaine { semaine: number; palier: string; total_jour: number }

/**
 * Montée sur 12 semaines, déduite de la table des paliers du serveur : à la fin de la semaine N, la ressource a cumulé
 * N × 5 jours d'envoi. Une seule lecture, jamais de geste ; le dernier palier n'a pas de fin et prolonge la courbe.
 */
export function courbe12Semaines(paliers: Chauffe['paliers']): LigneSemaine[] {
  if (paliers.length === 0) return [];
  const triee = [...paliers].sort((a, b) => a.jours_min - b.jours_min);
  const dernier = triee[triee.length - 1]!;
  return Array.from({ length: NB_SEMAINES }, (_, i) => {
    const jour = (i + 1) * JOURS_PAR_SEMAINE;
    const p = triee.find((x) => jour >= x.jours_min && jour <= x.jours_max) ?? dernier;
    return { semaine: i + 1, palier: p.palier, total_jour: p.total_jour };
  });
}
