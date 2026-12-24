/**
 * Les textes écrits et pas encore partis, un par réponse. En mémoire seulement (celle de React Query, vidée à la déconnexion), jamais dans le
 * stockage du navigateur : ils survivent au changement de réponse et de page, pas au rechargement.
 */
import { queryOptions, skipToken, useQuery, type QueryClient } from '@tanstack/react-query';
import type { Reponse } from './libelles';
import { BROUILLONS as CLE, numeroDeSession } from './session';

export interface Brouillon {
  /** Pour nommer la personne, et la mettre à l'écart, même si la réponse a quitté la liste. */
  reponse?: Reponse | undefined;
  corps: string;
  raccourciId: string | undefined;
  collegue: string;
}
type Brouillons = Readonly<Record<string, Brouillon>>;

// À part des réponses : relire celles-ci ne touche pas aux textes.
const LECTURE = queryOptions<Brouillons, Error, Brouillons, typeof CLE>({ queryKey: CLE, queryFn: skipToken, staleTime: Infinity, gcTime: Infinity });
const AUCUNE: Reponse[] = [];
const AUCUN_ID: string[] = [];

export const lireBrouillon = (client: QueryClient, id: string) => client.getQueryData<Brouillons>(CLE)?.[id];

export function garderBrouillon(client: QueryClient, id: string, brouillon: Brouillon): void {
  numeroDeSession(client); // Dès le premier texte, un changement de compte l'oublie.
  client.setQueryData<Brouillons>(CLE, (avant = {}) => ({ ...avant, [id]: brouillon }));
}

/** `corps` : seulement si c'est encore ce texte-là (complété pendant l'envoi, il reste). */
export function oublierBrouillon(client: QueryClient, id: string, corps?: string): void {
  const garde = lireBrouillon(client, id);
  if (garde === undefined || (corps !== undefined && garde.corps.trim() !== corps)) return;
  client.setQueryData<Brouillons>(CLE, (avant = {}) => Object.fromEntries(Object.entries(avant).filter(([autre]) => autre !== id)));
}

type Personne = Pick<Reponse, 'de' | 'destinataire_id'>;
/** Même adresse, ou même fiche. */
export const memePersonne = (a: Personne, b: Personne) =>
  a.de.trim().toLowerCase() === b.de.trim().toLowerCase() || (a.destinataire_id !== null && a.destinataire_id === b.destinataire_id);

/** Les réponses de la même personne qui ont une saisie en mémoire. */
export function saisiesDeLaPersonne(client: QueryClient, reponse: Reponse): string[] {
  return Object.entries(client.getQueryData<Brouillons>(CLE) ?? {})
    .filter(([, { reponse: r }]) => r !== undefined && memePersonne(r, reponse))
    .map(([id]) => id);
}

/** Cette réponse a-t-elle un texte gardé ? Ne change pas à chaque frappe. */
export function useBrouillonGarde(id: string): boolean {
  return useQuery({ ...LECTURE, select: (tous) => tous[id] !== undefined }).data ?? false;
}

/** Les réponses qui ont un texte gardé (jamais le texte lui-même). */
export function useReponsesAvecTexte(): Reponse[] {
  return useQuery({ ...LECTURE, select: (tous) => Object.values(tous).flatMap((b) => (b.corps.trim() === '' || b.reponse === undefined ? [] : [b.reponse])) }).data ?? AUCUNE;
}

/** Les réponses dont la saisie est encore en mémoire, vide ou non. */
export function useSaisiesGardees(): string[] {
  return useQuery({ ...LECTURE, select: (tous) => Object.keys(tous) }).data ?? AUCUN_ID;
}
