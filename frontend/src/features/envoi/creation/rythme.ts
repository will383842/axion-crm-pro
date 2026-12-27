/** Le rythme annoncé par l'assistant : le plafond réel du serveur (chauffe comprise), borné par le plafond saisi s'il est appliqué. */
import { useContexte } from './api';
import { planPrevu, type PlanPrevu } from './outils';
import { capacitesDe, type Saisie } from './saisie';

export function usePlanPrevu(saisie: Saisie, restant: number | null, depart: string | null): { parJour: number | null; plan: PlanPrevu | null } {
  const contexte = useContexte(saisie.capacites.boites ? saisie.boites : []);
  const plafond = capacitesDe(contexte.data).plafond && Number.isInteger(saisie.plafond) ? saisie.plafond : null;
  const serveur = contexte.data?.rythme?.jours;
  const jours = serveur ? serveur.map((n) => (plafond === null ? n : Math.min(n, plafond))) : plafond === null ? [] : [plafond];
  return {
    parJour: jours[0] ?? null,
    plan: restant === null || depart === null ? null : planPrevu(restant, saisie.sequence.map((l) => l.delai_jours), jours, depart),
  };
}
