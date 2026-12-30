/** Onglet « Journal » : qui a fait quoi et quand, en phrases simples, et la cible telle qu'elle était à la préparation. */
import { Card, EmptyState, QueryErrorState, Skeleton } from '@/components/ui';
import { useJournalCampagne } from '../api';

const quand = new Intl.DateTimeFormat('fr-FR', { timeZone: 'Europe/Paris', day: 'numeric', month: 'long', year: 'numeric', hour: '2-digit', minute: '2-digit' });

export function JournalCampagne({ campagneId }: { campagneId: string }) {
  const requete = useJournalCampagne(campagneId);
  if (requete.isPending) {
    return (
      <div role="status" aria-busy="true" aria-label="Chargement du journal" className="space-y-2">
        <Skeleton className="h-10 w-full" />
        <Skeleton className="h-10 w-full" />
      </div>
    );
  }
  if (requete.isError) return <QueryErrorState error={requete.error} contexte="le journal de cette campagne" onRetry={() => void requete.refetch()} />;
  if (requete.data.length === 0) return <EmptyState title="Journal vide" description="Chaque geste sur la campagne s’écrira ici." />;
  return (
    <Card className="p-4">
      <h2 className="text-lg font-bold text-slate-900">Journal</h2>
      <ol className="mt-3 divide-y divide-slate-100 text-sm" data-testid="journal-campagne">
        {requete.data.map((l, i) => (
          <li key={`${l.le}-${i}`} className="py-2">
            <span className="block text-slate-500">{quand.format(new Date(l.le))}</span>
            <span className="block break-words text-slate-900">{l.phrase}</span>
          </li>
        ))}
      </ol>
    </Card>
  );
}
