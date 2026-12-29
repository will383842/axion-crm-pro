/**
 * Sprint Pipeline 360° — AudiencesListPage.
 *
 * Liste des audiences email (segments dynamiques). Cards avec member count,
 * status pulsé, dernière refresh relative et menu actions (refresh / toggle / delete).
 */
import type { ReglageDestinataires } from './destinataires';
import { useMemo, useState } from 'react';
import { Link, useNavigate } from '@tanstack/react-router';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { toast } from 'sonner';
import {
  Users2, Plus, RefreshCw, Power, Trash2, MoreVertical, Clock,
} from 'lucide-react';
import { api, LectureDegradee, messageApiLisible } from '@/lib/api';
import { AlerteMiseAJour } from './AlerteMiseAJour';
import { ConfirmerSegment } from './ConfirmerSegment';
import { AUDIENCES_KEY, chargerAudiences, derniereConnue, libelleMembres, messageApresClic, messageEchecSegment } from './listeAudiences';
import { enteteVersion } from '@/lib/version';
import {
  Button,
  Card,
  DropdownMenu,
  Chiffre,
  Confirmation,
  EmptyState,
  KpiCard,
  PageHeader,
  QueryErrorState,
  Skeleton,
  StatusPill,
  type MenuItem,
} from '@/components/ui';
import { useMesPermissions } from '@/lib/permissions';

// ---------------------------------------------------------------------------
// Types (locaux — gardés ici tant que features/audiences/types.ts n'existe pas)
// ---------------------------------------------------------------------------
export interface AudienceCondition {
  field: string;
  op: string;
  value: unknown;
}

export interface AudienceCriteria {
  all?: AudienceCondition[];
  any?: AudienceCondition[];
  not?: AudienceCondition[];
}

export interface EmailAudience {
  id: number;
  name: string;
  description: string | null;
  criteria: AudienceCriteria;
  is_active: boolean;
  auto_refresh: boolean;
  member_count: number;
  refreshed_at: string | null;
  /** Le début du calcul en file d'un grand segment (`refreshed_at` est alors vide). */
  calcul_en_cours_depuis?: string | null;
  /** La date du segment, sinon celle du journal ; null : pas connue. */
  derniere_mise_a_jour_connue?: string | null;
  /** Ce que comptent les `member_count` lignes ; `null` ou absent : pas encore compté. */
  composition?: { entreprises: number; contacts: number } | null;
  created_at: string;
  /** 2026-09-30 — à qui écrire dans chaque organisation. */
  destinataires?: ReglageDestinataires;
  /**
   * DM1-CIB — vrai si le serveur sert l'onglet « Préparation campagne ».
   * Absent (le vrai serveur aujourd'hui) : l'onglet reste celui d'avant.
   */
  gestes_ciblage?: boolean;
  /** t3 — rendue par la lecture d'UN segment, à renvoyer en `If-Match`. */
  version?: string;
}

