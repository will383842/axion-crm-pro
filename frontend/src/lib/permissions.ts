/**
 * V1-29 — LES DROITS DU COMPTE COURANT, lus dans `/auth/me` (`permissions`, lecture seule).
 * Source unique côté serveur : `PermissionsAndRolesSeeder`. Ici on décide seulement quoi MONTRER ;
 * le serveur reste l'autorité (403 sur chaque route, y compris pour une adresse tapée à la main).
 *
 * Tant que la réponse n'est pas arrivée, ou si elle échoue : aucun droit (échec fermé).
 */
import { useQuery } from '@tanstack/react-query';
import { api } from '@/lib/api';
import { permissionsDe } from '@/features/origines/droits';

export const P = {
  voirEntreprises: 'companies.view',
  creer: 'companies.create',
  modifier: 'companies.update',
  supprimer: 'companies.delete',
  exporter: 'data.export',
  lancerCollecte: 'scraping.run',
  reglerRelais: 'proxies.config',
  voirCoordonnees: 'contacts.view_pii',
  gererUtilisateurs: 'users.manage',
  voirJournal: 'audit.view',
  gererEspace: 'workspaces.manage',
  traiterRgpd: 'rgpd.handle',
} as const;

/** Un geste, par son nom dans `P` : `droit="modifier"`. */
export type Droit = keyof typeof P;

/** Le message d'un geste réservé : le bouton reste visible, grisé, avec cette raison. */
export const RESERVE_AU_PROPRIETAIRE = 'Réservé au propriétaire';

export interface MesPermissions {
  connues: boolean;
  /** Droits pas encore reçus (faux dès que la lecture a réussi ou échoué). */
  enAttente: boolean;
  permissions: ReadonlySet<string>;
  a: (p: string | undefined) => boolean;
  /**
   * R6 — droits LUS, et celui-ci manque : le geste ou la lecture serait refusé (403), on ne le propose pas.
   * Droits attendus ou illisibles : faux. On ne retire rien sur une supposition, le serveur tranche.
   */
  refuse: (d: Droit) => boolean;
}

export function useMesPermissions(): MesPermissions {
  const { data, isPending } = useQuery<{ roles?: string[]; permissions?: string[] }>({
    queryKey: ['auth', 'me'],
    queryFn: async () => (await api.get<{ roles?: string[]; permissions?: string[] }>('/auth/me')).data,
    retry: false,
    staleTime: 5 * 60 * 1000,
  });
  const permissions = permissionsDe(data);
  const lues = Array.isArray(data?.permissions) || Array.isArray(data?.roles);
  return { connues: data !== undefined, enAttente: isPending, permissions, a: (p) => p === undefined || permissions.has(p), refuse: (d) => lues && !permissions.has(P[d]) };
}
