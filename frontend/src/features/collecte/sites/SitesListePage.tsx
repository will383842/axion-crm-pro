/** V1-43 — liste des sites de commerciaux. 5 états : chargement, vide, filtré vide, erreur, sans droit (403). */
import { useState } from 'react';
import { Link } from '@tanstack/react-router';
import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { Globe, Plus } from 'lucide-react';
import { Button, EmptyState, Input, PageHeader, QueryErrorState, Skeleton, StatusPill } from '@/components/ui';
import { useAntiRebond } from '@/hooks/useAntiRebond';
import { useEtatListe, usePageBornee } from '@/hooks/useEtatListe';
import { AjouterSiteModal } from './AjouterSiteModal';
import { TAILLE_PAGE, listerSites, useDroitsSites } from './api';
import { LIBELLE_STATUT, formaterDate } from './types';

export function SitesListePage() {
  const { etat, page, filtrer, allerPage } = useEtatListe({ q: '', archives: '' }, { permis: { archives: ['', '1'] } });
  const archives = etat.archives === '1';
  const [ouvert, setOuvert] = useState(false);
  const droits = useDroitsSites();
  // La recherche et les pages se font sur le serveur : le terme part après une courte pause de frappe.
  const terme = useAntiRebond(etat.q.trim());
  const liste = useQuery({
    queryKey: ['collecte-sites', { archives, terme, page }],
    queryFn: () => listerSites(archives, terme, page),
    placeholderData: keepPreviousData,
    retry: false,
  });
  const visibles = liste.data?.data ?? [];
  const total = liste.data?.total ?? 0;
  const pages = Math.max(1, Math.ceil(total / TAILLE_PAGE));
  usePageBornee(page, liste.isPlaceholderData || liste.data === undefined ? undefined : pages, allerPage);

  const echec = liste.error !== null && liste.data === undefined;
  const raisonAjout = droits.motif('scraping.config', droits.regler);

  return (
    <div className="space-y-6">
      <PageHeader
        title="Sites de commerciaux"
        subtitle="Les sites que l’on lit pour trouver des fiches de commerciaux."
        actions={
          <div className="flex flex-col items-end gap-1">
            <Button onClick={() => setOuvert(true)} disabled={!droits.regler} iconLeft={<Plus className="h-4 w-4" />}>
              Ajouter un site
            </Button>
            {raisonAjout ? <p className="text-sm md:text-xs text-slate-600">{raisonAjout}</p> : null}
          </div>
        }
      />
      <div className="flex flex-wrap items-center gap-4">
        <Input aria-label="Chercher un site" placeholder="Chercher un site…" value={etat.q} onChange={(e) => filtrer({ q: e.target.value })} />
        <label className="flex items-center gap-2 text-sm text-slate-700">
          <input type="checkbox" checked={archives} onChange={(e) => filtrer({ archives: e.target.checked ? '1' : '' })} />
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
      ) : visibles.length === 0 && terme === '' ? (
        <EmptyState
          icon={<Globe />}
          title="Aucun site pour le moment"
          description="Ajoutez le premier site à lire. Rien n’est lu tant que vous n’avez pas lancé un essai."
        />
      ) : visibles.length === 0 ? (
        <EmptyState
          icon={<Globe />}
          title="Aucun site ne correspond"
          description={`Aucun résultat pour « ${terme} ». Essayez un autre mot.`}
          action={<Button variant="secondary" onClick={() => filtrer({ q: '' })}>Effacer la recherche</Button>}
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
      {!echec && total > TAILLE_PAGE ? (
        <nav aria-label="Pages des sites" className="flex items-center justify-between text-sm text-slate-700">
          <Button variant="secondary" disabled={page <= 1} onClick={() => allerPage(page - 1)}>Page précédente</Button>
          <span>Page {page} sur {pages} · {total} sites</span>
          <Button variant="secondary" disabled={page >= pages} onClick={() => allerPage(page + 1)}>Page suivante</Button>
        </nav>
      ) : null}
      <AjouterSiteModal open={ouvert} onClose={() => setOuvert(false)} />
    </div>
  );
}