// ---------------------------------------------------------------------------
// Page
// ---------------------------------------------------------------------------
export function AudiencesListPage() {
  const lectureSeule = useMesPermissions().refuse('modifier');
  const navigate = useNavigate();
  const qc = useQueryClient();

  const { data, isLoading, error, refetch } = useQuery({
    queryKey: AUDIENCES_KEY,
    queryFn: chargerAudiences,
    refetchInterval: 30_000,
  });

  const audiences = useMemo<EmailAudience[]>(() => data?.data ?? [], [data]);
  // P0-3 — une panne n'est pas une liste vide : sans `data`, l'échec s'affiche.
  // Une réponse « dégradée » (le serveur n'a pas pu lire) en est une aussi.
  const degrade = data?.degraded === true;
  const echec = degrade || (error !== null && data === undefined);
  const chiffre = (n: number) => <Chiffre valeur={data === undefined ? null : n} enAttente />;

  const totals = useMemo(() => {
    const actifs = audiences.filter((a) => a.is_active);
    return { active: actifs.length, nuit: actifs.filter((a) => a.auto_refresh).length, all: audiences.length };
  }, [audiences]);

  const refreshMutation = useMutation({
    mutationFn: async (a: EmailAudience) =>
      (await api.post<{ data: EmailAudience }>(`/audiences/${a.id}/refresh`, undefined, enteteVersion(a.version))).data,
    onSuccess: (r) => { toast.success(messageApresClic(r.data)); void qc.invalidateQueries({ queryKey: ['audiences'] }); },
    // Refusé : la liste est relue, avec la version du moment.
    onError: (e) => { toast.error(messageEchecSegment(e, 'Mise à jour impossible')); void qc.invalidateQueries({ queryKey: ['audiences'] }); },
  });
  const toggleMutation = useMutation({
    mutationFn: async (a: EmailAudience) =>
      (await api.put<{ data: EmailAudience }>(`/audiences/${a.id}`, { is_active: !a.is_active })).data,
    onSuccess: () => { toast.success('Statut mis à jour'); void qc.invalidateQueries({ queryKey: ['audiences'] }); },
    onError: (e) => toast.error(extractApiMessage(e) ?? 'Mise à jour impossible'),
  });
  // Un segment figé ne se recalcule qu'après confirmation : sa liste gardée serait remplacée.
  const [aConfirmer, setAConfirmer] = useState<{ geste: 'remplacer' | 'desactiver'; segment: EmailAudience } | null>(null);
  const fermer = () => setAConfirmer(null);
  const mettreAJour = (a: EmailAudience) => { if (a.auto_refresh) refreshMutation.mutate(a); else setAConfirmer({ geste: 'remplacer', segment: a }); };
  const basculer = (a: EmailAudience) => { if (a.is_active) setAConfirmer({ geste: 'desactiver', segment: a }); else toggleMutation.mutate(a); };
  const [aSupprimer, setASupprimer] = useState<EmailAudience | null>(null);
  const deleteMutation = useMutation({
    mutationFn: async (id: number) => api.delete(`/audiences/${id}`),
    onSuccess: () => { toast.success('Segment supprimé'); void qc.invalidateQueries({ queryKey: ['audiences'] }); },
    onError: (e) => toast.error(extractApiMessage(e) ?? 'Suppression impossible'),
  });

  return (
    <div>
      <PageHeader
        title="Segments"
        subtitle="Des listes d’entreprises et de contacts, prêtes pour un envoi. Chacune est mise à jour chaque nuit, ou figée."
        actions={
          <Button
            droit="modifier"
            variant="primary"
            size="md"
            iconLeft={<Plus className="h-4 w-4" />}
            onClick={() => { void navigate({ to: '/audiences/new' }); }}
          >
            Nouveau segment
          </Button>
        }
      />

      {/* KPIs — masqués en cas d'échec : des zéros y seraient inventés. */}
      {echec ? null : <div className="mb-6 grid grid-cols-2 gap-3">
        <KpiCard tone="sky"     label="Total" value={chiffre(totals.all)}     sublabel="segments créés" />
        <KpiCard tone="emerald" label="Actifs"          value={chiffre(totals.active)}  sublabel={data === undefined ? 'segments actifs' : `dont ${totals.nuit} mis à jour chaque nuit`} />
      </div>}

      {/* Body */}
      {echec ? (
        <QueryErrorState error={degrade ? new LectureDegradee() : error} contexte="les segments" onRetry={() => void refetch()} />
      ) : isLoading ? (
        <ListSkeleton />
      ) : audiences.length === 0 ? (
        <EmptyState
          icon={<Users2 className="h-8 w-8" />}
          title="Aucun segment pour l'instant"
          description={lectureSeule ? 'Les segments créés par votre équipe apparaîtront ici.' : 'Créez un segment pour cibler des entreprises par département, taille ou secteur.'}
          action={
            <Button
              droit="modifier"
              variant="primary"
              size="md"
              iconLeft={<Plus className="h-4 w-4" />}
              onClick={() => { void navigate({ to: '/audiences/new' }); }}
            >
              Créer un segment
            </Button>
          }
        />
      ) : (
        <div className="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-3">
          {audiences.map((a) => (
            <AudienceCard
              key={a.id}
              audience={a}
              onRefresh={() => mettreAJour(a)}
              onToggle={() => basculer(a)}
              onDelete={() => setASupprimer(a)}
            />
          ))}
        </div>
      )}
      {aConfirmer ? (
        <ConfirmerSegment
          geste={aConfirmer.geste}
          segment={aConfirmer.segment}
          enCours={refreshMutation.isPending || toggleMutation.isPending}
          horsLigne={refreshMutation.isPaused || toggleMutation.isPaused}
          onFermer={fermer}
          onConfirmer={() => {
            if (aConfirmer.geste === 'remplacer') refreshMutation.mutate(aConfirmer.segment, { onSettled: fermer });
            else toggleMutation.mutate(aConfirmer.segment, { onSettled: fermer });
          }}
        />
      ) : null}
      {aSupprimer ? (
        <Confirmation
          titre="Supprimer ce segment ?"
          libelle="Supprimer"
          enCours={deleteMutation.isPending}
          horsLigne={deleteMutation.isPaused}
          onFermer={() => setASupprimer(null)}
          onConfirmer={() => deleteMutation.mutate(aSupprimer.id, { onSettled: () => setASupprimer(null) })}
        >
          <p>« {aSupprimer.name} » ({libelleMembres(aSupprimer)}). Les fiches elles-mêmes ne sont pas touchées.</p>
        </Confirmation>
      ) : null}
    </div>
  );
}

