import { useState, type ReactNode } from 'react';

/**
 * Fermer une fenêtre pendant l'envoi cacherait un échec, et la réponse tardive fermerait ou viderait la fenêtre ouverte ensuite.
 * Tant que `enCours`, toute fermeture (croix, Échap, voile, « Annuler ») est retenue et `avis`, à placer dans la fenêtre, dit pourquoi.
 */
export function useFermetureRetenue(enCours: boolean, fermer: () => void): { fermer: () => void; avis: ReactNode } {
  const [demandee, setDemandee] = useState(false);
  if (demandee && !enCours) setDemandee(false);
  return {
    fermer: () => { if (enCours) setDemandee(true); else fermer(); },
    avis: demandee && enCours ? (
      <p role="status" className="mt-3 text-sm text-slate-700 dark:text-slate-200">
        Réponse du serveur attendue : cette fenêtre reste ouverte jusque-là, pour que rien ne se perde.
      </p>
    ) : null,
  };
}
