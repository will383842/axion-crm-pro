/**
 * Lectures dont le serveur n'a pas (encore) le résultat.
 *
 *  - `refuserDegrade` : une réponse 200 marquée `degraded` veut dire « je n'ai pas pu lire la base ». Prise au pied de la
 *    lettre, sa liste vide s'affiche « 0 ». On la rend pour ce qu'elle est : un échec, avec « Réessayer ».
 *  - `relireSiInconnu` : sur une très grande base, un total ou un compteur peut arriver `null` (calcul en cours côté
 *    serveur). On relit quelques fois, puis on s'arrête : l'écran dit alors « — ».
 */
import { LectureDegradee } from './api';

export function refuserDegrade<T>(reponse: T): T {
  if (typeof reponse === 'object' && reponse !== null && (reponse as { degraded?: unknown }).degraded === true) throw new LectureDegradee();
  return reponse;
}

export const DELAI_RELECTURE_MS = 4_000;
const RELECTURES_MAX = 15;

/** Encore des relectures à faire ? `lectures` : nombre de réponses déjà reçues (`dataUpdateCount`). */
export const relectureEnCours = (lectures: number): boolean => lectures < RELECTURES_MAX;

export function relireSiInconnu(inconnu: boolean, lectures: number): number | false {
  return inconnu && relectureEnCours(lectures) ? DELAI_RELECTURE_MS : false;
}
