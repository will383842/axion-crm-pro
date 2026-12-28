/**
 * Sprint 19.7 — CollectesListePage.
 *
 * Liste des campagnes de scraping. Card-based, gradient title, KPIs en haut,
 * filter tabs par statut, cards avec progress bar live.
 */
import { useMemo, useState } from 'react';
import { Link, useNavigate } from '@tanstack/react-router';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { toast } from 'sonner';
import {
  Megaphone, Plus, Pause, Play, X, Search,
  Building2, Clock, Map as MapIcon, MoreVertical,
} from 'lucide-react';
import { api, messageApiLisible } from '@/lib/api';
import { useAntiRebond } from '@/hooks/useAntiRebond';
import {
  Button,
  Card,
  cn,
  DropdownMenu,
  Chiffre,
  EmptyState,
  Input,
  KpiCard,
  LiveBadge,
  PageHeader,
  QueryErrorState,
  Skeleton,
  StatusPill,
  Tabs,
  type MenuItem,
  type TabItem,
} from '@/components/ui';
import { useEtatListe, usePageBornee } from '@/hooks/useEtatListe';
import { Pagination } from '@/features/companies/components/Pagination';
import { AmpleurCollecte, ConfirmerGeste } from './ConfirmerGeste';
import { formaterDate } from '@/features/collecte/types';
import { useMesPermissions } from '@/lib/permissions';
import {
  type Campaign,
  type CampaignStatus,
  type CampaignsListResponse,
  STATUS_LABEL,
  PAUSED_REASON_LABEL,
  statusToTone,
  uneCampagneEnMouvement,
} from './types';
import { nomDeSource } from './sources';
import { refuserDegrade } from '@/lib/lecture';

type Filter = 'all' | CampaignStatus;

const FILTER_TABS: Array<{ id: Filter; label: string }> = [
  { id: 'all',       label: 'Toutes' },
  { id: 'draft',     label: 'Brouillons' },
  { id: 'scheduled', label: 'Planifiées' },
  { id: 'running',   label: 'En cours' },
  { id: 'paused',    label: 'En pause' },
  { id: 'completed', label: 'Terminées' },
  { id: 'failed',    label: 'En échec' },
  { id: 'cancelled', label: 'Annulées' },
];

const PAR_PAGE = 24;
const DEFAUTS = { onglet: 'all', archivees: 'non', search: '' };
const PERMIS = { onglet: FILTER_TABS.map((t) => t.id), archivees: ['non', 'oui'] };

/** `undefined` : le serveur n'a rien dit, on n'invente pas un zéro. */
const somme = (parStatut: Partial<Record<CampaignStatus, number>> | undefined): number | undefined =>
  parStatut && Object.values(parStatut).reduce((s, n) => s + n, 0);

