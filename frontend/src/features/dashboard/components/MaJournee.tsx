/**
 * LOT 4 — « Ma journée » de l'Accueil (maquette validée, PR #960) : trois
 * compteurs et la liste des tâches à faire : les retards d'abord, puis le jour. Le nombre de tâches est celui du serveur (`compteurs`). Routes existantes seulement (`/crm/taches`, `/crm/affaires`,
 * `/envoi/compteurs`) ; aucun montant n'est lu ni affiché. Pas de bouton « Nouvelle campagne » ici : l'en-tête reste la porte unique.
 *
 * « Affaires à relancer » = affaires ouvertes dont la signature prévue est passée.
 * Réponses à lire : seulement si Envoi est actif (même compteur que le menu).
 */
import { Link } from '@tanstack/react-router';
import { Card, EmptyState, QueryErrorState, Skeleton } from '@/components/ui';
import { useAffaires } from '@/features/crm/affaires/api';
import { aRelancer, FILTRE_A_RELANCER } from '@/features/crm/affaires/calculs';
import { useTaches } from '@/features/crm/taches/api';
import { ancreTache, dateCourte, grouper, phraseTaches } from '@/features/crm/taches/groupes';
import { useCompteursEnvoi } from '@/features/socle/EtatEnvois';

/** Au-delà, l'accueil annonce combien il en reste au lieu de les dérouler toutes. */
const RETARDS_MONTRES = 5;

const pluriel = (n: number, un: string, plusieurs: string): string => `${n.toLocaleString('fr-FR')} ${n > 1 ? plusieurs : un}`;

/** `texte` : `null` = en chargement ; la valeur `'erreur'` = le serveur n'a pas pu compter (jamais un faux 0). */
function Compteur({ texte, to, recherche, testId, libelle }: { texte: string | null; to: string; recherche?: Record<string, string>; testId: string; libelle: string }) {
  if (texte === null) return <Skeleton className="h-8 w-40" />;
  if (texte === 'erreur') {
    return (
      <span data-testid={testId} className="rounded-full bg-slate-100 px-4 py-1.5 text-sm font-semibold text-slate-600">
        {`${libelle} : indisponible pour le moment`}
      </span>
    );
  }
  return (
    <Link to={to} {...(recherche ? { search: recherche as never } : {})} data-testid={testId} className="rounded-full bg-brand-50 px-4 py-1.5 text-sm font-semibold text-brand-700 hover:bg-brand-100">
      {texte}
    </Link>
  );
}

export function MaJournee({ envoiActif, afficherReponses = true }: { envoiActif: boolean; afficherReponses?: boolean }) {
  const taches = useTaches();
  const affaires = useAffaires();
  const compteurs = useCompteursEnvoi(envoiActif);

  const groupes = taches.data ? grouper(taches.data.data, taches.data.aujourdhui) : null;
  const retards = groupes?.enRetard.slice(0, RETARDS_MONTRES) ?? [];
  const duJour = groupes?.aujourdhui ?? [];
  const compte = taches.data?.compteurs;
  const autresRetards = Math.max(0, (compte?.en_retard ?? groupes?.enRetard.length ?? 0) - retards.length);
  const nRelancer = affaires.data?.data.filter((a) => aRelancer(a, affaires.data.aujourdhui)).length;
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
          texte={taches.isError ? 'erreur' : taches.isPending ? null : compte === undefined ? 'erreur' : phraseTaches(compte)}
        />
        <Compteur
          testId="compteur-affaires"
          to="/affaires"
          {...(nRelancer ? { recherche: { filtre: FILTRE_A_RELANCER } } : {})}
          libelle="Affaires à relancer"
          texte={affaires.isError ? 'erreur' : nRelancer === undefined ? null : pluriel(nRelancer, 'affaire à relancer', 'affaires à relancer')}
        />
      </div>
      <Card padding="lg">
        {taches.isPending ? (
          <Skeleton className="h-16 w-full" />
        ) : taches.isError ? (
          <QueryErrorState error={taches.error} contexte="vos tâches" onRetry={() => void taches.refetch()} />
        ) : retards.length + duJour.length === 0 ? (
          <EmptyState title="Rien de prévu aujourd’hui." description="Vos tâches du jour apparaîtront ici." />
        ) : (
          <>
            <ul aria-label="Ma journée" className="flex flex-col divide-y divide-slate-100">
              {[...retards, ...duJour].map((t, i) => (
                <li key={t.id} className="text-sm text-slate-900">
                  <Link to="/taches" hash={ancreTache(t.id)} className="flex min-h-11 flex-wrap items-center gap-x-2 gap-y-1 py-2 hover:underline md:min-h-0">
                    {i < retards.length ? (
                      <span className="shrink-0 rounded-full bg-rose-50 px-2 py-0.5 text-xs font-medium text-rose-700">En retard · {dateCourte(t.echeance)}</span>
                    ) : null}
                    <span className="min-w-0">{[t.heure, t.titre, t.contexte].filter((x) => x !== null && x !== '').join(' · ')}</span>
                  </Link>
                </li>
              ))}
            </ul>
            {autresRetards > 0 ? (
              <Link to="/taches" className="mt-2 inline-block text-sm font-semibold text-rose-700 hover:underline">
                {`Voir ${pluriel(autresRetards, 'autre tâche en retard', 'autres tâches en retard')}`}
              </Link>
            ) : null}
          </>
        )}
      </Card>
    </section>
  );
}
