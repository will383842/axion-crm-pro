import { useMemo } from 'react';
import { useQuery } from '@tanstack/react-query';
import { Activity, Bot, Coins, FileText, KeyRound } from 'lucide-react';
import {
  Card,
  CardEyebrow,
  CardHeader,
  CardTitle,
  CompaniesTableSkeleton,
  EmptyState,
  KpiCard,
  PageHeader,
  QueryErrorState,
  StatusPill,
  Tabs,
  type TabItem,
  cn,
  TableScroll,
} from '@/components/ui';
import { useEtatListe } from '@/hooks/useEtatListe';
import { api } from '@/lib/api';
import { refuserDegrade } from '@/lib/lecture';
// D29-005 — les montants passent par le formateur partagé : `toFixed()` rendait
// un point décimal anglais et une espace sécable avant le symbole.
import { formaterEuros } from '@/lib/monnaie';
import { descriptionUsage, nomFournisseur, nomUsage } from './libelles';
import { DepensesEnrichissement } from './DepensesEnrichissement';

interface UseCase {
  id: number;
  slug: string;
  /** Réglage partagé par tous les espaces (D6). */
  commun?: boolean;
  description?: string | null;
  primary_provider: string;
  model: string;
  fallback_chain: string[];
  prompt_version: number;
  cost_cap_eur: number;
  enabled: boolean;
  last_used_at?: string | null;
  cost_per_1k?: number | null;
}

interface UsageSummary {
  total_eur: number;
  tokens_in?: number;
  tokens_out?: number;
  by_provider: Record<string, number>;
  by_use_case: Record<string, { cost_eur: number; tokens_in: number; tokens_out: number; calls: number }>;
}

type TabKey = 'use_cases' | 'providers' | 'prompts' | 'usage' | 'enrichissement';

const TABS: Array<TabItem<TabKey>> = [
  { id: 'use_cases', label: "Cas d'usage", icon: <Bot className="h-3.5 w-3.5" /> },
  { id: 'providers', label: 'Fournisseurs', icon: <KeyRound className="h-3.5 w-3.5" /> },
  { id: 'prompts', label: 'Versions des consignes', icon: <FileText className="h-3.5 w-3.5" /> },
  { id: 'usage', label: 'Usage sur 30 jours', icon: <Activity className="h-3.5 w-3.5" /> },
  { id: 'enrichissement', label: 'Enrichissement', icon: <Coins className="h-3.5 w-3.5" /> },
];

const PROVIDERS = ['anthropic', 'openai', 'mistral', 'groq', 'together'] as const;

const USE_CASES_GRID = 'minmax(180px,1.4fr) 130px minmax(160px,1fr) minmax(180px,1.2fr) 110px 100px';

