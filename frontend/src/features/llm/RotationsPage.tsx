import { useQuery } from '@tanstack/react-query';
import { Repeat } from 'lucide-react';
import {
  Card,
  CardEyebrow,
  CardTitle,
  CompaniesTableSkeleton,
  EmptyState,
  PageHeader,
  QueryErrorState,
  StatusPill,
  cn,
  TableScroll,
} from '@/components/ui';
import { api } from '@/lib/api';
import { refuserDegrade } from '@/lib/lecture';
import { Interrupteur } from './Interrupteur';

type Dimension = 'proxy' | 'user_agent' | 'target' | 'search_engine' | 'llm';

interface Rotation {
  id: number;
  version?: string;
  dimension: Dimension;
  slug: string;
  weight: number;
  cooldown_seconds: number;
  enabled: boolean;
  last_used_at?: string | null;
}

const DIMENSION_LABELS: Record<Dimension, string> = {
  proxy: 'Serveur relais',
  user_agent: 'Navigateur annoncé',
  target: 'Cible',
  search_engine: 'Moteur de recherche',
  llm: 'Fournisseur d’IA',
};

/** Droit technique exigé par le serveur pour arrêter ou activer une rotation. */
const DROIT_ROTATIONS = 'llm.config';

const ROW_GRID = 'minmax(180px,1fr) 90px 110px 190px 180px';

export function RotationsPage() {
  const { data, isLoading, error, refetch } = useQuery({
    queryKey: ['rotations'],
    queryFn: async () => refuserDegrade((await api.get<{ data: Rotation[] }>('/rotations')).data),
  });

  const byDimension = (data?.data ?? []).reduce<Record<string, Rotation[]>>((acc, r) => {
    (acc[r.dimension] ??= []).push(r);
    return acc;
  }, {});

  const total = (data?.data ?? []).length;

  return (
    <div>
      <PageHeader
        title="Rotation des accès"
        subtitle="Les accès qui tournent pour ne pas être bloqué : serveurs relais, navigateurs, moteurs de recherche, fournisseurs d’IA."
      />

      {error !== null && data === undefined ? (
        <QueryErrorState error={error} contexte="les rotations" onRetry={() => void refetch()} />
      ) : isLoading ? (
        <CompaniesTableSkeleton rows={5} />
      ) : total === 0 ? (
        <EmptyState
          icon={<Repeat className="h-10 w-10" />}
          title="Aucune rotation configurée"
          description="Aucune rotation n’est configurée sur le serveur."
        />
      ) : (
        <div className="space-y-4">
          {(Object.keys(DIMENSION_LABELS) as Dimension[]).map((dim) => {
            const items = byDimension[dim] ?? [];
            return (
              <Card key={dim} padding="none" className="overflow-hidden">
                <div className="flex items-center justify-between border-b border-slate-100 px-5 py-4 dark:border-slate-800">
                  <div>
                    <CardEyebrow>Accès qui tournent</CardEyebrow>
                    <CardTitle className="mt-0.5 text-base">{DIMENSION_LABELS[dim]}</CardTitle>
                  </div>
                  <StatusPill tone="neutral">{items.length}</StatusPill>
                </div>
                {items.length === 0 ? (
                  <div className="px-5 py-6 text-sm text-slate-500">
                    Aucune rotation configurée ici.
                  </div>
                ) : (
                  /* D30-002 — conteneur a defilement horizontal. Ce tableau
                     exige 738 px (650 px de colonnes fixes + 4 gouttieres de
                     12 + 2x20 de rembourrage `px-5`) ; l'ecran de reference en
                     fait 343. Le fragment `<>` qui etait ici ne defilait pas
                     et la Card, en `overflow-hidden`, coupait le reste. */
                  <TableScroll aria-label={DIMENSION_LABELS[dim]} tableau template={ROW_GRID} rembourrageX={20}>
                    <div
                      role="row"
                      className={cn(
                        'grid items-center gap-3 bg-slate-50/60 px-5 py-2 text-xs font-semibold uppercase tracking-wider text-slate-600',
                        'dark:bg-slate-900/40 dark:text-slate-400',
                      )}
                      style={{ gridTemplateColumns: ROW_GRID }}
                    >
                      <div role="columnheader">Identifiant</div>
                      <div role="columnheader" className="text-right">Poids</div>
                      <div role="columnheader" className="text-right">Délai d'attente</div>
                      <div role="columnheader">État</div>
                      <div role="columnheader">Dernière utilisation</div>
                    </div>
                    <div role="rowgroup" className="divide-y divide-slate-100 dark:divide-slate-800">
                      {items.map((r) => (
                        <div
                          key={r.id}
                          role="row"
                          className="grid items-center gap-3 px-5 py-3 text-sm"
                          style={{ gridTemplateColumns: ROW_GRID }}
                        >
                          <div role="cell" className="truncate font-mono text-xs">{r.slug}</div>
                          <div role="cell" className="text-right tabular-nums">{r.weight}</div>
                          <div role="cell" className="text-right tabular-nums text-xs">
                            {r.cooldown_seconds}s
                          </div>
                          <div role="cell" className="flex flex-wrap items-center gap-2">
                            <StatusPill tone={r.enabled ? 'success' : 'neutral'}>
                              {r.enabled ? 'Actif' : 'Arrêté'}
                            </StatusPill>
                            <Interrupteur url={`/rotations/${r.id}`} nom={r.slug} actif={r.enabled} droit={DROIT_ROTATIONS} cle="rotations" version={r.version} />
                          </div>
                          <div role="cell" className="text-xs text-slate-500">
                            {r.last_used_at
                              ? new Date(r.last_used_at).toLocaleString('fr-FR')
                              : 'Jamais'}
                          </div>
                        </div>
                      ))}
                    </div>
                  </TableScroll>
                )}
              </Card>
            );
          })}
        </div>
      )}
    </div>
  );
}

