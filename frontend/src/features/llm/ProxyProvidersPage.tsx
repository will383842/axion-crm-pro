import { useQuery } from '@tanstack/react-query';
import { Globe } from 'lucide-react';
import {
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
import { Interrupteur } from './Interrupteur';
import { nomRelais, nomSante, nomZone } from './libelles';

interface ProxyProvider {
  id: number;
  version?: string;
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

/** Identifiants techniques des relais : adresse de l'API, droit exigé, clé de lecture. */
const URL_RELAIS = '/proxy-providers';
const DROIT_RELAIS = 'proxies.config';
const CLE_RELAIS = 'proxy-providers';

const GRID = 'minmax(160px,1fr) 200px 120px 120px 110px 180px 90px';

export function ProxyProvidersPage() {
  const list = useQuery({
    queryKey: [CLE_RELAIS],
    queryFn: async () => refuserDegrade((await api.get<{ data: ProxyProvider[] }>(URL_RELAIS)).data),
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
            <div role="columnheader">État</div>
            <div role="columnheader">Type</div>
            <div role="columnheader">Zone</div>
            <div role="columnheader" className="text-right">Points de sortie</div>
            <div role="columnheader">État de santé</div>
            <div role="columnheader" className="text-right">Poids</div>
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
                <div role="cell" className="flex flex-wrap items-center gap-2">
                  <StatusPill tone={p.enabled ? 'success' : 'neutral'}>{p.enabled ? 'Actif' : 'Arrêté'}</StatusPill>
                  <Interrupteur url={`${URL_RELAIS}/${p.id}`} nom={p.slug} actif={p.enabled} droit={DROIT_RELAIS} cle={CLE_RELAIS} version={p.version} />
                </div>
                <div role="cell">
                  <StatusPill tone={TYPE_TONE[p.type]} forme="point">{nomRelais(p.type)}</StatusPill>
                </div>
                <div role="cell" className="text-xs text-slate-500">{nomZone(p.zone)}</div>
                <div role="cell" className="text-right tabular-nums">{p.endpoints_count}</div>
                <div role="cell" className="text-xs text-slate-500">
                  {p.last_health_status ? (
                    <StatusPill tone={p.last_health_status === 'healthy' ? 'success' : 'danger'}>
                      {nomSante(p.last_health_status)}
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
              </div>
            ))}
          </div>
          </TableScroll>
        </Card>
      )}
    </div>
  );
}
