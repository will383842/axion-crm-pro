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
  modifier: 'companies.update',
  voirCoordonnees: 'contacts.view_pii',
  gererUtilisateurs: 'users.manage',
  voirJournal: 'audit.view',
  gererEspace: 'workspaces.manage',
  traiterRgpd: 'rgpd.handle',
} as const;

/** Le message d'un geste réservé : le bouton reste visible, grisé, avec cette raison. */
export const RESERVE_AU_PROPRIETAIRE = 'Réservé au propriétaire';

export function useMesPermissions(): { connues: boolean; permissions: ReadonlySet<string>; a: (p: string | undefined) => boolean } {
  const { data } = useQuery<{ roles?: string[]; permissions?: string[] }>({
    queryKey: ['auth', 'me'],
    queryFn: async () => (await api.get<{ roles?: string[]; permissions?: string[] }>('/auth/me')).data,
    retry: false,
    staleTime: 5 * 60 * 1000,
  });
  const permissions = permissionsDe(data);
  return { connues: data !== undefined, permissions, a: (p) => p === undefined || permissions.has(p) };
}
