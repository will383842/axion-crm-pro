/**
 * Les textes écrits et pas encore partis, un par réponse. En mémoire seulement (celle de React Query, vidée à la déconnexion), jamais dans le
 * stockage du navigateur : ils survivent au changement de réponse et de page, pas au rechargement.
 */
import { queryOptions, skipToken, useQuery, type QueryClient } from '@tanstack/react-query';
import type { Reponse } from './libelles';

export interface Brouillon {
  /** Pour nommer la personne, et la mettre à l'écart, même si la réponse a quitté la liste. */
  reponse?: Reponse | undefined;
  corps: string;
  raccourciId: string | undefined;
  collegue: string;
}
type Brouillons = Readonly<Record<string, Brouillon>>;

const CLE = ['envoi', 'brouillons-de-reponse'] as const;
// À part des réponses : relire celles-ci ne touche pas aux textes.
const LECTURE = queryOptions<Brouillons, Error, Brouillons, typeof CLE>({ queryKey: CLE, queryFn: skipToken, staleTime: Infinity, gcTime: Infinity });
const AUCUNE: Reponse[] = [];

export const lireBrouillon = (client: QueryClient, id: string) => client.getQueryData<Brouillons>(CLE)?.[id];

export function garderBrouillon(client: QueryClient, id: string, brouillon: Brouillon): void {
  client.setQueryData<Brouillons>(CLE, (avant = {}) => ({ ...avant, [id]: brouillon }));
}

/** `corps` : seulement si c'est encore ce texte-là (complété pendant l'envoi, il reste). */
export function oublierBrouillon(client: QueryClient, id: string, corps?: string): void {
  const garde = lireBrouillon(client, id);
  if (garde === undefined || (corps !== undefined && garde.corps.trim() !== corps)) return;
  client.setQueryData<Brouillons>(CLE, (avant = {}) => Object.fromEntries(Object.entries(avant).filter(([autre]) => autre !== id)));
}

/** Cette réponse a-t-elle un texte gardé ? Ne change pas à chaque frappe. */
export function useBrouillonGarde(id: string): boolean {
  return useQuery({ ...LECTURE, select: (tous) => tous[id] !== undefined }).data ?? false;
}

/** Les réponses qui ont un texte gardé (jamais le texte lui-même). */
export function useReponsesAvecTexte(): Reponse[] {
  return useQuery({ ...LECTURE, select: (tous) => Object.values(tous).flatMap((b) => (b.corps.trim() === '' || b.reponse === undefined ? [] : [b.reponse])) }).data ?? AUCUNE;
}
