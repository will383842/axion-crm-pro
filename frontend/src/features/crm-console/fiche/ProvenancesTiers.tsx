/** D'où vient un contact fourni par un TIERS (`contacts_provenances_tiers`). Le serveur ne répond qu'au propriétaire ; rien à dire, rien d'affiché. */
import { useQuery } from '@tanstack/react-query';
import { Card, CardTitle, QueryErrorState } from '@/components/ui';
import { api } from '@/lib/api';
import { dateFr } from '@/features/contacts/ajout-rapide/types';

interface Provenance {
  id: number;
  origine: string;
  reference_externe: string;
  information_tiers_version: string | null;
  information_suffisante: boolean;
  recu_le: string | null;
}

export function ProvenancesTiers({ contactId }: { contactId: number }) {
  const lecture = useQuery({
    queryKey: ['crm', 'provenances-tiers', contactId],
    queryFn: async () => (await api.get<{ data: Provenance[] }>(`/crm/contacts/${contactId}/provenances-tiers`)).data.data,
    retry: false,
  });
  if (lecture.data === undefined && !lecture.isError) return null;
  if (lecture.data?.length === 0) return null;
  return (
    <section aria-label="Transmis par un tiers">
      <Card>
        <CardTitle>Transmis par un tiers</CardTitle>
        {lecture.data === undefined ? (
          <QueryErrorState error={lecture.error} contexte="l’origine de ce contact" onRetry={() => void lecture.refetch()} />
        ) : (
          <ul className="mt-2 flex flex-col gap-2 text-xs text-slate-600 dark:text-slate-300">
            {lecture.data.map((p) => (
              <li key={p.id} className="[overflow-wrap:anywhere]">
                <div className="font-medium text-slate-900 dark:text-white">{p.origine}</div>
                <div>Référence : {p.reference_externe}</div>
                <div>Reçu le {dateFr(p.recu_le)}</div>
                <div>{p.information_suffisante ? `Personne informée (texte ${p.information_tiers_version ?? '—'})` : 'Information de la personne insuffisante : aucun envoi possible'}</div>
              </li>
            ))}
          </ul>
        )}
      </Card>
    </section>
  );
}
