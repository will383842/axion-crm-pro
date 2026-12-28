/**
 * V1-33 — fiche source d'un système de collecte : état, dernier et prochain passage, journal.
 * Seules les collectes de la liste blanche du serveur se lancent (V3-12) ; sinon « Lancer » reste INACTIF, motif écrit.
 */
import { Link, useParams } from '@tanstack/react-router';
import { Button, Card, EmptyState, PageHeader, QueryErrorState, Skeleton, StatusPill } from '@/components/ui';
import { LancerCollecte } from './LancerCollecte';
import { libelleEtat, phraseMotif } from './motifs';
import { dernierPassageConnu, estArrete, etatDeCarte, formaterDate, LIBELLE_ETAT_CARTE, LIBELLE_ISSUE } from './types';
import { usePassagesDuSysteme, useSystemesCollecte } from './useCollecte';

export const MOTIF_LANCEMENT_FERME =
  'Le lancement depuis l’écran n’est pas encore sûr : il s’ouvrira quand les plafonds et le mode essai seront en place.';

export function CollecteSystemePage() {
  const { cle = '' } = useParams({ strict: false });
  const systemes = useSystemesCollecte();
  const passages = usePassagesDuSysteme(cle);
  const systeme = systemes.data?.data.find((s) => s.cle === cle);
  const echecSysteme = systemes.error !== null && systemes.data === undefined;
  const echecJournal = passages.error !== null && passages.data === undefined;
  const lancements = passages.data?.lancements ?? [];

  // Clé inconnue : rien d'autre à dire, ni bouton, ni journal (qui répondrait 404).
  if (systemes.data !== undefined && systeme === undefined && passages.data === undefined) {
    return (
      <div data-testid="collecte-systeme">
        <PageHeader title="Système de collecte" subtitle={<Link to="/collecte" className="underline">Retour à la vue d’ensemble</Link>} />
        <EmptyState title="Système inconnu" description="Cette clé ne figure pas au registre de collecte." />
      </div>
    );
  }

  return (
    <div data-testid="collecte-systeme">
      <PageHeader
        title={systeme?.libelle ?? 'Système de collecte'}
        subtitle={<Link to="/collecte" className="underline">Retour à la vue d’ensemble</Link>}
        actions={
          lancements.length > 0 ? null : <div className="flex flex-col items-end gap-1">
            <Button variant="secondary" size="sm" disabled aria-describedby="motif-lancer" data-testid="bouton-lancer">
              Lancer
            </Button>
            <span id="motif-lancer" className="max-w-xs text-right text-xs text-slate-500">{MOTIF_LANCEMENT_FERME}</span>
          </div>
        }
      />
      {echecSysteme ? (
        <QueryErrorState error={systemes.error} contexte="ce système de collecte" onRetry={() => void systemes.refetch()} />
      ) : systemes.isLoading ? (
        <Skeleton className="h-32" />
      ) : systeme === undefined ? null : (
        <Card className="mb-6 p-4">
          <dl className="grid grid-cols-2 gap-x-3 gap-y-2 text-sm md:grid-cols-4">
            <dt>État</dt>
            <dd><StatusPill tone={systeme.anomalie ? 'danger' : 'neutral'}>{LIBELLE_ETAT_CARTE[etatDeCarte(systeme)]}</StatusPill></dd>
            <dt>Programme de collecte</dt>
            <dd>{estArrete(systeme) ? 'Arrêté' : systeme.etat === 'en_marche' ? 'En marche' : 'Au repos entre deux passages'}{systeme.version ? ` (version ${systeme.version})` : ''}</dd>
            <dt>Dernier passage</dt>
            <dd>{dernierPassageConnu(systeme)}</dd>
            <dt>Prochain passage</dt>
            <dd>{systeme.prochain_passage ? formaterDate(systeme.prochain_passage) : 'Non planifié'}</dd>
          </dl>
          {systeme.ferme_par_drapeau ? <p className="mt-3 text-sm md:text-xs text-amber-700">Éteint par un réglage du serveur.</p> : null}
        </Card>
      )}

      {lancements.length > 0 ? (
        <LancerCollecte cle={cle} lancements={lancements} enCours={passages.data?.en_cours ?? false} passages={passages.data?.data ?? []} />
      ) : null}

      <h2 className="mb-2 text-lg font-semibold">Journal des passages</h2>
      {echecJournal ? (
        <QueryErrorState error={passages.error} contexte="le journal des passages" onRetry={() => void passages.refetch()} />
      ) : passages.isLoading ? (
        <Skeleton className="h-24" />
      ) : (passages.data?.data ?? []).length === 0 ? (
        <EmptyState title="Aucun passage enregistré" description="Le journal des passages ne contient rien pour ce système dans cet espace. Un import plus ancien que ce journal peut ne pas y figurer." />
      ) : (
        <ul className="divide-y rounded-xl border bg-white dark:bg-slate-900" data-testid="journal-passages">
          {(passages.data?.data ?? []).map((p) => (
            <li key={p.id} className="flex flex-wrap items-center justify-between gap-2 px-4 py-2 text-sm">
              <span>{formaterDate(p.debut_le)}</span>
              <span>{p.mode === 'essai' ? 'Essai' : 'Réel'}</span>
              <StatusPill tone={p.issue === 'reussi' ? 'success' : p.issue === 'en_cours' ? 'running' : p.issue === 'echec' ? 'danger' : 'warning'}>{libelleEtat(LIBELLE_ISSUE, p.issue, p.motif_arret)}</StatusPill>
              {phraseMotif(p.motif_arret, p.issue) ? <span className="text-xs text-slate-500">{phraseMotif(p.motif_arret, p.issue)}</span> : null}
            </li>
          ))}
        </ul>
      )}
    </div>
  );
}
