/** Onglet « Essai » : lance un essai de la recette courante, dit la vraie raison s'il est impossible, et montre le dernier résultat. */
import { useEffect, useRef } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Button, QueryErrorState } from '@/components/ui';
import { consigneEssai, etatDuPassage } from '../motifs';
import { messageRefus } from '../PassagesPage';
import { ESSAI_INCONNU, lancerEssai, listerPassages, useDroitsSites } from './api';
import { LIBELLE_ISSUE, formaterDate, libelleIssue, type Passage, type SiteReglages } from './types';

/** Au-delà, un essai resté « en cours » est mort (le serveur l'arrête à 10 minutes) : il ne bloque plus le bouton. */
const ESSAI_PERDU_MS = 15 * 60_000;
const enCours = (p: Passage | undefined) => p?.issue === 'en_cours' && Date.now() - Date.parse(p.debut_le ?? '') < ESSAI_PERDU_MS;

/** Le serveur rend les compteurs en objet ou en texte JSON. */
function fichesLues(compteurs: unknown): number | null {
  try {
    const c = (typeof compteurs === 'string' ? JSON.parse(compteurs) : compteurs) as { fiches?: unknown } | null;
    return typeof c?.fiches === 'number' ? c.fiches : null;
  } catch {
    return null;
  }
}

export function OngletEssai({ site }: { site: SiteReglages }) {
  const qc = useQueryClient();
  const droits = useDroitsSites();
  const cle = ['collecte-passages', site.id];
  const passages = useQuery({
    queryKey: cle, queryFn: () => listerPassages(site.id), retry: false,
    refetchInterval: (q) => (enCours(q.state.data?.find((p) => p.mode === 'essai')) ? 3000 : false),
  });
  const dernier = passages.data?.find((p) => p.mode === 'essai');
  const tourne = enCours(dernier);
  // Deux clics rapprochés partent avant que le bouton soit grisé : un seul essai.
  const parti = useRef(false);
  const essai = useMutation({ mutationFn: () => lancerEssai(site.id), onSettled: () => { parti.current = false; return qc.invalidateQueries({ queryKey: cle }); } });
  const lancer = () => { if (!parti.current) { parti.current = true; essai.mutate(); } };

  // L'essai fini change ce qui est permis (rendre le site actif) : la fiche est relue.
  const etat = dernier ? `${dernier.id}:${dernier.issue ?? ''}` : null;
  const vu = useRef<string | null>(null);
  useEffect(() => {
    if (vu.current !== null && vu.current !== etat) void qc.invalidateQueries({ queryKey: ['collecte-site', site.id] });
    vu.current = etat;
  }, [etat, qc, site.id]);

  const refus = droits.motif('scraping.run', droits.essayer)
    ?? (site.essai_refus === undefined ? ESSAI_INCONNU : site.essai_refus === null ? null : `Essai impossible : ${site.essai_refus}.`)
    ?? (tourne ? 'Un essai est en cours : son résultat s’affichera ici.' : null);
  const bloque = !droits.essayer || refus !== null;
  const fiches = fichesLues(dernier?.compteurs);
  return (
    <div className="space-y-3">
      <p className="text-sm text-slate-700">Un essai lit au plus 5 fiches du site pour vérifier la recette. Aucune fiche n’est enregistrée, personne n’est contacté.</p>
      <Button disabled={bloque} aria-describedby={refus ? 'motif-essai' : undefined} loading={essai.isPending} onClick={lancer}>Lancer un essai</Button>
      {refus ? <p id="motif-essai" role={tourne ? 'status' : undefined} className="text-sm text-slate-600">{refus}</p> : null}
      {essai.isError ? <p role="alert" className="text-sm text-rose-700">{messageRefus(essai.error)}</p> : null}
      {passages.isError && !passages.data ? <QueryErrorState error={passages.error} contexte="le dernier essai" onRetry={() => void passages.refetch()} /> : null}
      {dernier && consigneEssai(dernier) ? <p role="status" className="text-sm font-medium text-amber-800">{consigneEssai(dernier)}</p> : null}
      {dernier ? (
        <p role="status" className="rounded-lg border border-slate-200 bg-white p-3 text-sm text-slate-800">
          Dernier essai, le {formaterDate(dernier.debut_le)}{dernier.recette_version === null ? '' : `, version ${dernier.recette_version}`} :{' '}
          <strong>{dernier.issue !== null && dernier.issue in LIBELLE_ISSUE ? etatDuPassage(LIBELLE_ISSUE, dernier.issue, dernier.motif_arret) : libelleIssue(dernier.issue)}</strong>
          {fiches === null || dernier.issue === 'en_cours' ? '' : ` · ${fiches} fiche${fiches > 1 ? 's' : ''} lue${fiches > 1 ? 's' : ''}`}
        </p>
      ) : passages.isSuccess ? <p className="text-sm text-slate-600">Aucun essai pour ce site.</p> : null}
    </div>
  );
}