// ---------------------------------------------------------------------------
// AudienceCard
// ---------------------------------------------------------------------------
function AudienceCard({
  audience,
  onRefresh,
  onToggle,
  onDelete,
}: {
  audience: EmailAudience;
  onRefresh: () => void;
  onToggle: () => void;
  onDelete: () => void;
}) {
  const { refuse } = useMesPermissions();
  const derniere = derniereConnue(audience);
  const modifier: MenuItem[] = refuse('modifier') ? [] : [
    { id: 'refresh', label: 'Mettre à jour', icon: <RefreshCw className="h-3.5 w-3.5" />, onSelect: onRefresh },
    { id: 'toggle',  label: audience.is_active ? 'Désactiver' : 'Activer', icon: <Power className="h-3.5 w-3.5" />, onSelect: onToggle },
  ];
  const menuItems: MenuItem[] = refuse('supprimer') ? modifier : [
    ...modifier,
    { id: 'div',     label: '', divider: true },
    { id: 'delete',  label: 'Supprimer', icon: <Trash2 className="h-3.5 w-3.5" />, destructive: true, onSelect: onDelete },
  ];

  return (
    <Card hover padding="md" className="flex flex-col gap-3">
      <div className="flex items-start justify-between gap-2">
        <Link
          to="/audiences/$audienceId"
          params={{ audienceId: String(audience.id) }}
          className="min-w-0 flex-1"
        >
          <h3 className="truncate text-base font-semibold tracking-tight text-slate-900 dark:text-white">
            {audience.name}
          </h3>
          {audience.description ? (
            <p className="mt-0.5 line-clamp-2 text-sm md:text-xs text-slate-500 dark:text-slate-400">{audience.description}</p>
          ) : null}
        </Link>
        {menuItems.length > 0 ? <DropdownMenu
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
        /> : null}
      </div>

      <div className="flex flex-wrap items-center gap-2">
        <StatusPill tone={audience.is_active ? 'success' : 'neutral'} pulse={audience.is_active}>
          {audience.is_active ? 'Actif' : 'Inactif'}
        </StatusPill>
        {audience.auto_refresh ? (
          <StatusPill tone="info">Mise à jour auto</StatusPill>
        ) : (
          <StatusPill tone="neutral">Liste figée</StatusPill>
        )}
      </div>

      {/* Member count chip */}
      <div className="rounded-xl bg-slate-50 p-3 ring-1 ring-slate-100 dark:bg-slate-800/60 dark:ring-slate-800">
        <div className="flex items-center gap-1.5 text-xs font-medium uppercase tracking-wider text-slate-500 dark:text-slate-400">
          <Users2 className="h-3 w-3" />
          Membres
        </div>
        <div className="mt-0.5 text-lg font-semibold tracking-tight tabular-nums text-slate-900 dark:text-white">
          {libelleMembres(audience)}
        </div>
      </div>

      <div className="flex items-center gap-1.5 text-xs text-slate-500 dark:text-slate-400">
        <Clock className="h-3 w-3" />
        {/* Lot 3 — la date de la dernière mise à jour des membres (automatique chaque nuit à 4 h). */}
        Dernière mise à jour :{' '}
        <span
          className="font-medium text-slate-700 dark:text-slate-300"
          title={derniere ? new Date(derniere).toLocaleString('fr-FR') : undefined}
        >
          {derniere ? formatRelative(derniere) : 'date inconnue'}
        </span>
      </div>
      <AlerteMiseAJour segment={audience} />

      <div className="mt-1 flex items-center gap-2 border-t border-slate-100 pt-3 dark:border-slate-800">
        <Button
          droit="modifier"
          variant="ghost"
          size="sm"
          iconLeft={<RefreshCw className="h-3.5 w-3.5" />}
          onClick={onRefresh}
        >
          Mettre à jour
        </Button>
        <Link
          to="/audiences/$audienceId"
          params={{ audienceId: String(audience.id) }}
          className="ml-auto text-xs font-medium text-brand-600 hover:text-brand-700 dark:text-brand-400"
        >
          Détails →
        </Link>
      </div>
    </Card>
  );
}

// ---------------------------------------------------------------------------
// Utils
// ---------------------------------------------------------------------------
function formatRelative(iso: string | null): string {
  if (!iso) return 'jamais';
  const date = new Date(iso);
  const diffSec = Math.floor((Date.now() - date.getTime()) / 1000);
  if (diffSec < 60) return 'à l\'instant';
  if (diffSec < 3600) return `il y a ${Math.floor(diffSec / 60)} min`;
  if (diffSec < 86400) return `il y a ${Math.floor(diffSec / 3600)} h`;
  if (diffSec < 2592000) return `il y a ${Math.floor(diffSec / 86400)} j`;
  return date.toLocaleDateString('fr-FR');
}

function ListSkeleton() {
  return (
    <div className="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-3">
      {Array.from({ length: 6 }).map((_, i) => (
        <Card key={i} padding="md" className="flex flex-col gap-3">
          <Skeleton className="h-5 w-40" />
          <Skeleton className="h-3 w-24" />
          <Skeleton className="h-16 w-full" />
          <Skeleton className="h-3 w-32" />
        </Card>
      ))}
    </div>
  );
}

/** Lot 2 UX — jamais un code brut à l'écran (voir `messageApiLisible`). */
function extractApiMessage(err: unknown): string | null {
  return messageApiLisible(err);
}
