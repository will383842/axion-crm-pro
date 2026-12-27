import { useMemo, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Link } from '@tanstack/react-router';
import { toast } from 'sonner';
import { api, messageApiLisible } from '@/lib/api';
import { useAttente } from '@/hooks/useAttente';
import { misAJour } from '@/lib/fraicheur';
import { refuserDegrade, relireSiBesoin, totalARelire, type MetaDatee } from '@/lib/lecture';
import {
  Button,
  Card,
  Chiffre,
  cn,
  Drawer,
  DropdownMenu,
  EmptyState,
  IconButton,
  KpiCard,
  LiveBadge,
  mapStatusToTone,
  Modal,
  PageHeader,
  QueryErrorState,
  SearchInput,
  Skeleton,
  StatusPill,
  Tabs,
  Toolbar,
  Tooltip,
  type MenuItem,
  type TabItem,
  TableScroll,
} from '@/components/ui';
import { useMesPermissions } from '@/lib/permissions';

/**
 * D30-002 — le gabarit de colonnes, en UN seul endroit.
 *
 * Il vivait en double, recopié dans deux `className` Tailwind — la classe
 * arbitraire `grid-cols` suivie du gabarit entre crochets — une fois pour
 * l'en-tête et une fois pour la ligne. (Le gabarit n'est PAS réécrit ici en
 * toutes lettres : la garde `tests/components/tableaux-defilables.test.tsx`
 * cherche ce motif dans les sources, commentaires compris, et le prendrait pour
 * un onzième tableau non enfermé.) Deux copies d'un gabarit, c'est deux
 * occasions de le
 * désaccorder, et surtout aucun endroit d'où `TableScroll` puisse calculer la
 * largeur minimale. Somme des minima : 80+120+80+140+140+140+72 = 772 px,
 * plus 6 gouttières de 12 et 2×16 de rembourrage → **876 px** exigés, pour
 * 343 px visibles sur téléphone.
 *
 * ⚠️ Ce tableau n'était PAS dans la liste des neuf de D30-002 : l'audit les a
 * cherchés par `gridTemplateColumns` et celui-ci passait par une classe. C'est
 * le même défaut, exactement, sur un dixième écran.
 */
const RUNS_GRID = 'minmax(120px,1fr) 80px 140px 140px minmax(140px,1.2fr) 72px';

// ---------------------------------------------------------------------------
// Types — alignés sur ScraperRunsController@index (response: { data: Run[] })
// ---------------------------------------------------------------------------
// Exporté depuis G41-012 : `uneCourseEnMouvement` (plus bas) le porte dans sa
// signature publique, et sa garde le nomme.
export type RunStatus = 'pending' | 'running' | 'success' | 'completed' | 'failed' | 'cancelled' | string;

interface RequestPayload {
  type?: string;
  department?: string;
  naf?: string | null;
  size_category?: string | null;
  limit?: number;
  [k: string]: unknown;
}

interface ResponsePayload {
  companies_created?: number;
  companies_target?: number;
  [k: string]: unknown;
}

interface Run {
  id: number;
  source: string;
  status: RunStatus;
  workspace_id?: string | null;
  company_id?: number | null;
  latency_ms?: number | null;
  error?: string | null;
  started_at?: string | null;
  finished_at?: string | null;
  /** Date d'écriture en base : la seule qui existe toujours. */
  created_at?: string | null;
  request_payload?: RequestPayload | null;
  response_payload?: ResponsePayload | null;
}

interface ApiList { data: Run[]; meta?: MetaDatee & { per_page?: number; current_page?: number; last_page?: number } }

type Filter = 'all' | 'running' | 'pending' | 'success' | 'failed' | 'cancelled';

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------
const PAGE_SIZE = 15;

/**
 * G41-012 — les états qu'un journal de collecte peut encore quitter TOUT SEUL.
 *
 * Une course terminée (`success`/`completed`/`failed`/`cancelled`) ne changera
 * plus : la scruter est du bruit pur. Seules `pending` et `running` bougent sans
 * geste dans cet onglet. La liste est nommée ici plutôt qu'écrite dans la
 * requête : elle est ainsi visible, et testable.
 */
export const ETATS_DE_COURSE_EN_MOUVEMENT: ReadonlySet<string> = new Set(['pending', 'running']);

