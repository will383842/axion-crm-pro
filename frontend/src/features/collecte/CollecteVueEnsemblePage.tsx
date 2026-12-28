/**
 * V1-32 — Collecte, « Vue d'ensemble » : une carte par système du registre.
 * États : chargé / exécuteur pas installé / aucun passage enregistré / déjà lancé / anomalie, et panne de l'API
 * (`QueryErrorState` : une panne ne se lit JAMAIS « aucun système »).
 */
import { Link } from '@tanstack/react-router';
import { Card, EmptyState, PageHeader, QueryErrorState, Skeleton, StatusPill, type StatusTone } from '@/components/ui';
import { CollectesGithub } from '@/features/collecte-github/CollectesGithub';
import { dernierPassageConnu, etatDeCarte, formaterDate, LIBELLE_ETAT_CARTE, type EtatCarte, type SystemeCollecte } from './types';
import { useSystemesCollecte } from './useCollecte';

const TON: Record<EtatCarte, StatusTone> = { charge: 'success', pas_installe: 'neutral', sans_passage: 'neutral', deja_lance: 'info', anomalie: 'danger', arrete: 'warning', ferme: 'warning' };

export function CarteSysteme({ systeme }: { systeme: SystemeCollecte }) {
  const etat = etatDeCarte(systeme);
  return (
    <Card data-testid={`carte-systeme-${systeme.cle}`} data-etat={etat}>
      <div className="flex items-start justify-between gap-2 p-4">
        <Link to="/collecte/systemes/$cle" params={{ cle: systeme.cle }} className="font-semibold text-slate-900 hover:underline dark:text-slate-100">
          {systeme.libelle}
        </Link>
        <StatusPill tone={TON[etat]}>{LIBELLE_ETAT_CARTE[etat]}</StatusPill>
      </div>
      <dl className="grid grid-cols-2 gap-x-3 gap-y-1 px-4 pb-4 text-sm text-slate-600 dark:text-slate-300">
        <dt>Dernier passage</dt>
        <dd>{dernierPassageConnu(systeme)}</dd>
        <dt>Prochain passage</dt>
        <dd>{systeme.prochain_passage ? formaterDate(systeme.prochain_passage) : 'Non planifié'}</dd>
      </dl>
      {systeme.ferme_par_drapeau ? (
        <p className="px-4 pb-4 text-sm md:text-xs text-amber-700 dark:text-amber-300">Éteint par un réglage du serveur : rien ne part tant qu’il n’est pas allumé.</p>
      ) : null}
    </Card>
  );
}

export function CollecteVueEnsemblePage() {
  const requete = useSystemesCollecte();
  const echec = requete.error !== null && requete.data === undefined;
  const systemes = requete.data?.data ?? [];

  return (
    <div data-testid="collecte-vue-ensemble">
      <PageHeader title="Vue d’ensemble" subtitle="Tous les systèmes de collecte : état, dernier et prochain passage." />
      {echec ? (
        <QueryErrorState error={requete.error} contexte="les systèmes de collecte" onRetry={() => void requete.refetch()} />
      ) : requete.isLoading ? (
        <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-3" aria-busy="true">
          {[0, 1, 2].map((i) => (
            <Skeleton key={i} className="h-32" />
          ))}
        </div>
      ) : systemes.length === 0 ? (
        <EmptyState title="Le serveur n’a décrit aucun système" description="Ce n’est pas normal : le registre n’est jamais vide. Réessayez plus tard." />
      ) : (
        <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
          {systemes.map((s) => (
            <CarteSysteme key={s.cle} systeme={s} />
          ))}
        </div>
      )}
      <CollectesGithub />
    </div>
  );
}
