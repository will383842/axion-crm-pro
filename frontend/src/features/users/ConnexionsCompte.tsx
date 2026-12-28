/** Les dernières connexions d'un autre compte de l'espace (`users.manage`). Aucune adresse IP. */
import { useQuery } from '@tanstack/react-query';
import { Modal, QueryErrorState, Skeleton } from '@/components/ui';
import { dateFr } from '@/features/origines/libelles';
import { api } from '@/lib/api';

interface Connexion { id: number; le: string; methode: string | null; appareil: string | null }

const METHODES: Record<string, string> = { mot_de_passe: 'mot de passe', lien_magique: 'lien reçu par e-mail' };

export function ConnexionsCompte({ compte, onClose }: { compte: { id: string | number; name: string }; onClose: () => void }) {
  const q = useQuery({
    queryKey: ['users', compte.id, 'connexions'],
    queryFn: async () => (await api.get<{ data: Connexion[] }>(`/users/${compte.id}/connexions`)).data.data,
    retry: false,
  });

  return (
    <Modal open onClose={onClose} title={`Connexions de ${compte.name}`}>
      {q.error !== null && q.data === undefined ? (
        <QueryErrorState error={q.error} contexte="les connexions de ce compte" onRetry={() => void q.refetch()} />
      ) : q.isPending ? (
        <Skeleton className="h-24 w-full" />
      ) : q.data.length === 0 ? (
        <p className="text-sm text-slate-600">Aucune connexion enregistrée.</p>
      ) : (
        <ul className="max-h-80 divide-y divide-slate-100 overflow-y-auto" aria-label="Connexions" tabIndex={0}>
          {q.data.map((c) => (
            <li key={c.id} className="py-3">
              <p className="text-sm font-medium text-slate-900">{c.appareil ?? 'Appareil inconnu'}</p>
              <p className="text-xs text-slate-600">{dateFr(c.le, true)}{c.methode === null ? '' : ` · ${METHODES[c.methode] ?? c.methode}`}</p>
            </li>
          ))}
        </ul>
      )}
    </Modal>
  );
}
