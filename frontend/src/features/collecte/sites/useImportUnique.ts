import { useRef } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { nouvelleCle } from '@/features/prospection-linkedin/api';
import { importerRecette } from './api';

/**
 * Enregistre UNE version de recette par geste. Deux clics rapprochés partent avant que le bouton soit grisé : le second est ignoré ici, et
 * la clé (la même jusqu'au succès) fait rendre au serveur la version déjà créée si la première réponse s'est perdue.
 */
export function useImportUnique(siteId: string, apres: () => void) {
  const qc = useQueryClient();
  const parti = useRef(false);
  const cle = useRef<string | null>(null);
  const envoi = useMutation({
    mutationFn: (definition: unknown) => importerRecette(siteId, definition, (cle.current ??= nouvelleCle())),
    onSuccess: () => {
      cle.current = null;
      void qc.invalidateQueries({ queryKey: ['collecte-recette', siteId] });
      void qc.invalidateQueries({ queryKey: ['collecte-versions', siteId] });
      // Une version neuve n'est pas essayée : ce qui est permis au site change.
      void qc.invalidateQueries({ queryKey: ['collecte-site', siteId] });
      apres();
    },
    onSettled: () => { parti.current = false; },
  });
  const importer = (definition: unknown) => {
    if (parti.current) return;
    parti.current = true;
    envoi.mutate(definition);
  };
  return { ...envoi, importer };
}
