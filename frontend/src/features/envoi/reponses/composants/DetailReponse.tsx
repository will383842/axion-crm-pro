import { useId, useLayoutEffect, useRef, useState, type ReactNode } from 'react';
import { isAxiosError } from 'axios';
import { Sparkles } from 'lucide-react';
import { Button, QueryErrorState, RelecturePerdue, Skeleton, useEcranQuitte } from '@/components/ui';
import { GESTE_PERDU, reponsePerdue } from '@/lib/api';
import { useMesPermissions } from '@/lib/permissions';
import { SANS_DROIT, refusConnu, CLASSEMENTS, CLASSEMENTS_AVEC_TACHE, CLASSEMENT_HORS_LIGNE, ECHEC_CLASSEMENT, EFFET_SUGGESTION, FIL_INCOMPLET, PERDU_CLASSEMENT, PLUS_D_ENVOI, REPONSE_PARTIE, STOP_A_REDEMANDER, TEXTE_GARDE, formaterDate, initiales, nomComplet, type Classement, type Reponse } from './libelles';
import { useALEcart } from './ecart';
import { FilMessages } from './FilMessages';
import { FormulaireReponse } from './FormulaireReponse';
import { Initiales, PastilleClassement } from './PastilleClassement';
import { ModaleStop } from './ModaleStop';
import { classementHorsLigne, enStop, ficheMasquee, useClasser, useDetailReponse, useNotifierNomme, type ReponseApresGeste } from './requetes';

export interface DetailReponseProps {
  id: string;
  /** Sa ligne dans la liste : elle nomme la personne dans la fenêtre du STOP quand la fiche n'a pas pu être chargée. */
  resume: Reponse | undefined;
  /** La réponse a quitté la liste sans geste d'ici : plus rien ne la classe, sauf un STOP. */
  partie: boolean;
  stopOuvert: boolean;
  onStopOuvert: (ouvert: boolean) => void;
  /** Le dernier STOP de cette réponse n'est pas enregistré. Gardé hors des pages (`stops.ts`) : il se dit même la fiche quittée, puis rouverte. */
  echecStop: string | null;
  onGeste: (nom: string, resume: NonNullable<ReponseApresGeste['resume_crm']>) => void;
  /** L'échec d'un geste dont la fiche n'est plus à l'écran : la page le dit, en nommant la réponse. `null` : ce geste recommence. */
  onEchec: (geste: 'classer' | 'repondre', echec: EchecNomme | null) => void;
}

/** `nom` : la personne ; `texte` : ce qui a échoué, sans la nommer. */
export interface EchecNomme { nom: string; texte: string }

const GESTES: ReadonlyArray<{ touche: string; classement: Classement; libelle: string }> = [
  { touche: '1', classement: 'refus', libelle: 'Pas intéressé' },
  { touche: '2', classement: 'pas_maintenant', libelle: 'Plus tard' },
  { touche: '3', classement: 'absence', libelle: 'Absent' },
  { touche: '4', classement: 'interesse', libelle: 'Intéressé' },
  { touche: '5', classement: 'question', libelle: 'Question' },
];