/** Vrai si AU MOINS une course de la liste peut encore changer d'état. */
export function uneCourseEnMouvement(runs: ReadonlyArray<{ status: RunStatus }>): boolean {
  return runs.some((r) => ETATS_DE_COURSE_EN_MOUVEMENT.has(r.status));
}

function getZone(run: Run): string {
  const payload = run.request_payload ?? {};
  if (payload.department) return String(payload.department);
  return '—';
}

/**
 * La date à montrer. Un passage reçu d'un fichier (les événements, par exemple) n'a pas d'heure de départ : on montre
 * celle de son enregistrement, en le DISANT, plutôt qu'une case vide. Aucune date n'est devinée.
 */
export function datePassage(run: Pick<Run, 'started_at' | 'finished_at' | 'created_at'>): { iso: string | null; nature: 'demarre' | 'enregistre' } {
  if (run.started_at) return { iso: run.started_at, nature: 'demarre' };
  return { iso: run.finished_at ?? run.created_at ?? null, nature: 'enregistre' };
}

function getCompaniesStat(run: Run): { created: number; target: number } | null {
  const resp = run.response_payload ?? {};
  const req = run.request_payload ?? {};
  const created = typeof resp.companies_created === 'number' ? resp.companies_created : null;
  const target = typeof resp.companies_target === 'number'
    ? resp.companies_target
    : typeof req.limit === 'number' ? req.limit : null;
  if (created === null && target === null) return null;
  return { created: created ?? 0, target: target ?? 0 };
}

function isCancellable(s: RunStatus): boolean {
  return s === 'pending' || s === 'running';
}

function isRetryable(s: RunStatus): boolean {
  return s === 'failed' || s === 'cancelled';
}

function formatRelative(iso: string | null | undefined): string {
  if (!iso) return '—';
  const t = new Date(iso).getTime();
  if (Number.isNaN(t)) return '—';
  const diffMs = Date.now() - t;
  const sec = Math.floor(diffMs / 1000);
  if (sec < 5) return 'à l’instant';
  if (sec < 60) return `il y a ${sec}s`;
  const min = Math.floor(sec / 60);
  if (min < 60) return `il y a ${min}m`;
  const h = Math.floor(min / 60);
  if (h < 24) return `il y a ${h}h`;
  const d = Math.floor(h / 24);
  if (d < 7) return `il y a ${d}j`;
  return new Date(iso).toLocaleDateString('fr-FR');
}

function formatAbsolute(iso: string | null | undefined): string {
  if (!iso) return '—';
  const d = new Date(iso);
  if (Number.isNaN(d.getTime())) return '—';
  return d.toLocaleString('fr-FR');
}

function statusLabel(s: RunStatus): string {
  const map: Record<string, string> = {
    pending: 'En attente',
    running: 'En cours',
    success: 'Terminé',
    completed: 'Terminé',
    failed: 'Échec',
    cancelled: 'Annulé',
  };
  return map[s] ?? s;
}

function isSuccess(s: RunStatus): boolean {
  return s === 'success' || s === 'completed';
}

