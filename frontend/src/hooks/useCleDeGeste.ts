import { useRef } from 'react';

/**
 * La clé d'un geste d'écriture : un double clic envoie deux fois la même, le serveur n'agit qu'une fois et rend deux fois le même
 * compte rendu (`App\Support\UnSeulGeste`). La clé suit le contenu envoyé : une saisie modifiée est un autre geste.
 * `terminer()` : refaire exprès le même geste, une fois le premier réussi, en est un nouveau.
 */
export function useCleDeGeste() {
  const geste = useRef<{ contenu: string; cle: string } | null>(null);
  return {
    pour: (contenu: unknown): { headers: { 'Idempotency-Key': string } } => {
      const texte = JSON.stringify(contenu);
      if (geste.current?.contenu !== texte) geste.current = { contenu: texte, cle: crypto.randomUUID() };
      return { headers: { 'Idempotency-Key': geste.current.cle } };
    },
    terminer: () => { geste.current = null; },
  };
}
