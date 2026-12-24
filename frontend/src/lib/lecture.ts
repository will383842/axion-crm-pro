/**
 * Lectures dont le serveur n'a pas (encore) le résultat.
 *
 *  - `refuserDegrade` : une réponse 200 marquée `degraded` veut dire « je n'ai pas pu lire la base ». Prise au pied de la
 *    lettre, sa liste vide s'affiche « 0 ». On la rend pour ce qu'elle est : un échec, avec « Réessayer ».
 *  - `relireSiBesoin` : sur une très grande base, un total ou un compteur peut arriver `null` (calcul en cours côté
 *    serveur) ou ancien, avec sa date. On relit quelques fois, puis on s'arrête.
 */
import { LectureDegradee } from './api';

export function refuserDegrade<T>(reponse: T): T {
  if (typeof reponse === 'object' && reponse !== null && (reponse as { degraded?: unknown }).degraded === true) throw new LectureDegradee();
  return reponse;
}

export const DELAI_RELECTURE_MS = 4_000;
const RELECTURES_MAX = 15;

/** Ce que React Query passe à `refetchInterval`, réduit à ce qui sert ici. */
interface LectureSuivie { state: { dataUpdateCount: number; errorUpdateCount: number } }

/** Pour chaque lecture à refaire : le nombre de réponses déjà reçues quand l'attente a commencé. */
const debuts = new WeakMap<object, number>();
const reponses = (lecture: LectureSuivie): number => lecture.state.dataUpdateCount + lecture.state.errorUpdateCount;

/** Attend-on encore ? Faux après quinze relectures sans résultat (une minute environ) : l'écran dit alors « — ». */
export function relectureEnCours(lecture: LectureSuivie | undefined): boolean {
  const debut = lecture === undefined ? undefined : debuts.get(lecture);
  return lecture === undefined || debut === undefined || reponses(lecture) - debut < RELECTURES_MAX;
}

/** Cadence de relecture d'un chiffre inconnu ou ancien ; `false` dès qu'il est à jour, ou après quinze essais. */
export function relireSiBesoin(lecture: LectureSuivie, besoin: boolean): number | false {
  if (!besoin) {
    debuts.delete(lecture);
    return false;
  }
  if (!debuts.has(lecture)) debuts.set(lecture, reponses(lecture));
  return relectureEnCours(lecture) ? DELAI_RELECTURE_MS : false;
}

/** Ce que le serveur dit d'un total : `null` = inconnu ; `calcule_le` = sa date ; `a_relire` = ancien ou inconnu, redemander. */
export interface MetaDatee { total?: number | null; calcule_le?: string | null; a_relire?: boolean }
export const totalARelire = (meta: MetaDatee | undefined): boolean => meta !== undefined && (meta.total === null || meta.a_relire === true);
