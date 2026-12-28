/**
 * `/collectes/new` : l'assistant, vide, rempli d'après une collecte existante (`?copie=<numéro>`, « Dupliquer »), ou ouvert sur un
 * brouillon à corriger (`?modifier=<numéro>`, « Modifier »).
 */
import { useState } from 'react';
import { Link, useMatch } from '@tanstack/react-router';
import { useQuery } from '@tanstack/react-query';
import { api } from '@/lib/api';
import { classesBouton, EmptyState, QueryErrorState, ReponseVideState, Spinner } from '@/components/ui';
import { CollecteAssistantPage } from './CollecteAssistantPage';
import type { Campaign } from './types';

const numero = (brut: unknown): string | null => ((typeof brut === 'number' || typeof brut === 'string') && /^[1-9]\d{0,17}$/.test(`${brut}`) ? `${brut}` : null);

export function CollecteNouvellePage() {
  const { search } = useMatch({ strict: false });
  const { copie, modifier } = search as { copie?: unknown; modifier?: unknown };
  const aModifier = numero(modifier);
  const lue = aModifier ?? numero(copie);
  const [lecture, setLecture] = useState(0);
  const { data, error, isFetching, refetch } = useQuery({
    queryKey: ['collecte-a-reprendre', lue, lecture],
    queryFn: async () => (await api.get<Campaign>(`/collectes/${lue}`)).data,
    enabled: lue !== null,
    // Relue à chaque ouverture, jamais pendant la saisie : l'assistant ne lit ses réglages qu'une fois.
    gcTime: 0,
    staleTime: Infinity,
    retry: false,
  });

  if (lue === null) return <CollecteAssistantPage />;
  if (data && aModifier !== null && data.status !== 'draft') {
    return (
      <EmptyState
        title="Cette collecte ne se modifie plus"
        description="Seul un brouillon se modifie. Dupliquez-la pour repartir de ses réglages."
        action={<Link to="/collectes/$collecteId" params={{ collecteId: lue }} className={classesBouton('secondary')}>Voir la collecte</Link>}
      />
    );
  }
  if (data) return <CollecteAssistantPage key={`${lue}-${lecture}`} modele={data} modifier={aModifier !== null} onRecharger={() => { setLecture((n) => n + 1); }} />;
  if (isFetching) return <div className="flex h-[60vh] items-center justify-center"><Spinner /></div>;
  // Jamais un assistant vide à la place : on croirait avoir copié.
  const contexte = aModifier === null ? 'la collecte à copier' : 'la collecte à modifier';
  return error !== null
    ? <QueryErrorState error={error} contexte={contexte} onRetry={() => void refetch()} />
    : <ReponseVideState contexte={contexte} onRetry={() => void refetch()} />;
}
