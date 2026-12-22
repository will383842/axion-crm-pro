/** CRM v2 · L8-08 — matrice rôles × droits (`GET /crm/droits`, droit `users.manage`). Lecture seule. */
import { useQuery } from '@tanstack/react-query';
import { Card, PageHeader, QueryErrorState } from '@/components/ui';
import { api } from '@/lib/api';
import { ConsoleGate, ConsoleListSkeleton } from '@/features/crm-console/ConsoleGate';

interface Matrice {
  roles: Array<{ nom: string; libelle: string; permissions: string[] }>;
  permissions: Array<{ nom: string; libelle: string }>;
}

export function DroitsPage() {
  return (
    <div>
      <PageHeader surTitre="Commun" title="Droits par rôle" subtitle="Ce que chaque rôle peut faire. Cette page se consulte, elle ne modifie rien." />
      <ConsoleGate><Tableau /></ConsoleGate>
    </div>
  );
}

function Tableau() {
  const q = useQuery({
    queryKey: ['crm', 'droits'],
    queryFn: async () => (await api.get<Matrice>('/crm/droits')).data,
    retry: false,
  });
  if (q.error !== null && q.data === undefined) {
    return <QueryErrorState error={q.error} contexte="les droits par rôle" onRetry={() => void q.refetch()} />;
  }
  if (q.isPending) return <ConsoleListSkeleton />;

  return (
    <Card padding="none" className="overflow-hidden">
      <div className="overflow-x-auto" role="region" aria-label="Tableau des droits" tabIndex={0}>
        <table aria-label="Droits par rôle" className="w-full min-w-[720px] text-left text-sm">
          <thead className="border-b border-slate-200 bg-slate-50 text-xs font-semibold text-slate-600">
            <tr>
              <th scope="col" className="px-4 py-3">Droit</th>
              {q.data.roles.map((r) => <th key={r.nom} scope="col" className="px-4 py-3">{r.libelle}</th>)}
            </tr>
          </thead>
          <tbody className="divide-y divide-slate-100">
            {q.data.permissions.map((p) => (
              <tr key={p.nom}>
                <th scope="row" className="px-4 py-3 font-medium text-slate-900">{p.libelle}</th>
                {q.data.roles.map((r) => {
                  const oui = r.permissions.includes(p.nom);
                  return <td key={r.nom} className={oui ? 'px-4 py-3 font-semibold text-sky-700' : 'px-4 py-3 text-slate-500'}>{oui ? 'Oui' : 'Non'}</td>;
                })}
              </tr>
            ))}
          </tbody>
        </table>
      </div>
    </Card>
  );
}
