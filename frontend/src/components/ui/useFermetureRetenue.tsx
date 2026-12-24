import { useEffect, useRef, useState, type ReactNode } from 'react';
import { reponsePerdue } from '@/lib/api';

export const HORS_LIGNE = 'Vous êtes hors ligne : rien n’est encore parti. L’envoi se fera au retour de la connexion ; gardez cette page ouverte.';

/**
 * Fermer une fenêtre pendant l'envoi cacherait un échec, et la réponse tardive fermerait ou viderait la fenêtre ouverte ensuite.
 * Tant que `enCours`, toute fermeture (croix, Échap, voile, « Annuler ») est retenue et `avis`, à placer dans la fenêtre, dit pourquoi.
 * `horsLigne` (`isPaused` de l'envoi) : la demande attend la connexion, `avis` le dit (`texteHorsLigne`) sans attendre qu'on veuille fermer.
 */
export function useFermetureRetenue(enCours: boolean, fermer: () => void, horsLigne = false, texteHorsLigne = HORS_LIGNE): { fermer: () => void; avis: ReactNode } {
  const [demandee, setDemandee] = useState(false);
  if (demandee && !enCours) setDemandee(false);
  return {
    fermer: () => { if (enCours) setDemandee(true); else fermer(); },
    avis: enCours && (demandee || horsLigne) ? (
      <p role="status" className="mt-3 text-sm text-slate-700 dark:text-slate-200">
        {horsLigne ? texteHorsLigne : 'Réponse du serveur attendue : cette fenêtre reste ouverte jusque-là, pour que rien ne se perde.'}
      </p>
    ) : null,
  };
}

/**
 * L'écran a-t-il été quitté ? Un envoi va au bout même après ; seuls les rappels posés dans `useMutation` jouent encore, pas ceux de
 * `mutate(...)`. Ils disent alors l'échec dans une notification, puisque la fenêtre n'est plus là.
 */
export function useEcranQuitte(): () => boolean {
  const quitte = useRef(false);
  useEffect(() => {
    quitte.current = false;
    return () => { quitte.current = true; };
  }, []);
  return () => quitte.current;
}

/**
 * Réponse perdue, puis l'état relu montre que le geste est `fait` : on le confirme, sans attendre un second clic.
 * Déjà `fait` avant l'envoi : c'était l'état en cache, il ne confirme rien. Relu `fait` PENDANT l'envoi : c'est nouveau, il confirme
 * (après une première réponse perdue, la relecture peut n'arriver que pendant le second envoi).
 */
export function useConfirmeParRelecture({ error: erreur, isPending: enCours }: { error: unknown; isPending: boolean }, fait: boolean, confirmer: () => void): void {
  const dejaFait = useRef(false);
  useEffect(() => {
    if (enCours) return;
    if (!reponsePerdue(erreur)) dejaFait.current = fait;
    else if (fait && !dejaFait.current) confirmer();
  }, [erreur, enCours, fait, confirmer]);
}
