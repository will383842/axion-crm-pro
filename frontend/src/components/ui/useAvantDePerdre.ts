import { useEffect, useRef } from 'react';
import { useBlocker } from '@tanstack/react-router';

export const ABANDONNER = 'Votre saisie n’est pas enregistrée. L’abandonner ?';

/**
 * t11 — tant que `aPerdre`, changer de page ou fermer l'onglet pose la question. `garder(fermer)` la pose aussi avant de fermer une
 * fenêtre ; `oublier()` la lève quand la saisie vient d'être enregistrée et que l'écran change de lui-même.
 */
export function useAvantDePerdre(aPerdre: boolean): { garder: (fermer: () => void) => () => void; oublier: () => void } {
  const perdre = useRef(aPerdre);
  useEffect(() => { perdre.current = aPerdre; }, [aPerdre]);
  useBlocker({
    enableBeforeUnload: () => perdre.current,
    shouldBlockFn: ({ current, next }) => current.pathname !== next.pathname && perdre.current && !window.confirm(ABANDONNER),
  });
  return {
    garder: (fermer) => () => { if (!perdre.current || window.confirm(ABANDONNER)) fermer(); },
    oublier: () => { perdre.current = false; },
  };
}
