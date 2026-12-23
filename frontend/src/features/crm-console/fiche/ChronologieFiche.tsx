/**
 * Lot 3 F8 — chronologie unifiée de la fiche (route `chronologie`, pagination par curseur).
 * Aucun texte n'arrive ici : « Lire » passe par la route journalisée. Le serveur reste l'autorité ;
 * l'écran cache seulement ce que le droit de l'utilisateur ne permet pas.
 */
import { useInfiniteQuery, useQuery } from '@tanstack/react-query';
import { Link } from '@tanstack/react-router';
import { Button, Card, CardTitle } from '@/components/ui';
import { api } from '@/lib/api';
import { dateFr } from '@/features/contacts/ajout-rapide/types';
import { permissionsDe } from '@/features/origines/droits';
import type { EntreeChronologie, ReponseChronologie } from '../types';
import { LireTexte } from './LireTexte';

export function ChronologieFiche({ personKey, contactId }: { personKey: string; contactId: number | null }) {
  const moi = useQuery({
    queryKey: ['auth', 'me'],
    queryFn: async () => (await api.get<{ roles?: string[]; permissions?: string[] }>('/auth/me')).data,
    retry: false,
    staleTime: 5 * 60 * 1000,
  });
  const droits = permissionsDe(moi.data);
  const voirPii = droits.has('contacts.view_pii');
  const gerer = droits.has('users.manage');

  const liste = useInfiniteQuery({
    queryKey: ['crm', 'chronologie', personKey],
    initialPageParam: null as string | null,
    queryFn: async ({ pageParam }) =>
      (await api.get<ReponseChronologie>(`/crm/persons/${personKey}/chronologie`, { params: pageParam === null ? {} : { avant: pageParam } })).data,
    getNextPageParam: (derniere) => derniere.suivant,
  });
  const entrees: EntreeChronologie[] = liste.data?.pages.flatMap((p) => p.data) ?? [];

  return (
    <section aria-label="Chronologie">
      <Card>
        <CardTitle>Chronologie</CardTitle>
        {liste.isError ? (
          <p role="alert" className="mt-2 text-xs text-rose-700">La chronologie n’a pas pu être chargée.</p>
        ) : entrees.length === 0 && !liste.isLoading ? (
          <p className="mt-2 text-xs text-slate-500 dark:text-slate-400">Aucun échange enregistré.</p>
        ) : (
          <ol className="mt-3 flex flex-col gap-3">
            {entrees.map((e) => (
              <li key={`${e.univers}-${e.genre}-${e.id}`} className="border-l-2 border-slate-200 pl-3 dark:border-slate-700">
                <div className="text-xs text-slate-500">{dateFr(e.le)}</div>
                <div className="text-sm text-slate-900 dark:text-white">{e.titre ?? e.genre}</div>
                {e.texte_disponible && voirPii && (e.genre === 'appel' || e.genre === 'note') ? (
                  <LireTexte personKey={personKey} genre={e.genre} id={e.id} />
                ) : null}
                {e.texte_disponible && voirPii && gerer && e.genre === 'reponse' && e.reponse_id !== undefined ? (
                  <LireTexte personKey={personKey} genre="reponse" id={String(e.reponse_id)} />
                ) : null}
                {gerer && e.genre === 'reponse' && contactId !== null ? (
                  <Link to="/envoi/reponses" search={{ contact_id: contactId }} className="text-xs underline">
                    Ouvrir dans les retours
                  </Link>
                ) : null}
              </li>
            ))}
          </ol>
        )}
        {liste.hasNextPage ? (
          <div className="mt-3">
            <Button variant="secondary" size="sm" loading={liste.isFetchingNextPage} onClick={() => void liste.fetchNextPage()}>
              Voir plus
            </Button>
          </div>
        ) : null}
      </Card>
    </section>
  );
}