export function CollectesListePage() {
  const navigate = useNavigate();
  const qc = useQueryClient();
  // Gardés dans l'adresse : revenir d'une fiche ramène au même endroit. La recherche, texte libre, n'y paraît jamais.
  const { etat, page, filtrer, allerPage } = useEtatListe(DEFAUTS, { permis: PERMIS, prives: ['search'] });
  const filter = etat.onglet as Filter;
  const search = etat.search;
  // Lot 3 — les collectes archivées (tests, anciennes) sont masquées par
  // défaut ; rien n'est supprimé, une case les fait réapparaître.
  const voirArchivees = etat.archivees === 'oui';
  // G42-010 — anti-rebond de 300 ms AVANT la requete.
  //
  // Mesure du 2026-08-20 sur `/companies`, meme cablage (voir
  // `tests/perf/recherche-anti-rebond.test.tsx`) : taper « boulangerie »
  // (11 caracteres) lancait 11 requetes serveur. Apres : 1.
  //
  // ⚠️ Le champ garde `search` (valeur IMMEDIATE) pour son `value` : la
  // lettre s'affiche sans attendre. Seule la requete patiente.
  const rechercheDifferee = useAntiRebond(search);

  const { data, isLoading, isPlaceholderData, error, refetch } = useQuery({
    queryKey: ['campaigns', { search: rechercheDifferee, voirArchivees, filter, page }],
    queryFn: async () =>
      refuserDegrade((await api.get<CampaignsListResponse>('/collectes', {
        params: { per_page: PAR_PAGE, page, status: filter === 'all' ? undefined : filter, search: rechercheDifferee || undefined, archivees: voirArchivees ? 'tous' : undefined },
      })).data),
    placeholderData: (precedent) => precedent,
    /**
     * G41-012 — la scrutation SUSPEND, elle ne disparaît pas.
     *
     * L'écran se rappelait toutes les dix secondes SANS AUCUNE condition :
     * ouvert la nuit sur une liste où plus rien ne bouge, il interrogeait le
     * serveur 8 640 fois par jour pour la même réponse. Le patron de la
     * réparation existait déjà à côté (`CollecteDetailPage`, constat G42-007) :
     * `refetchInterval` en EXPRESSION, lue à chaque tour.
     *
     * ⚠️ Ce qu'il ne faut SURTOUT pas faire : supprimer la scrutation. Une liste
     * qui ne se rafraîchit plus pendant qu'une collecte tourne serait une
     * régression fonctionnelle, pas une économie. On suspend sur les états, on
     * ne coupe jamais pendant qu'un état peut changer.
     */
    refetchInterval: (requete) =>
      uneCampagneEnMouvement(requete.state.data?.data ?? []) ? 10_000 : false,
    // Onglet en arrière-plan : personne ne regarde. C'est déjà le défaut de
    // React Query ; on l'écrit pour que le jour où un défaut global change,
    // l'intention de cet écran reste lisible.
    refetchIntervalInBackground: false,
  });

  const campaigns = useMemo<Campaign[]>(() => data?.data ?? [], [data]);

  // Comptés par le serveur sur toute la sélection : la page n'en montre qu'une partie.
  const { par_statut: parStatut, totaux } = data?.meta ?? {};
  const lastPage = data?.meta?.last_page ?? 1;
  usePageBornee(page, isPlaceholderData ? undefined : data?.meta?.last_page, allerPage);

  const pauseMutation = useMutation({
    mutationFn: async (id: number) => (await api.post<Campaign>(`/collectes/${id}/pause`)).data,
    onSuccess: () => { toast.success('Collecte mise en pause'); void qc.invalidateQueries({ queryKey: ['campaigns'] }); },
    onError: (e) => toast.error(extractApiMessage(e) ?? 'Pause impossible'),
  });
  const resumeMutation = useMutation({
    mutationFn: async (id: number) => (await api.post<Campaign>(`/collectes/${id}/resume`)).data,
    onSuccess: () => { toast.success('Collecte reprise'); void qc.invalidateQueries({ queryKey: ['campaigns'] }); },
    onError: (e) => toast.error(extractApiMessage(e) ?? 'Reprise impossible'),
  });
  const cancelMutation = useMutation({
    mutationFn: async (id: number) => (await api.post<Campaign>(`/collectes/${id}/cancel`)).data,
    onSuccess: () => { toast.success('Collecte annulée'); void qc.invalidateQueries({ queryKey: ['campaigns'] }); },
    onError: (e) => toast.error(extractApiMessage(e) ?? 'Annulation impossible'),
  });
  const [aAnnuler, setAAnnuler] = useState<number | null>(null);
  const [aReprendre, setAReprendre] = useState<number | null>(null);
  // La liste ne dit pas combien de départements compte une région : la fiche, si.
  const ficheAReprendre = useQuery({
    queryKey: ['campaign', aReprendre],
    queryFn: async () => (await api.get<Campaign>(`/collectes/${aReprendre}`)).data,
    enabled: aReprendre !== null,
  });
  const [aSupprimer, setASupprimer] = useState<Campaign | null>(null);
  const archiveMutation = useMutation({
    mutationFn: async ({ id, archiver }: { id: number; archiver: boolean }) =>
      (await api.post<Campaign>(`/collectes/${id}/${archiver ? 'archive' : 'unarchive'}`)).data,
    onSuccess: (_d, v) => {
      toast.success(v.archiver ? 'Collecte archivée (masquée de la liste)' : 'Collecte désarchivée');
      void qc.invalidateQueries({ queryKey: ['campaigns'] });
    },
    onError: (e) => toast.error(extractApiMessage(e) ?? 'Archivage impossible'),
  });
  const deleteMutation = useMutation({
    mutationFn: async (id: number) => api.delete(`/collectes/${id}`),
    onSuccess: () => { toast.success('Collecte supprimée'); void qc.invalidateQueries({ queryKey: ['campaigns'] }); },
    onError: (e) => toast.error(extractApiMessage(e) ?? 'Suppression impossible'),
  });

  // Rien reçu (chargement, panne) : aucun chiffre n'est connu, donc aucun zéro.
  const lues = data !== undefined;
  const chiffre = (n: number | undefined) => <Chiffre valeur={n} enAttente={!lues && error === null} />;

  const tabs: Array<TabItem<Filter>> = FILTER_TABS.map((t) => ({
    id: t.id,
    label: t.label,
    ...(parStatut ? { count: t.id === 'all' ? somme(parStatut) ?? 0 : parStatut[t.id] ?? 0 } : {}),
  }));

  return (
    <div>
      <PageHeader
        title="Collectes d’entreprises"
        subtitle="Vos collectes d’entreprises."
        badge={<LiveBadge label="En direct" refreshLabel="Mis à jour toutes les 10 secondes" />}
        actions={
          <Button
            droit="lancerCollecte"
            variant="primary"
            size="md"
            iconLeft={<Plus className="h-4 w-4" />}
            onClick={() => { void navigate({ to: '/collectes/new' }); }}
          >
            Nouvelle collecte
          </Button>
        }
      />

      <ConfirmerGeste
        geste="annuler"
        ouverte={aAnnuler !== null}
        enCours={cancelMutation.isPending}
        horsLigne={cancelMutation.isPaused}
        onConfirmer={() => { if (aAnnuler !== null) cancelMutation.mutate(aAnnuler, { onSettled: () => setAAnnuler(null) }); }}
        onFermer={() => setAAnnuler(null)}
      />
      <ConfirmerGeste
        geste="reprendre"
        ouverte={aReprendre !== null}
        enCours={resumeMutation.isPending}
        horsLigne={resumeMutation.isPaused}
        onConfirmer={() => { if (aReprendre !== null) resumeMutation.mutate(aReprendre, { onSettled: () => setAReprendre(null) }); }}
        onFermer={() => setAReprendre(null)}
        bloque={ficheAReprendre.data === undefined}
      >
        {ficheAReprendre.data ? <AmpleurCollecte collecte={ficheAReprendre.data} /> : (
          <div className="flex flex-wrap items-center gap-3 text-sm text-slate-600" role="status">
            {ficheAReprendre.isError && !ficheAReprendre.isFetching ? (
              <>
                Nombre de départements indisponible : la collecte ne peut pas être reprise d’ici pour l’instant.
                <Button variant="secondary" size="sm" onClick={() => void ficheAReprendre.refetch()}>Réessayer</Button>
              </>
            ) : 'Lecture du nombre de départements…'}
          </div>
        )}
      </ConfirmerGeste>
      <ConfirmerGeste
        geste="supprimer"
        ouverte={aSupprimer !== null}
        enCours={deleteMutation.isPending}
        horsLigne={deleteMutation.isPaused}
        onConfirmer={() => { if (aSupprimer !== null) deleteMutation.mutate(aSupprimer.id, { onSettled: () => setASupprimer(null) }); }}
        onFermer={() => setASupprimer(null)}
      >
        {aSupprimer !== null ? <p className="break-words text-sm font-medium text-slate-800 dark:text-slate-100">{aSupprimer.name}</p> : null}
      </ConfirmerGeste>

      {/* KPIs */}
      <div className="mb-6 grid grid-cols-2 gap-3 md:grid-cols-4">
        <KpiCard tone="sky"     label="Total"               value={chiffre(somme(totaux))}      sublabel="collectes" />
        <KpiCard tone="violet"  label="En cours"            value={chiffre(totaux && (totaux.running ?? 0))}  sublabel={totaux?.paused ? `+ ${totaux.paused} en pause` : 'en exécution'} />
        <KpiCard tone="emerald" label="Terminées"           value={chiffre(totaux && (totaux.completed ?? 0))} sublabel="succès complets" />
        <KpiCard tone="amber"   label="Entreprises créées"  value={chiffre(data?.meta?.entreprises_creees)} sublabel="toutes collectes, archivées comprises" />
      </div>

      {/* Filters + search */}
      <div className="mb-4 flex flex-wrap items-center gap-3">
        <Tabs items={tabs} value={filter} onChange={(onglet) => filtrer({ onglet })} variant="pills" />
        <label className="inline-flex items-center gap-2 text-sm text-slate-600 dark:text-slate-300">
          <input
            type="checkbox"
            checked={voirArchivees}
            onChange={(e) => filtrer({ archivees: e.target.checked ? 'oui' : 'non' })}
            className="h-4 w-4 rounded border-slate-300"
          />
          Afficher les collectes archivées
        </label>
        <div className="ml-auto w-full max-w-xs">
          <Input
            iconLeft={<Search className="h-4 w-4" />}
            placeholder="Rechercher par nom…"
            value={search}
            onChange={(e) => filtrer({ search: e.target.value })}
          />
        </div>
      </div>

      {/* Body — P0-3 : une panne n'est jamais une liste vide. */}
      {error !== null && data === undefined ? (
        <QueryErrorState error={error} contexte="les collectes" onRetry={() => void refetch()} />
      ) : isLoading ? (
        <ListSkeleton />
      ) : campaigns.length === 0 ? (
        <EmptyState
          icon={<Megaphone className="h-8 w-8" />}
          title={search || filter !== 'all' ? 'Aucune collecte ne correspond' : 'Aucune collecte pour l’instant'}
          description={
            search || filter !== 'all'
              ? 'Aucun résultat avec ces filtres.'
              : 'Aucune collecte pour l’instant.'
          }
          action={
            search || filter !== 'all' ? (
              <Button variant="secondary" size="sm" onClick={() => filtrer({ search: '', onglet: 'all' })}>
                Réinitialiser
              </Button>
            ) : (
              <Button
                droit="lancerCollecte"
                variant="primary"
                size="md"
                iconLeft={<Plus className="h-4 w-4" />}
                onClick={() => { void navigate({ to: '/collectes/new' }); }}
              >
                Créer une collecte
              </Button>
            )
          }
        />
      ) : (
        <div className="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-3">
          {campaigns.map((c) => (
            <CampaignCard
              key={c.id}
              campaign={c}
              enCours={pauseMutation.isPending || resumeMutation.isPending || cancelMutation.isPending}
              onEdit={() => { void navigate({ to: '/collectes/new', search: { modifier: c.id } as never }); }}
              onPause={() => pauseMutation.mutate(c.id)}
              onResume={() => setAReprendre(c.id)}
              onCancel={() => setAAnnuler(c.id)}
              onDelete={() => setASupprimer(c)}
              onArchive={(archiver) => archiveMutation.mutate({ id: c.id, archiver })}
            />
          ))}
        </div>
      )}
      <Pagination page={page} lastPage={lastPage} total={data?.meta?.total} onChange={allerPage} />
    </div>
  );
}

