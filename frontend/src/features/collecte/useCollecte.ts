import { useQuery } from '@tanstack/react-query';
import { api } from '@/lib/api';
import type { PassagesReponse, SystemesReponse } from './types';

export const CLE_SYSTEMES = ['collecte', 'systemes'] as const;

export function useSystemesCollecte() {
  return useQuery({
    queryKey: CLE_SYSTEMES,
    queryFn: async () => (await api.get<SystemesReponse>('/collecte/systemes')).data,
    staleTime: 15_000,
  });
}

export function usePassagesDuSysteme(cle: string) {
  return useQuery({
    queryKey: ['collecte', 'passages', cle],
    queryFn: async () => (await api.get<PassagesReponse>(`/collecte/systemes/${encodeURIComponent(cle)}/passages`)).data,
    // Tant qu'un passage lancé à l'écran tourne, on relit pour voir sa fin.
    refetchInterval: (requete) => (requete.state.data?.en_cours ? 5_000 : false),
  });
}
