/**
 * V2-31 — fiche d'un apporteur, en LECTURE : identité, étape, contrat, synchronisation. Aucun onglet d'activité.
 * « Resynchroniser » (propriétaire seul) ouvre la fiche dans la console Partners (`VITE_CONSOLE_URL`) ; le CRM
 * n'appelle jamais Partners lui-même et n'écrit rien ici.
 */
import { useQuery } from '@tanstack/react-query';
import { Link, useParams } from '@tanstack/react-router';
import { Card, CardHeader, CardTitle, PageHeader, QueryErrorState, StatusPill } from '@/components/ui';
import { api } from '@/lib/api';
import { rechercheDeLaListe } from '@/hooks/useEtatListe';
import { useEstOwner } from '@/features/propositions/useEstOwner';
import { nomDe } from './nomApporteur';
import { dateEtape, etapeDe, formaterDate, libelleType, lienConsole, LIBELLE_ETAPE, TON_ETAPE, type Apporteur } from './types';

function Ligne({ libelle, valeur }: { libelle: string; valeur: string }) {
  return (
    <div className="flex justify-between gap-4 py-1 text-sm">
      <dt className="text-muted">{libelle}</dt>
      <dd className="min-w-0 break-all text-right">{valeur}</dd>
    </div>
  );
}

export function ApporteurFichePage() {
  const { apporteurId } = useParams({ from: '/layout/apporteurs/$apporteurId' });
  const owner = useEstOwner();
  const fiche = useQuery<Apporteur>({
    queryKey: ['crm', 'reseau-apporteurs', apporteurId],
    queryFn: async () => (await api.get<{ data: Apporteur }>(`/crm/reseau-apporteurs/${encodeURIComponent(apporteurId)}`)).data.data,
    retry: false,
  });

  if (fiche.error !== null && fiche.data === undefined) {
    return <QueryErrorState error={fiche.error} contexte="la fiche de l'apporteur" onRetry={() => void fiche.refetch()} />;
  }
  const a = fiche.data;
  if (a === undefined) return <PageHeader title="Apporteur" />;

  const nom = nomDe(a);
  const etape = etapeDe(a);
  const lien = owner ? lienConsole(import.meta.env.VITE_CONSOLE_URL, a.reference_externe) : null;

  return (
    <div>
      <PageHeader title={nom ?? <span className="break-all">Apporteur {a.reference_externe}</span>} badge={<StatusPill tone={TON_ETAPE[etape]}>{LIBELLE_ETAPE[etape]}</StatusPill>} subtitle={libelleType(a.type)} />
      <p className="mb-3 text-sm"><Link to="/apporteurs" search={rechercheDeLaListe('/apporteurs')}>← Tous les apporteurs</Link></p>
      <div className="grid gap-3 md:grid-cols-3">
        <Card>
          <CardHeader><CardTitle>Identité</CardTitle></CardHeader>
          <dl>
            {nom === null ? null : <Ligne libelle="Nom" valeur={nom} />}
            <Ligne libelle="Référence" valeur={a.reference_externe} />
            <Ligne libelle="Type" valeur={libelleType(a.type)} />
          </dl>
          {a.nom_efface === true ? <p className="mt-2 text-sm text-slate-600 dark:text-slate-400">Nom effacé à la demande de la personne.</p> : null}
        </Card>
        <Card>
          <CardHeader><CardTitle>Contrat</CardTitle></CardHeader>
          <dl>
            <Ligne libelle="Étape" valeur={LIBELLE_ETAPE[etape]} />
            <Ligne libelle="Depuis le" valeur={formaterDate(dateEtape(a))} />
            <Ligne libelle="Signé le" valeur={formaterDate(a.contrat_signe_le)} />
            <Ligne libelle="Fin du contrat" valeur={formaterDate(a.contrat_fin_le)} />
          </dl>
        </Card>
        <Card>
          <CardHeader><CardTitle>Synchronisation</CardTitle></CardHeader>
          <dl>
            <Ligne libelle="Envoyé par le site le" valeur={formaterDate(a.emis_le, true)} />
            <Ligne libelle="Reçu le" valeur={formaterDate(a.derniere_synchro_le, true)} />
          </dl>
          {lien !== null ? (
            <a href={lien} target="_blank" rel="noopener noreferrer" className="mt-2 inline-block text-sm underline">
              Resynchroniser
            </a>
          ) : null}
        </Card>
      </div>
    </div>
  );
}
