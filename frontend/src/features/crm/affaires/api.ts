import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { api } from '@/lib/api';
import type { Affaire, EtapeAffaire, ReponseAffaires } from './etapes';

export const CLE_AFFAIRES = ['crm', 'affaires'] as const;

export function useAffaires() {
  return useQuery({
    queryKey: CLE_AFFAIRES,
    queryFn: async ({ signal }) => (await api.get<ReponseAffaires>('/crm/affaires', { signal })).data,
  });
}

/**
 * `onRefus` est posé sur la mutation, pas sur `mutate()` : React Query n'appelle le rappel de `mutate()` que pour le
 * DERNIER geste, et le refus d'un déplacement suivi d'un autre resterait muet.
 */
export function useDeplacerAffaire(onRefus?: (e: unknown) => void) {
  const client = useQueryClient();
  return useMutation({
    mutationFn: async ({ id, etape, raison_perte }: { id: string; etape: EtapeAffaire; raison_perte?: string }) =>
      (await api.patch<Affaire>(`/crm/affaires/${id}`, { etape, raison_perte })).data,
    onError: (e) => onRefus?.(e),
    // Sans attendre la relecture : l'échec se dit tout de suite.
    onSettled: () => { void client.invalidateQueries({ queryKey: CLE_AFFAIRES }); },
  });
}
