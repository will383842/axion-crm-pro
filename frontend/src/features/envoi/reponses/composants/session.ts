/**
 * De qui est la mémoire de cette page ? Elle change de propriétaire à la déconnexion (la mémoire est vidée) ou quand un autre compte est relu,
 * par exemple après une déconnexion dans un autre onglet : les textes écrits s'en vont aussitôt, quel que soit l'écran affiché.
 */
import type { QueryClient } from '@tanstack/react-query';

/** Clés des textes gardés, des STOP non enregistrés, des personnes à l'écart et des envois, ici pour les oublier ensemble. */
export const BROUILLONS = ['envoi', 'brouillons-de-reponse'] as const;
export const STOPS = ['envoi', 'stops-non-enregistres'] as const;
export const ECART = ['envoi', 'personnes-a-l-ecart'] as const;
export const REPONDRE = ['envoi', 'reponses', 'repondre'] as const;

const MOI = ['auth', 'me'] as const;
/** Présente tant que la mémoire n'est pas vidée. */
const TEMOIN = ['envoi', 'session-des-reponses'] as const;
const SESSIONS = new WeakMap<QueryClient, { numero: number }>();

const compteDe = (client: QueryClient) => client.getQueryData<{ user?: { id?: string } }>(MOI)?.user?.id;
const est = (cle: readonly unknown[], voulue: readonly string[]) => cle.length === voulue.length && voulue.every((v, i) => cle[i] === v);

/** Le numéro de la session : le même tant que la mémoire est au même compte. */
export function numeroDeSession(client: QueryClient): number {
  const connue = SESSIONS.get(client);
  if (connue) return connue.numero;
  const session = { numero: 0 };
  SESSIONS.set(client, session);
  const poserTemoin = () => { client.setQueryDefaults(TEMOIN, { gcTime: Infinity }); client.setQueryData(TEMOIN, true); };
  poserTemoin();
  let compte = compteDe(client);
  client.getQueryCache().subscribe(({ type, query }) => {
    if (type === 'removed' && est(query.queryKey as readonly unknown[], TEMOIN)) {
      session.numero += 1;
      compte = undefined;
      poserTemoin();
    } else if (type === 'updated' && est(query.queryKey as readonly unknown[], MOI)) {
      const relu = compteDe(client);
      if (relu === undefined || relu === compte) return;
      const autre = compte !== undefined;
      compte = relu;
      if (!autre) return;
      session.numero += 1;
      client.setQueryData(BROUILLONS, {});
      client.setQueryData(STOPS, {});
      client.setQueryData(ECART, { personnes: [], effaces: {} });
      for (const envoi of client.getMutationCache().findAll({ mutationKey: REPONDRE })) client.getMutationCache().remove(envoi);
    }
  });
  return session.numero;
}
