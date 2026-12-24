import { useCallback, useSyncExternalStore } from 'react';
import { useQueryClient, type QueryKey } from '@tanstack/react-query';
import { relectureEnCours } from '@/lib/lecture';

/**
 * Attend-on encore le chiffre de cette lecture ? S'abonne à la lecture elle-même : après la dernière relecture, la réponse est
 * identique à la précédente, React Query ne redessine donc pas l'écran, et le squelette resterait affiché pour toujours.
 */
export function useAttente(queryKey: QueryKey): boolean {
  const cache = useQueryClient().getQueryCache();
  const abonner = useCallback((prevenir: () => void) => cache.subscribe(prevenir), [cache]);
  return useSyncExternalStore(abonner, () => relectureEnCours(cache.find({ queryKey, exact: true })));
}
