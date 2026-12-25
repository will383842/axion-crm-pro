/**
 * DM2-REP — réponses reçues d'une adresse inconnue : rattacher à une fiche
 * existante, ou créer une nouvelle personne (avec sa provenance). Rien n'est supprimé.
 */
import { useState } from 'react';
import { CheckCircle2, Link2 } from 'lucide-react';
import { EmptyState, PageHeader, QueryErrorState, RelecturePerdue, Skeleton } from '@/components/ui';
import { reponsePerdue } from '@/lib/api';
import { NOM_DU_PRODUIT, useProduitCourant } from '@/features/socle/produit/useProduitCourant';
import { OngletsReponses } from './OngletsReponses';
import { CarteARattacher } from './composants/CarteARattacher';
import { PagePrecedente, PagesReponses } from './composants/PagesReponses';
import { useListeReponses } from './composants/requetes';

export function ReponsesARattacherPage() {
  const produit = useProduitCourant();
  const { liste, haut, pagination } = useListeReponses('a_rattacher');
  const [fait, setFait] = useState<string | null>(null);
  /** Les réponses dont le rattachement est resté sans réponse du serveur : parties de la liste relue, c'est fait. */
  const [perdues, setPerdues] = useState<ReadonlyArray<{ id: string; de: string }>>([]);
  /** La réponse dont la fenêtre « nouvelle fiche » est ouverte. */
  const [enFiche, setEnFiche] = useState<string | null>(null);
  const reponses = liste.data?.data ?? [];
  /** La saisie de cette fenêtre vit dans sa carte : une relecture en erreur ne doit pas la démonter. */
  const fenetreOuverte = reponses.some((r) => String(r.id) === enFiche);
  const enErreur = liste.isError && (liste.data === undefined || (!fenetreOuverte && !reponsePerdue(liste.error)));
  const parties = liste.data === undefined ? [] : perdues.filter(({ id }) => !reponses.some((r) => String(r.id) === id));
  const plusieurs = parties.length > 1;
  // Une seule en cause : « cette réponse » suffit. Sinon chacune est nommée.
  const noms = perdues.length > 1 ? ` (${parties.map(({ de }) => de).join(', ')})` : '';
  const fenetrePartie = enFiche !== null && !perdues.some(({ id }) => id === enFiche) && liste.data !== undefined && !reponses.some((r) => String(r.id) === enFiche);
  // Plusieurs pages : elle a pu glisser sur une autre, rien ne prouve qu'elle est rattachée.
  const confirmees = parties.length === 0 || pagination.pages > 1 ? null : `C’est confirmé : ${plusieurs ? 'ces réponses ne sont' : 'cette réponse n’est'} plus à rattacher${noms}.`;
  const messages = [fait, confirmees].filter((m) => m !== null);
  /** Rattachée : elle n'est plus en cause, ni celles déjà confirmées à l'écran. Une autre, encore sans réponse, reste suivie. */
  const terminee = (id: string) => {
    setPerdues((p) => p.filter((x) => x.id !== id && !parties.includes(x)));
    setEnFiche((e) => (e === id ? null : e));
  };
  const allerPage = (page: number) => { setPerdues([]); setFait(null); setEnFiche(null); pagination.allerPage(page); };

  return (
    <div ref={haut} tabIndex={-1} className="outline-none">
      <PageHeader
        title="Réponses à rattacher"
        surTitre={NOM_DU_PRODUIT[produit]}
        subtitle={liste.isSuccess && pagination.total > 0 ? `${pagination.total} ${pagination.total > 1 ? 'adresses inconnues' : 'adresse inconnue'}. Choisissez la bonne fiche.` : 'Les réponses venues d’une adresse inconnue.'}
      />
      <OngletsReponses />
      <div className="mt-4 space-y-4">
        {messages.length > 0 ? (
          <div role="status" aria-label="Rattachement terminé" className="flex items-start gap-3 rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-900">
            <CheckCircle2 className="mt-0.5 h-4 w-4 shrink-0" aria-hidden />
            <div className="space-y-1">{messages.map((m) => <p key={m}>{m}</p>)}</div>
          </div>
        ) : null}
        {parties.length > 0 && confirmees === null ? <p role="status" className="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">{plusieurs ? `Ces réponses ne sont plus sur cette page${noms}, mais nous ne savons pas si elles sont rattachées. Cherchez-les dans les autres pages ; si elles y sont, recommencez.` : `Cette réponse n’est plus sur cette page${noms}, mais nous ne savons pas si elle est rattachée. Cherchez-la dans les autres pages ; si elle y est, recommencez.`}</p> : null}
        {fenetrePartie ? <p role="status" className="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">La réponse choisie n’est plus sur cette page : la fenêtre s’est fermée. Cherchez-la dans « À traiter » ou dans les autres pages avant de recommencer.</p> : null}
        {liste.isError && !enErreur ? <RelecturePerdue onRetry={() => void liste.refetch()} /> : null}
        {liste.isPending ? (
          <div role="status" aria-label="Chargement en cours"><Skeleton className="h-64 w-full" /></div>
        ) : enErreur ? (
          <QueryErrorState error={liste.error} contexte="les réponses à rattacher" onRetry={() => void liste.refetch()} />
        ) : reponses.length === 0 ? (
          <EmptyState icon={<Link2 />} title="Rien à rattacher" description="Toutes les réponses ont une fiche." />
        ) : (
          reponses.map((r) => <CarteARattacher key={String(r.id)} reponse={r} onTerminee={(m) => { terminee(String(r.id)); setFait(m); }} onPerdue={() => { setFait(null); setPerdues((p) => [...p.filter(({ id }) => id !== String(r.id)), { id: String(r.id), de: r.de }]); }} onFenetre={(ouverte) => { setEnFiche(ouverte ? String(r.id) : null); }} />)
        )}
        {liste.isError ? <PagePrecedente {...pagination} allerPage={allerPage} /> : <PagesReponses {...pagination} allerPage={allerPage} />}
      </div>
    </div>
  );
}
