/**
 * PROVENANCES VENUES D'UN TIERS (A10) — lecture seule, propriétaire seulement : le serveur répond 403 à tout autre rôle,
 * et l'écran ne l'appelle pas pour eux.
 */
import { useQuery } from '@tanstack/react-query';
import { Card, CardTitle, QueryErrorState, Skeleton } from '@/components/ui';
import { api } from '@/lib/api';
import { dateFr } from '@/features/contacts/ajout-rapide/types';

interface Provenance {
  id: number;
  origine: string;
  reference_externe: string;
  information_suffisante: boolean;
  information_tiers_numero: number | null;
  recu_le: string | null;
}

const ORIGINES: Record<string, string> = { apporteur: 'Apporteur', commercial: 'Commercial', societe: 'Société' };

export function ProvenancesTiers({ contactId }: { contactId: number }) {
  const lecture = useQuery({
    queryKey: ['crm', 'provenances-tiers', contactId],
    queryFn: async () => (await api.get<{ data: Provenance[] }>(`/crm/contacts/${contactId}/provenances-tiers`)).data,
    retry: false,
  });

  return (
    <section aria-label="Apportée par un tiers">
      <Card>
        <CardTitle>Apportée par un tiers</CardTitle>
        {lecture.isPending ? (
          <Skeleton className="mt-2 h-10 w-full" />
        ) : lecture.data === undefined ? (
          <QueryErrorState error={lecture.error} contexte="les provenances" onRetry={() => void lecture.refetch()} />
        ) : lecture.data.data.length === 0 ? (
          <p className="mt-2 text-xs text-slate-500">Aucun tiers n’a apporté cette personne.</p>
        ) : (
          <ul className="mt-2 flex flex-col gap-3 text-xs text-slate-600 dark:text-slate-300">
            {lecture.data.data.map((p) => (
              <li key={p.id}>
                <div className="break-words font-medium text-slate-900 dark:text-white">{ORIGINES[p.origine] ?? p.origine} · {p.reference_externe}</div>
                {p.recu_le !== null ? <div>Reçue le {dateFr(p.recu_le)}</div> : null}
                <div>
                  {p.information_suffisante ? 'Information de la personne suffisante' : 'Information de la personne insuffisante'}
                  {p.information_tiers_numero !== null ? ` (version ${p.information_tiers_numero})` : ''}
                </div>
              </li>
            ))}
          </ul>
        )}
      </Card>
    </section>
  );
}
