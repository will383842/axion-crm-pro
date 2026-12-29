/**
 * MC-07 — une transmission : ce qui a été reçu, face aux fiches proches, et la décision du propriétaire.
 *
 *  - Au doute, l'écran ne choisit jamais : ni fiche cochée d'avance, ni confirmation envoyée à la place de l'humain.
 *  - « C'est une autre personne » (`confirme_autre_personne`) ne part qu'après la case cochée devant l'alerte ; elle repart décochée à chaque relecture.
 *  - Une adresse ou un numéro qui ne sera pas écrit est dit AVANT de créer. Ni qui, ni pourquoi.
 *  - L'écran ne se relit pas tout seul : une correction en cours ne doit pas se perdre. L'empreinte envoyée est celle de ce qui est affiché.
 */
import { useEffect, useId, useRef, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Link, useNavigate, useParams } from '@tanstack/react-router';
import { toast } from 'sonner';
import { Button, Card, EmptyState, Modal, PageHeader, useFermetureRetenue, useAvantDePerdre } from '@/components/ui';
import { ConsoleGate } from '@/features/crm-console/ConsoleGate';
import { GESTE_PERDU, reponsePerdue } from '@/lib/api';
import { rechercheDeLaListe } from '@/hooks/useEtatListe';
import { CLE, lireDetail, lireFermees, messageDuRefus, motifDuRefus, refuser, valider, type Validation } from './api';
import { Avis, Chargement, LectureManquee, Pastille } from './Cadre';
import { Comparaison } from './Comparaison';
import { comparer } from './comparer';
import { Correction, type Corrections } from './Correction';
import {
  CHAMPS, EFFACEMENT_DANS_LE_CARNET, MOTIFS, STATUTS, enAttente, etatApporteur, intituleDe, nomApporteur, nomTransmis, phraseFermees, quand,
  type Candidate, type Coordonnee, type Entite, type TransmissionDetail, type Valeurs,
} from './types';

export function TransmissionPage() {
  return <ConsoleGate><Lecture /></ConsoleGate>;
}

function Lecture() {
  const { transmissionId } = useParams({ from: '/layout/contacts-a-valider/$transmissionId' });
  const id = Number(transmissionId);
  const lecture = useQuery({ queryKey: [...CLE, 'detail', id], queryFn: () => lireDetail(id), retry: false, gcTime: 0, staleTime: Infinity, refetchOnWindowFocus: false, refetchOnReconnect: false });
  // Le refus survit à la relecture qu'il provoque : la fiche change dessous, la raison reste lue.
  const [refus, setRefus] = useState<unknown>(null);
  const d = lecture.data;
  return (
    <div>
      <Link to="/contacts-a-valider" search={rechercheDeLaListe('/contacts-a-valider')} className="mb-2 inline-flex min-h-11 items-center text-sm underline">← Retour à la liste</Link>
      {lecture.isPending ? <Chargement quoi="de la transmission" />
        : d === undefined ? <LectureManquee error={lecture.error} contexte="cette transmission" onRetry={() => { void lecture.refetch(); }} />
          : <Detail key={d.empreinte} d={d} refus={refus} onRefus={setRefus} relire={() => { void lecture.refetch(); }} />}
    </div>
  );
}

type Action = Validation['action'];

