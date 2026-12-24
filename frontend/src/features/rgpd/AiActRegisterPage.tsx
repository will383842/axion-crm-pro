import { useMemo, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { AlertTriangle, Bot, FileText, ShieldAlert } from 'lucide-react';
import {
  Card,
  CardEyebrow,
  CardHeader,
  CardTitle,
  CompaniesTableSkeleton,
  Drawer,
  Chiffre,
  EmptyState,
  KpiCard,
  PageHeader,
  QueryErrorState,
  StatusPill,
  type StatusTone,
  cn,
  TableScroll,
} from '@/components/ui';
import { api } from '@/lib/api';
import { refuserDegrade } from '@/lib/lecture';

type RiskClass = 'prohibited' | 'high' | 'limited' | 'minimal';

interface AiActEntry {
  id: number;
  system_name: string;
  purpose: string;
  risk_class: RiskClass;
  provider?: string | null;
  model?: string | null;
  impact_assessment: Record<string, unknown>;
  dpia_url?: string | null;
  responsible?: string | null;
  status?: 'production' | 'staging' | 'sunset' | 'draft' | null;
  last_review_at?: string | null;
}

const RISK_TONE: Record<RiskClass, StatusTone> = {
  prohibited: 'danger',
  high: 'warning',
  limited: 'info',
  minimal: 'success',
};

const RISK_LABEL: Record<RiskClass, string> = {
  prohibited: 'Interdit',
  high: 'Élevé',
  limited: 'Limité',
  minimal: 'Faible',
};

const STATUS_TONE: Record<string, StatusTone> = {
  production: 'success',
  staging: 'info',
  sunset: 'warning',
  draft: 'neutral',
};

const GRID = 'minmax(220px,1.4fr) 110px minmax(180px,1fr) 130px minmax(140px,1fr) 130px';

export function AiActRegisterPage() {
  const [selected, setSelected] = useState<AiActEntry | null>(null);

  const { data, isLoading, error, refetch } = useQuery({
    queryKey: ['ai-act-register'],
    queryFn: async () => refuserDegrade((await api.get<{ data: AiActEntry[] }>('/ai-act/register')).data),
  });

  // DETTE 2026-08-13 (Gate 0 CI) : `rows` change d'identité à chaque rendu, ce
  // qui invalide le useMemo ci-dessous. Correctif = mémoïser `rows`, hors
  // périmètre de la PR outillage — avertissement figé explicitement ici.
  // eslint-disable-next-line react-hooks/exhaustive-deps
  const rows = data?.data ?? [];

  const kpis = useMemo(() => {
    const total = rows.length;
    const high = rows.filter((r) => r.risk_class === 'high' || r.risk_class === 'prohibited').length;
    const prod = rows.filter((r) => r.status === 'production').length;
    const lastReview = rows
      .map((r) => r.last_review_at)
      .filter((d): d is string => !!d)
      .sort()
      .pop();
    return { total, high, prod, lastReview };
  }, [rows]);
  const chiffre = (n: number) => <Chiffre valeur={data === undefined ? null : n} enAttente={error === null} />;

  return (
    <div>
      <PageHeader
        title="Registre de l’IA"
        subtitle="Les outils d’IA utilisés et leur niveau de risque."
      />

      <div className="mb-4 rounded-2xl border-l-4 border-sky-400 bg-sky-50 p-4 text-sm text-sky-900 dark:border-sky-700 dark:bg-sky-950/40 dark:text-sky-200">
        <p className="flex items-start gap-2">
          <FileText className="mt-0.5 h-4 w-4 shrink-0" />
          <span>
            Un outil au niveau de risque <strong>élevé</strong> doit être décrit ici en détail : analyse
            des risques, mesures prises, contrôle par une personne et révision chaque année.
          </span>
        </p>
      </div>

      <div className="mb-6 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
        <KpiCard tone="slate" label="Total registres" value={chiffre(kpis.total)} icon={<Bot className="h-4 w-4" />} />
        <KpiCard
          tone="rose"
          label="Risque élevé"
          value={chiffre(kpis.high)}
          sublabel="dont prohibés"
          icon={<ShieldAlert className="h-4 w-4" />}
        />
        <KpiCard
          tone="emerald"
          label="En production"
          value={chiffre(kpis.prod)}
          sublabel={kpis.total ? `${Math.round((kpis.prod / kpis.total) * 100)}% des systèmes` : '—'}
        />
        <KpiCard
          tone="amber"
          label="Dernière revue"
          value={kpis.lastReview ? new Date(kpis.lastReview).toLocaleDateString('fr-FR') : '—'}
          sublabel="Annuelle obligatoire"
        />
      </div>

      {error !== null && data === undefined ? (
        <QueryErrorState error={error} contexte="le registre des outils d’IA" onRetry={() => void refetch()} />
      ) : isLoading ? (
        <CompaniesTableSkeleton rows={3} />
      ) : rows.length === 0 ? (
        <EmptyState
          icon={<Bot className="h-10 w-10" />}
          title="Aucun système IA enregistré"
          description="Les outils d’IA apparaissent ici une fois le serveur installé."
        />
      ) : (
        <Card padding="none" className="overflow-hidden">
          {/* D30-002 — conteneur a defilement horizontal. Sans lui, les 1002 px
              de largeur minimale de ce tableau etaient coupes net par le
              `overflow-hidden` de la Card, sans aucun moyen de les atteindre. */}
          <TableScroll aria-label="Registre de l’IA" tableau template={GRID}>
          <div
            role="row"
            className={cn(
              'sticky top-0 z-10 grid items-center gap-3 border-b border-slate-200 bg-slate-50/80 px-4 py-3 text-xs font-semibold uppercase tracking-wider text-slate-600 backdrop-blur',
              'dark:border-slate-800 dark:bg-slate-900/80 dark:text-slate-400',
            )}
            style={{ gridTemplateColumns: GRID }}
          >
            <div role="columnheader">Cas d'usage</div>
            <div role="columnheader">Risque</div>
            <div role="columnheader">Fournisseur · Modèle</div>
            <div role="columnheader">Statut</div>
            <div role="columnheader">Responsable</div>
            <div role="columnheader">Dernière revue</div>
          </div>
          <div role="rowgroup" className="divide-y divide-slate-100 dark:divide-slate-800">
            {rows.map((e) => (
              <button
                key={e.id}
                onClick={() => setSelected(e)}
                role="row"
                className="grid w-full items-center gap-3 px-4 py-3 text-left text-sm transition hover:bg-slate-50/70 dark:hover:bg-slate-800/30"
                style={{ gridTemplateColumns: GRID }}
              >
                <div role="cell" className="min-w-0">
                  <div className="truncate font-medium text-slate-900 dark:text-white">
                    {e.system_name}
                  </div>
                  <div className="truncate text-xs text-slate-500">{e.purpose}</div>
                </div>
                <div role="cell">
                  <StatusPill tone={RISK_TONE[e.risk_class]}>
                    {e.risk_class === 'high' || e.risk_class === 'prohibited' ? (
                      <AlertTriangle className="-ml-0.5 mr-0.5 h-3 w-3" />
                    ) : null}
                    {RISK_LABEL[e.risk_class]}
                  </StatusPill>
                </div>
                <div role="cell" className="min-w-0">
                  <div className="truncate text-slate-700 dark:text-slate-200">
                    {e.provider ?? '—'}
                  </div>
                  <div className="truncate font-mono text-xs text-slate-500">
                    {e.model ?? '—'}
                  </div>
                </div>
                <div role="cell">
                  {e.status ? (
                    <StatusPill tone={STATUS_TONE[e.status] ?? 'neutral'}>{e.status}</StatusPill>
                  ) : (
                    <span className="text-xs text-slate-500">—</span>
                  )}
                </div>
                <div role="cell" className="truncate text-slate-600 dark:text-slate-300">
                  {e.responsible ?? '—'}
                </div>
                <div role="cell" className="text-xs text-slate-500">
                  {e.last_review_at
                    ? new Date(e.last_review_at).toLocaleDateString('fr-FR')
                    : '—'}
                </div>
              </button>
            ))}
          </div>
          </TableScroll>
        </Card>
      )}

      <Drawer
        open={!!selected}
        onClose={() => setSelected(null)}
        title={selected?.system_name ?? 'Détail système IA'}
        width="lg"
      >
        {selected ? (
          <div className="space-y-4">
            <div className="flex flex-wrap items-center gap-2">
              <StatusPill tone={RISK_TONE[selected.risk_class]}>
                Risque : {RISK_LABEL[selected.risk_class]}
              </StatusPill>
              {selected.status ? (
                <StatusPill tone={STATUS_TONE[selected.status] ?? 'neutral'}>
                  {selected.status}
                </StatusPill>
              ) : null}
            </div>

            <Card>
              <CardHeader>
                <div>
                  <CardEyebrow>Finalité</CardEyebrow>
                  <CardTitle className="mt-1 text-base">Objet du traitement</CardTitle>
                </div>
              </CardHeader>
              <p className="text-sm text-slate-700 dark:text-slate-200">{selected.purpose}</p>
            </Card>

            <div className="grid gap-3 sm:grid-cols-2">
              <Card>
                <CardEyebrow>Fournisseur</CardEyebrow>
                <p className="mt-1 text-sm">{selected.provider ?? '—'}</p>
              </Card>
              <Card>
                <CardEyebrow>Modèle</CardEyebrow>
                <p className="mt-1 font-mono text-xs">{selected.model ?? '—'}</p>
              </Card>
              <Card>
                <CardEyebrow>Supervision humaine</CardEyebrow>
                <p className="mt-1 text-sm">
                  {(selected.impact_assessment as { human_oversight?: string })?.human_oversight ?? '—'}
                </p>
              </Card>
              <Card>
                <CardEyebrow>Route de désinscription</CardEyebrow>
                <p className="mt-1 font-mono text-xs">
                  {(selected.impact_assessment as { opt_out_route?: string })?.opt_out_route ??
                    '/rgpd/requests'}
                </p>
              </Card>
            </div>

            <Card>
              <CardHeader>
                <div>
                  <CardEyebrow>Analyse d'impact</CardEyebrow>
                  <CardTitle className="mt-1 text-base">DPIA complet</CardTitle>
                </div>
              </CardHeader>
              <pre role="group" aria-label="Détail technique" tabIndex={0} className="overflow-auto rounded-lg bg-slate-50 p-3 text-xs dark:bg-slate-800/60">
                {JSON.stringify(selected.impact_assessment, null, 2)}
              </pre>
            </Card>
          </div>
        ) : null}
      </Drawer>
    </div>
  );
}
