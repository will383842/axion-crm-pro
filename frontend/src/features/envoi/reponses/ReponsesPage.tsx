/**
 * DM2-REP — la boîte des réponses d'Envoi.
 *
 * Les réponses vivent ICI ; le CRM n'en reçoit qu'un résumé (affiché comme
 * confirmation). Un STOP met la personne à l'écart des envois : les données
 * sont gardées, rien n'est supprimé.
 *
 * Raccourcis : J (suivante), K (précédente), 1 (pas intéressé), 2 (plus tard),
 * 3 (absent), S (STOP). Ils ne jouent pas pendant la saisie d'un texte.
 */
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { Link, useSearch } from '@tanstack/react-router';
import { useQuery } from '@tanstack/react-query';
import { Inbox } from 'lucide-react';
import { EmptyState, KpiCard, PageHeader, QueryErrorState, Skeleton } from '@/components/ui';
import { NOM_DU_PRODUIT, useProduitCourant } from '@/features/socle/produit/useProduitCourant';
import { OngletsReponses } from './OngletsReponses';
import { ConfirmationCrm, type ConfirmationGeste } from './composants/ConfirmationCrm';
import { DetailReponse } from './composants/DetailReponse';
import { FiltreClasses } from './composants/FiltreClasses';
import { ListeReponses } from './composants/ListeReponses';
import { useClasser, type ListeReponses as DonneesListe } from './composants/requetes';
import { api } from '@/lib/api';
import type { Classement } from './composants/libelles';
import { CLASSEMENTS_AVEC_TACHE, nomComplet } from './composants/libelles';

const TOUCHES_CLASSEMENT: Record<string, Classement> = { '1': 'refus', '2': 'pas_maintenant', '3': 'absence', '4': 'interesse', '5': 'question' };

function estSaisie(cible: EventTarget | null): boolean {
  if (!(cible instanceof HTMLElement)) return false;
  return cible.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(cible.tagName);
}

/** Lot 3 F11 : `contact_id` de l'adresse (entier > 0), sinon aucun filtre. */
function lireContact(valeur: unknown): number | null {
  const n = typeof valeur === 'string' && /^[1-9][0-9]{0,14}$/.test(valeur) ? Number(valeur) : valeur;
  return typeof n === 'number' && Number.isSafeInteger(n) && n > 0 ? n : null;
}

/**
 * La file « à traiter », éventuellement restreinte à un contact. Même clé de cache que `useListeReponses` (préfixe
 * `envoi/reponses/liste`) : les gestes qui la rafraîchissent la rafraîchissent aussi. Sans contact, la requête est celle d'avant.
 */
function useListeDuContact(classement: Classement | '', contactId: number | null) {
  return useQuery({
    queryKey: ['envoi', 'reponses', 'liste', 'a_traiter', '', classement, contactId],
    queryFn: async () => {
      const { data } = await api.get<DonneesListe>('/envoi/reponses', {
        params: { file: 'a_traiter', par_page: 100, ...(classement !== '' ? { classement } : {}), ...(contactId !== null ? { contact_id: contactId } : {}) },
      });
      return data;
    },
  });
}

