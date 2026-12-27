/** Temps restant pour annuler une validation : l'échéance vient du serveur, l'heure aussi (celle de l'appareil ne sert qu'à décompter). */
import { useEffect, useState } from 'react';

export function dureeLisible(secondes: number): string {
  return `${Math.floor(secondes / 60)} min ${String(secondes % 60).padStart(2, '0')} s`;
}

/** Secondes restantes, ou `null` tant qu'on ne sait pas : on ne propose alors rien. `recuLe` : instant local où `maintenant` a été reçu. */
export function useResteAnnulation(annulableJusqua: string | null | undefined, maintenant: string | undefined, recuLe: number): number | null {
  const [, battre] = useState(0);
  const reste =
    annulableJusqua && maintenant
      ? Math.max(0, Math.floor((Date.parse(annulableJusqua) - Date.parse(maintenant) - (Date.now() - recuLe)) / 1000))
      : null;
  useEffect(() => {
    if (reste === null || reste <= 0) return;
    const minuterie = window.setTimeout(() => { battre((n) => n + 1); }, 1000);
    return () => { window.clearTimeout(minuterie); };
  });
  return reste;
}
