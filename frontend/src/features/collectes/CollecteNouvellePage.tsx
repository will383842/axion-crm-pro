/** `/collectes/new` : l'assistant, vide, ou rempli d'après une collecte existante (`?copie=<numéro>`, bouton « Dupliquer »). */
import { useQuery } from '@tanstack/react-query';
import { useMatch } from '@tanstack/react-router';
import { api } from '@/lib/api';
import { QueryErrorState, ReponseVideState, Spinner } from '@/components/ui';
import { CollecteAssistantPage } from './CollecteAssistantPage';
import type { Campaign } from './types';

export function CollecteNouvellePage() {
  const { search } = useMatch({ strict: false });
  const { copie: brut } = search as { copie?: unknown };
  const copie = (typeof brut === 'number' || typeof brut === 'string') && /^[1-9]\d{0,17}$/.test(`${brut}`) ? `${brut}` : null;
  const { data, error, isFetching, refetch } = useQuery({
    queryKey: ['collecte-a-copier', copie],
    queryFn: async () => (await api.get<Campaign>(`/collectes/${copie}`)).data,
    enabled: copie !== null,
    // Relue à chaque ouverture, jamais pendant la saisie : l'assistant ne lit ses réglages qu'une fois.
    gcTime: 0,
    staleTime: Infinity,
    retry: false,
  });

  if (copie === null) return <CollecteAssistantPage />;
  if (data) return <CollecteAssistantPage key={copie} modele={data} />;
  if (isFetching) return <div className="flex h-[60vh] items-center justify-center"><Spinner /></div>;
  // Jamais un assistant vide à la place : on croirait avoir copié.
  return error !== null
    ? <QueryErrorState error={error} contexte="la collecte à copier" onRetry={() => void refetch()} />
    : <ReponseVideState contexte="la collecte à copier" onRetry={() => void refetch()} />;
}