export function ReponsesPage() {
  const produit = useProduitCourant();
  const recherche: Record<string, unknown> = useSearch({ strict: false });
  const contactId = lireContact(recherche['contact_id']);
  const [classe, setClasse] = useState<Classement | ''>('');
  const liste = useListeDuContact(classe, contactId);
  const classer = useClasser();
  const [choix, setChoix] = useState<string | null>(null);
  const [stopOuvert, setStopOuvert] = useState(false);
  const [confirmation, setConfirmation] = useState<ConfirmationGeste | null>(null);
  const dernierRang = useRef(0);
  const detailRef = useRef<HTMLDivElement>(null);

  const reponses = useMemo(() => liste.data?.data ?? [], [liste.data]);
  const rangChoisi = reponses.findIndex((r) => String(r.id) === choix);
  // Si la réponse choisie a disparu (traitée), on reste au même rang : la suivante prend sa place.
  const rang = rangChoisi >= 0 ? rangChoisi : Math.min(dernierRang.current, Math.max(0, reponses.length - 1));
  const courante = reponses[rang];
  const selection = courante ? String(courante.id) : null;

  useEffect(() => {
    if (rangChoisi >= 0) dernierRang.current = rangChoisi;
  }, [rangChoisi]);

  const choisir = useCallback((id: string) => {
    setChoix(id);
    setStopOuvert(false);
    if (window.matchMedia('(max-width: 1023px)').matches) detailRef.current?.scrollIntoView?.({ block: 'start' });
  }, []);

  useEffect(() => {
    function auClavier(e: KeyboardEvent) {
      if (e.ctrlKey || e.metaKey || e.altKey || estSaisie(e.target) || stopOuvert) return;
      const touche = e.key.toLowerCase();
      if (touche === 'j' || touche === 'k') {
        const suivant = reponses[rang + (touche === 'j' ? 1 : -1)];
        if (suivant) setChoix(String(suivant.id));
      } else if (selection && courante && touche in TOUCHES_CLASSEMENT) {
        classer.mutate(
          { id: selection, classement: TOUCHES_CLASSEMENT[touche]!, ...(CLASSEMENTS_AVEC_TACHE.includes(TOUCHES_CLASSEMENT[touche]!) ? { creer_tache: true } : {}) },
          { onSuccess: (r) => r.resume_crm && setConfirmation({ nom: nomComplet(courante), resume: r.resume_crm }) },
        );
      } else if (touche === 's' && selection) {
        setStopOuvert(true);
      } else {
        return;
      }
      e.preventDefault();
    }
    window.addEventListener('keydown', auClavier);
    return () => window.removeEventListener('keydown', auClavier);
  }, [reponses, rang, selection, courante, stopOuvert, classer]);

  const parFile = liste.data?.par_file;
  const interessees = reponses.filter((r) => r.classement === 'interesse' || r.suggestion.classement === 'interesse').length;
  const total = parFile?.a_traiter ?? reponses.length;

  return (
    <div>
      <PageHeader
        title="Réponses"
        surTitre={NOM_DU_PRODUIT[produit]}
        subtitle={liste.isSuccess ? (total === 0 ? 'Rien à traiter pour le moment.' : `${total} ${total > 1 ? 'réponses' : 'réponse'} à traiter. Répondez sans quitter l’outil.`) : 'Répondez sans quitter l’outil.'}
      />
      <OngletsReponses />
      {contactId !== null ? (
        <p role="status" className="mt-3 flex flex-wrap items-center gap-x-3 gap-y-1 rounded-xl bg-sky-50 px-3 py-2 text-sm text-sky-900">
          <span>Affichage filtré sur un contact.</span>
          <Link to="/envoi/reponses" search={{}} className="font-medium underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-produit">
            Tout voir
          </Link>
        </p>
      ) : null}

      {liste.isPending ? (
        <div role="status" aria-label="Chargement en cours" className="mt-4 space-y-3">
          <Skeleton className="h-24 w-full" />
          <Skeleton className="h-72 w-full" />
        </div>
      ) : liste.isError ? (
        <div className="mt-4">
          <QueryErrorState error={liste.error} contexte="les réponses" onRetry={() => void liste.refetch()} />
        </div>
      ) : (
        <>
          <div className="mt-4 grid grid-cols-1 gap-3 sm:grid-cols-3">
            <KpiCard label="Intéressées" value={interessees} sublabel="à rappeler" tone="emerald" />
            <KpiCard label="À traiter" value={total} sublabel="réponses en attente" tone="sky" />
            <Link to="/envoi/reponses/a-rattacher" className="block rounded-2xl focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-produit">
              <KpiCard label="À rattacher" value={parFile?.a_rattacher ?? 0} sublabel="adresse inconnue" tone="violet" />
            </Link>
          </div>

          <FiltreClasses parClassement={liste.data?.par_classement} choisie={classe} onChoisir={setClasse} />

          <div className="mt-4">
            {confirmation ? <ConfirmationCrm confirmation={confirmation} /> : null}
            {reponses.length === 0 ? (
              <EmptyState icon={<Inbox />} title="Aucune réponse à traiter" description="Tout est traité. Les nouvelles réponses apparaîtront ici." />
            ) : (
              <div className="grid grid-cols-1 gap-4 lg:grid-cols-[22rem_minmax(0,1fr)]">
                <ListeReponses reponses={reponses} selection={selection} onChoisir={choisir} />
                <div ref={detailRef} className="min-w-0 scroll-mt-4">
                  {selection ? (
                    <DetailReponse
                      key={selection}
                      id={selection}
                      stopOuvert={stopOuvert}
                      onStopOuvert={setStopOuvert}
                      onGeste={(nom, resume) => setConfirmation({ nom, resume })}
                    />
                  ) : null}
                </div>
              </div>
            )}
          </div>
        </>
      )}
    </div>
  );
}
