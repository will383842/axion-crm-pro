/**
 * V2-31 — « Apporteurs sous contrat » : liste en LECTURE. Identité (référence, type), contrat (statut, dates) et
 * synchronisation. Aucun onglet d'activité, aucune commission : ces données restent chez Partners.
 */
import { useQuery } from '@tanstack/react-query';
import { Link } from '@tanstack/react-router';
import { Card, EmptyState, PageHeader, QueryErrorState, SearchInput, Skeleton } from '@/components/ui';
import { api } from '@/lib/api';
import { useConsoleFeaturesQuery } from '@/features/crm-console/useConsoleFeatures';
import { useAntiRebond } from '@/hooks/useAntiRebond';
import { useEtatListe, usePageBornee } from '@/hooks/useEtatListe';
import { Pagination } from '@/features/companies/components/Pagination';
import { formaterDate, LIBELLE_STATUT, LIBELLE_TYPE, type Apporteur, type StatutApporteur } from './types';

const STATUTS: StatutApporteur[] = ['en_attente', 'actif', 'suspendu', 'termine'];

const PAR_PAGE = 50;

export function ApporteursPage() {
  const { etat: { statut, recherche }, page, filtrer, allerPage } = useEtatListe({ statut: '', recherche: '' }, { permis: { statut: ['', ...STATUTS] } });
  const differee = useAntiRebond(recherche);
  // Sans le droit, le serveur rend une liste vide : ce n'est pas « aucun apporteur ».
  const { data: features, isPending: droitEnLecture } = useConsoleFeaturesQuery();
  const lisible = features?.universes?.apporteurs;

  // `lisible: false` : le serveur refuse cette liste, même si le droit était encore annoncé (gardé 5 min à l'écran).
  const liste = useQuery<{ data: Apporteur[]; meta: { total: number; lisible?: boolean } }>({
    queryKey: ['crm', 'reseau-apporteurs', statut, differee, page],
    queryFn: async () => {
      const params = new URLSearchParams({ per_page: String(PAR_PAGE), page: String(page) });
      if (statut !== '') params.set('statut', statut);
      if (differee.trim() !== '') params.set('q', differee.trim());
      return (await api.get<{ data: Apporteur[]; meta: { total: number; lisible?: boolean } }>(`/crm/reseau-apporteurs?${params.toString()}`)).data;
    },
    placeholderData: (precedent) => precedent,
    enabled: lisible !== false,
  });

  const lignes = liste.data?.data ?? [];
  const dernierePage = Math.ceil((liste.data?.meta.total ?? 0) / PAR_PAGE);
  usePageBornee(page, liste.isSuccess && !liste.isPlaceholderData ? dernierePage : undefined, allerPage);

  const entete = <PageHeader title="Apporteurs sous contrat" subtitle="Lecture seule : les données sensibles restent chez Partners." />;
  if (lisible === false || liste.data?.meta.lisible === false) {
    return (
      <div>
        {entete}
        <EmptyState title="La liste des apporteurs n’est pas accessible avec votre compte." description="Demandez à un administrateur de vous y donner accès." />
      </div>
    );
  }

  return (
    <div>
      {entete}
      <div className="mb-3 flex flex-wrap items-center gap-2">
        <SearchInput value={recherche} onChange={(v) => filtrer({ recherche: v })} label="Rechercher une référence" placeholder="Rechercher une référence" />
        <select aria-label="Statut" value={statut} onChange={(e) => filtrer({ statut: e.target.value })} className="rounded border px-2 py-1 text-sm">
          <option value="">Tous les statuts</option>
          {STATUTS.map((s) => (
            <option key={s} value={s}>{LIBELLE_STATUT[s]}</option>
          ))}
        </select>
      </div>

      {liste.error !== null && liste.data === undefined ? (
        <QueryErrorState error={liste.error} contexte="la liste des apporteurs" onRetry={() => void liste.refetch()} />
      ) : liste.isPending || (lignes.length === 0 && (droitEnLecture || liste.isPlaceholderData)) ? (
        <div role="status" aria-label="Chargement des apporteurs">
          <Skeleton className="h-40 w-full" />
        </div>
      ) : lignes.length === 0 ? (
        lisible === true
          ? <EmptyState title="Aucun apporteur" description="Aucun apporteur sous contrat n'a encore été reçu dans cette vue." />
          : <EmptyState title="Rien à afficher" description="Nous ne savons pas si votre compte peut lire cette liste : elle est peut-être vide, ou réservée." />
      ) : (
        <Card>
          <div role="group" aria-label="Tableau des apporteurs" tabIndex={0} className="overflow-x-auto">
          <table className="w-full min-w-[720px] text-sm">
            <thead>
              <tr className="text-left">
                <th scope="col">Référence</th>
                <th scope="col">Type</th>
                <th scope="col">Statut</th>
                <th scope="col">Contrat signé le</th>
                <th scope="col">Fin du contrat</th>
                <th scope="col">Dernière synchronisation</th>
              </tr>
            </thead>
            <tbody>
              {lignes.map((a) => (
                <tr key={a.id}>
                  <td><Link to="/apporteurs/$apporteurId" params={{ apporteurId: a.id }}>{a.reference_externe}</Link></td>
                  <td>{LIBELLE_TYPE[a.type]}</td>
                  <td>{LIBELLE_STATUT[a.statut]}</td>
                  <td>{formaterDate(a.contrat_signe_le)}</td>
                  <td>{formaterDate(a.contrat_fin_le)}</td>
                  <td>{formaterDate(a.derniere_synchro_le, true)}</td>
                </tr>
              ))}
            </tbody>
          </table>
          </div>
        </Card>
      )}
      <Pagination page={page} lastPage={dernierePage} total={liste.data?.meta.total} onChange={allerPage} />
    </div>
  );
}
