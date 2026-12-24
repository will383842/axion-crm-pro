/**
 * Les STOP qui ne sont pas enregistrés, ou dont on ne sait rien, un par réponse. Hors des pages : ils se disent jusqu'au STOP réussi, à une
 * relecture qui le montre enregistré, ou à « Masquer ». En mémoire seulement, liés à la session comme les textes.
 */
import { queryOptions, skipToken, useQuery, type QueryClient } from '@tanstack/react-query';
import type { Reponse } from './libelles';
import { STOPS as CLE } from './session';

export interface StopNonEnregistre { reponse: Reponse; texte: string }
type Stops = Readonly<Record<string, StopNonEnregistre>>;

const LECTURE = queryOptions<Stops, Error, Stops, typeof CLE>({ queryKey: CLE, queryFn: skipToken, staleTime: Infinity, gcTime: Infinity });
const AUCUN: StopNonEnregistre[] = [];

export function noterStop(client: QueryClient, stop: StopNonEnregistre): void {
  client.setQueryDefaults(CLE, { gcTime: Infinity });
  client.setQueryData<Stops>(CLE, (avant = {}) => ({ ...avant, [String(stop.reponse.id)]: stop }));
}

export function oublierStop(client: QueryClient, id: string): void {
  if (client.getQueryData<Stops>(CLE)?.[id] === undefined) return;
  client.setQueryData<Stops>(CLE, (avant = {}) => Object.fromEntries(Object.entries(avant).filter(([autre]) => autre !== id)));
}

export function useStopsNonEnregistres(): StopNonEnregistre[] {
  return useQuery({ ...LECTURE, select: (tous) => Object.values(tous) }).data ?? AUCUN;
}