export function LlmRouterPage() {
  const { etat, filtrer } = useEtatListe({ onglet: 'use_cases' }, { permis: { onglet: TABS.map((t) => t.id) } });
  const tab = etat.onglet as TabKey;

  const useCases = useQuery({
    queryKey: ['llm', 'use-cases'],
    queryFn: async () => refuserDegrade((await api.get<{ data: UseCase[]; meta?: { communs_modifiables: boolean } }>('/llm/use-cases')).data),
    enabled: tab === 'use_cases' || tab === 'prompts' || tab === 'providers',
  });

  const usage = useQuery({
    queryKey: ['llm', 'usage-summary'],
    queryFn: async () => refuserDegrade((await api.get<{ summary: UsageSummary }>('/llm/usage/summary')).data.summary),
    enabled: tab === 'usage',
  });

  const useCasesData = useCases.data?.data ?? [];
  const communs = useCasesData.some((u) => u.commun === true);

  const tabItems = useMemo<Array<TabItem<TabKey>>>(() => {
    return TABS.map((t) =>
      t.id === 'use_cases' && useCasesData.length > 0
        ? { ...t, count: useCasesData.length }
        : t,
    );
  }, [useCasesData.length]);

  return (
    <div>
      <PageHeader
        title="Moteurs d’IA"
        subtitle="Quelle IA sert à quoi, avec quelle solution de secours et pour quel coût."
      />

      <div className="mb-6">
        <Tabs items={tabItems} value={tab} onChange={(onglet) => { filtrer({ onglet }); }} />
      </div>

      {communs && (tab === 'use_cases' || tab === 'prompts') && (
        <p role="note" className="mb-4 rounded-lg bg-sky-50 p-3 text-sm text-sky-900 ring-1 ring-sky-200">
          {useCases.data?.meta?.communs_modifiables === true
            ? 'Des réglages sont communs à tous les espaces : un changement vaut pour tous les espaces. Cet écran les affiche, il ne les modifie pas.'
            : 'Des réglages sont communs à tous les espaces. Ils sont ici en lecture seule : seul le propriétaire de l’espace principal peut les modifier.'}
        </p>
      )}

      {tab === 'use_cases' && (
        useCases.error !== null && useCases.data === undefined ? (
          <QueryErrorState error={useCases.error} contexte="les moteurs d’IA" onRetry={() => void useCases.refetch()} />
        ) : useCases.isLoading ? (
          <CompaniesTableSkeleton rows={5} />
        ) : useCasesData.length === 0 ? (
          <EmptyState
            icon={<Bot className="h-10 w-10" />}
            title="Aucun cas d'usage configuré"
            description="Les usages de l’IA sont créés à l’installation du serveur."
          />
        ) : (
          <Card padding="none" className="overflow-hidden">
            {/* D30-002 — conteneur a defilement horizontal. Sans lui, les 952 px
                de largeur minimale de ce tableau etaient coupes net par le
                `overflow-hidden` de la Card, sans aucun moyen de les atteindre. */}
            <TableScroll aria-label="Usages de l’IA" tableau template={USE_CASES_GRID}>
            <div
              role="row"
              className={cn(
                'sticky top-0 z-10 grid items-center gap-3 border-b border-slate-200 bg-slate-50/80 px-4 py-3 text-xs font-semibold uppercase tracking-wider text-slate-600 backdrop-blur',
                'dark:border-slate-800 dark:bg-slate-900/80 dark:text-slate-400',
              )}
              style={{ gridTemplateColumns: USE_CASES_GRID }}
            >
              <div role="columnheader">Cas d'usage</div>
              <div role="columnheader">Fournisseur</div>
              <div role="columnheader">Modèle</div>
              <div role="columnheader">Si le premier ne répond pas</div>
              <div role="columnheader" className="text-right">Plafond €</div>
              <div role="columnheader">État</div>
            </div>
            <div role="rowgroup" className="divide-y divide-slate-100 dark:divide-slate-800">
              {useCasesData.map((u) => (
                <div
                  key={u.id}
                  role="row"
                  className="grid items-center gap-3 px-4 py-3 text-sm transition hover:bg-slate-50/70 dark:hover:bg-slate-800/30"
                  style={{ gridTemplateColumns: USE_CASES_GRID }}
                >
                  <div role="cell" className="min-w-0 text-xs text-slate-700 dark:text-slate-200">
                    <span className="block truncate" title={u.slug}>{nomUsage(u.slug)}</span>
                    {u.commun === true && <span className="text-slate-600 dark:text-slate-400">Commun à tous les espaces</span>}
                  </div>
                  <div role="cell" className="text-slate-700 dark:text-slate-200">
                    {nomFournisseur(u.primary_provider)}
                  </div>
                  <div role="cell" className="truncate font-mono text-xs text-slate-500">{u.model}</div>
                  <div role="cell" className="truncate text-xs text-slate-500">
                    {(u.fallback_chain ?? []).map(nomFournisseur).join(' → ') || '—'}
                  </div>
                  <div role="cell" className="text-right tabular-nums">{u.cost_cap_eur}</div>
                  <div role="cell">
                    <StatusPill tone={u.enabled ? 'success' : 'neutral'}>
                      {u.enabled ? 'Actif' : 'Arrêté'}
                    </StatusPill>
                  </div>
                </div>
              ))}
            </div>
            </TableScroll>
          </Card>
        )
      )}

      {tab === 'enrichissement' && <DepensesEnrichissement />}

      {tab === 'providers' && (
        <>
        <p role="note" className="mb-4 text-sm text-slate-600 dark:text-slate-300">Le CRM ne sait pas dire d’ici si la clé d’un fournisseur est posée : les clés se règlent sur le serveur.</p>
        {useCases.error !== null && useCases.data === undefined ? <div className="mb-4"><QueryErrorState error={useCases.error} contexte="les moteurs d’IA" onRetry={() => void useCases.refetch()} /></div> : null}
        <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
          {PROVIDERS.map((p) => (
            <Card key={p}>
              <CardHeader>
                <div>
                  <CardEyebrow>Fournisseur</CardEyebrow>
                  <CardTitle className="mt-1 text-base">{nomFournisseur(p)}</CardTitle>
                </div>
              </CardHeader>
              <div className="space-y-2 text-sm">
                <div className="flex items-center justify-between">
                  <span className="text-slate-500">Usages confiés à ce fournisseur</span>
                  <span className="font-medium">
                    {useCases.data === undefined ? '—' : useCasesData.filter((u) => u.primary_provider === p).length}
                  </span>
                </div>
              </div>
            </Card>
          ))}
        </div>
        </>
      )}

      {tab === 'prompts' && (
        useCases.error !== null && useCases.data === undefined ? (
          <QueryErrorState error={useCases.error} contexte="les consignes des moteurs d’IA" onRetry={() => void useCases.refetch()} />
        ) : useCases.isLoading ? (
          <CompaniesTableSkeleton rows={5} />
        ) : useCasesData.length === 0 ? (
          <EmptyState
            icon={<FileText className="h-10 w-10" />}
            title="Aucune consigne"
            description="Les modèles de consignes sont conservés avec toutes leurs versions."
          />
        ) : (
          <>
          <p className="mb-4 text-sm text-slate-600 dark:text-slate-300">La version en service pour chaque usage. Le texte des consignes ne s’affiche pas ici.</p>
          <div className="grid gap-3 md:grid-cols-2 xl:grid-cols-3">
            {useCasesData.map((u) => (
              <Card key={u.id} hover>
                <CardHeader>
                  <div className="min-w-0">
                    <CardEyebrow>{nomFournisseur(u.primary_provider)}</CardEyebrow>
                    <CardTitle className="mt-1 truncate text-sm">{nomUsage(u.slug)}</CardTitle>
                  </div>
                  <StatusPill tone="info">Version {u.prompt_version}</StatusPill>
                </CardHeader>
                <p className="line-clamp-2 text-sm text-slate-600 dark:text-slate-300">
                  {descriptionUsage(u.slug, u.description)}
                </p>
                <div className="mt-3 flex items-center justify-between text-xs text-slate-500">
                  <span>Modèle</span>
                  <code className="rounded bg-slate-100 px-1.5 py-0.5 dark:bg-slate-800">
                    {u.model}
                  </code>
                </div>
              </Card>
            ))}
          </div>
          </>
        )
      )}

      {tab === 'usage' && (
        usage.error !== null && usage.data === undefined ? (
          <QueryErrorState error={usage.error} contexte="la consommation des moteurs d’IA" onRetry={() => void usage.refetch()} />
        ) : usage.isLoading ? (
          <CompaniesTableSkeleton rows={5} />
        ) : (
          <div className="space-y-4">
            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
              <KpiCard
                tone="violet"
                label="Coût total (30 jours)"
                value={formaterEuros(usage.data?.total_eur ?? 0)}
                icon={<Activity className="h-4 w-4" />}
              />
              <KpiCard
                tone="sky"
                label="Texte envoyé (30 jours)"
                value={(usage.data?.tokens_in ?? 0).toLocaleString('fr-FR')}
                sublabel="estimé"
              />
              <KpiCard
                tone="emerald"
                label="Texte reçu (30 jours)"
                value={(usage.data?.tokens_out ?? 0).toLocaleString('fr-FR')}
                sublabel="estimé"
              />
              <KpiCard
                tone="amber"
                label="Cas d'usage actifs"
                value={Object.keys(usage.data?.by_use_case ?? {}).length}
                sublabel="sur 30 jours"
              />
            </div>

            <Card>
              <CardHeader>
                <div>
                  <CardEyebrow>Répartition</CardEyebrow>
                  <CardTitle className="mt-1 text-base">Coût par fournisseur</CardTitle>
                </div>
              </CardHeader>
              <div className="space-y-2">
                {Object.entries(usage.data?.by_provider ?? {}).length === 0 ? (
                  <p className="text-sm text-slate-500">Aucune donnée — pas encore d'appel facturé.</p>
                ) : (
                  Object.entries(usage.data?.by_provider ?? {}).map(([p, eur]) => {
                    const total = usage.data?.total_eur ?? 0;
                    const pct = total ? Math.round((eur / total) * 100) : 0;
                    return (
                      <div key={p}>
                        <div className="mb-1 flex justify-between text-sm">
                          <span className="text-slate-700 dark:text-slate-200">{nomFournisseur(p)}</span>
                          <span className="tabular-nums">
                            {formaterEuros(eur)} · {pct}%
                          </span>
                        </div>
                        <div className="h-1.5 w-full overflow-hidden rounded-full bg-slate-100 dark:bg-slate-800">
                          <div
                            className="h-full rounded-full bg-gradient-to-r from-violet-500 to-fuchsia-600"
                            style={{ width: `${Math.max(2, pct)}%` }}
                          />
                        </div>
                      </div>
                    );
                  })
                )}
              </div>
            </Card>
          </div>
        )
      )}
    </div>
  );
}
