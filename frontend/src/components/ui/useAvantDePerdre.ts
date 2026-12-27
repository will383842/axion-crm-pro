import { useEffect, useRef } from 'react';
import { useBlocker } from '@tanstack/react-router';

export const ABANDONNER = 'Votre saisie n’est pas enregistrée. L’abandonner ?';

/** Plusieurs saisies sur le même écran : un départ, une seule question (les gardes sont consultées à la suite). */
let reponse: boolean | null = null;
function abandonner(question = ABANDONNER): boolean {
  if (reponse === null) {
    reponse = window.confirm(question);
    setTimeout(() => { reponse = null; }, 0);
  }
  return reponse;
}

/** Les saisies à l'écran, pour les gestes qui les perdent sans changer de page (onglet) ou qui passent d'abord par le serveur (déconnexion). */
const saisies = new Set<{ current: boolean; question?: string }>();
/** Le départ est accepté : rien n'est redemandé tant qu'il est en route. */
let consenti = false;

/** Pose la question s'il y a une saisie en cours ; `true` : on peut continuer. */
export function demanderAvantDePerdre(): boolean {
  const enCours = [...saisies].find((s) => s.current);
  return enCours === undefined || abandonner(enCours.question);
}

/** La question AVANT une déconnexion. `null` : refusé, ou déjà en cours. Sinon, appeler le retour une fois parti, ou resté. */
export function consentirAuDepart(): (() => void) | null {
  if (consenti || !demanderAvantDePerdre()) return null;
  consenti = true;
  return () => { consenti = false; };
}

/**
 * Écran à garde propre : sa saisie compte avant une déconnexion, avec ses mots. Le retour dit si le départ est déjà accepté :
 * la garde de l'écran se tait alors.
 */
export function useSaisieInscrite(aPerdre: boolean, question: string): () => boolean {
  const saisie = useRef({ current: aPerdre, question });
  useEffect(() => { saisie.current.current = aPerdre; }, [aPerdre]);
  useEffect(() => { const s = saisie.current; saisies.add(s); return () => { saisies.delete(s); }; }, []);
  return () => consenti;
}

/** Ce qui était saisi n'existe plus (fiche supprimée) : aucune question en partant. */
export function oublierSaisies(): void {
  for (const s of saisies) s.current = false;
}

/**
 * t11 — tant que `aPerdre`, changer de page ou fermer l'onglet pose la question. `garder(fermer)` la pose aussi avant de fermer une
 * fenêtre ; `oublier()` la lève quand la saisie vient d'être enregistrée et que l'écran change de lui-même.
 */
export function useAvantDePerdre(aPerdre: boolean): { garder: (fermer: () => void) => () => void; oublier: () => void } {
  const perdre = useRef(aPerdre);
  useEffect(() => { perdre.current = aPerdre; }, [aPerdre]);
  useEffect(() => { saisies.add(perdre); return () => { saisies.delete(perdre); }; }, []);
  useBlocker({
    enableBeforeUnload: () => perdre.current && !consenti,
    shouldBlockFn: ({ current, next }) => current.pathname !== next.pathname && perdre.current && !consenti && !abandonner(),
  });
  return {
    garder: (fermer) => () => { if (!perdre.current || window.confirm(ABANDONNER)) fermer(); },
    oublier: () => { perdre.current = false; },
  };
}
