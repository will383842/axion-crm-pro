/**
 * V2-31 — « Apporteurs sous contrat » : liste en LECTURE. Identité (référence, type), contrat (statut, dates) et
 * synchronisation. Aucun onglet d'activité, aucune commission : ces données restent chez Partners.
 */
import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { Link } from '@tanstack/react-router';
import { Card, EmptyState, PageHeader, QueryErrorState, SearchInput } from '@/components/ui';
import { api } from '@/lib/api';
import { useAntiRebond } from '@/hooks/useAntiRebond';
import { Pagination } from '@/features/companies/components/Pagination';
import { formaterDate, LIBELLE_STATUT, LIBELLE_TYPE, type Apporteur, type StatutApporteur } from './types';

const STATUTS: StatutApporteur[] = ['en_attente', 'actif', 'suspendu', 'termine'];

const PAR_PAGE = 50;

export function ApporteursPage() {
  const [page, setPage] = useState(1);
  const [statut, setStatut] = useState<'' | StatutApporteur>('');
  const [recherche, setRecherche] = useState('');
  const differee = useAntiRebond(recherche);

  const liste = useQuery<{ data: Apporteur[]; meta: { total: number } }>({
    queryKey: ['crm', 'reseau-apporteurs', statut, differee, page],
    queryFn: async () => {
      const params = new URLSearchParams({ per_page: String(PAR_PAGE), page: String(page) });
      if (statut !== '') params.set('statut', statut);
      if (differee.trim() !== '') params.set('q', differee.trim());
      return (await api.get<{ data: Apporteur[]; meta: { total: number } }>(`/crm/reseau-apporteurs?${params.toString()}`)).data;
    },
    placeholderData: (precedent) => precedent,
  });

  const lignes = liste.data?.data ?? [];

  return (
    <div>
      <PageHeader title="Apporteurs sous contrat" subtitle="Lecture seule : les données sensibles restent chez Partners." />
      <div className="mb-3 flex flex-wrap items-center gap-2">
        <SearchInput value={recherche} onChange={(v) => { setRecherche(v); setPage(1); }} label="Rechercher une référence" placeholder="Rechercher une référence" />
        <select aria-label="Statut" value={statut} onChange={(e) => { setStatut(e.target.value as '' | StatutApporteur); setPage(1); }} className="rounded border px-2 py-1 text-sm">
          <option value="">Tous les statuts</option>
          {STATUTS.map((s) => (
            <option key={s} value={s}>{LIBELLE_STATUT[s]}</option>
          ))}
        </select>
      </div>

      {liste.error !== null && liste.data === undefined ? (
        <QueryErrorState error={liste.error} contexte="la liste des apporteurs" onRetry={() => void liste.refetch()} />
      ) : lignes.length === 0 && !liste.isPending ? (
        <EmptyState title="Aucun apporteur" description="Aucun apporteur sous contrat n'a encore été reçu dans cette vue." />
      ) : (
        <Card>
          <table className="w-full text-sm">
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
        </Card>
      )}
      <Pagination page={page} lastPage={Math.ceil((liste.data?.meta.total ?? 0) / PAR_PAGE)} total={liste.data?.meta.total} onChange={setPage} />
    </div>
  );
}
