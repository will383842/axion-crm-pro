/**
 * `?creer=1` (menu « Créer ») : ouvre le formulaire de création de l'écran, puis retire le paramètre, pour qu'un rechargement ou un
 * second clic se comporte comme le premier. Le droit d'écrire se vérifie au rendu du formulaire.
 */
import { useEffect } from 'react';
import { useMatch, useNavigate } from '@tanstack/react-router';

export function useCreationDemandee(ouvrir: () => void): void {
  const demandee = (useMatch({ strict: false }).search as { creer?: unknown }).creer !== undefined;
  const navigate = useNavigate();
  useEffect(() => {
    if (!demandee) return;
    ouvrir();
    void navigate({
      to: '.',
      replace: true,
      search: ((avant: object) => Object.fromEntries(Object.entries(avant).filter(([cle]) => cle !== 'creer'))) as never,
    });
    // eslint-disable-next-line react-hooks/exhaustive-deps -- seulement quand l’adresse le demande
  }, [demandee]);
}
