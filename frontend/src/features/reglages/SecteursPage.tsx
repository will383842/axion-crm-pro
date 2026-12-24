/**
 * V2-05b — Réglages > Secteurs : ajouter, renommer, désactiver. JAMAIS supprimer (aucun bouton, aucune route).
 * Pas de code à saisir : le serveur le fabrique à partir du libellé, et il ne change jamais.
 * Quatre états : chargement, vide, erreur (403 = « sans droit », dit comme tel), liste.
 */
import { useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { toast } from 'sonner';
import { api, messageApiLisible } from '@/lib/api';
import { Button, EmptyState, Input, PageHeader, QueryErrorState, Skeleton } from '@/components/ui';

export interface Secteur {
  code: string;
  libelle: string;
  actif: boolean;
}

const CLE = ['reglages', 'secteurs'] as const;

export function SecteursPage() {
  const qc = useQueryClient();
  const [nouveau, setNouveau] = useState('');
  const [enEdition, setEnEdition] = useState<{ code: string; libelle: string } | null>(null);

  const liste = useQuery({ queryKey: CLE, queryFn: async () => (await api.get<Secteur[]>('/reglages/secteurs')).data });

  const ecrire = useMutation({
    mutationFn: async (a: { methode: 'post' | 'put'; code?: string; corps: Partial<Secteur> }) =>
      a.methode === 'post'
        ? (await api.post<Secteur>('/reglages/secteurs', a.corps)).data
        : (await api.put<Secteur>(`/reglages/secteurs/${a.code}`, a.corps)).data,
    onSuccess: async () => {
      setNouveau('');
      setEnEdition(null);
      await qc.invalidateQueries({ queryKey: CLE });
    },
    onError: (e) => toast.error(messageApiLisible(e) ?? 'Enregistrement impossible.'),
  });

  const secteurs = liste.data;
  const echec = liste.error !== null && secteurs === undefined;

  return (
    <div>
      <PageHeader
        title="Secteurs"
        subtitle="La liste des secteurs du classement et des filtres. On peut en ajouter, les renommer ou les désactiver ; on ne les supprime jamais."
      />

      {echec ? (
        <QueryErrorState error={liste.error} contexte="la liste des secteurs" onRetry={() => void liste.refetch()} />
      ) : liste.isLoading || secteurs === undefined ? (
        <div role="status" aria-label="Chargement des secteurs">
          <Skeleton className="h-10 w-full" />
        </div>
      ) : (
        <>
          <form
            className="mb-4 flex gap-2"
            onSubmit={(e) => {
              e.preventDefault();
              if (nouveau.trim() !== '') ecrire.mutate({ methode: 'post', corps: { libelle: nouveau.trim() } });
            }}
          >
            <Input aria-label="Nouveau secteur" placeholder="Nom du nouveau secteur" value={nouveau} onChange={(e) => setNouveau(e.target.value)} />
            <Button type="submit" variant="primary" disabled={nouveau.trim() === '' || ecrire.isPending}>
              Ajouter
            </Button>
          </form>

          {secteurs.length === 0 ? (
            <EmptyState title="Aucun secteur" description="Ajoutez le premier secteur avec le champ ci-dessus." />
          ) : (
            <ul className="divide-y rounded-lg border">
              {secteurs.map((s) => (
                <li key={s.code} className="flex flex-wrap items-center gap-x-3 gap-y-1 px-3 py-2">
                  {enEdition?.code === s.code ? (
                    <>
                      <Input
                        aria-label={`Nom de ${s.libelle}`}
                        value={enEdition.libelle}
                        onChange={(e) => setEnEdition({ code: s.code, libelle: e.target.value })}
                      />
                      <Button onClick={() => ecrire.mutate({ methode: 'put', code: s.code, corps: { libelle: enEdition.libelle.trim() } })} disabled={ecrire.isPending}>
                        Enregistrer
                      </Button>
                      <Button variant="ghost" onClick={() => setEnEdition(null)}>
                        Annuler
                      </Button>
                    </>
                  ) : (
                    <>
                      <span className={s.actif ? 'min-w-40 flex-1' : 'min-w-40 flex-1 text-gray-500 line-through'}>
                        {s.libelle}
                        {!s.actif && <span className="ml-2 text-xs">(désactivé)</span>}
                      </span>
                      <Button variant="ghost" onClick={() => setEnEdition({ code: s.code, libelle: s.libelle })}>
                        Renommer
                      </Button>
                      {s.code !== 'non_classe' && (
                        <Button variant="ghost" disabled={ecrire.isPending} onClick={() => ecrire.mutate({ methode: 'put', code: s.code, corps: { actif: !s.actif } })}>
                          {s.actif ? 'Désactiver' : 'Réactiver'}
                        </Button>
                      )}
                    </>
                  )}
                </li>
              ))}
            </ul>
          )}
        </>
      )}
    </div>
  );
}
