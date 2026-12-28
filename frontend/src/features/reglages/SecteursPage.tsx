/**
 * V2-05b — Réglages > Secteurs : ajouter, renommer, désactiver. JAMAIS supprimer (aucun bouton, aucune route).
 * Pas de code à saisir : le serveur le fabrique à partir du libellé, et il ne change jamais.
 * Quatre états : chargement, vide, erreur (403 = « sans droit », dit comme tel), liste.
 */
import { useUneFois } from '@/hooks/useUneFois';
import { useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { toast } from 'sonner';
import { api, messageApiLisible } from '@/lib/api';
import { CLE_SECTEURS } from '@/lib/secteurs';
import { enteteVersion, estConflitDeVersion } from '@/lib/version';
import { Button, Confirmation, EmptyState, FicheModifieeAilleurs, Input, PageHeader, QueryErrorState, Skeleton, useAvantDePerdre } from '@/components/ui';

export interface Secteur {
  code: string;
  libelle: string;
  actif: boolean;
  /** t3 — à renvoyer en `If-Match` avec un renommage. */
  version?: string;
}

const CLE = ['reglages', 'secteurs'] as const;

export function SecteursPage() {
  const qc = useQueryClient();
  const [nouveau, setNouveau] = useState('');
  const [enEdition, setEnEdition] = useState<{ code: string; libelle: string; version: string | undefined } | null>(null);

  const liste = useQuery({ queryKey: CLE, queryFn: async () => (await api.get<Secteur[]>('/reglages/secteurs')).data });

  const [aDesactiver, setADesactiver] = useState<Secteur | null>(null);
  const saisie = useAvantDePerdre(nouveau.trim() !== '' || (enEdition !== null && enEdition.libelle !== liste.data?.find((s) => s.code === enEdition.code)?.libelle));

  // Un double clic part avant que le bouton soit grisé : la seconde demande serait refusée (« existe déjà ») alors que la première a réussi.
  const uneFois = useUneFois();
  const ecrire = useMutation({
    onSettled: () => uneFois.liberer(),
    mutationFn: async (a: { methode: 'post' | 'put'; code?: string; corps: Partial<Secteur>; version?: string | undefined; /** Ce qui se dit une fois fait. */ fait: string }) =>
      a.methode === 'post'
        ? (await api.post<Secteur>('/reglages/secteurs', a.corps)).data
        : (await api.put<Secteur>(`/reglages/secteurs/${a.code}`, a.corps, enteteVersion(a.version))).data,
    onSuccess: async (_r, a) => {
      toast.success(a.fait);
      setNouveau('');
      setEnEdition(null);
      // Les filtres lisent la même liste (`useSecteurs`) : ils la relisent aussi.
      await Promise.all([qc.invalidateQueries({ queryKey: CLE }), qc.invalidateQueries({ queryKey: CLE_SECTEURS })]);
    },
    onError: (e) => { if (!estConflitDeVersion(e)) toast.error(messageApiLisible(e) ?? 'Enregistrement impossible.'); },
  });
  const recharger = async () => {
    const relu = (await liste.refetch()).data?.find((s) => s.code === enEdition?.code);
    if (relu === undefined) return;
    setEnEdition({ code: relu.code, libelle: relu.libelle, version: relu.version });
    ecrire.reset();
  };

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
              if (nouveau.trim() !== '') uneFois.lancer(() => ecrire.mutate({ methode: 'post', corps: { libelle: nouveau.trim() }, fait: `Secteur « ${nouveau.trim()} » ajouté` }));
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
                        onChange={(e) => setEnEdition({ ...enEdition, libelle: e.target.value })}
                      />
                      <Button onClick={() => uneFois.lancer(() => ecrire.mutate({ methode: 'put', code: s.code, corps: { libelle: enEdition.libelle.trim() }, version: enEdition.version, fait: `Secteur renommé en « ${enEdition.libelle.trim()} »` }))} disabled={ecrire.isPending}>
                        Enregistrer
                      </Button>
                      <Button variant="ghost" onClick={saisie.garder(() => setEnEdition(null))}>
                        Annuler
                      </Button>
                      {estConflitDeVersion(ecrire.error) ? (
                        <div className="w-full"><FicheModifieeAilleurs enCours={liste.isFetching} onRecharger={() => void recharger()} /></div>
                      ) : null}
                    </>
                  ) : (
                    <>
                      <span className={s.actif ? 'min-w-40 flex-1' : 'min-w-40 flex-1 text-gray-500 line-through'}>
                        {s.libelle}
                        {!s.actif && <span className="ml-2 text-xs">(désactivé)</span>}
                      </span>
                      <Button variant="ghost" onClick={() => { ecrire.reset(); setEnEdition({ code: s.code, libelle: s.libelle, version: s.version }); }}>
                        Renommer
                      </Button>
                      {s.code !== 'non_classe' && (
                        <Button variant="ghost" disabled={ecrire.isPending} onClick={() => { if (s.actif) setADesactiver(s); else uneFois.lancer(() => ecrire.mutate({ methode: 'put', code: s.code, corps: { actif: true }, fait: `Secteur « ${s.libelle} » réactivé` })); }}>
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
      {aDesactiver ? (
        <Confirmation
          titre={`Désactiver « ${aDesactiver.libelle} » ?`}
          libelle="Désactiver"
          enCours={ecrire.isPending}
          horsLigne={ecrire.isPaused}
          onFermer={() => setADesactiver(null)}
          onConfirmer={() => uneFois.lancer(() => ecrire.mutate(
            { methode: 'put', code: aDesactiver.code, corps: { actif: false }, fait: `Secteur « ${aDesactiver.libelle} » désactivé` },
            { onSettled: () => setADesactiver(null) },
          ))}
        >
          <p>Il ne sera plus proposé dans les filtres d’Entreprises. Les fiches gardent leur secteur, et vous pourrez le réactiver.</p>
        </Confirmation>
      ) : null}
    </div>
  );
}
