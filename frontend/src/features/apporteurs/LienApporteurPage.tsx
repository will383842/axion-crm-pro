/**
 * V2-31b — arrivée depuis « Voir dans le CRM Pro » (console du site) : l'uuid mène à la fiche, dont l'adresse REMPLACE celle-ci.
 * Lecture seule. Un 404 ne dit jamais pourquoi (inconnu, ou sans droit) ; une panne n'est jamais prise pour une absence.
 */
import { useQuery } from '@tanstack/react-query';
import { Link, Navigate, useParams } from '@tanstack/react-router';
import { PageHeader, QueryErrorState } from '@/components/ui';
import { isAxiosError } from 'axios';
import { api, qualifierErreur } from '@/lib/api';

export function LienApporteurPage() {
  const { uuid } = useParams({ from: '/layout/reseau/lien/$uuid' });
  const lien = useQuery<string>({
    queryKey: ['crm', 'reseau-lien', uuid],
    queryFn: async () => (await api.get<{ data: { id: string } }>(`/crm/reseau/lien/${encodeURIComponent(uuid)}`)).data.data.id,
    retry: false,
  });

  if (lien.data !== undefined) return <Navigate to="/apporteurs/$apporteurId" params={{ apporteurId: lien.data }} replace />;

  const introuvable = lien.error !== null && qualifierErreur(lien.error).nature === 'introuvable';
  // Seul le 404 de cette route dit `introuvable`. Un autre 404 (console fermée) ne dit rien de l'apporteur.
  const absent = introuvable && isAxiosError<{ erreur?: string }>(lien.error) && lien.error.response?.data?.erreur === 'introuvable';

  return (
    <div>
      <PageHeader title={absent ? 'Cet apporteur n’est pas encore dans le CRM' : 'Ouverture de la fiche de l’apporteur'} />
      {/* Région toujours présente : le lecteur d'écran annonce le changement de texte. */}
      <div role="status" className="text-sm">
        {lien.isPending ? <p>Recherche de la fiche…</p> : null}
        {absent ? <p>L’apporteur n’est pas encore dans le CRM : sa fiche peut arriver avec un prochain échange avec le site.</p> : null}
      </div>
      {absent ? <p className="mt-3 text-sm"><Link to="/apporteurs" className="underline">Voir la liste des apporteurs</Link></p> : null}
      {introuvable && !absent ? (
        <p role="alert" className="text-sm">Ce lien ne peut pas être ouvert pour le moment : cette partie du CRM est peut-être fermée. Cela ne dit pas si l’apporteur y est enregistré.</p>
      ) : null}
      {lien.error !== null && !introuvable ? (
        <QueryErrorState error={lien.error} contexte="la fiche de l’apporteur" onRetry={() => void lien.refetch()} />
      ) : null}
    </div>
  );
}