function Detail({ d, refus, onRefus, relire: relireFiche }: { d: TransmissionDetail; refus: unknown; onRefus: (e: unknown) => void; relire: () => void }) {
  const qc = useQueryClient();
  const navigate = useNavigate();
  const [corrections, setCorrections] = useState<Corrections>({});
  const [enCorrection, setEnCorrection] = useState(false);
  const arbitre = d.action_proposee === 'a_arbitrer';
  const seule = (liste: Candidate[]): number | null => (liste.length === 1 ? liste[0]?.id ?? null : null);
  const [choixE, setChoixE] = useState<number | null>(seule(d.entreprises_candidates));
  const [choixP, setChoixP] = useState<number | 'autre' | null>(arbitre ? null : seule(d.personnes_candidates));
  const [acceptes, setAcceptes] = useState<ReadonlySet<string>>(new Set());
  const [autrePersonne, setAutrePersonne] = useState(false);
  const [demandeRefus, setDemandeRefus] = useState(false);
  /** Une relecture se vérifie à nouveau : la case se décoche, même si rien n'a changé. */
  const relire = (): void => { setAutrePersonne(false); relireFiche(); };
  const idAide = useId();
  // Au clavier : quitter le formulaire ramène sur le bouton qui l'a ouvert.
  const boutonCorriger = useRef<HTMLButtonElement>(null);
  const aCorrige = useRef(false);
  useEffect(() => {
    if (!enCorrection && aCorrige.current) boutonCorriger.current?.focus();
    aCorrige.current = enCorrection;
  }, [enCorrection]);

  const attente = enAttente(d.statut);
  const alerte = attente && d.alerte === EFFACEMENT_DANS_LE_CARNET;
  const entreprise = d.entreprises_candidates.find((c) => c.id === choixE);
  const personne = d.personnes_candidates.find((c) => c.id === choixP);
  const aUnePersonne = d.transmis?.personne != null;
  const personneAChoisir = d.personnes_candidates.length > 0 && choixP === null;
  // Une personne qui sera créée : dans une nouvelle entreprise, ou dans celle qui est choisie.
  // Même SIREN ou même SIRET : le serveur refuse toujours une seconde fiche, le bouton ne se propose donc pas.
  const creationPossible = d.entreprises_candidates.length === 0 || (arbitre && !d.entreprises_candidates.some((c) => c.motif === 'meme_siren' || c.motif === 'meme_siret'));
  const nouvelleDansLaFiche = entreprise !== undefined && !entreprise.a_la_corbeille && aUnePersonne && !personneAChoisir && personne === undefined;

  const corrigees: Valeurs = Object.fromEntries(Object.entries(corrections.personne ?? {}).filter(([cle]) => cle === 'email' || cle === 'telephone'));
  const aVerifier = attente && d.type !== 'media' && Object.keys(corrigees).length > 0;
  const lire = (cible: number | null) => ({ queryKey: [...CLE, 'coordonnees', d.id, cible, corrigees], queryFn: () => lireFermees(d.id, corrigees, cible), retry: false, gcTime: 0, staleTime: Infinity, refetchOnWindowFocus: false } as const);
  const neuve = useQuery({ ...lire(null), enabled: aVerifier && creationPossible });
  const dansFiche = useQuery({ ...lire(choixE), enabled: aVerifier && entreprise !== undefined });
  /** `null` : on n'a pas pu savoir ; `undefined` : pas encore. */
  const etat = (q: typeof neuve, recu: Coordonnee[] | null | undefined): Coordonnee[] | null | undefined => (!aVerifier ? recu : q.isError ? null : q.data);
  const fermeesNeuve = etat(neuve, d.coordonnees_fermees);
  const fermeesFiche = etat(dansFiche, entreprise?.coordonnees_fermees ?? null);
  const verifie = (creationPossible && fermeesNeuve === undefined) || (entreprise !== undefined && fermeesFiche === undefined);

  const aPerdre = useAvantDePerdre(attente && Object.keys(corrections).length > 0);
  const fin = (): void => { void qc.invalidateQueries({ queryKey: CLE, predicate: (q) => q.queryKey[3] !== 'detail' }); };
  const versListe = (): void => { void navigate({ to: '/contacts-a-valider', search: rechercheDeLaListe('/contacts-a-valider') }); };
  const echec = (e: unknown): void => {
    onRefus(e);
    fin();
    // L'état a changé côté serveur (ou on ne le sait plus) : on relit. « Situation changée » attend le geste de l'humain, qui a peut-être corrigé.
    if (reponsePerdue(e) || ['opposee', 'effacement_dans_le_carnet', 'introuvable'].includes(motifDuRefus(e) ?? '')) relire();
  };
  const champsDe = (entite: Entite, fiche: Candidate) => comparer(entite, fiche, corrections[entite] ?? {}, aVerifier ? fermeesFiche ?? [] : []);

  const envoi = useMutation({
    mutationFn: (action: Action) => {
      const conflits = [
        ...(action === 'mettre_a_jour' && entreprise !== undefined ? champsDe('entreprise', entreprise) : []),
        ...(action !== 'creer' && personne !== undefined ? champsDe('personne', personne) : []),
      ].filter((c) => c.effet === 'conflit' && acceptes.has(c.champ)).map((c) => c.champ);
      return valider(d.id, {
        action,
        empreinte: d.empreinte,
        ...(action !== 'creer' && entreprise !== undefined ? { cible_entreprise_id: entreprise.id } : {}),
        ...(action !== 'creer' && personne !== undefined ? { cible_contact_id: personne.id } : {}),
        ...(conflits.length > 0 ? { champs_conflit_acceptes: conflits } : {}),
        ...(Object.keys(corrections).length > 0 ? { valeurs_modifiees: corrections } : {}),
        ...(alerte && autrePersonne ? { confirme_autre_personne: true as const } : {}),
      });
    },
    onMutate: () => { onRefus(null); },
    onSuccess: () => { toast.success('C’est fait : contact validé. Il s’annule depuis le journal pendant 90 jours.'); fin(); aPerdre.oublier(); versListe(); },
    onError: echec,
  });
  const rejet = useMutation({
    mutationFn: () => refuser(d.id),
    onMutate: () => { onRefus(null); },
    onSuccess: () => { toast.success('C’est noté : transmission refusée. Aucune fiche n’est touchée.'); fin(); aPerdre.oublier(); versListe(); },
    onError: (e) => { setDemandeRefus(false); echec(e); },
  });
  const fermeture = useFermetureRetenue(rejet.isPending, () => { setDemandeRefus(false); }, rejet.isPaused);
  const occupe = envoi.isPending || rejet.isPending;

  const actions: Array<[Action, string]> = [];
  if (d.type !== 'media') {
    if (entreprise !== undefined && !entreprise.a_la_corbeille && !personneAChoisir) {
      if (choixP !== 'autre') actions.push(['mettre_a_jour', 'Mettre à jour la fiche']);
      if (aUnePersonne) actions.push(['rattacher', 'Rattacher la personne seule']);
    }
    if (creationPossible) actions.push(['creer', d.entreprises_candidates.length > 0 ? 'Créer une autre fiche' : 'Créer la fiche']);
  }
  const bloque = alerte && !autrePersonne;
  const nom = intituleDe(d);

  return (
    <>
      <PageHeader title={nom} subtitle={nomTransmis(d) !== null ? d.transmis?.entreprise['denomination'] ?? undefined : undefined} className="mb-4" />
      <div className="grid gap-4 lg:grid-cols-[minmax(0,1fr)_19rem] lg:items-start">
        <div className="flex min-w-0 flex-col gap-4">
          {refus !== null ? <Refus e={refus} relire={() => { onRefus(null); relire(); }} /> : null}
          {alerte ? (
            <Avis ton="ambre">
              <h2 className="titre-section">Une personne de ce carnet a demandé son effacement</h2>
              <p className="mt-1">Elle y était connue sous un autre nom, ou sous un nom qu’on ne sait plus lire. Vérifiez que ce contact est bien quelqu’un d’autre. Au doute, refusez.</p>
              <label className="mt-1 flex min-h-11 cursor-pointer items-center gap-3 font-medium">
                <input type="checkbox" className="h-5 w-5 shrink-0" checked={autrePersonne} onChange={(e) => { setAutrePersonne(e.target.checked); }} />
                J’ai vérifié : c’est une autre personne
              </label>
            </Avis>
          ) : null}
          {d.transmis === null ? <EmptyState title="Contenu retiré" description="Ses informations ne sont plus montrées : la personne s’est opposée ou a demandé l’effacement." />
            : enCorrection ? <Correction transmis={d.transmis} depart={corrections} onGarder={(c) => { setCorrections(c); setAcceptes(new Set()); setEnCorrection(false); }} onAbandonner={() => { setEnCorrection(false); }} />
              : (
                <>
                  {attente && d.type === 'media' ? <Avis ton="bleu">Un média ne se crée pas d’ici : cette transmission ne peut être que refusée.</Avis>
                    : attente && arbitre ? <Avis ton="ambre"><strong>Un doute.</strong> Le CRM ne choisit jamais à votre place.</Avis> : null}
                  {d.entreprises_candidates.length > 0 ? (
                    <Candidates entite="entreprise" liste={d.entreprises_candidates} seule={d.entreprises_candidates.length === 1} choix={choixE} onChoix={(v) => { setChoixE(v === 'autre' ? null : v); setAcceptes(new Set()); }} champsDe={champsDe} acceptes={acceptes} setAcceptes={setAcceptes} />
                  ) : <Recu titre="Entreprise transmise" entite="entreprise" d={d} corrections={corrections} />}
                  {!aUnePersonne ? null : d.personnes_candidates.length > 0 ? (
                    <Candidates entite="personne" liste={d.personnes_candidates} seule={d.personnes_candidates.length === 1 && !arbitre} choix={choixP} onChoix={(v) => { setChoixP(v); setAcceptes(new Set()); }} champsDe={champsDe} acceptes={acceptes} setAcceptes={setAcceptes} />
                  ) : <Recu titre={d.entreprises_candidates.length > 0 ? 'Nouvelle personne' : 'Personne transmise'} entite="personne" d={d} corrections={corrections} />}
                  {d.entreprises_candidates.length > 0 && entreprise === undefined ? <Recu titre="Entreprise transmise" entite="entreprise" d={d} corrections={corrections} /> : null}
                  {d.personnes_candidates.length > 0 && personne === undefined ? <Recu titre="Personne transmise" entite="personne" d={d} corrections={corrections} /> : null}
                </>
              )}
        </div>

        <section aria-label="Décision" className="lg:sticky lg:top-4">
          <Card>
            <dl className="divide-y divide-slate-100 text-sm dark:divide-slate-800">
              <Fait terme="Statut"><Pastille de={STATUTS[d.statut]} /></Fait>
              <Fait terme="Reçu le">{quand(d.recu_le)}</Fait>
              {d.decidee_le !== null ? <Fait terme="Décidé le">{quand(d.decidee_le)}</Fait> : null}
              <Fait terme="Transmis par">
                {d.apporteur === undefined ? nomApporteur(d.transmis_par) : <Pastille de={etatApporteur(d.apporteur)} />}
                {d.apporteur ? <Link to="/apporteurs/$apporteurId" params={{ apporteurId: d.apporteur.id }} className="mt-1 flex min-h-8 items-center underline">Voir la fiche de l’apporteur</Link> : null}
              </Fait>
            </dl>
            {attente && !enCorrection ? (
              <div className="mt-3 flex flex-col gap-2">
                <Refusees fiches={[...d.entreprises_candidates, ...d.personnes_candidates]} />
                {d.type !== 'media' && aUnePersonne ? (
                  <Fermees verifie={verifie} neuve={creationPossible ? fermeesNeuve : []} fiche={nouvelleDansLaFiche || (entreprise !== undefined && aVerifier && fermeesFiche === null) ? fermeesFiche : []} deux={creationPossible && nouvelleDansLaFiche} reessayer={aVerifier ? () => { void neuve.refetch(); void dansFiche.refetch(); } : undefined} />
                ) : null}
                {d.type !== 'media' && d.entreprises_candidates.length > 0 && (entreprise === undefined || personneAChoisir) ? <p className="text-sm text-slate-700 dark:text-slate-200">Choisissez d’abord la fiche{entreprise !== undefined ? ' de la personne' : ''}.</p> : null}
                {bloque && actions.length > 0 ? <p id={idAide} className="text-sm text-slate-700 dark:text-slate-200">Pour valider, cochez d’abord <span className="whitespace-nowrap">« J’ai vérifié ».</span></p> : null}
                {actions.map(([action, texte], i) => (
                  <Button key={action} full variant={i === 0 && !(arbitre && action === 'creer') ? 'primary' : 'secondary'} className="max-md:h-11" disabled={occupe || bloque || (verifie && aUnePersonne)} aria-describedby={bloque ? idAide : undefined} loading={envoi.isPending && envoi.variables === action} onClick={() => { envoi.mutate(action); }}>{texte}</Button>
                ))}
                {d.type !== 'media' ? <Button ref={boutonCorriger} full variant="secondary" className="max-md:h-11" disabled={occupe} onClick={() => { setEnCorrection(true); }}>Corriger</Button> : null}
                <Button full variant="ghost" className="max-md:h-11" disabled={occupe} onClick={() => { setDemandeRefus(true); }}>Refuser</Button>
              </div>
            ) : null}
            {!attente ? <p className="mt-3 text-sm"><Link to="/contacts-a-valider/journal" className="inline-flex min-h-8 items-center underline">Voir le journal</Link></p> : null}
          </Card>
        </section>
      </div>
      <Modal
        open={demandeRefus}
        onClose={fermeture.fermer}
        title="Refuser cette transmission ?"
        footer={(
          <>
            <Button variant="secondary" className="max-md:h-11" onClick={fermeture.fermer}>Fermer</Button>
            <Button variant="destructive" className="max-md:h-11" loading={rejet.isPending} onClick={() => { rejet.mutate(); }}>Refuser</Button>
          </>
        )}
      >
        <p className="text-sm">Aucune fiche n’est touchée. Un refus ne s’annule pas.</p>
        {fermeture.avis}
      </Modal>
    </>
  );
}

