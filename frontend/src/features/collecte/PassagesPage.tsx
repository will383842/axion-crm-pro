/**
 * V2-15b — passages d'un site de collecte (onglet « Passages » de E-09) : « Lancer maintenant », pause, reprise, arrêt.
 * Lancer un passage réel est réservé au propriétaire : le bouton reste visible, grisé, avec sa raison (le serveur reste
 * l'autorité : 403). Un refus du serveur (409) affiche son motif tel quel. Aucune prise de contact : on ne pilote que la lecture.
 */
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Play } from 'lucide-react';
import { Button, Card, EmptyState, PageHeader, QueryErrorState, Spinner } from '@/components/ui';
import { api, messageApiLisible } from '@/lib/api';
import { RESERVE_AU_PROPRIETAIRE } from '@/lib/permissions';
import { etatDuPassage } from './motifs';

export interface PassageSite {
  id: string;
  mode: 'essai' | 'reel';
  declencheur: string;
  debut_le: string;
  fin_le: string | null;
  issue: string;
  motif_arret: string | null;
}

const ISSUES: Record<string, string> = {
  en_cours: 'En cours', reussi: 'Réussi', echec: 'Échec', pause: 'En pause', arrete_manuel: 'Arrêté à la main',
  arrete_plafond_jour: 'Arrêté : plafond du jour', arrete_plafond_passage: 'Arrêté : plafond du passage',
  arrete_refus_site: 'Arrêté : refus du site', arrete_recette_cassee: 'Recette à réparer',
};

type Geste = 'pause' | 'reprise' | 'arret';
const LIBELLES: Record<Geste, string> = { pause: 'Pause', reprise: 'Reprendre', arret: 'Arrêter' };

/** Les gestes permis selon l'état du passage (le serveur refuse le reste en 409). */
export function gestesPermis(p: Pick<PassageSite, 'mode' | 'issue'>): Geste[] {
  if (p.mode !== 'reel') return [];
  if (p.issue === 'en_cours') return ['pause', 'arret'];
  if (p.issue === 'pause') return ['reprise', 'arret'];
  return [];
}

export function PassagesPage({ siteId }: { siteId: string }) {
  const qc = useQueryClient();
  const cle = ['collecte', 'sites', siteId, 'passages'];
  const moi = useQuery({
    queryKey: ['auth', 'me'],
    queryFn: async () => (await api.get<{ roles?: string[] }>('/auth/me')).data,
    retry: false,
    staleTime: 5 * 60 * 1000,
  });
  const proprietaire = moi.data?.roles?.includes('owner') === true;
  const liste = useQuery({
    queryKey: cle,
    queryFn: async () => (await api.get<{ data: PassageSite[] }>(`/collecte/sites/${siteId}/passages`)).data.data,
  });
  const lancer = useMutation({
    mutationFn: async () => (await api.post<{ data: { id: string } }>(`/collecte/sites/${siteId}/passages`, { mode: 'reel' })).data.data,
    onSettled: () => qc.invalidateQueries({ queryKey: cle }),
  });
  const geste = useMutation({
    mutationFn: async (v: { id: string; geste: Geste }) => (await api.post<{ data: { id: string } }>(`/collecte/passages/${v.id}/${v.geste}`)).data.data,
    onSettled: () => qc.invalidateQueries({ queryKey: cle }),
  });
  const erreur = lancer.error ?? geste.error;
  const passages = liste.data ?? [];

  return (
    <div>
      <PageHeader title="Passages" subtitle="Les lectures de ce site. Un passage en pause ou arrêté ne perd rien de ce qui a déjà été lu." />
      <Card padding="md" className="mb-6">
        <div className="flex flex-wrap items-center gap-3">
          <Button
            iconLeft={<Play className="h-4 w-4" />}
            disabled={lancer.isPending ? true : !proprietaire}
            title={proprietaire ? undefined : RESERVE_AU_PROPRIETAIRE}
            onClick={() => lancer.mutate()}
          >
            Lancer maintenant
          </Button>
          {!proprietaire && <span className="text-sm text-slate-500">{RESERVE_AU_PROPRIETAIRE}</span>}
        </div>
        {erreur !== null && (
          <p role="alert" className="mt-3 text-sm text-red-700 dark:text-red-400">
            {messageApiLisible(erreur) ?? 'Action impossible pour le moment.'}
          </p>
        )}
      </Card>

      {liste.isPending ? (
        <div className="flex justify-center py-12"><Spinner /></div>
      ) : liste.error !== null ? (
        <QueryErrorState error={liste.error} contexte="les passages de ce site" onRetry={() => void liste.refetch()} />
      ) : passages.length === 0 ? (
        <EmptyState title="Aucun passage pour l’instant" description="Le premier apparaît ici dès qu’un essai ou une lecture a eu lieu." />
      ) : (
        <table className="w-full text-left text-sm">
          <thead>
            <tr className="border-b border-slate-200 text-xs uppercase text-slate-500 dark:border-slate-700">
              <th className="py-2 pr-3">Début</th><th className="py-2 pr-3">Type</th><th className="py-2 pr-3">État</th><th className="py-2">Actions</th>
            </tr>
          </thead>
          <tbody>
            {passages.map((p) => (
              <tr key={p.id} data-testid={`passage-${p.id}`} className="border-b border-slate-100 dark:border-slate-800">
                <td className="py-2 pr-3">{p.debut_le}</td>
                <td className="py-2 pr-3">{p.mode === 'reel' ? 'Réel' : 'Essai'}</td>
                <td className="py-2 pr-3">{etatDuPassage(ISSUES, p.issue, p.motif_arret)}</td>
                <td className="flex gap-2 py-2">
                  {gestesPermis(p).map((g) => (
                    <Button key={g} size="sm" variant="secondary" disabled={geste.isPending} onClick={() => geste.mutate({ id: p.id, geste: g })}>
                      {LIBELLES[g]}
                    </Button>
                  ))}
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      )}
    </div>
  );
}
