/**
 * V1-29 — les drapeaux et les droits qui décident ce que le menu montre, pour tout composant qui doit
 * montrer EXACTEMENT les mêmes pages que lui (la recherche Ctrl+K). Mêmes sources que `Sidebar.tsx` :
 * console v2, vivier, propriétaire, file LinkedIn, Envoi ; droits lus dans `/auth/me`.
 * Même clé de requête pour la file LinkedIn : une seule sonde, partagée.
 */
import { useQuery } from '@tanstack/react-query';
import { api } from '@/lib/api';
import { useConsoleFeatures } from '@/features/crm-console/useConsoleFeatures';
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

export function useDrapeauxMenu(actif = true): { drapeaux: DrapeauxMenu; permissions: ReadonlySet<string> } {
  const features = useConsoleFeatures();
  const owner = useEstOwner();
  const visibles = useProduitsVisibles();
  const { permissions } = useMesPermissions();
  const { data: moi } = useQuery<{ user?: { current_workspace_id?: string | null } }>({
    queryKey: ['auth', 'me'],
    queryFn: async () => (await api.get<{ user?: { current_workspace_id?: string | null } }>('/auth/me')).data,
    retry: false,
    staleTime: 5 * 60_000,
  });
  const espaceCourant = moi?.user?.current_workspace_id ?? null;
  const { data: linkedin } = useQuery({
    queryKey: ['menu', 'prospection-linkedin-disponible', espaceCourant],
    queryFn: fileLinkedinDisponible,
    enabled: actif && espaceCourant !== null,
    retry: false,
    staleTime: 5 * 60_000,
    refetchOnWindowFocus: false,
  });
  return {
    drapeaux: {
      ...DRAPEAUX_FERMES,
      console_v2: features.console_v2,
      vivier: features.universes?.vivier === true,
      owner,
      linkedin: linkedin === true,
      envoi: visibles.envoi,
    },
    permissions,
  };
}
