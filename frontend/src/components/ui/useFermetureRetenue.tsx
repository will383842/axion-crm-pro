import { useEffect, useState, type ReactNode } from 'react';
import { reponsePerdue } from '@/lib/api';

export const HORS_LIGNE = 'Vous êtes hors ligne : rien n’est encore parti. L’envoi se fera au retour de la connexion ; gardez cette page ouverte.';

/**
 * Fermer une fenêtre pendant l'envoi cacherait un échec, et la réponse tardive fermerait ou viderait la fenêtre ouverte ensuite.
 * Tant que `enCours`, toute fermeture (croix, Échap, voile, « Annuler ») est retenue et `avis`, à placer dans la fenêtre, dit pourquoi.
 * `horsLigne` (`isPaused` de l'envoi) : la demande attend la connexion, `avis` le dit sans attendre qu'on veuille fermer.
 */
export function useFermetureRetenue(enCours: boolean, fermer: () => void, horsLigne = false): { fermer: () => void; avis: ReactNode } {
  const [demandee, setDemandee] = useState(false);
  if (demandee && !enCours) setDemandee(false);
  return {
    fermer: () => { if (enCours) setDemandee(true); else fermer(); },
    avis: enCours && (demandee || horsLigne) ? (
      <p role="status" className="mt-3 text-sm text-slate-700 dark:text-slate-200">
        {horsLigne ? HORS_LIGNE : 'Réponse du serveur attendue : cette fenêtre reste ouverte jusque-là, pour que rien ne se perde.'}
      </p>
    ) : null,
  };
}

/** Réponse perdue, puis l'état relu montre que le geste est `fait` : on le confirme, sans attendre un second clic. */
export function useConfirmeParRelecture(erreur: unknown, fait: boolean, confirmer: () => void): void {
  useEffect(() => {
    if (fait && reponsePerdue(erreur)) confirmer();
  }, [erreur, fait, confirmer]);
}
