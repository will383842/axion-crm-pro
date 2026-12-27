/** Listes à curseur : « Afficher la suite », et reprise du nombre de pages gardé dans l'adresse après un rechargement ou un retour. */
import { useEffect } from 'react';
import type { InfiniteData, UseInfiniteQueryResult } from '@tanstack/react-query';
import { Button } from '@/components/ui';

/** Pages rechargées d'office au plus (50 fiches chacune) : une adresse trafiquée ne lance pas des milliers de lectures. */
const REPRISE_MAX = 40;

export function AfficherLaSuite({ liste, page, allerPage, affichees }: { liste: UseInfiniteQueryResult<InfiniteData<unknown>>; page: number; allerPage: (page: number) => void; affichees: number }) {
  const lues = liste.data?.pages.length ?? 0;
  const { hasNextPage, isFetching, isPlaceholderData, isFetchNextPageError, fetchNextPage } = liste;
  useEffect(() => {
    if (hasNextPage && !isFetching && !isPlaceholderData && !isFetchNextPageError && lues < Math.min(page, REPRISE_MAX)) void fetchNextPage();
  }, [hasNextPage, isFetching, isPlaceholderData, isFetchNextPageError, lues, page, fetchNextPage]);

  if (!hasNextPage && lues <= 1) return null;
  return (
    <div className="flex flex-wrap items-center justify-center gap-3 border-t border-slate-100 p-3">
      <span role="status" className="text-xs text-slate-600">{affichees} {affichees > 1 ? 'fiches affichées' : 'fiche affichée'}</span>
      {hasNextPage ? (
        <Button variant="secondary" loading={liste.isFetchingNextPage} onClick={() => { allerPage(lues + 1); void fetchNextPage(); }}>
          Afficher la suite
        </Button>
      ) : null}
      {isFetchNextPageError ? <span role="alert" className="text-sm text-rose-700">La suite n’a pas pu être chargée. Réessayez.</span> : null}
    </div>
  );
}