const Fait = ({ terme, children }: { terme: string; children: React.ReactNode }) => (
  <div className="flex flex-wrap justify-between gap-x-3 py-2"><dt className="text-slate-600 dark:text-slate-300">{terme}</dt><dd className="min-w-0 font-medium break-words">{children}</dd></div>
);

function Refus({ e, relire }: { e: unknown; relire: () => void }) {
  const perdue = reponsePerdue(e);
  const motif = motifDuRefus(e);
  return (
    <Avis ton={perdue ? 'ambre' : 'rouge'} role="alert">
      <h2 className="titre-section">{perdue ? 'Réponse perdue' : motif === 'opposee' ? 'Transmission écartée' : 'Validation refusée'}</h2>
      <p>{perdue ? `${GESTE_PERDU} Regardez le statut ci-contre avant de recommencer.` : messageDuRefus(e)}</p>
      {motif === 'situation_changee' ? <Button variant="secondary" className="mt-2 max-md:h-11" onClick={relire}>Recharger</Button> : null}
    </Avis>
  );
}

/** Avant le clic : une fiche proche visible a refusé. « C'est une autre personne » se décide en le sachant. */
function Refusees({ fiches }: { fiches: Candidate[] }) {
  const refus = fiches.some((f) => f.a_refuse === true);
  if (!refus && !fiches.some((f) => f.a_refuse === null)) return null;
  return (
    <Avis ton="ambre">
      <p>{refus ? 'Une fiche proche a refusé d’être contactée. Vérifiez qu’il s’agit bien d’une autre personne. Au doute, refusez.' : 'On n’a pas pu vérifier si les fiches proches ont refusé d’être contactées.'}</p>
    </Avis>
  );
}

