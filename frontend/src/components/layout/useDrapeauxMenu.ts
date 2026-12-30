/**
 * V1-29 — les drapeaux et les droits qui décident ce que le menu montre, pour tout composant qui doit
 * montrer EXACTEMENT les mêmes pages que lui (la recherche Ctrl+K). Mêmes sources que `MenuDeuxNiveaux.tsx` :
 * console v2, vivier, propriétaire, file LinkedIn, Envoi ; droits lus dans `/auth/me`.
 * Même clé de requête pour la file LinkedIn : une seule sonde, partagée.
 */
import { useQuery } from '@tanstack/react-query';
import { api } from '@/lib/api';
import { useConsoleFeatures, useConsoleFeaturesQuery } from '@/features/crm-console/useConsoleFeatures';
import { useEstOwner } from '@/features/propositions/useEstOwner';
import { useProduitsVisibles } from '@/features/socle/produits/useProduits';
import { useMesPermissions } from '@/lib/permissions';
import { DRAPEAUX_FERMES, type DrapeauxMenu } from './navigationRegistre';

/**
 * LI-D2 — l'entrée « File LinkedIn » n'existe que si le serveur sert la file : 404 (module absent), refus ou
 * erreur quelconque => pas d'entrée (échec fermé). Lecture seule, aucun effet.
 */
export async function fileLinkedinDisponible(): Promise<boolean> {
  try {
    await api.get('/prospection-linkedin/file');
    return true;
  } catch {
    return false;
  }
}

/**
 * R1 — la seule sonde de la file LinkedIn, partagée par les menus et Ctrl+K. Elle ne part pas si le compte n'a pas
 * le droit de lire la file (403) ni si le serveur l'annonce éteinte (404). La clé porte l'espace : jamais la réponse
 * d'un espace pour un autre.
 */
export function useFileLinkedin(actif = true): boolean {
  const { refuse } = useMesPermissions();
  const features = useConsoleFeaturesQuery();
  const { data: moi } = useQuery<{ user?: { current_workspace_id?: string | null } }>({
    queryKey: ['auth', 'me'],
    queryFn: async () => (await api.get<{ user?: { current_workspace_id?: string | null } }>('/auth/me')).data,
    retry: false,
    staleTime: 5 * 60_000,
  });
  const espace = moi?.user?.current_workspace_id ?? null;
  const fermee = refuse('gererEspace') || features.data?.lectures?.linkedin === false;
  const { data } = useQuery({
    queryKey: ['menu', 'prospection-linkedin-disponible', espace],
    queryFn: fileLinkedinDisponible,
    enabled: actif && espace !== null && !features.isPending && !fermee,
    retry: false,
    staleTime: 5 * 60_000,
    refetchOnWindowFocus: false,
  });
  return !fermee && data === true;
}

export function useDrapeauxMenu(actif = true): { drapeaux: DrapeauxMenu; permissions: ReadonlySet<string> } {
  const features = useConsoleFeatures();
  const owner = useEstOwner();
  const visibles = useProduitsVisibles();
  const { permissions } = useMesPermissions();
  const linkedin = useFileLinkedin(actif);
  return {
    drapeaux: {
      ...DRAPEAUX_FERMES,
      console_v2: features.console_v2,
      vivier: features.universes?.vivier === true,
      owner,
      linkedin,
      envoi: visibles.envoi,
      apporteurs_reseau: features.universes?.apporteurs === true,
      a_valider: features.lectures?.a_valider === true,
    },
    permissions,
  };
}