/** Le détail d'une réponse : fil, suggestion appliquée en un geste, réponse, classement. */
export function DetailReponse({ id, resume, partie, stopOuvert, onStopOuvert, echecStop, onGeste, onEchec }: DetailReponseProps) {
  const detail = useDetailReponse(id);
  const classer = useClasser();
  const quittee = useEcranQuitte();
  const sansDroit = useMesPermissions().refuse('gererEspace');
  const idSansDroit = useId();
  const notifier = useNotifierNomme();
  /** L'échec d'un classement autre qu'un STOP : dans la fiche seulement. */
  const [erreur, setErreur] = useState<string | null>(null);
  /** STOP étendu dont la réponse s'est perdue : même relu enregistré, l'extension reste à redemander. */
  const [extensionPerdue, setExtensionPerdue] = useState(false);

  const connue = detail.data?.reponse ?? resume;
  const nom = connue ? nomComplet(connue) : 'Cette réponse';

  function classerEn(classement: Classement, options: { creer_tache?: boolean; toute_organisation?: boolean } = {}) {
    setErreur(null);
    if (classement === 'stop') setExtensionPerdue(false);
    onEchec('classer', null);
    if (classementHorsLigne(classement)) { setErreur(CLASSEMENT_HORS_LIGNE); return; }
    if (partie && classement !== 'stop') { setErreur(REPONSE_PARTIE); return; }
    // Une promesse : les rappels de `mutate(...)` se taisent dès que la fiche est quittée.
    classer.mutateAsync({ id, classement, ...options, reponse: connue }).then(
        (r) => {
          if (r.resume_crm) onGeste(nom, r.resume_crm);
          // Le succès d'un autre classement ne ferme pas la fenêtre du STOP ouverte entre-temps.
          if (classement === 'stop') onStopOuvert(false);
        },
        (e: unknown) => {
          const stop = classement === 'stop';
          // Fiche quittée : un STOP est déjà dit par `useClasser`.
          if (quittee()) {
            if (!stop) onEchec('classer', { nom, texte: reponsePerdue(e) ? `${GESTE_PERDU} ${PERDU_CLASSEMENT}` : ECHEC_CLASSEMENT });
            return;
          }
          // L'échec d'un STOP est gardé, et dit, hors de la fiche (`stops.ts`).
          if (!reponsePerdue(e)) {
            if (!stop) setErreur(isAxiosError(e) && e.response?.status === 403 ? refusConnu(e) ?? SANS_DROIT : ECHEC_CLASSEMENT);
            return;
          }
          if (!stop) setErreur(`${GESTE_PERDU} ${PERDU_CLASSEMENT}`);
          else setExtensionPerdue(options.toute_organisation === true);
          // La réponse relue (la demande est déjà partie, voir `useGeste`) dit si le classement est enregistré.
          void detail.refetch({ cancelRefetch: false }).then(({ data }) => {
            if (data?.reponse.traitee !== true || data.reponse.classement !== classement) return;
            // STOP relu, mais extension demandée et pas relue : seule une nouvelle confirmation le dira.
            if (options.toute_organisation && data.reponse.extension_stop?.etat !== 'enregistree') return;
            // La fiche a pu être quittée pendant la relecture : la réponse est nommée.
            notifier('success', `${quittee() ? `${nom} : ` : ''}${stop ? `C’est confirmé : le STOP est enregistré${options.toute_organisation ? ', et l’entreprise n’est plus à démarcher' : ''}.` : 'C’est confirmé : le classement est enregistré.'}`);
            if (stop) { setExtensionPerdue(false); onStopOuvert(false); }
          });
        },
    );
  }

  /** En STOP, ou une autre réponse de la même personne l'est : plus de champ de réponse. */
  const ecartee = useALEcart(connue) || (connue !== undefined && enStop(connue));
  /** Le champ disparaît avec le clavier dedans (envoi arrêté) : le clavier reste dans cette partie de la fiche. */
  const repondre = useRef<HTMLElement>(null);
  const clavierIci = useRef(false);
  useLayoutEffect(() => {
    // Déjà ailleurs : il n'est pas déplacé.
    if (ecartee && clavierIci.current && !stopOuvert && (document.activeElement ?? document.body) === document.body) repondre.current?.focus();
  }, [ecartee, stopOuvert]);
  // La fenêtre d'un STOP étendu parle d'abord du geste perdu ; la fiche, de ce qui n'est pas confirmé.
  const stopADire = echecStop ?? (extensionPerdue ? `${GESTE_PERDU} ${STOP_A_REDEMANDER}` : null);
  const avisErreur = [erreur, stopOuvert ? null : stopADire].map((texte) => (texte === null ? null : <p key={texte} role="alert" className="text-sm text-rose-700">{texte}</p>));
  /** Toujours à la même place, fiche affichée ou non : la fenêtre du STOP ne se démonte pas quand la fiche arrive. */
  const avecStop = (contenu: ReactNode) => (
    <>
      {contenu}
      {connue ? (
        <ModaleStop
          reponse={connue}
          ouverte={stopOuvert}
          enCours={classer.isPending}
          horsLigne={classer.isPaused}
          erreur={classer.isPending ? null : extensionPerdue ? `${GESTE_PERDU} ${STOP_A_REDEMANDER}` : stopADire}
          onAnnuler={() => onStopOuvert(false)}
          onConfirmer={(toute) => classerEn('stop', { toute_organisation: toute })}
        />
      ) : null}
    </>
  );
  const boutonStop = (
    <Button variant="destructive" aria-keyshortcuts="S" className="max-md:h-11" onClick={() => onStopOuvert(true)}>
      <Touche>S</Touche>
      STOP
    </Button>
  );

  if (detail.data === undefined || ficheMasquee(detail, stopOuvert)) {
    return avecStop(
      <div className="space-y-3">
        {detail.isError
          ? <QueryErrorState error={detail.error} contexte="cette réponse" onRetry={() => void detail.refetch()} />
          : <div role="status" aria-label="Chargement de la réponse"><Skeleton className="h-64 w-full" /></div>}
        {/* Pas pendant un simple chargement : la fiche qui arrive déplacerait le bouton sous le clic. La touche S, elle, répond déjà. */}
        {connue && (detail.isError || detail.isPaused) ? boutonStop : null}
        {avisErreur}
      </div>,
    );
  }
  const { reponse, fil, fil_complet: filComplet } = detail.data;
  const suggestion = reponse.suggestion;
  function appliquerSuggestion() {
    if (suggestion.classement === 'stop') {
      onStopOuvert(true);
      return;
    }
    classerEn(suggestion.classement, { creer_tache: CLASSEMENTS_AVEC_TACHE.includes(suggestion.classement) });
  }

  return avecStop(
    <article aria-label={`Réponse de ${nom}`} className="space-y-5 rounded-xl border border-slate-200 bg-white p-4 md:p-5">
      <header className="flex flex-wrap items-start gap-3">
        <Initiales texte={initiales(reponse)} />
        <div className="min-w-0 flex-1">
          <h2 className="text-lg font-bold text-slate-900">{nom}</h2>
          <p className="break-words text-xs text-slate-500">
            {[reponse.organisation, reponse.de].filter(Boolean).join(' · ')} · {formaterDate(reponse.recue_le)}
          </p>
          {reponse.campagne_nom ? <p className="break-words text-xs text-slate-500">Campagne : {reponse.campagne_nom}</p> : null}
        </div>
        <PastilleClassement classement={reponse.classement} />
      </header>

      <FilMessages fil={fil} personne={reponse.de} />
      {filComplet === false ? <p role="status" className="rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">{FIL_INCOMPLET}</p> : null}

      <section aria-label="Suggestion" className="rounded-xl bg-produit-pale p-4">
        <p className="flex items-center gap-2 text-sm font-semibold text-slate-900">
          <Sparkles className="h-4 w-4 text-produit" aria-hidden />
          Suggestion : {CLASSEMENTS[suggestion.classement].libelle} ({suggestion.confiance} %)
        </p>
        <p className="mt-1 text-sm text-slate-700">{EFFET_SUGGESTION[suggestion.classement]}</p>
        {suggestion.classement === 'a_rattacher' ? null : <div className="mt-3">
          <Button className="max-md:h-11" loading={classer.isPending} disabled={sansDroit && suggestion.classement !== 'stop'} aria-describedby={sansDroit ? idSansDroit : undefined} onClick={appliquerSuggestion}>
            Appliquer la suggestion
          </Button>
        </div>}
      </section>

      <section
        ref={repondre}
        aria-label="Répondre"
        tabIndex={-1}
        className="outline-none"
        onFocus={() => { clavierIci.current = true; }}
        // Sortie sans nouvel élément actif : un clic dans le vide. Pas une sortie : la fenêtre quittée (l'élément reste actif), ou « Envoyer » qui se désactive.
        onBlur={(e) => { if (e.relatedTarget || (document.activeElement !== e.target && !e.target.matches(':disabled'))) clavierIci.current = e.currentTarget.contains(e.relatedTarget); }}
      >
        <h3 className="mb-2 text-sm font-semibold text-slate-900">Répondre</h3>
        {ecartee ? <p className="text-sm text-slate-700">{PLUS_D_ENVOI}</p> : <FormulaireReponse id={id} reponse={reponse} partie={partie} onEchec={(texte) => onEchec('repondre', texte === null ? null : { nom, texte: `${texte} ${TEXTE_GARDE}` })} />}
      </section>

      <div role="group" aria-label="Classer autrement" className="flex flex-wrap gap-2 border-t border-slate-100 pt-4">
        {GESTES.map((g) => (
          <Button key={g.touche} variant="secondary" aria-keyshortcuts={g.touche} disabled={sansDroit} aria-describedby={sansDroit ? idSansDroit : undefined} className="max-md:h-11" onClick={() => classerEn(g.classement, { creer_tache: CLASSEMENTS_AVEC_TACHE.includes(g.classement) })}>
            <Touche>{g.touche}</Touche>
            {g.libelle}
          </Button>
        ))}
        {boutonStop}
      </div>
      {sansDroit ? <p id={idSansDroit} className="text-sm text-slate-700">{SANS_DROIT} Pour un STOP, « STOP » vous dit qui prévenir.</p> : null}
      {detail.isError ? <RelecturePerdue onRetry={() => void detail.refetch()} /> : null}
      {avisErreur}
    </article>,
  );
}

function Touche({ children }: { children: string }) {
  return (
    <kbd aria-hidden className="mr-1 inline-flex h-5 min-w-5 items-center justify-center rounded bg-white/70 px-1 text-xs font-semibold text-slate-700 ring-1 ring-slate-300">
      {children}
    </kbd>
  );
}
