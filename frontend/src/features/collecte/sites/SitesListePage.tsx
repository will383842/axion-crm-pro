/** V1-43 — liste des sites de commerciaux. 5 états : chargement, vide, filtré vide, erreur, sans droit (403). */
import { useMemo, useState } from 'react';
import { Link } from '@tanstack/react-router';
import { useQuery } from '@tanstack/react-query';
import { Globe, Plus } from 'lucide-react';
import { Button, EmptyState, Input, PageHeader, QueryErrorState, Skeleton, StatusPill } from '@/components/ui';
import { AjouterSiteModal } from './AjouterSiteModal';
import { listerSites, useDroitsSites } from './api';
import { LIBELLE_STATUT, formaterDate } from './types';

export function SitesListePage() {
  const [recherche, setRecherche] = useState('');
  const [archives, setArchives] = useState(false);
  const [ouvert, setOuvert] = useState(false);
  const droits = useDroitsSites();
  const liste = useQuery({ queryKey: ['collecte-sites', { archives }], queryFn: () => listerSites(archives), retry: false });

  const visibles = useMemo(() => {
    const q = recherche.trim().toLowerCase();
    return (liste.data ?? []).filter((s) => q === '' || s.domaine.toLowerCase().includes(q) || (s.nom ?? '').toLowerCase().includes(q));
  }, [liste.data, recherche]);

  const echec = liste.error !== null && liste.data === undefined;
  const raisonAjout = droits.charges && !droits.regler ? 'Il vous manque la permission scraping.config.' : null;

  return (
    <div className="space-y-6">
      <PageHeader
        title="Sites de commerciaux"
        subtitle="Les sites que l’on lit pour trouver des fiches de commerciaux."
        actions={
          <div className="flex flex-col items-end gap-1">
            <Button onClick={() => setOuvert(true)} disabled={raisonAjout !== null || !droits.charges} iconLeft={<Plus className="h-4 w-4" />}>
              Ajouter un site
            </Button>
            {raisonAjout ? <p className="text-xs text-slate-600">{raisonAjout}</p> : null}
          </div>
        }
      />
      <div className="flex flex-wrap items-center gap-4">
        <Input aria-label="Chercher un site" placeholder="Chercher un site…" value={recherche} onChange={(e) => setRecherche(e.target.value)} />
        <label className="flex items-center gap-2 text-sm text-slate-700">
          <input type="checkbox" checked={archives} onChange={(e) => setArchives(e.target.checked)} />
          Voir aussi les sites archivés
        </label>
      </div>

      {echec ? (
        <QueryErrorState error={liste.error} contexte="les sites de commerciaux" onRetry={() => void liste.refetch()} />
      ) : liste.isLoading ? (
        <div role="status" aria-label="Chargement des sites" className="space-y-2">
          <Skeleton className="h-14 w-full" />
          <Skeleton className="h-14 w-full" />
          <Skeleton className="h-14 w-full" />
        </div>
      ) : (liste.data ?? []).length === 0 ? (
        <EmptyState
          icon={<Globe />}
          title="Aucun site pour le moment"
          description="Ajoutez le premier site à lire. Rien n’est lu tant que vous n’avez pas lancé un essai."
        />
      ) : visibles.length === 0 ? (
        <EmptyState
          icon={<Globe />}
          title="Aucun site ne correspond"
          description={`Aucun résultat pour « ${recherche.trim()} ». Essayez un autre mot.`}
          action={<Button variant="secondary" onClick={() => setRecherche('')}>Effacer la recherche</Button>}
        />
      ) : (
        <ul className="divide-y divide-slate-200 rounded-xl border border-slate-200 bg-white">
          {visibles.map((s) => (
            <li key={s.id} className="flex flex-wrap items-center justify-between gap-3 px-4 py-3">
              <div>
                <Link to="/collecte/sites/$siteId" params={{ siteId: s.id }} className="font-medium text-slate-900 hover:underline">
                  {s.nom ?? s.domaine}
                </Link>
                <p className="text-sm text-slate-600">{s.domaine}{s.reseau ? ` · ${s.reseau}` : ''} · modifié le {formaterDate(s.modifie_le)}</p>
              </div>
              <StatusPill tone={s.statut === 'actif' ? 'success' : s.statut === 'archive' ? 'neutral' : 'info'}>{LIBELLE_STATUT[s.statut]}</StatusPill>
            </li>
          ))}
        </ul>
      )}
      <AjouterSiteModal open={ouvert} onClose={() => setOuvert(false)} />
    </div>
  );
}
