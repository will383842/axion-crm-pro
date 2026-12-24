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
import { useCallback, useEffect, useId, useLayoutEffect, useMemo, useRef, useState } from 'react';
import { Link, useSearch } from '@tanstack/react-router';
import { useQueryClient } from '@tanstack/react-query';
import { Inbox } from 'lucide-react';
import { Button, EmptyState, KpiCard, PageHeader, QueryErrorState, RelecturePerdue, Skeleton, useEcranQuitte } from '@/components/ui';
import { GESTE_PERDU, reponsePerdue } from '@/lib/api';
import { NOM_DU_PRODUIT, useProduitCourant } from '@/features/socle/produit/useProduitCourant';
import { OngletsReponses } from './OngletsReponses';
import { ConfirmationCrm, type ConfirmationGeste } from './composants/ConfirmationCrm';
import { useReponsesAvecTexte, useSaisiesGardees } from './composants/brouillons';
import { DetailReponse, type EchecNomme } from './composants/DetailReponse';
import { FiltreClasses } from './composants/FiltreClasses';
import { ListeReponses } from './composants/ListeReponses';
import { PagePrecedente, PagesReponses } from './composants/PagesReponses';
import { classementHorsLigne, ficheMasquee, oublierTexte, useClasseesIci, useClasser, useDetailReponse, useEnvois, useListeReponses, useNotifierNomme, type ReponseResume } from './composants/requetes';
import type { Classement } from './composants/libelles';
import { CLASSEMENTS_AVEC_TACHE, CLASSEMENT_HORS_LIGNE, ECHEC_CLASSEMENT, FICHE_ABSENTE, PERDU_CLASSEMENT, REPONSE_PARTIE, STOP_SANS_LISTE, nomComplet } from './composants/libelles';

const TOUCHES_CLASSEMENT: Record<string, Classement> = { '1': 'refus', '2': 'pas_maintenant', '3': 'absence', '4': 'interesse', '5': 'question' };

const ALERTE = 'mt-3 rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800';

function estSaisie(cible: EventTarget | null): boolean {
  if (!(cible instanceof HTMLElement)) return false;
  return cible.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(cible.tagName);
}

/** Un geste échoué. L'envoi se dit « Envoi à … » ; le classement et le STOP, par le nom seul. */
interface Echec extends EchecNomme { id: string; geste: 'classer' | 'repondre' | 'stop' }
const phrase = (e: Omit<Echec, 'id'>) => `${e.geste === 'repondre' ? 'Envoi à ' : ''}${e.nom} : ${e.texte}`;

/** Un texte écrit pour une réponse qui n'est plus dans la liste : sans ce rappel, il ne se retrouverait plus. */
function TexteGarde({ reponse, onRouvrir, onEffacer }: { reponse: ReponseResume; onRouvrir: () => void; onEffacer: () => void }) {
  const nom = nomComplet(reponse);
  // En cours d'envoi : rien à rappeler, son échec se dira.
  if (useEnvois(String(reponse.id)).at(-1)?.statut === 'pending') return null;
  return (
    <div className="mt-3 flex flex-wrap items-center gap-2 rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">
      <p role="status" className="min-w-0 flex-1 basis-60 break-words">Un texte écrit pour {nom} est gardé, mais cette réponse n’est pas dans la liste affichée. Rouvrez-la pour relire ou envoyer votre texte.</p>
      <Button variant="secondary" className="max-md:h-11" aria-label={`Rouvrir la réponse de ${nom}`} onClick={onRouvrir}>Rouvrir la réponse</Button>
      <Button variant="secondary" className="max-md:h-11" aria-label={`Effacer le texte pour ${nom}`} onClick={onEffacer}>Effacer le texte</Button>
    </div>
  );
}

/** Lot 3 F11 : `contact_id` de l'adresse (entier > 0), sinon aucun filtre. */
function lireContact(valeur: unknown): number | null {
  const n = typeof valeur === 'string' && /^[1-9][0-9]{0,14}$/.test(valeur) ? Number(valeur) : valeur;
  return typeof n === 'number' && Number.isSafeInteger(n) && n > 0 ? n : null;
}

