/**
 * Les STOP qui ne sont pas enregistrés, ou dont on ne sait rien, un par réponse ; et leur extension à l'organisation, tant qu'elle n'est pas
 * confirmée. Hors des pages : ils se disent jusqu'au geste réussi, à une relecture qui le montre enregistré, ou à « Masquer ». En mémoire seulement, liés à la session comme les textes.
 */
import { queryOptions, skipToken, useQuery, type QueryClient } from '@tanstack/react-query';
import { EXTENSION, EXTENSION_NON_CONFIRMEE, type Reponse } from './libelles';
import { STOPS as CLE } from './session';

export interface StopNonEnregistre { reponse: Reponse; texte: string; /** L'extension à l'organisation était demandée. */ etendue: boolean }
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

/** Cette réponse est relue en STOP : il est enregistré. Son extension, elle, se dit encore si la relecture ne la montre pas. */
export function stopRelu(client: QueryClient, reponse: Reponse): void {
  const id = String(reponse.id);
  const note = client.getQueryData<Stops>(CLE)?.[id];
  if (note === undefined) return;
  const etat = reponse.extension_stop?.etat;
  // Impossible : la redemander ne servirait à rien, et « Traitées » n'offre pas de bouton pour le faire.
  const texte = etat === 'sans_siren' || etat === 'entreprise_inconnue' ? EXTENSION[etat] : EXTENSION_NON_CONFIRMEE;
  if (!note.etendue || etat === 'enregistree') oublierStop(client, id);
  else if (note.texte !== texte) noterStop(client, { ...note, texte });
}

export function useStopsNonEnregistres(): StopNonEnregistre[] {
  return useQuery({ ...LECTURE, select: (tous) => Object.values(tous) }).data ?? AUCUN;
}
