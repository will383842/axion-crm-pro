/**
 * LOT 4 — « Ma journée » de l'Accueil (maquette validée, PR #960) : le bouton « Nouvelle campagne », trois
 * compteurs et la liste des tâches du jour. Routes existantes seulement (`/crm/taches`, `/crm/affaires`,
 * `/envoi/compteurs`) ; aucun montant n'est lu ni affiché.
 *
 * « Affaires à relancer » = affaires ouvertes dont la signature prévue est passée.
 * Réponses à lire : seulement si Envoi est actif (même compteur que le menu).
 */
import { Link } from '@tanstack/react-router';
import { Card, EmptyState, QueryErrorState, Skeleton } from '@/components/ui';
import { useAffaires } from '@/features/crm/affaires/api';
import { estOuverte } from '@/features/crm/affaires/etapes';
import { useTaches } from '@/features/crm/taches/api';
import { useCompteursEnvoi } from '@/features/socle/EtatEnvois';

const pluriel = (n: number, un: string, plusieurs: string): string => `${n.toLocaleString('fr-FR')} ${n > 1 ? plusieurs : un}`;

function Compteur({ texte, to, testId }: { texte: string | null; to: string; testId: string }) {
  if (texte === null) return <Skeleton className="h-8 w-40" />;
  return (
    <Link to={to} data-testid={testId} className="rounded-full bg-brand-50 px-4 py-1.5 text-sm font-semibold text-brand-700 hover:bg-brand-100">
      {texte}
    </Link>
  );
}

export function MaJournee({ envoiActif }: { envoiActif: boolean }) {
  const taches = useTaches();
  const affaires = useAffaires();
  const compteurs = useCompteursEnvoi(envoiActif);

  const aujourdhui = taches.data?.aujourdhui;
  const duJour = (taches.data?.data ?? [])
    .filter((t) => !t.faite && t.echeance === aujourdhui)
    .sort((a, b) => (a.heure ?? '99:99').localeCompare(b.heure ?? '99:99'));
  const aRelancer = affaires.data?.data.filter((a) => estOuverte(a.etape) && a.signature_prevue !== null && a.signature_prevue < affaires.data.aujourdhui).length;
  const reponses = compteurs.data?.reponses_a_traiter;

  return (
    <section aria-labelledby="titre-ma-journee" className="flex flex-col gap-3.5">
      <div className="flex flex-wrap items-center gap-3">
        <h2 id="titre-ma-journee" className="mr-auto text-lg font-bold text-slate-900">
          Ma journée
        </h2>
        {envoiActif ? (
          <Link
            to="/envoi/campagnes/nouvelle"
            className="inline-flex h-11 items-center rounded-xl bg-brand-600 px-5 text-sm font-semibold text-white hover:bg-brand-700 md:h-9"
          >
            Nouvelle campagne
          </Link>
        ) : null}
      </div>
      <div className="flex flex-wrap gap-2">
        {envoiActif && typeof reponses === 'number' ? (
          <Compteur testId="compteur-reponses" to="/envoi/reponses" texte={pluriel(reponses, 'réponse à lire', 'réponses à lire')} />
        ) : null}
        <Compteur testId="compteur-taches" to="/taches" texte={taches.isPending ? null : pluriel(duJour.length, 'tâche aujourd’hui', 'tâches aujourd’hui')} />
        <Compteur
          testId="compteur-affaires"
          to="/affaires"
          texte={aRelancer === undefined ? null : pluriel(aRelancer, 'affaire à relancer', 'affaires à relancer')}
        />
      </div>
      <Card padding="lg">
        {taches.isPending ? (
          <Skeleton className="h-16 w-full" />
        ) : taches.isError ? (
          <QueryErrorState error={taches.error} contexte="vos tâches" onRetry={() => void taches.refetch()} />
        ) : duJour.length === 0 ? (
          <EmptyState title="Rien de prévu aujourd’hui." description="Vos tâches du jour apparaîtront ici." />
        ) : (
          <ul aria-label="Ma journée" className="flex flex-col divide-y divide-slate-100">
            {duJour.map((t) => (
              <li key={t.id} className="py-2 text-sm text-slate-900">
                {[t.heure, t.titre, t.contexte].filter((x) => x !== null && x !== '').join(' · ')}
              </li>
            ))}
          </ul>
        )}
      </Card>
    </section>
  );
}