/** Avant de créer : ce qui ne sera pas écrit. Jamais la raison ni la personne. */
function Fermees({ verifie, neuve, fiche, deux, reessayer }: { verifie: boolean; neuve: Coordonnee[] | null | undefined; fiche: Coordonnee[] | null | undefined; deux: boolean; reessayer: (() => void) | undefined }) {
  if (verifie) return <p role="status" className="text-sm text-slate-700 dark:text-slate-200">Vérification de l’adresse et du numéro…</p>;
  const phrases = [...new Set(([[neuve, 'Nouvelle fiche'], [fiche, 'Fiche choisie']] as const).flatMap(([f, ou]) => {
    if (f === undefined || f?.length === 0) return [];
    const phrase = f === null ? 'On n’a pas pu vérifier si l’adresse et le numéro peuvent être écrits.' : phraseFermees(f);
    return [deux ? `${ou} : ${phrase}` : phrase];
  }))];
  if (phrases.length === 0) return null;
  return (
    <Avis ton="ambre" nom="Avant de créer">
      {phrases.map((p) => <p key={p}>{p}</p>)}
      {neuve === null || fiche === null ? (reessayer !== undefined ? <Button variant="secondary" size="sm" className="mt-2 max-md:h-11" onClick={reessayer}>Vérifier à nouveau</Button> : null) : <p>Le reste le sera.</p>}
    </Avis>
  );
}

