/** F6 — « Analyser le site » sur la fiche d'un site déjà ajouté : mêmes droits, mêmes horaires et même refus que dans la fenêtre d'ajout. */
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { Button } from '@/components/ui';
import { useUneFois } from '@/hooks/useUneFois';
import { bilanAnalyse } from './analyse';
import { analyserSite, useDroitsSites } from './api';
import { messageErreur, raisonAnalyse } from './refus';
import type { SiteReglages } from './types';

/** L'état de l'analyse, tenu par la fiche : le bouton, lui, disparaît avec son onglet. */
export function useAnalyseSite(siteId: string) {
  const qc = useQueryClient();
  const uneFois = useUneFois();
  const analyse = useMutation({
    mutationFn: () => analyserSite(siteId),
    onSettled: () => {
      uneFois.liberer();
      // Une analyse peut écrire un brouillon de recette et change ce qui est permis : on relit.
      for (const cle of ['collecte-site', 'collecte-recette', 'collecte-versions']) void qc.invalidateQueries({ queryKey: [cle, siteId] });
    },
  });
  return { analyse, lancer: () => uneFois.lancer(() => analyse.mutate()) };
}

export type Analyse = ReturnType<typeof useAnalyseSite>;

export function AnalyserSite({ site, etat: { analyse, lancer } }: { site: SiteReglages; etat: Analyse }) {
  const droits = useDroitsSites();
  const refus = raisonAnalyse(droits, site.analyse_refus);
  const bloque = !droits.essayer || refus !== null;
  return (
    <div className="space-y-1">
      <Button variant="secondary" disabled={bloque} aria-describedby={refus ? 'motif-analyse-fiche' : undefined} loading={analyse.isPending} onClick={lancer}>Analyser le site</Button>
      {refus ? <p id="motif-analyse-fiche" className="text-sm md:text-xs text-slate-600">{refus}</p> : null}
      {analyse.isSuccess ? <p role="status" className="text-sm text-slate-800">{bilanAnalyse(analyse.data)}</p> : null}
      {analyse.isError ? <p role="alert" className="text-sm text-rose-700">{messageErreur(analyse.error, 'L’analyse n’a pas pu se faire. Réessayez.')}</p> : null}
    </div>
  );
}
