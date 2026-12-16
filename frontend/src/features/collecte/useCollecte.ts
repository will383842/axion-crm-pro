import { useQuery } from '@tanstack/react-query';
import { api } from '@/lib/api';
import type { PassageJournal, SystemesReponse } from './types';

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
    queryFn: async () => (await api.get<{ data: PassageJournal[] }>(`/collecte/systemes/${encodeURIComponent(cle)}/passages`)).data,
  });
}