// ---------------------------------------------------------------------------
// Icons (inline SVG, zéro dépendance)
// ---------------------------------------------------------------------------
function IconDownload() {
  return (
    <svg viewBox="0 0 20 20" className="h-3.5 w-3.5" fill="none" aria-hidden>
      <path d="M10 3v10m0 0l-3.5-3.5M10 13l3.5-3.5" stroke="currentColor" strokeWidth="1.6" strokeLinecap="round" strokeLinejoin="round" />
      <path d="M4 16h12" stroke="currentColor" strokeWidth="1.6" strokeLinecap="round" />
    </svg>
  );
}
function IconStop() {
  return (
    <svg viewBox="0 0 20 20" className="h-3.5 w-3.5" fill="currentColor" aria-hidden>
      <rect x="6" y="6" width="8" height="8" rx="1.5" />
    </svg>
  );
}
function IconRetry() {
  return (
    <svg viewBox="0 0 20 20" className="h-3.5 w-3.5" fill="none" aria-hidden>
      <path d="M4 10a6 6 0 1 0 1.76-4.24" stroke="currentColor" strokeWidth="1.6" strokeLinecap="round" />
      <path d="M3 3v4h4" stroke="currentColor" strokeWidth="1.6" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}
function IconDots() {
  return (
    <svg viewBox="0 0 20 20" className="h-4 w-4" fill="currentColor" aria-hidden>
      <circle cx="5" cy="10" r="1.5" />
      <circle cx="10" cy="10" r="1.5" />
      <circle cx="15" cy="10" r="1.5" />
    </svg>
  );
}
function IconRocket() {
  return (
    <svg viewBox="0 0 24 24" className="h-8 w-8" fill="none" aria-hidden>
      <path d="M14 5l5 5-7 7-5-5 7-7zM5 19l3-3M14 5l1-2 4 4-2 1M5 19l-1 1" stroke="currentColor" strokeWidth="1.6" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

// ---------------------------------------------------------------------------
// CSV Export
// ---------------------------------------------------------------------------
function exportCsv(runs: Run[]) {
  const headers = ['id', 'source', 'zone', 'status', 'started_at', 'finished_at', 'latency_ms', 'error'];
  const rows = runs.map((r) => [
    r.id,
    r.source,
    getZone(r),
    r.status,
    r.started_at ?? '',
    r.finished_at ?? '',
    r.latency_ms ?? '',
    (r.error ?? '').replace(/[\r\n,;"]+/g, ' ').slice(0, 200),
  ]);
  const csv = [headers, ...rows].map((row) => row.map((c) => `"${String(c).replace(/"/g, '""')}"`).join(',')).join('\n');
  const blob = new Blob([csv], { type: 'text/csv;charset=utf-8;' });
  const url = URL.createObjectURL(blob);
  const link = document.createElement('a');
  link.href = url;
  link.download = `scraper-runs-${new Date().toISOString().slice(0, 10)}.csv`;
  document.body.appendChild(link);
  link.click();
  document.body.removeChild(link);
  URL.revokeObjectURL(url);
}

// ---------------------------------------------------------------------------
// Page
// ---------------------------------------------------------------------------
export function ScraperRunsPage() {
  const qc = useQueryClient();

  const { data, isLoading, error, refetch } = useQuery({
    queryKey: ['scraper-runs'],
    queryFn: async () => refuserDegrade((await api.get<ApiList>('/scraper-runs?per_page=50')).data),
    /**
     * G41-012 — la scrutation SUSPEND, elle ne disparaît pas.
     *
     * L'écran se rappelait toutes les dix secondes SANS AUCUNE condition :
     * ouvert la nuit sur des journaux où plus rien ne bouge, il interrogeait le
     * serveur 8 640 fois par jour pour la même réponse. Le patron existait déjà
     * dans `CampaignDetailPage` (constat G42-007) : `refetchInterval` en
     * EXPRESSION, relue à chaque tour.
     *
     * ⚠️ Ne jamais supprimer la scrutation : une liste figée pendant qu'une
     * collecte tourne serait une régression, pas une économie.
     */
    refetchInterval: (requete) =>
      uneCourseEnMouvement(requete.state.data?.data ?? []) ? 10_000 : relireSiBesoin(requete, totalARelire(requete.state.data?.meta)),
    // Onglet en arrière-plan : personne ne regarde. C'est déjà le défaut de
    // React Query ; on l'écrit pour que l'intention reste lisible.
    refetchIntervalInBackground: false,
  });

  const totalAttendu = useAttente(['scraper-runs']);

  const runs = useMemo<Run[]>(() => data?.data ?? [], [data]);

  const [filter, setFilter] = useState<Filter>('all');
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(1);
  const [selected, setSelected] = useState<Run | null>(null);
  const [confirmCancel, setConfirmCancel] = useState<Run | null>(null);

  // ----------------------------------------------------------------------
  // KPIs
  // ----------------------------------------------------------------------
  const counts = useMemo(() => {
    const c = { all: runs.length, running: 0, pending: 0, success: 0, failed: 0, cancelled: 0 };
    for (const r of runs) {
      if (r.status === 'running') c.running++;
      else if (r.status === 'pending') c.pending++;
      else if (isSuccess(r.status)) c.success++;
      else if (r.status === 'failed') c.failed++;
      else if (r.status === 'cancelled') c.cancelled++;
    }
    return c;
  }, [runs]);

  const successRate = useMemo(() => {
    const finished = counts.success + counts.failed + counts.cancelled;
    // Aucun passage terminé : il n'y a pas de taux, et surtout pas « 0 % ».
    if (finished === 0) return null;
    return Math.round((counts.success / finished) * 100);
  }, [counts]);

  // ----------------------------------------------------------------------
  // Filtrage
  // ----------------------------------------------------------------------
  const filtered = useMemo(() => {
    const q = search.trim().toLowerCase();
    return runs.filter((r) => {
      // Tab filter
      if (filter === 'running' && r.status !== 'running') return false;
      if (filter === 'pending' && r.status !== 'pending') return false;
      if (filter === 'success' && !isSuccess(r.status)) return false;
      if (filter === 'failed' && r.status !== 'failed') return false;
      if (filter === 'cancelled' && r.status !== 'cancelled') return false;
      // Search filter
      if (q) {
        const hay = `${r.source} ${getZone(r)} ${r.id}`.toLowerCase();
        if (!hay.includes(q)) return false;
      }
      return true;
    });
  }, [runs, filter, search]);

  const totalPages = Math.max(1, Math.ceil(filtered.length / PAGE_SIZE));
  const currentPage = Math.min(page, totalPages);
  const pageStart = (currentPage - 1) * PAGE_SIZE;
  const pageRows = filtered.slice(pageStart, pageStart + PAGE_SIZE);

  // Reset page when filter/search change
  function handleFilter(f: Filter) {
    setFilter(f);
    setPage(1);
  }
  function handleSearch(v: string) {
    setSearch(v);
    setPage(1);
  }

  // ----------------------------------------------------------------------
  // Mutations
  // ----------------------------------------------------------------------
  const cancelMutation = useMutation({
    mutationFn: async (id: number) => {
      const resp = await api.post<Run>(`/scraper-runs/${id}/cancel`);
      return resp.data;
    },
    onSuccess: (run, id) => {
      toast.success(`Passage n° ${run.id} annulé`);
      void qc.invalidateQueries({ queryKey: ['scraper-runs'] });
      // La réponse de A ne ferme pas la confirmation ouverte depuis sur B.
      setConfirmCancel((ouverte) => (ouverte?.id === id ? null : ouverte));
    },
    onError: (err: unknown) => {
      const msg = extractApiMessage(err) ?? 'Annulation impossible';
      toast.error(msg);
    },
  });

  const retryMutation = useMutation({
    mutationFn: async (id: number) => {
      const resp = await api.post<Run>(`/scraper-runs/${id}/retry`);
      return { sourceId: id, newRun: resp.data };
    },
    onSuccess: ({ sourceId, newRun }) => {
      toast.success(`Passage n° ${sourceId} relancé`, { description: `Nouveau passage n° ${newRun.id}` });
      void qc.invalidateQueries({ queryKey: ['scraper-runs'] });
    },
    onError: (err: unknown) => {
      const msg = extractApiMessage(err) ?? 'Relance impossible';
      toast.error(msg);
    },
  });

  // Rien reçu (chargement, panne) : aucun chiffre n'est connu, donc aucun zéro.
  const lus = data !== undefined;
  const enAttente = !lus && error === null;
  const clos = counts.success + counts.failed + counts.cancelled;
  const surLesDerniers = lus ? `sur ${counts.all > 1 ? `les ${counts.all} derniers` : 'le dernier'}` : 'sur les derniers';
  const total = data?.meta?.total;

  const tabs: Array<TabItem<Filter>> = ([
    { id: 'all',       label: 'Tous',       count: counts.all },
    { id: 'running',   label: 'En cours',   count: counts.running },
    { id: 'pending',   label: 'En attente', count: counts.pending },
    { id: 'success',   label: 'Terminés',   count: counts.success },
    { id: 'failed',    label: 'Échec',      count: counts.failed },
    { id: 'cancelled', label: 'Annulés',    count: counts.cancelled },
  ] as Array<TabItem<Filter> & { count: number }>).map(({ count, ...onglet }) => (lus ? { ...onglet, count } : onglet));

  return (
    <div data-testid="scraper-runs-page">
      <PageHeader
        title="Passages"
        subtitle="Chaque passage de collecte, en direct : en cours, terminés, en échec."
        badge={<LiveBadge label="En direct" refreshLabel="Mis à jour toutes les 10 secondes" />}
        actions={
          <>
            <Button
              variant="secondary"
              size="sm"
              iconLeft={<IconDownload />}
              onClick={() => exportCsv(filtered)}
              disabled={filtered.length === 0}
              data-testid="scraper-runs-export"
            >
              Exporter en CSV
            </Button>
          </>
        }
      />

      {/* KPI cards */}
      <div className="mb-6 grid grid-cols-2 gap-3 md:grid-cols-4">
        <KpiCard
          tone="sky"
          label="Total"
          value={<Chiffre valeur={total} enAttente={enAttente || (total === null && totalAttendu)} />}
          sublabel={['passages enregistrés', typeof total === 'number' ? misAJour(data?.meta?.calcule_le) : null].filter(Boolean).join(' · ')}
        />
        <KpiCard
          tone="violet"
          label="En cours"
          value={<Chiffre valeur={lus ? counts.running : null} enAttente={enAttente} />}
          sublabel={counts.pending > 0 ? `+ ${counts.pending} en attente` : surLesDerniers}
        />
        <KpiCard
          tone="emerald"
          label="Taux de succès"
          value={<Chiffre valeur={successRate} enAttente={enAttente} suffixe="%" />}
          sublabel={!lus ? surLesDerniers : clos === 0 ? 'aucun passage terminé' : `${counts.success} OK / ${clos} clos, ${surLesDerniers}`}
          {...(successRate === null ? {} : { progress: successRate })}
        />
        <KpiCard
          tone="rose"
          label="Échecs"
          value={<Chiffre valeur={lus ? counts.failed : null} enAttente={enAttente} />}
          sublabel={!lus ? surLesDerniers : counts.failed > 0 ? `à relancer, ${surLesDerniers}` : `aucun échec ${surLesDerniers}`}
        />
      </div>

      {/* Filters + search */}
      <div className="mb-4">
        <Tabs items={tabs} value={filter} onChange={handleFilter} variant="pills" />
      </div>

      <Toolbar
        left={
          <SearchInput
            label="Rechercher un passage par source, département ou numéro"
            value={search}
            onChange={handleSearch}
            placeholder="Rechercher source, dept, id…"
          />
        }
        right={
          <span className="text-xs text-slate-500 dark:text-slate-400 tabular-nums">
            {lus ? <>{filtered.length} passage{filtered.length > 1 ? 's' : ''} affiché{filtered.length > 1 ? 's' : ''}</> : null}
          </span>
        }
      />

      {/* Table — P0-3 : une panne n'est jamais une liste vide. */}
      {error !== null && data === undefined ? (
        <QueryErrorState error={error} contexte="l’historique des collectes" onRetry={() => void refetch()} />
      ) : isLoading ? (
        <RunsTableSkeleton />
      ) : filtered.length === 0 ? (
        <EmptyState
          icon={<IconRocket />}
          title={search || filter !== 'all' ? 'Aucun passage ne correspond' : 'Aucun passage pour l’instant'}
          description={
            search || filter !== 'all'
              ? 'Aucun résultat avec ces filtres.'
              : 'Aucun passage de collecte enregistré pour l’instant.'
          }
          action={
            search || filter !== 'all' ? (
              <Button variant="secondary" size="sm" onClick={() => { setSearch(''); setFilter('all'); }}>
                Réinitialiser
              </Button>
            ) : (
              // Un seul élément interactif (audit P1-4 : plus de bouton dans un lien).
              <Link
                to="/coverage"
                className="inline-flex h-10 items-center justify-center rounded-lg bg-brand-600 px-4 text-sm font-medium text-white shadow-sm hover:bg-brand-700"
              >
                Récupérer des entreprises
              </Link>
            )
          }
        />
      ) : (
        <Card padding="none" className="overflow-hidden" data-testid="scraper-runs-table">
          {/* D30-002 — conteneur a defilement horizontal. Sans lui, les 876 px
              de largeur minimale de ce tableau etaient coupes net par le
              `overflow-hidden` de la Card, sans aucun moyen de les atteindre. */}
          <TableScroll aria-label="Passages" template={RUNS_GRID}>
          {/* Header (sticky) */}
          <div
            className="sticky top-0 z-10 grid gap-3 border-b border-slate-200/70 bg-slate-50/80 px-4 py-2.5 text-xs font-semibold uppercase tracking-wider text-slate-500 backdrop-blur dark:border-slate-800 dark:bg-slate-900/80 dark:text-slate-400"
            style={{ gridTemplateColumns: RUNS_GRID }}
          >
            <div>Source</div>
            <div>Zone</div>
            <div>Statut</div>
            <div>Entreprises</div>
            <div>Démarré</div>
            <div className="text-right">Actions</div>
          </div>

          {/* Rows */}
          <div className="divide-y divide-slate-100 dark:divide-slate-800">
            {pageRows.map((run) => (
              <RunRow
                key={run.id}
                run={run}
                onOpenDetail={() => setSelected(run)}
                onAskCancel={() => setConfirmCancel(run)}
                onRetry={() => retryMutation.mutate(run.id)}
                retryLoading={retryMutation.isPending && retryMutation.variables === run.id}
              />
            ))}
          </div>
          </TableScroll>

          {/* Pagination */}
          {totalPages > 1 ? (
            <div className="flex items-center justify-between border-t border-slate-100 bg-white/60 px-4 py-3 text-xs text-slate-600 dark:border-slate-800 dark:bg-slate-900/40 dark:text-slate-400">
              <span>
                Page {currentPage} / {totalPages}
                <span className="mx-2 text-slate-500 dark:text-slate-700">·</span>
                {filtered.length} {filtered.length > 1 ? 'passages' : 'passage'}
              </span>
              <div className="flex items-center gap-1">
                <Button
                  variant="ghost"
                  size="sm"
                  onClick={() => setPage((p) => Math.max(1, p - 1))}
                  disabled={currentPage <= 1}
                >
                  ‹ Précédent
                </Button>
                <Button
                  variant="ghost"
                  size="sm"
                  onClick={() => setPage((p) => Math.min(totalPages, p + 1))}
                  disabled={currentPage >= totalPages}
                >
                  Suivant ›
                </Button>
              </div>
            </div>
          ) : null}
        </Card>
      )}

      {/* Drawer détail */}
      <Drawer
        open={!!selected}
        onClose={() => setSelected(null)}
        title={selected ? `Passage n° ${selected.id}` : ''}
        width="lg"
      >
        {selected ? <RunDrawerContent run={selected} /> : null}
      </Drawer>

      {/* Confirm cancel modal */}
      <Modal
        open={!!confirmCancel}
        onClose={() => setConfirmCancel(null)}
        title="Annuler ce passage ?"
        description={confirmCancel ? `Passage n° ${confirmCancel.id} · source ${confirmCancel.source}. Les traitements en cours seront interrompus.` : ''}
        size="sm"
        footer={
          <>
            <Button variant="ghost" onClick={() => setConfirmCancel(null)} disabled={cancelMutation.isPending}>
              Garder
            </Button>
            <Button
              variant="destructive"
              loading={cancelMutation.isPending}
              onClick={() => confirmCancel && cancelMutation.mutate(confirmCancel.id)}
              data-testid="scraper-runs-cancel-confirm"
            >
              Annuler le passage
            </Button>
          </>
        }
      />
    </div>
  );
}

// ---------------------------------------------------------------------------
// Menu items builder (extracted to avoid TS spread inference issues)
// ---------------------------------------------------------------------------
function buildMenuItems(args: {
  cancellable: boolean;
  retryable: boolean;
  onOpenDetail: () => void;
  onAskCancel: () => void;
  onRetry: () => void;
}): MenuItem[] {
  const { cancellable, retryable, onOpenDetail, onAskCancel, onRetry } = args;
  const items: MenuItem[] = [
    { id: 'detail', label: 'Voir détails', onSelect: onOpenDetail },
  ];
  if (cancellable || retryable) {
    items.push({ id: 'div', divider: true, label: '' });
  }
  if (cancellable) {
    items.push({ id: 'cancel', label: 'Annuler le passage', destructive: true, onSelect: onAskCancel });
  }
  if (retryable) {
    items.push({ id: 'retry', label: 'Relancer', onSelect: onRetry });
  }
  return items;
}

// ---------------------------------------------------------------------------
// Row component
// ---------------------------------------------------------------------------
function RunRow({
  run,
  onOpenDetail,
  onAskCancel,
  onRetry,
  retryLoading,
}: {
  run: Run;
  onOpenDetail: () => void;
  onAskCancel: () => void;
  onRetry: () => void;
  retryLoading: boolean;
}) {
  const agir = !useMesPermissions().refuse('lancerCollecte');
  const cancellable = agir && isCancellable(run.status);
  const retryable = agir && isRetryable(run.status);
  const stat = getCompaniesStat(run);
  const date = datePassage(run);

  return (
    <div
      // t17 : la ligne reste cliquable à la souris ; au clavier, c'est le nom qui ouvre le détail (jamais un bouton dans un bouton).
      onClick={onOpenDetail}
      data-testid={`run-row-${run.id}`}
      data-run-id={run.id}
      className={cn(
        'grid cursor-pointer items-center gap-3 px-4 py-3 text-sm transition-colors',
        'hover:bg-slate-50 dark:hover:bg-slate-800/40',
      )}
      // TABLEAU-DEFILABLE: enferme par ScraperRunsPage.tsx — cette ligne est
      // montee a l'interieur du <TableScroll> de la liste, pas ici.
      style={{ gridTemplateColumns: RUNS_GRID }}
    >
      <div className="min-w-0 truncate font-medium text-slate-900 dark:text-white" title={run.source}>
        <button type="button" className="max-w-full truncate text-left" onClick={(e) => { e.stopPropagation(); onOpenDetail(); }}>{run.source}</button>
      </div>
      <div className="text-xs text-slate-600 tabular-nums dark:text-slate-400">{getZone(run)}</div>
      <div>
        <StatusPill tone={mapStatusToTone(run.status)} pulse={run.status === 'running'}>
          {statusLabel(run.status)}
        </StatusPill>
      </div>
      <div className="text-xs tabular-nums text-slate-700 dark:text-slate-300">
        {stat ? (
          <>
            <span className="font-medium">{stat.created}</span>
            <span className="text-slate-500">/{stat.target || '?'}</span>
          </>
        ) : (
          <span className="text-slate-500">—</span>
        )}
      </div>
      <Tooltip content={date.iso === null ? 'Date inconnue' : `${date.nature === 'demarre' ? 'Démarré' : 'Heure de départ inconnue ; enregistré'} le ${formatAbsolute(date.iso)}`}>
        <span className="text-xs text-slate-600 dark:text-slate-400">{date.nature === 'enregistre' && date.iso !== null ? 'enregistré ' : ''}{formatRelative(date.iso)}</span>
      </Tooltip>
      <div className="flex items-center justify-end gap-1" onClick={(e) => e.stopPropagation()}>
        {cancellable ? (
          <Tooltip content="Annuler">
            <IconButton
              label="Annuler le passage"
              size="sm"
              variant="ghost"
              onClick={onAskCancel}
              data-testid="run-cancel"
            >
              <IconStop />
            </IconButton>
          </Tooltip>
        ) : retryable ? (
          <Tooltip content="Relancer">
            <IconButton
              label="Relancer le passage"
              size="sm"
              variant="ghost"
              onClick={onRetry}
              disabled={retryLoading}
              data-testid="run-retry"
            >
              <IconRetry />
            </IconButton>
          </Tooltip>
        ) : null}
        <DropdownMenu
          trigger={
            <IconButton label="Actions" size="sm" variant="ghost">
              <IconDots />
            </IconButton>
          }
          items={buildMenuItems({ cancellable, retryable, onOpenDetail, onAskCancel, onRetry })}
        />
      </div>
    </div>
  );
}

// ---------------------------------------------------------------------------
// Drawer content
// ---------------------------------------------------------------------------
function RunDrawerContent({ run }: { run: Run }) {
  const stat = getCompaniesStat(run);
  const payload = run.request_payload ?? {};
  const response = run.response_payload ?? {};

  return (
    <div className="space-y-5 text-sm">
      <div className="flex items-center gap-3">
        <StatusPill tone={mapStatusToTone(run.status)} pulse={run.status === 'running'}>
          {statusLabel(run.status)}
        </StatusPill>
      </div>

      <div>
        <div className="text-xs font-semibold uppercase tracking-wider text-slate-500 dark:text-slate-400">
          Source · Zone
        </div>
        <div className="mt-1 text-base font-medium text-slate-900 dark:text-white">
          {run.source} <span className="text-slate-500">·</span> {getZone(run)}
        </div>
      </div>

      <div className="grid grid-cols-2 gap-3">
        <DataItem label="Démarré" value={run.started_at ? formatAbsolute(run.started_at) : 'Heure inconnue'} hint={run.started_at ? formatRelative(run.started_at) : `enregistré le ${formatAbsolute(datePassage(run).iso)}`} />
        <DataItem label="Terminé" value={formatAbsolute(run.finished_at)} hint={run.finished_at ? formatRelative(run.finished_at) : 'en cours'} />
        <DataItem
          label="Entreprises"
          value={stat ? `${stat.created} / ${stat.target || '?'}` : '—'}
          {...(stat && stat.target > 0 ? { hint: `${Math.round((stat.created / stat.target) * 100)}%` } : {})}
        />
      </div>

      {run.error ? (
        <div className="rounded-lg bg-rose-50 p-3 ring-1 ring-rose-200 dark:bg-rose-950/40 dark:ring-rose-900/50">
          <div className="text-xs font-semibold uppercase tracking-wider text-rose-700 dark:text-rose-300">
            Erreur
          </div>
          <pre role="group" aria-label="Détail de l’erreur" tabIndex={0} className="mt-1 max-h-32 overflow-auto whitespace-pre-wrap break-words font-mono text-xs text-rose-800 dark:text-rose-200">
            {run.error}
          </pre>
        </div>
      ) : null}

      {Object.keys(payload).length > 0 ? (
        <details className="rounded-lg bg-slate-50 p-3 ring-1 ring-slate-200 dark:bg-slate-800/40 dark:ring-slate-800">
          <summary className="cursor-pointer text-xs font-semibold uppercase tracking-wider text-slate-500 dark:text-slate-400">
            Données envoyées
          </summary>
          <pre role="group" aria-label="Données envoyées" tabIndex={0} className="mt-2 max-h-48 overflow-auto whitespace-pre-wrap break-words font-mono text-xs text-slate-700 dark:text-slate-300">
            {JSON.stringify(payload, null, 2)}
          </pre>
        </details>
      ) : null}

      {Object.keys(response).length > 0 ? (
        <details className="rounded-lg bg-slate-50 p-3 ring-1 ring-slate-200 dark:bg-slate-800/40 dark:ring-slate-800">
          <summary className="cursor-pointer text-xs font-semibold uppercase tracking-wider text-slate-500 dark:text-slate-400">
            Données reçues
          </summary>
          <pre role="group" aria-label="Données reçues" tabIndex={0} className="mt-2 max-h-48 overflow-auto whitespace-pre-wrap break-words font-mono text-xs text-slate-700 dark:text-slate-300">
            {JSON.stringify(response, null, 2)}
          </pre>
        </details>
      ) : null}
    </div>
  );
}

function DataItem({ label, value, hint }: { label: string; value: string; hint?: string }) {
  return (
    <div className="rounded-lg bg-slate-50 p-2.5 ring-1 ring-slate-100 dark:bg-slate-800/40 dark:ring-slate-800">
      <div className="text-xs font-semibold uppercase tracking-wider text-slate-500 dark:text-slate-400">{label}</div>
      <div className="mt-0.5 truncate font-medium text-slate-900 dark:text-white" title={value}>{value}</div>
      {hint ? <div className="text-xs text-slate-500 dark:text-slate-400">{hint}</div> : null}
    </div>
  );
}

// ---------------------------------------------------------------------------
// Skeleton
// ---------------------------------------------------------------------------
function RunsTableSkeleton() {
  return (
    <Card padding="none" className="overflow-hidden" aria-busy="true">
      <div className="border-b border-slate-200/70 px-4 py-2.5 dark:border-slate-800">
        <Skeleton className="h-3.5 w-32" />
      </div>
      <div className="divide-y divide-slate-100 dark:divide-slate-800">
        {Array.from({ length: 8 }).map((_, i) => (
          <div key={i} className="grid grid-cols-7 items-center gap-3 px-4 py-3">
            <Skeleton className="h-3 w-12" />
            <Skeleton className="h-3.5 w-24" />
            <Skeleton className="h-3 w-10" />
            <Skeleton className="h-5 w-20 rounded-full" />
            <Skeleton className="h-3 w-14" />
            <Skeleton className="h-3 w-20" />
            <Skeleton className="h-7 w-16 justify-self-end" />
          </div>
        ))}
      </div>
    </Card>
  );
}

// ---------------------------------------------------------------------------
// Helpers (axios error → string)
// ---------------------------------------------------------------------------
/** Lot 2 UX — jamais un code brut à l'écran (voir `messageApiLisible`). */
function extractApiMessage(err: unknown): string | null {
  return messageApiLisible(err);
}
