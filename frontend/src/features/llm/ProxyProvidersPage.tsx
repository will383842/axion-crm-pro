import { useMutation, useQuery } from '@tanstack/react-query';
import { Activity, Globe } from 'lucide-react';
import {
  Button,
  Card,
  CompaniesTableSkeleton,
  EmptyState,
  PageHeader,
  QueryErrorState,
  StatusPill,
  type StatusTone,
  cn,
  TableScroll,
} from '@/components/ui';
import { api } from '@/lib/api';
import { refuserDegrade } from '@/lib/lecture';
import { toast } from 'sonner';

interface ProxyProvider {
  id: number;
  slug: string;
  type: 'residential' | 'datacenter' | 'mobile';
  zone: string;
  enabled: boolean;
  weight: number;
  endpoints_count: number;
  last_health_check_at?: string | null;
  last_health_status?: string | null;
}

const TYPE_TONE: Record<ProxyProvider['type'], StatusTone> = {
  residential: 'info',
  datacenter: 'success',
  mobile: 'warning',
};

const GRID = 'minmax(160px,1fr) 120px 120px 110px 180px 90px 100px';

export function ProxyProvidersPage() {
  const list = useQuery({
    queryKey: ['proxy-providers'],
    queryFn: async () => refuserDegrade((await api.get<{ data: ProxyProvider[] }>('/proxy-providers')).data),
  });

  const testMut = useMutation({
    mutationFn: async (id: number) =>
      (await api.post<{ healthy: boolean }>(`/proxy-providers/${id}/test`)).data,
    onSuccess: (r) => (r.healthy ? toast.success('Opérationnel') : toast.error('Indisponible')),
    onError: () => toast.error('Échec du test'),
  });

  const rows = list.data?.data ?? [];

  return (
    <div>
      <PageHeader
        title="Serveurs relais"
        subtitle="Fournisseurs d’adresses réseau utilisés pour la collecte."
      />

      {list.error !== null && list.data === undefined ? (
        <QueryErrorState error={list.error} contexte="les fournisseurs de proxies" onRetry={() => void list.refetch()} />
      ) : list.isLoading ? (
        <CompaniesTableSkeleton rows={4} />
      ) : rows.length === 0 ? (
        <EmptyState
          icon={<Globe className="h-10 w-10" />}
          title="Aucun fournisseur configuré"
          description="Aucun fournisseur de serveurs relais n’est configuré sur le serveur."
          action={
            <Button variant="secondary" iconLeft={<Activity className="h-3.5 w-3.5" />}>
              Voir la documentation
            </Button>
          }
        />
      ) : (
        <Card padding="none" className="overflow-hidden">
          {/* D30-002 — conteneur a defilement horizontal. Sans lui, les 984 px
              de largeur minimale de ce tableau etaient coupes net par le
              `overflow-hidden` de la Card, sans aucun moyen de les atteindre. */}
          <TableScroll aria-label="Serveurs relais" tableau template={GRID}>
          <div
            role="row"
            className={cn(
              'sticky top-0 z-10 grid items-center gap-3 border-b border-slate-200 bg-slate-50/80 px-4 py-3 text-xs font-semibold uppercase tracking-wider text-slate-600 backdrop-blur',
              'dark:border-slate-800 dark:bg-slate-900/80 dark:text-slate-400',
            )}
            style={{ gridTemplateColumns: GRID }}
          >
            <div role="columnheader">Identifiant</div>
            <div role="columnheader">Type</div>
            <div role="columnheader">Zone</div>
            <div role="columnheader" className="text-right">Points de sortie</div>
            <div role="columnheader">État de santé</div>
            <div role="columnheader" className="text-right">Poids</div>
            <div role="columnheader" className="text-right">Actions</div>
          </div>
          <div role="rowgroup" className="divide-y divide-slate-100 dark:divide-slate-800">
            {rows.map((p) => (
              <div
                key={p.id}
                role="row"
                className="grid items-center gap-3 px-4 py-3 text-sm transition hover:bg-slate-50/70 dark:hover:bg-slate-800/30"
                style={{ gridTemplateColumns: GRID }}
              >
                <div role="cell" className="truncate font-medium text-slate-900 dark:text-white">{p.slug}</div>
                <div role="cell">
                  <StatusPill tone={TYPE_TONE[p.type]}>{p.type}</StatusPill>
                </div>
                <div role="cell" className="font-mono text-xs text-slate-500">{p.zone}</div>
                <div role="cell" className="text-right tabular-nums">{p.endpoints_count}</div>
                <div role="cell" className="text-xs text-slate-500">
                  {p.last_health_status ? (
                    <StatusPill tone={p.last_health_status === 'healthy' ? 'success' : 'danger'}>
                      {p.last_health_status}
                    </StatusPill>
                  ) : (
                    '—'
                  )}
                  {p.last_health_check_at ? (
                    <span className="ml-1 text-xs text-slate-500">
                      {new Date(p.last_health_check_at).toLocaleString('fr-FR')}
                    </span>
                  ) : null}
                </div>
                <div role="cell" className="text-right tabular-nums">{p.weight}</div>
                <div role="cell" className="text-right">
                  <Button
                    droit="reglerRelais"
                    variant="secondary"
                    size="sm"
                    loading={testMut.isPending}
                    onClick={() => testMut.mutate(p.id)}
                  >
                    Tester
                  </Button>
                </div>
              </div>
            ))}
          </div>
          </TableScroll>
        </Card>
      )}
    </div>
  );
}