export function ReponsesPage() {
  const produit = useProduitCourant();
  const recherche: Record<string, unknown> = useSearch({ strict: false });
  const contactId = lireContact(recherche['contact_id']);
  const [classe, setClasse] = useState<Classement | ''>('');
  const classer = useClasser();
  const classees = useClasseesIci();
  const filtre = `${classe}|${String(contactId)}`;
  /** La réponse affichée, par son identifiant : la liste relue peut se décaler, jamais la fiche. */
  const [choix, setChoix] = useState<{ id: string; filtre: string; /** Rouverte pour son texte, hors de la liste : elle y reste. */ rouverte?: boolean } | null>(null);
  /** La réponse visée par la fenêtre du STOP : elle reste affichée jusqu'à la fermeture, même si la liste relue change ou ne la contient plus. */
  const [stopPour, setStopPour] = useState<string | null>(null);
  const stopOuvert = stopPour !== null;
  const { liste, haut, pagination } = useListeReponses('a_traiter', '', classe, contactId, stopOuvert);
  const [confirmation, setConfirmation] = useState<ConfirmationGeste | null>(null);
  /** Les gestes échoués que la fiche affichée ne dit pas (clavier, ou fiche quittée) : un par réponse et par geste, jusqu'au nouvel essai. */
  const [echecs, setEchecs] = useState<readonly Echec[]>([]);
  /** Une touche sans effet, et pourquoi. `pour` : la réponse visée ; `null` quand aucune n'était affichée. */
  const [avis, setAvis] = useState<{ texte: string; pour: string | null } | null>(null);
  const idEchecs = useId();
  const quittee = useEcranQuitte();
  const notifier = useNotifierNomme();
  const direEchec = useCallback((id: string, geste: Echec['geste'], echec: EchecNomme | null) => {
    if (echec !== null && quittee()) { notifier('error', phrase({ geste, ...echec })); return; }
    setEchecs((avant) => [...avant.filter((e) => e.id !== id || e.geste !== geste), ...(echec === null ? [] : [{ id, geste, ...echec }])]);
  }, [quittee, notifier]);
  const client = useQueryClient();
  const avecTexte = useReponsesAvecTexte();
  // Le texte a été oublié (STOP, autre compte) : l'échec de son envoi, qui le dit gardé, s'en va avec lui.
  const saisies = useSaisiesGardees();
  if (echecs.some((e) => e.geste === 'repondre' && !saisies.includes(e.id))) setEchecs(echecs.filter((e) => e.geste !== 'repondre' || saisies.includes(e.id)));
  const dernierRang = useRef(0);
  const detailRef = useRef<HTMLDivElement>(null);

  const reponses = useMemo(() => liste.data?.data ?? [], [liste.data]);
  const rangChoisi = reponses.findIndex((r) => String(r.id) === choix?.id);
  const absente = liste.data !== undefined && choix !== null && rangChoisi < 0;
  // Rien de choisi, filtre changé, ou réponse classée ici : au même rang, la suivante prend sa place. Sinon la réponse affichée le reste.
  if (liste.data !== undefined && !stopOuvert) {
    if (choix === null || (absente && (choix.filtre !== filtre || (classees.includes(choix.id) && choix.rouverte !== true)))) {
      const suivante = reponses[Math.min(dernierRang.current, reponses.length - 1)];
      if (suivante || choix) setChoix(suivante ? { id: String(suivante.id), filtre } : null);
    } else if (choix.filtre !== filtre) setChoix({ ...choix, filtre });
  }
  const partie = absente && (choix.rouverte === true || !classees.includes(choix.id));
  const enErreur = liste.isError && (liste.data === undefined || (!stopOuvert && !reponsePerdue(liste.error)));
  const selection = stopPour ?? choix?.id ?? null;
  const courante = reponses[rangChoisi];
  /** La dernière ligne lue de la réponse affichée : partie de la liste sans que sa fiche ait pu être chargée, elle se nomme encore pour un STOP. */
  const [connue, setConnue] = useState<ReponseResume>();
  if (courante && courante !== connue) setConnue(courante);
  const fiche = useDetailReponse(selection);
  /** Aucune fiche à l'écran (liste ou fiche en chargement, ou en erreur) : aucune touche ne classe. */
  const cachee = enErreur || liste.isPending || ficheMasquee(fiche, stopOuvert);
  /** L'envoi en échec et le STOP non enregistré de la fiche affichée s'y disent déjà : pas deux fois. */
  const dansLaFiche = (e: Echec) => e.id === selection && (e.geste === 'stop' ? !enErreur && !liste.isPending : e.geste === 'repondre' && !cachee);
  const echecsADire = echecs.filter((e) => !dansLaFiche(e));
  const textesHorsListe = liste.data === undefined ? [] : avecTexte.filter(({ id }) => String(id) !== selection && !reponses.some((r) => r.id === id));
  // Effacé, pas masqué : il ne vaut que pour la réponse visée, tant que sa cause dure.
  if (avis !== null && avis.pour !== null && (avis.pour !== selection || !(avis.texte === REPONSE_PARTIE ? partie : cachee))) setAvis(null);

  useEffect(() => {
    if (rangChoisi >= 0) dernierRang.current = rangChoisi;
  }, [rangChoisi]);

  /** Première ligne de la page demandée, ou la dernière quand le clavier remonte. */
  const allerPage = useCallback((page: number, rangVoulu = 0) => {
    dernierRang.current = rangVoulu;
    setChoix(null);
    pagination.allerPage(page);
  }, [pagination]);

  const choisir = useCallback((id: string) => {
    setAvis(null);
    setChoix({ id, filtre });
    setStopPour(null);
    if (window.matchMedia('(max-width: 1023px)').matches) detailRef.current?.scrollIntoView?.({ block: 'start' });
  }, [filtre]);

  const ouvrirStop = useCallback((id: string) => {
    setAvis(null);
    // Rouverte pour son texte, elle le reste : fermer la fenêtre ne doit pas faire passer à une autre personne.
    setChoix((c) => ({ ...(c?.id === id ? c : {}), id, filtre }));
    setStopPour(id);
  }, [filtre]);

  // Avant l'affichage, pas après : une touche tapée entre les deux viserait la réponse précédente.
  useLayoutEffect(() => {
    function auClavier(e: KeyboardEvent) {
      if (e.ctrlKey || e.metaKey || e.altKey || estSaisie(e.target) || stopOuvert) return;
      const touche = e.key.toLowerCase();
      if (touche === 'j' || touche === 'k') {
        setAvis(null);
        // Réponse partie : celle qui a pris son rang est la suivante.
        const suivant = reponses[rangChoisi >= 0 ? rangChoisi + (touche === 'j' ? 1 : -1) : dernierRang.current - (touche === 'j' ? 0 : 1)];
        if (suivant) setChoix({ id: String(suivant.id), filtre });
        else if (touche === 'j' && pagination.page < pagination.pages) allerPage(pagination.page + 1);
        else if (touche === 'k' && pagination.page > 1) allerPage(pagination.page - 1, Infinity);
      } else if (selection && cachee && touche in TOUCHES_CLASSEMENT) {
        setAvis({ texte: FICHE_ABSENTE, pour: selection });
      } else if (partie && touche in TOUCHES_CLASSEMENT) {
        setAvis({ texte: REPONSE_PARTIE, pour: selection });
      } else if (selection && courante && touche in TOUCHES_CLASSEMENT) {
        const nom = nomComplet(courante);
        if (classementHorsLigne(TOUCHES_CLASSEMENT[touche]!)) { direEchec(selection, 'classer', { nom, texte: CLASSEMENT_HORS_LIGNE }); return; }
        setAvis(null);
        direEchec(selection, 'classer', null);
        // Une promesse par geste : les rappels de `mutate(...)` ne jouent que pour le dernier de deux gestes rapprochés.
        classer.mutateAsync({ id: selection, classement: TOUCHES_CLASSEMENT[touche]!, ...(CLASSEMENTS_AVEC_TACHE.includes(TOUCHES_CLASSEMENT[touche]!) ? { creer_tache: true } : {}) }).then(
          (r) => { if (r.resume_crm) setConfirmation({ nom, resume: r.resume_crm }); },
          (err: unknown) => { direEchec(selection, 'classer', { nom, texte: reponsePerdue(err) ? `${GESTE_PERDU} ${PERDU_CLASSEMENT}` : ECHEC_CLASSEMENT }); },
        );
      } else if (touche === 's' && selection && liste.data !== undefined) {
        // Jamais refusé, même fiche cachée : la fenêtre, elle, s'affiche toujours et nomme la personne.
        ouvrirStop(selection);
      } else if (touche === 's' && liste.data === undefined) {
        setAvis({ texte: STOP_SANS_LISTE, pour: null });
      } else {
        return;
      }
      e.preventDefault();
    }
    window.addEventListener('keydown', auClavier);
    return () => window.removeEventListener('keydown', auClavier);
  }, [liste.data, reponses, rangChoisi, filtre, partie, cachee, selection, courante, stopOuvert, classer, ouvrirStop, pagination, allerPage, direEchec]);

  const parFile = liste.data?.par_file;
  const parClasse = liste.data?.par_classement;
  const interessees = parClasse ? (parClasse.interesse ?? 0) : reponses.filter((r) => r.classement === 'interesse' || r.suggestion.classement === 'interesse').length;
  const total = parFile?.a_traiter ?? reponses.length;

  return (
    <div ref={haut} tabIndex={-1} className="outline-none">
      <PageHeader
        title="Réponses"
        surTitre={NOM_DU_PRODUIT[produit]}
        subtitle={liste.isSuccess ? (total === 0 ? 'Rien à traiter pour le moment.' : `${total} ${total > 1 ? 'réponses' : 'réponse'} à traiter. Répondez sans quitter l’outil.`) : 'Répondez sans quitter l’outil.'}
      />
      <OngletsReponses />
      {contactId !== null ? (
        <p role="status" className="mt-3 flex flex-wrap items-center gap-x-3 gap-y-1 rounded-xl bg-sky-50 px-3 py-2 text-sm text-sky-900">
          <span>Affichage filtré sur un contact : seuls ses retours « à traiter » (un seul contact, pas toute la personne s’il figure dans plusieurs entreprises).</span>
          <Link to="/envoi/reponses" search={{}} className="font-medium underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-produit">
            Tout voir
          </Link>
        </p>
      ) : null}

      {avis !== null ? <p role="alert" className={ALERTE}>{avis.texte}</p> : null}
      {echecsADire.map((e, rang) => (
        <div key={`${e.geste} ${e.id}`} className={`flex flex-wrap items-center justify-between gap-2 ${ALERTE}`}>
          <p id={`${idEchecs}-${rang}`} role="alert" className="min-w-0 flex-1 basis-60">{phrase(e)}</p>
          <Button variant="secondary" className="max-md:h-11" aria-label={echecsADire.length > 1 ? `Masquer ce message (${rang + 1} sur ${echecsADire.length})` : undefined} aria-describedby={`${idEchecs}-${rang}`} onClick={() => { direEchec(e.id, e.geste, null); haut.current?.focus(); }}>Masquer ce message</Button>
        </div>
      ))}
      {textesHorsListe.map((r) => (
        <TexteGarde
          key={String(r.id)}
          reponse={r}
          onRouvrir={() => { choisir(String(r.id)); setConnue(r); setChoix({ id: String(r.id), filtre, rouverte: true }); haut.current?.focus(); }}
          onEffacer={() => { oublierTexte(client, String(r.id)); direEchec(String(r.id), 'repondre', null); haut.current?.focus(); }}
        />
      ))}

      {liste.isPending ? (
        <div role="status" aria-label="Chargement des réponses…" className="mt-4 space-y-3">
          <p className="text-sm text-slate-600">Chargement des réponses…</p>
          <Skeleton className="h-24 w-full" />
          <Skeleton className="h-72 w-full" />
        </div>
      ) : enErreur ? (
        <div className="mt-4">
          <QueryErrorState error={liste.error} contexte="les réponses" onRetry={() => void liste.refetch()} />
          <PagePrecedente {...pagination} allerPage={allerPage} />
        </div>
      ) : (
        <>
          {liste.isError ? <RelecturePerdue onRetry={() => void liste.refetch()} /> : null}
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
            {reponses.length === 0 && !stopOuvert && !partie ? (
              <EmptyState icon={<Inbox />} title="Aucune réponse à traiter" description="Tout est traité. Les nouvelles réponses apparaîtront ici." />
            ) : (
              <div className="grid grid-cols-1 gap-4 lg:grid-cols-[22rem_minmax(0,1fr)]">
                <div className="min-w-0">
                  <ListeReponses reponses={reponses} selection={selection} onChoisir={choisir} />
                  <PagesReponses {...pagination} allerPage={allerPage} />
                </div>
                <div ref={detailRef} className="min-w-0 scroll-mt-4">
                  {partie ? (
                    <div role="status" className="mb-3 flex flex-wrap items-center gap-3 rounded-xl border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">
                      <p>Cette réponse n’est plus dans cette liste : traitée ailleurs, ou passée sur une autre page. Elle ne se classe plus d’ici ; le STOP reste possible, et l’envoi d’une réponse vous demandera une confirmation.</p>
                      <Button variant="secondary" className="max-md:h-11" onClick={() => { setChoix(null); setAvis(null); haut.current?.focus(); }}>Passer à la suivante</Button>
                    </div>
                  ) : null}
                  {selection ? (
                    <DetailReponse
                      key={selection}
                      id={selection}
                      resume={courante ?? (String(connue?.id) === selection ? connue : undefined)}
                      partie={partie}
                      stopOuvert={stopOuvert}
                      onStopOuvert={(ouvert) => { if (ouvert) ouvrirStop(selection); else setStopPour((p) => (p === selection ? null : p)); }}
                      echecStop={echecs.find((e) => e.geste === 'stop' && e.id === selection)?.texte ?? null}
                      onGeste={(nom, resume) => setConfirmation({ nom, resume })}
                      onEchec={(geste, echec) => {
                        // Un nouveau geste efface l'avis d'une touche sans effet ; pas le résultat tardif d'un geste d'avant, il pourrait cacher un STOP non enregistré.
                        if (echec === null) setAvis(null);
                        direEchec(selection, geste, echec);
                      }}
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
