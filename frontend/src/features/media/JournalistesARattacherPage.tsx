/**
 * V2-55 — « Journalistes à rattacher », en trois piles, sur l'API EXISTANTE
 * (`GET/POST /journalists/rattachement`). Aucune route nouvelle.
 *
 *  - Pile A : la chaîne ne nomme aucun média → recherche à la main, rien n'est proposé.
 *  - Pile B : une évidence → un bouton « Rattacher ».
 *  - Pile C : plusieurs candidats, ou aucun → l'humain tranche.
 *
 * Une pile est une aide au tri, jamais un verdict : rien n'est rattaché sans un clic.
 */
import { useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { toast } from 'sonner';
import { Button, Card, EmptyState, Spinner, Tabs, type TabItem } from '@/components/ui';
import { api } from '@/lib/api';

export type Pile = 'b' | 'c' | 'a';

export interface CandidatMedia {
  id: number;
  name: string;
  city: string | null;
  similarite: number | string;
}

export interface GroupeARattacher {
  media_raw: string;
  nb_contacts: number;
  pile: Pile;
  contacts: Array<{ id: number; first_name: string | null; last_name: string | null; role: string | null }>;
  candidats: CandidatMedia[];
}

interface Reponse {
  data: GroupeARattacher[];
  meta: { total: number; piles?: Record<Pile, number> };
}

export const PILES: ReadonlyArray<{ id: Pile; label: string; aide: string }> = [
  { id: 'b', label: 'Une évidence', aide: 'Un seul média correspond : vérifiez puis rattachez.' },
  { id: 'c', label: 'À arbitrer', aide: 'Plusieurs médias possibles, ou aucun : choisissez.' },
  { id: 'a', label: 'Aucun média nommé', aide: 'La chaîne ne nomme pas de média : il s’agit de recherche, pas d’arbitrage.' },
];

export function JournalistesARattacherPage() {
  const [pile, setPile] = useState<Pile>('b');
  const qc = useQueryClient();
  const requete = useQuery<Reponse>({
    queryKey: ['journalistes', 'rattachement', pile],
    queryFn: async () => (await api.get<Reponse>('/journalists/rattachement', { params: { pile } })).data,
  });
  const rattacher = useMutation({
    mutationFn: async (v: { media_raw: string; media_id: number }) => api.post('/journalists/rattachement', v),
    onSuccess: () => {
      toast.success('Rattaché.');
      void qc.invalidateQueries({ queryKey: ['journalistes', 'rattachement'] });
    },
    onError: () => toast.error('Le rattachement a échoué ; rien n’a été modifié.'),
  });

  const volumes = requete.data?.meta.piles;
  const items: Array<TabItem<Pile>> = PILES.map((p) => ({
    id: p.id,
    label: p.label,
    ...(volumes && volumes[p.id] > 0 ? { count: volumes[p.id] } : {}),
  }));
  const courante = PILES.find((p) => p.id === pile);

  return (
    <div>
      <Tabs items={items} value={pile} onChange={setPile} variant="pills" className="mb-3" />
      <p className="mb-4 text-sm text-slate-500">{courante?.aide}</p>
      {requete.isPending ? (
        <div className="flex h-32 items-center justify-center"><Spinner /></div>
      ) : requete.isError ? (
        <div role="alert" className="text-sm text-red-600">Les journalistes à rattacher n’ont pas pu être lus.</div>
      ) : requete.data.data.length === 0 ? (
        <EmptyState title="Rien à rattacher dans cette pile" description="Tous les journalistes de cette pile ont un média." />
      ) : (
        <ul className="space-y-3">
          {requete.data.data.map((g) => (
            <li key={g.media_raw}>
              <Card>
                <div className="font-medium text-slate-900 dark:text-white">{g.media_raw}</div>
                <div className="mb-2 text-xs text-slate-500">
                  {g.nb_contacts} contact{g.nb_contacts > 1 ? 's' : ''}
                </div>
                {g.candidats.length === 0 ? (
                  <p className="text-sm text-slate-500">Aucun média proposé.</p>
                ) : (
                  <ul className="space-y-1">
                    {g.candidats.map((c) => (
                      <li key={c.id} className="flex items-center justify-between gap-2 text-sm">
                        <span>{c.name}{c.city ? ` — ${c.city}` : ''}</span>
                        <Button
                          size="sm"
                          variant="secondary"
                          disabled={rattacher.isPending}
                          onClick={() => rattacher.mutate({ media_raw: g.media_raw, media_id: c.id })}
                        >
                          Rattacher à ce média
                        </Button>
                      </li>
                    ))}
                  </ul>
                )}
              </Card>
            </li>
          ))}
        </ul>
      )}
    </div>
  );
}
