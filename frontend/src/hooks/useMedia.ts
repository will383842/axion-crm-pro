import { useEffect, useState } from 'react';

/** Sous 640 px (le seuil `sm` de Tailwind) : les listes passent en cartes. */
export const TELEPHONE_COMPACT = '(max-width: 639px)';

/**
 * ⚠️ `matchMedia` et non `window.innerWidth` : une media query ne notifie qu'au FRANCHISSEMENT du seuil. Dans le banc,
 * `tests/setup.ts` rend toujours `matches: false` : les essais voient le tableau, sauf à remplacer `matchMedia`.
 */
export function useMedia(requete: string, avantMesure: boolean): boolean {
  const [vrai, setVrai] = useState(avantMesure);

  useEffect(() => {
    if (typeof window.matchMedia !== 'function') return;

    const mq = window.matchMedia(requete);
    const appliquer = () => setVrai(mq.matches);
    appliquer();
    mq.addEventListener('change', appliquer);

    return () => mq.removeEventListener('change', appliquer);
  }, [requete]);

  return vrai;
}
