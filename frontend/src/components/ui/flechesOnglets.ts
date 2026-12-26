import type { KeyboardEvent } from 'react';

/** Flèches gauche et droite, Début et Fin dans une liste d'onglets : l'onglet voisin prend le focus et s'ouvre. À poser sur le `role="tablist"`. */
export function flechesOnglets(e: KeyboardEvent<HTMLElement>): void {
  const onglets = [...e.currentTarget.querySelectorAll<HTMLElement>('[role="tab"]:not([disabled])')];
  const ici = onglets.indexOf(document.activeElement as HTMLElement);
  if (ici === -1) return;
  const vers = { ArrowRight: (ici + 1) % onglets.length, ArrowLeft: (ici - 1 + onglets.length) % onglets.length, Home: 0, End: onglets.length - 1 }[e.key];
  if (vers === undefined) return;
  e.preventDefault();
  onglets[vers]?.focus();
  onglets[vers]?.click();
}
