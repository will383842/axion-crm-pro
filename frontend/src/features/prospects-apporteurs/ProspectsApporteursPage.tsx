/**
 * V2-08 — rubrique « Prospects apporteurs d'affaires » : les commerciaux repérés par la collecte, par site.
 * Lecture seule ici (la correction et le rattachement passent par l'API V2-07). Une panne n'est jamais
 * présentée comme une liste vide. Le serveur filtre sur l'espace de travail et sur la permission.
 */
import { useQuery } from '@tanstack/react-query';
import { Link } from '@tanstack/react-router';
import { Download, Handshake } from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';
import { Button, Card, EmptyState, Input, PageHeader, QueryErrorState, Spinner } from '@/components/ui';
import { api, messageExport } from '@/lib/api';
import { telechargerBlob } from '@/features/listes/listes';
import { useEtatListe, usePageBornee } from '@/hooks/useEtatListe';

export interface ProspectApporteur {
  id: string;
  site_id: string;
  url: string | null;
  nom: string | null;
  telephone: string | null;
  code_postal: string | null;
  departement: string | null;
  region: string | null;
  absente_depuis?: string | null;
}
interface SiteEffectif {
  id: string;
  domaine: string;
  total: number;
}
interface Reponse {
  data: ProspectApporteur[];
  sites: SiteEffectif[];
  page: number;
  limite: number;
  total: number;
  /** V2-04 — désaccords et doublons qui attendent une décision (hors « plus tard »). */
  a_decider?: number;
}

const LIMITE = 50;

