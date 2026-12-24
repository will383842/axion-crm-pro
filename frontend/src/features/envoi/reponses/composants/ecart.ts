/**
 * Les personnes lues en STOP depuis l'ouverture de la session, et les textes effacés à cause d'un STOP, à dire jusqu'à « Masquer ».
 * En mémoire seulement, liés à la session. Une adresse mise à l'écart mais jamais lue ici n'y est pas : le serveur reste le dernier garde.
 */
import { queryOptions, skipToken, useQuery, type QueryClient } from '@tanstack/react-query';
import { memePersonne } from './brouillons';
import type { Reponse } from './libelles';
import { ECART as CLE } from './session';

type Personne = Pick<Reponse, 'de' | 'destinataire_id'>;
/** `arrete` : un envoi a été retenu juste avant de partir. Le texte lui-même n'est jamais gardé ici. */
export interface TexteEfface { reponse: Reponse; arrete: boolean }
interface Ecart { personnes: readonly Personne[]; effaces: Readonly<Record<string, TexteEfface>> }

const VIDE: Ecart = { personnes: [], effaces: {} };
const LECTURE = queryOptions<Ecart, Error, Ecart, typeof CLE>({ queryKey: CLE, queryFn: skipToken, staleTime: Infinity, gcTime: Infinity });
const AUCUN: TexteEfface[] = [];

const lire = (client: QueryClient) => client.getQueryData<Ecart>(CLE) ?? VIDE;
function changer(client: QueryClient, change: Partial<Ecart>): void {
  client.setQueryDefaults(CLE, { gcTime: Infinity });
  client.setQueryData<Ecart>(CLE, { ...lire(client), ...change });
}

export const aLEcart = (client: QueryClient, r: Personne) => lire(client).personnes.some((p) => memePersonne(p, r));

export function mettreALEcart(client: QueryClient, { de, destinataire_id }: Personne): void {
  const { personnes } = lire(client);
  if (!personnes.some((p) => p.de === de && p.destinataire_id === destinataire_id)) changer(client, { personnes: [...personnes, { de, destinataire_id }] });
}

export function noterEfface(client: QueryClient, efface: TexteEfface): void {
  changer(client, { effaces: { ...lire(client).effaces, [String(efface.reponse.id)]: efface } });
}

export function oublierEfface(client: QueryClient, id: string): void {
  changer(client, { effaces: Object.fromEntries(Object.entries(lire(client).effaces).filter(([autre]) => autre !== id)) });
}

export function useALEcart(r: Personne | undefined): boolean {
  return useQuery({ ...LECTURE, select: ({ personnes }) => r !== undefined && personnes.some((p) => memePersonne(p, r)) }).data ?? false;
}

export function useTextesEffaces(): TexteEfface[] {
  return useQuery({ ...LECTURE, select: ({ effaces }) => Object.values(effaces) }).data ?? AUCUN;
}