// ---------------------------------------------------------------------------
// CampaignCard
// ---------------------------------------------------------------------------
function CampaignCard({
  campaign,
  enCours,
  onEdit,
  onPause,
  onResume,
  onCancel,
  onDelete,
  onArchive,
}: {
  campaign: Campaign;
  /** Un geste est parti : un second clic donnerait « repris » ET « impossible de reprendre ». */
  enCours: boolean;
  onEdit: () => void;
  onPause: () => void;
  onResume: () => void;
  onCancel: () => void;
  onDelete: () => void;
  onArchive: (archiver: boolean) => void;
}) {
  const tone = statusToTone(campaign.status);
  const isLive = campaign.status === 'running';
  const isPaused = campaign.status === 'paused';

  const sources = (campaign.sources ?? []).slice(0, 5);
  const moreSources = Math.max(0, (campaign.sources?.length ?? 0) - sources.length);

  const menuItems: MenuItem[] = [
    { id: 'open', label: 'Voir détails', onSelect: () => { window.location.assign(`/collectes/${campaign.id}`); } },
  ];
  const { refuse } = useMesPermissions();
  const agir = !refuse('lancerCollecte');
  if (agir && campaign.status === 'draft') {
    menuItems.push({ id: 'edit', label: 'Modifier', onSelect: onEdit });
  }
  if (agir && campaign.can_pause) {
    menuItems.push({ id: 'pause', label: 'Mettre en pause', onSelect: onPause });
  }
  if (agir && campaign.can_resume) {
    menuItems.push({ id: 'resume', label: 'Reprendre', onSelect: onResume });
  }
  if (agir && campaign.can_cancel) {
    menuItems.push({ id: 'cancel', label: 'Annuler', destructive: true, onSelect: onCancel });
  }
  if (agir && campaign.archived_at) {
    menuItems.push({ id: 'unarchive', label: 'Désarchiver', onSelect: () => onArchive(false) });
  } else if (agir && ['draft', 'completed', 'cancelled', 'failed'].includes(campaign.status)) {
    menuItems.push({ id: 'archive', label: 'Archiver (masquer de la liste)', onSelect: () => onArchive(true) });
  }
  if (campaign.status === 'draft' && !refuse('supprimer')) {
    menuItems.push({ id: 'div', divider: true, label: '' });
    menuItems.push({ id: 'delete', label: 'Supprimer', destructive: true, onSelect: onDelete });
  }

  return (
    <Card hover padding="md" className="flex flex-col gap-3">
      <div className="flex items-start justify-between gap-2">
        <Link
          to="/collectes/$collecteId"
          params={{ collecteId: String(campaign.id) }}
          className="min-w-0 flex-1"
        >
          <h3 className="truncate text-base font-semibold tracking-tight text-slate-900 dark:text-white">
            {campaign.name}
          </h3>
          {campaign.description ? (
            <p className="mt-0.5 truncate text-sm md:text-xs text-slate-500 dark:text-slate-400">{campaign.description}</p>
          ) : null}
        </Link>
        <DropdownMenu
          trigger={
            <button
              type="button"
              aria-label="Actions"
              className="rounded-md p-1 text-slate-500 hover:bg-slate-100 hover:text-slate-700 dark:hover:bg-slate-800"
            >
              <MoreVertical className="h-4 w-4" />
            </button>
          }
          items={menuItems}
        />
      </div>

      <div className="flex items-center gap-2">
        <StatusPill tone={tone} pulse={isLive}>{STATUS_LABEL[campaign.status]}</StatusPill>
        {campaign.archived_at ? (
          <span className="text-xs font-medium text-slate-500 dark:text-slate-400">· archivée</span>
        ) : null}
        {campaign.status === 'scheduled' && campaign.scheduled_at ? (
          <span className="text-xs text-slate-500 dark:text-slate-400">· prévue le {formaterDate(campaign.scheduled_at)}</span>
        ) : null}
        {isPaused && campaign.paused_reason ? (
          <span className="text-xs text-slate-500 dark:text-slate-400">
            · {PAUSED_REASON_LABEL[campaign.paused_reason] ?? campaign.paused_reason}
          </span>
        ) : null}
      </div>

      {campaign.sans_etape ? (
        <p className="rounded-lg bg-amber-50 p-2 text-sm text-amber-900 ring-1 ring-amber-200">
          <strong>Rien à collecter.</strong> {campaign.sans_etape}
        </p>
      ) : null}

      {/* Sources */}
      <div className="flex flex-wrap items-center gap-1.5">
        {sources.map((s) => (
          <span
            key={s}
            className="inline-flex items-center gap-1 rounded-md bg-slate-100 px-2 py-0.5 text-xs font-medium text-slate-700 dark:bg-slate-800 dark:text-slate-300"
          >
            {nomDeSource(s)}
          </span>
        ))}
        {moreSources > 0 ? (
          <span className="text-xs text-slate-500 dark:text-slate-400">+ {moreSources}</span>
        ) : null}
      </div>

      {/* Zones */}
      <div className="flex flex-wrap items-center gap-1.5">
        <MapIcon className="h-3 w-3 text-slate-500" />
        {(campaign.zones ?? []).slice(0, 6).map((z, i) => (
          <span
            key={`${z.type}-${z.code}-${i}`}
            className="inline-flex items-center gap-1 rounded-md bg-sky-50 px-1.5 py-0.5 text-xs font-medium text-sky-700 dark:bg-sky-950/40 dark:text-sky-300"
          >
            {z.type === 'department' ? 'Dépt' : z.type === 'region' ? 'Rég' : 'Ville'} {z.code}
          </span>
        ))}
        {(campaign.zones?.length ?? 0) > 6 ? (
          <span className="text-xs text-slate-500">+ {(campaign.zones?.length ?? 0) - 6}</span>
        ) : null}
      </div>

      {/* Progress entreprises */}
      <div>
        <div className="flex items-baseline justify-between gap-2 text-xs">
          <span className="inline-flex items-center gap-1 text-slate-500 dark:text-slate-400">
            <Building2 className="h-3 w-3" /> Entreprises
          </span>
          <span className="font-mono tabular-nums text-slate-700 dark:text-slate-300">
            <span className="font-semibold text-slate-900 dark:text-white">{campaign.companies_created}</span>
            <span className="text-slate-500"> / {campaign.max_companies}</span>
          </span>
        </div>
        <div className="mt-1 h-1.5 w-full overflow-hidden rounded-full bg-slate-100 dark:bg-slate-800">
          <div
            className={cn(
              'h-full rounded-full bg-gradient-to-r transition-[width] duration-500',
              isLive ? 'from-emerald-500 to-teal-600' : 'from-slate-400 to-slate-500',
            )}
            style={{ width: `${Math.min(100, Math.round((campaign.companies_created / Math.max(1, campaign.max_companies)) * 100))}%` }}
          />
        </div>
      </div>

      {/* Progress durée */}
      <div>
        <div className="flex items-baseline justify-between gap-2 text-xs">
          <span className="inline-flex items-center gap-1 text-slate-500 dark:text-slate-400">
            <Clock className="h-3 w-3" /> Durée
          </span>
          <span className="font-mono tabular-nums text-slate-700 dark:text-slate-300">
            <span className="font-semibold text-slate-900 dark:text-white">{campaign.elapsed_minutes}</span>
            <span className="text-slate-500"> / {campaign.max_duration_minutes} min</span>
          </span>
        </div>
        <div className="mt-1 h-1.5 w-full overflow-hidden rounded-full bg-slate-100 dark:bg-slate-800">
          <div
            className="h-full rounded-full bg-gradient-to-r from-sky-500 to-blue-600 transition-[width] duration-500"
            style={{ width: `${Math.min(100, Math.round((campaign.elapsed_minutes / Math.max(1, campaign.max_duration_minutes)) * 100))}%` }}
          />
        </div>
      </div>

      <div className="mt-1 flex items-center gap-2 border-t border-slate-100 pt-3 dark:border-slate-800">
        {campaign.can_pause ? (
          <Button droit="lancerCollecte" variant="ghost" size="sm" iconLeft={<Pause className="h-3.5 w-3.5" />} disabled={enCours} onClick={onPause}>
            Pause
          </Button>
        ) : null}
        {campaign.can_resume ? (
          <Button droit="lancerCollecte" variant="ghost" size="sm" iconLeft={<Play className="h-3.5 w-3.5" />} disabled={enCours} onClick={onResume}>
            Reprendre
          </Button>
        ) : null}
        {campaign.can_cancel ? (
          <Button droit="lancerCollecte" variant="ghost" size="sm" iconLeft={<X className="h-3.5 w-3.5" />} disabled={enCours} onClick={onCancel}>
            Annuler
          </Button>
        ) : null}
        <Link
          to="/collectes/$collecteId"
          params={{ collecteId: String(campaign.id) }}
          className="ml-auto text-xs font-medium text-brand-600 hover:text-brand-700 dark:text-brand-400"
        >
          Voir détails →
        </Link>
      </div>
    </Card>
  );
}

function ListSkeleton() {
  return (
    <div className="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-3">
      {Array.from({ length: 6 }).map((_, i) => (
        <Card key={i} padding="md" className="flex flex-col gap-3">
          <Skeleton className="h-5 w-40" />
          <Skeleton className="h-3 w-24" />
          <Skeleton className="h-2 w-full" />
          <Skeleton className="h-2 w-full" />
        </Card>
      ))}
    </div>
  );
}

/** Lot 2 UX — jamais un code brut à l'écran (voir `messageApiLisible`). */
function extractApiMessage(err: unknown): string | null {
  return messageApiLisible(err);
}
