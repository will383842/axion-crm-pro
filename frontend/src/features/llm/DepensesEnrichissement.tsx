import { useQuery } from '@tanstack/react-query';
import { Card, CompaniesTableSkeleton, EmptyState, KpiCard, QueryErrorState } from '@/components/ui';
import { formaterMicro } from '@/features/collecte/sites/types';
import { api } from '@/lib/api';

/** `GET /enrichissement/depenses` (contrat : backend/openapi/crm/depenses-enrichissement.yaml). Montants en micro-dollars. */
export interface DepensesEnrichissementReponse {
  unite: 'micro';
  total: { appels: number; compte_micro: number; reel_micro: number };
  lignes: Array<{ mois: string; poste: string; appels: number; compte_micro: number; reel_micro: number }>;
}

const POSTES: Record<string, string> = { 'recherche-web': 'Recherche de sites', arbitrage: 'Arbitrage', extraction: 'Lecture de pages' };

const moisLisible = (mois: string) => new Date(`${mois}-01T00:00:00Z`).toLocaleDateString('fr-FR', { month: 'long', year: 'numeric', timeZone: 'UTC' });

/** R10 — la dépense d'enrichissement, par mois et par poste. Lecture seule. */
export function DepensesEnrichissement() {
  const depenses = useQuery({
    queryKey: ['enrichissement', 'depenses'],
    queryFn: async () => (await api.get<{ data: DepensesEnrichissementReponse }>('/enrichissement/depenses')).data.data,
    retry: false,
  });

  if ((depenses.error as { response?: { status?: number } } | null)?.response?.status === 403) {
    return <p role="note" className="text-sm text-slate-600 dark:text-slate-300">La dépense d’enrichissement se lit depuis l’espace de prospection.</p>;
  }
  if (depenses.error !== null && depenses.data === undefined) {
    return <QueryErrorState error={depenses.error} contexte="la dépense d’enrichissement" onRetry={() => void depenses.refetch()} />;
  }
  if (depenses.data === undefined) return <CompaniesTableSkeleton rows={3} />;

  const { total, lignes } = depenses.data;
  if (lignes.length === 0) {
    return <EmptyState title="Aucune dépense d’enrichissement" description="Les appels payants apparaîtront ici dès le premier." />;
  }

  return (
    <div className="space-y-4">
      <div className="grid gap-3 sm:grid-cols-3">
        <KpiCard tone="violet" label="Coût réel connu" value={formaterMicro(total.reel_micro)} sublabel="depuis le début" />
        <KpiCard tone="amber" label="Compté au plafond" value={formaterMicro(total.compte_micro)} sublabel="réponses illisibles comprises" />
        <KpiCard tone="sky" label="Appels" value={total.appels.toLocaleString('fr-FR')} />
      </div>
      <Card padding="none" className="overflow-hidden">
        <div role="group" aria-label="Dépense d’enrichissement, tableau défilant" tabIndex={0} className="overflow-x-auto">
          <table className="w-full min-w-[36rem] text-sm">
            <thead className="text-left text-xs uppercase tracking-wider text-slate-600 dark:text-slate-400">
              <tr>
                <th scope="col" className="px-4 py-3">Mois</th>
                <th scope="col" className="px-4 py-3">Poste</th>
                <th scope="col" className="px-4 py-3 text-right">Appels</th>
                <th scope="col" className="px-4 py-3 text-right">Compté au plafond</th>
                <th scope="col" className="px-4 py-3 text-right">Réel connu</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-100 tabular-nums dark:divide-slate-800">
              {lignes.map((l) => (
                <tr key={`${l.mois}-${l.poste}`}>
                  <td className="px-4 py-3">{moisLisible(l.mois)}</td>
                  <td className="px-4 py-3">{POSTES[l.poste] ?? l.poste}</td>
                  <td className="px-4 py-3 text-right">{l.appels.toLocaleString('fr-FR')}</td>
                  <td className="px-4 py-3 text-right">{formaterMicro(l.compte_micro)}</td>
                  <td className="px-4 py-3 text-right">{formaterMicro(l.reel_micro)}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </Card>
    </div>
  );
}