function Recu({ titre, entite, d, corrections }: { titre: string; entite: Entite; d: TransmissionDetail; corrections: Corrections }) {
  const recues = d.transmis?.[entite] ?? null;
  if (recues === null) return null;
  const neuves = corrections[entite] ?? {};
  return (
    <Card>
      <h2 className="titre-section text-slate-900 dark:text-white">{titre}</h2>
      <dl className="mt-1 divide-y divide-slate-100 text-sm dark:divide-slate-800">
        {CHAMPS[entite].filter(({ cle }) => cle in neuves || Boolean(recues[cle])).map(({ cle, libelle }) => (
          <Fait key={cle} terme={libelle}>
            {(cle in neuves ? neuves[cle] : recues[cle]) ?? <span className="font-normal text-slate-600 dark:text-slate-300">non repris</span>}
            {cle in neuves ? <span className="ml-2"><Pastille de={['Corrigé', 'info']} /></span> : null}
          </Fait>
        ))}
      </dl>
    </Card>
  );
}

function Candidates({ entite, liste, seule, choix, onChoix, champsDe, acceptes, setAcceptes }: {
  entite: Entite; liste: Candidate[]; seule: boolean; choix: number | 'autre' | null; onChoix: (v: number | 'autre') => void;
  champsDe: (entite: Entite, fiche: Candidate) => ReturnType<typeof comparer>; acceptes: ReadonlySet<string>; setAcceptes: (v: ReadonlySet<string>) => void;
}) {
  const groupe = useId();
  const titre = `${entite === 'entreprise' ? 'Entreprise' : 'Personne'}${seule ? '' : ' : laquelle ?'}`;
  const radio = (valeur: number | 'autre', texte: string) => (
    <label className="flex min-h-11 cursor-pointer items-center gap-3 font-semibold break-words text-slate-900 dark:text-white">
      <input type="radio" name={groupe} className="h-5 w-5 shrink-0" checked={choix === valeur} onChange={() => { onChoix(valeur); }} />
      {texte}
    </label>
  );
  return (
    <div className="flex flex-col gap-3" {...(seule ? {} : { role: 'radiogroup', 'aria-label': titre })}>
      <h2 className="titre-section text-slate-900 dark:text-white">{titre}</h2>
      {liste.map((f) => {
        const avant = (cle: string): string | null => f.champs.find((c) => c.champ === `${entite}.${cle}`)?.avant ?? null;
        const nom = (entite === 'entreprise' ? avant('denomination') : [avant('prenom'), avant('nom')].filter(Boolean).join(' ')) || `Fiche n° ${f.id}`;
        const suite = (entite === 'entreprise' ? ['code_postal', 'ville', 'siren'] : ['fonction', 'email', 'telephone']).map(avant).filter(Boolean).join(' · ');
        return (
          <Card key={f.id}>
            {seule ? <h3 className="font-semibold break-words text-slate-900 dark:text-white">{nom}</h3> : radio(f.id, nom)}
            <p className="text-sm break-words text-slate-600 dark:text-slate-300">Fiche n° {f.id}{suite !== '' ? ` · ${suite}` : ''}</p>
            <div className="mt-2 flex flex-wrap gap-2">
              <Pastille de={[MOTIFS[f.motif] ?? 'Fiche proche', 'info']} />
              {f.protegee ? <Pastille de={['Fiche protégée', 'warning']} /> : null}
              {f.a_refuse === true ? <Pastille de={['A refusé d’être contactée', 'danger']} /> : null}
              {f.a_la_corbeille ? <Pastille de={['À la corbeille : restaurez-la d’abord', 'danger']} /> : null}
            </div>
            {choix === f.id ? (
              <Comparaison entite={entite} champs={champsDe(entite, f)} protegee={f.protegee} acceptes={acceptes} onAccepter={(champ, pris) => { const suivants = new Set(acceptes); if (pris) suivants.add(champ); else suivants.delete(champ); setAcceptes(suivants); }} />
            ) : null}
          </Card>
        );
      })}
      {entite === 'personne' && !seule ? <Card>{radio('autre', 'Aucune : c’est une autre personne')}</Card> : null}
    </div>
  );
}
