/**
 * LOT 4 — « Ma journée » de l'Accueil (maquette validée, PR #960) : trois
 * compteurs et la liste des tâches du jour. Routes existantes seulement (`/crm/taches`, `/crm/affaires`,
 * `/envoi/compteurs`) ; aucun montant n'est lu ni affiché. Pas de bouton « Nouvelle campagne » ici : l'en-tête reste la porte unique.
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

/** `texte` : `null` = en chargement ; la valeur `'erreur'` = le serveur n'a pas pu compter (jamais un faux 0). */
function Compteur({ texte, to, testId, libelle }: { texte: string | null; to: string; testId: string; libelle: string }) {
  if (texte === null) return <Skeleton className="h-8 w-40" />;
  if (texte === 'erreur') {
    return (
      <span data-testid={testId} className="rounded-full bg-slate-100 px-4 py-1.5 text-sm font-semibold text-slate-600">
        {`${libelle} : indisponible pour le moment`}
      </span>
    );
  }
  return (
    <Link to={to} data-testid={testId} className="rounded-full bg-brand-50 px-4 py-1.5 text-sm font-semibold text-brand-700 hover:bg-brand-100">
      {texte}
    </Link>
  );
}

export function MaJournee({ envoiActif, afficherReponses = true }: { envoiActif: boolean; afficherReponses?: boolean }) {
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
      <h2 id="titre-ma-journee" className="text-lg font-bold text-slate-900">
        Ma journée
      </h2>
      <div className="flex flex-wrap gap-2">
        {envoiActif && afficherReponses && compteurs.isError ? (
          <Compteur testId="compteur-reponses" to="/envoi/reponses" libelle="Réponses à lire" texte="erreur" />
        ) : envoiActif && afficherReponses && typeof reponses === 'number' ? (
          <Compteur testId="compteur-reponses" to="/envoi/reponses" libelle="Réponses à lire" texte={pluriel(reponses, 'réponse à lire', 'réponses à lire')} />
        ) : null}
        <Compteur
          testId="compteur-taches"
          to="/taches"
          libelle="Tâches du jour"
          texte={taches.isError ? 'erreur' : taches.isPending ? null : pluriel(duJour.length, 'tâche aujourd’hui', 'tâches aujourd’hui')}
        />
        <Compteur
          testId="compteur-affaires"
          to="/affaires"
          libelle="Affaires à relancer"
          texte={affaires.isError ? 'erreur' : aRelancer === undefined ? null : pluriel(aRelancer, 'affaire à relancer', 'affaires à relancer')}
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