export function ProspectsApporteursPage() {
  const { etat: { site, q, presence }, page, filtrer, allerPage } = useEtatListe({ site: '', q: '', presence: '' }, { permis: { presence: ['', 'present', 'absent'] }, prives: ['q'] });

  const liste = useQuery({
    queryKey: ['prospects-apporteurs', { site, q, presence, page }],
    queryFn: async () =>
      (await api.get<Reponse>('/prospects-apporteurs', { params: { site_id: site || undefined, q: q.trim() || undefined, presence: presence || undefined, page, limite: LIMITE } })).data,
  });

  const lignes = liste.data?.data ?? [];
  const total = liste.data?.total ?? 0;
  const domaines = new Map((liste.data?.sites ?? []).map((s) => [s.id, s.domaine]));
  const dernierePage = Math.max(1, Math.ceil(total / LIMITE));
  const filtre = site !== '' || q.trim() !== '' || presence !== '';
  const [exportEnCours, setExportEnCours] = useState(false);
  /** Le serveur choisit ce qui sort : tous les prospects de l'espace, sans les personnes opposées ni les numéros fermés, coordonnées masquées selon le compte. */
  const exporter = async () => {
    setExportEnCours(true);
    try {
      const r = await api.get<Blob>('/prospects-apporteurs/export', { responseType: 'blob' });
      telechargerBlob(`prospects-apporteurs-${new Date().toISOString().slice(0, 10)}.csv`, r.data);
      toast.success('Export téléchargé.');
    } catch (e) {
      toast.error(messageExport(e, 'L’export n’a pas pu se faire.'));
    } finally {
      setExportEnCours(false);
    }
  };
  usePageBornee(page, liste.isSuccess ? dernierePage : undefined, allerPage);

  return (
    <div>
      <PageHeader title="Prospects apporteurs d’affaires" subtitle="Les commerciaux repérés sur les sites de collecte, site par site. Rien n’est effacé : un doublon est rattaché, pas supprimé."
        actions={<Button droit="exporter" variant="secondary" iconLeft={<Download className="h-4 w-4" />} loading={exportEnCours} onClick={() => void exporter()}>Exporter tous les prospects (CSV)</Button>} />
      <p className="mb-4 text-sm">
        <Link to="/prospects-apporteurs/a-verifier" search={{}} className="font-semibold underline">Informations à vérifier{liste.data?.a_decider !== undefined ? ` (${liste.data.a_decider})` : ''}</Link>
      </p>
      <Card padding="md" className="mb-6">
        <div className="flex flex-wrap items-end gap-3">
          <label className="flex flex-col gap-1 text-xs font-semibold text-slate-600 dark:text-slate-300">
            Site de collecte
            <select
              aria-label="Site de collecte"
              value={site}
              onChange={(e) => filtrer({ site: e.target.value })}
              className="h-9 rounded-md border border-slate-300 bg-white px-2 text-sm dark:border-slate-600 dark:bg-slate-900"
            >
              <option value="">Tous les sites</option>
              {(liste.data?.sites ?? []).map((s) => (
                <option key={s.id} value={s.id}>{s.domaine} ({s.total})</option>
              ))}
            </select>
          </label>
          <label className="flex flex-col gap-1 text-xs font-semibold text-slate-600 dark:text-slate-300">
            Recherche
            <Input aria-label="Recherche" value={q} maxLength={100} placeholder="Nom, numéro ou page" onChange={(e) => filtrer({ q: e.target.value })} className="w-72" />
          </label>
          <label className="flex flex-col gap-1 text-xs font-semibold text-slate-600 dark:text-slate-300">
            Présence sur le site
            <select
              aria-label="Présence sur le site"
              value={presence}
              onChange={(e) => filtrer({ presence: e.target.value })}
              className="h-9 rounded-md border border-slate-300 bg-white px-2 text-sm dark:border-slate-600 dark:bg-slate-900"
            >
              <option value="">Toutes</option>
              <option value="present">Non signalées absentes</option>
              <option value="absent">Plus sur le site</option>
            </select>
          </label>
        </div>
      </Card>

      {liste.isPending ? (
        <div className="flex justify-center py-12"><Spinner /></div>
      ) : liste.error !== null ? (
        <QueryErrorState error={liste.error} contexte="les prospects apporteurs d’affaires" onRetry={() => void liste.refetch()} />
      ) : lignes.length === 0 && filtre ? (
        <EmptyState icon={<Handshake className="h-10 w-10" />} title="Aucun prospect ne correspond" description="Aucun prospect ne correspond à votre recherche ou à vos filtres."
          action={<Button variant="secondary" onClick={() => filtrer({ site: '', q: '', presence: '' })}>{q.trim() !== '' && site === '' && presence === '' ? 'Effacer la recherche' : 'Effacer les filtres'}</Button>} />
      ) : lignes.length === 0 ? (
        <EmptyState icon={<Handshake className="h-10 w-10" />} title="Aucun prospect pour l’instant" description="Ils apparaissent ici dès que la collecte en a repéré sur un site." />
      ) : (
        <>
          <div role="group" aria-label="Tableau des prospects" tabIndex={0} className="overflow-x-auto">
          <table className="w-full min-w-[600px] text-left text-sm">
            <thead>
              <tr className="border-b border-slate-200 text-xs uppercase text-slate-500 dark:border-slate-700">
                <th className="py-2 pr-3">Nom</th><th className="py-2 pr-3">Téléphone</th><th className="py-2 pr-3">Localisation</th><th className="py-2">Site</th>
              </tr>
            </thead>
            <tbody>
              {lignes.map((p) => (
                <tr key={p.id} data-testid={`prospect-${p.id}`} className="border-b border-slate-100 dark:border-slate-800">
                  <td className="py-2 pr-3"><Link to="/prospects-apporteurs/$prospectId" params={{ prospectId: p.id }} className="underline">{p.nom ?? '—'}</Link>
                    {p.absente_depuis ? <span className="ml-2 rounded-full bg-amber-100 px-2 py-0.5 text-xs text-amber-800">N’est plus sur le site</span> : null}
                  </td>
                  <td className="py-2 pr-3">{p.telephone ?? '—'}</td>
                  <td className="py-2 pr-3">{[p.code_postal, p.departement, p.region].filter(Boolean).join(' · ') || '—'}</td>
                  <td className="py-2">{domaines.get(p.site_id) ?? '—'}</td>
                </tr>
              ))}
            </tbody>
          </table>
          </div>
          <div className="mt-4 flex items-center gap-3 text-sm">
            <button type="button" disabled={page <= 1} onClick={() => allerPage(page - 1)} className="rounded border px-3 py-1 disabled:opacity-50">Précédent</button>
            <span>Page {page} sur {dernierePage} — {total} prospect(s)</span>
            <button type="button" disabled={page >= dernierePage} onClick={() => allerPage(page + 1)} className="rounded border px-3 py-1 disabled:opacity-50">Suivant</button>
          </div>
        </>
      )}
    </div>
  );
}
