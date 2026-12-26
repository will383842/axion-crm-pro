import { useRef } from 'react';

/**
 * Un geste, une demande. Deux clics rapprochés partent avant que le bouton soit grisé : le second est ignoré tant que `liberer` n'est pas
 * appelé (à la réponse, ou jamais si le geste ne se refait pas). `cle` : l'objet du geste, si l'écran en montre plusieurs.
 */
export function useUneFois() {
  const partis = useRef(new Set<string | number>());
  return {
    lancer: (envoyer: () => void, cle: string | number = '') => {
      if (partis.current.has(cle)) return;
      partis.current.add(cle);
      envoyer();
    },
    liberer: (cle: string | number = '') => { partis.current.delete(cle); },
  };
}
