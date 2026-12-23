/**
 * V2-36f — à l'arrivée depuis la console : le réseau est-il ouvert, et a-t-on reçu quelque chose ? Lectures seules, des nombres
 * seulement. Fermé, refusé ou en panne : on le dit à la place du formulaire. Rien n'est encore reçu : on le dit au-dessus.
 */
import type { ReactNode } from 'react';
import { PlugZap } from 'lucide-react';
import { Button, EmptyState, QueryErrorState, Skeleton } from '@/components/ui';
import { qualifierErreur } from '@/lib/api';
import { SEGMENT_VIDE, useCompteApporteurs, type Segment } from '@/features/audiences/apporteurs/criteres';

/** Tout apporteur dont les indicateurs sont reçus a un nombre de cooptations, même nul : ce compte dit s'il en existe. */
const AVEC_INDICATEURS: Segment = { ...SEGMENT_VIDE, criteres: { cooptations: { min: 0 } } };

function estFerme(erreur: unknown): boolean {
  const { nature, status } = qualifierErreur(erreur);
  return status === 404 || (status === 503 && nature !== 'trop_longue');
}

export function PorteReseau({ children }: { children: ReactNode }) {
  const tous = useCompteApporteurs(SEGMENT_VIDE);
  const connus = tous.data?.compte ?? 0;
  const avecIndicateurs = useCompteApporteurs(AVEC_INDICATEURS, connus > 0);

  // Une réponse déjà reçue reste valable : un rafraîchissement raté n'efface pas la saisie.
  if (tous.data === undefined) {
    if (!tous.isError) {
      return (
        <div role="status" aria-label="Chargement en cours">
          <Skeleton className="h-72 w-full" />
        </div>
      );
    }
    if (!estFerme(tous.error)) return <QueryErrorState error={tous.error} contexte="le réseau d’apporteurs" onRetry={() => { void tous.refetch(); }} />;
    return (
      <EmptyState
        icon={<PlugZap />}
        title="Le réseau d’apporteurs n’est pas encore ouvert"
        description="Le CRM ne reçoit pas encore les apporteurs du site : aucune campagne ne peut leur être préparée pour l’instant. Rien n’a été enregistré ni envoyé."
        action={<Button variant="secondary" loading={tous.isFetching} onClick={() => { void tous.refetch(); }}>Vérifier de nouveau</Button>}
      />
    );
  }

  const note =
    connus === 0
      ? 'Aucun apporteur au contrat n’est encore connu du CRM. Vous pouvez préparer le texte ; la validation attendra leur réception.'
      : avecIndicateurs.data?.compte === 0
        ? 'Aucun indicateur n’est encore reçu du site (ventes, cooptations, département) : ces critères ne retiendraient personne. Vous pouvez écrire à tous les apporteurs.'
        : null;

  return (
    <>
      {note !== null ? <p role="note" className="mb-4 rounded-lg bg-amber-50 p-3 text-sm text-amber-900 ring-1 ring-amber-200">{note}</p> : null}
      {children}
    </>
  );
}
