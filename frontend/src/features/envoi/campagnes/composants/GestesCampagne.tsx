/**
 * DM2-CAM — les gestes sur une campagne : Lancer, Pause / Reprendre, Changer la
 * date, Dupliquer, Terminer, Arrêter. Utilisés dans chaque ligne de la liste ET
 * dans l'en-tête du suivi. Terminer et Arrêter sont irréversibles et demandent
 * une confirmation ; rien n'est jamais effacé (les inscriptions sont fermées,
 * pas supprimées). L5-D : Lancer et Arrêter, une clé de rejeu par clic, un texte
 * français par refus du serveur.
 */
import { useId, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { useNavigate } from '@tanstack/react-router';
import { toast } from 'sonner';
import { messageErreur as messageErreurServeur } from '../../infrastructure/composants/format';
import { Ban, CalendarClock, Copy, Pause, Play, Rocket, Square } from 'lucide-react';
import { Button, Modal, useConfirmeParRelecture, useFermetureRetenue } from '@/components/ui';
import { GESTE_PERDU, reponsePerdue } from '@/lib/api';
import { useMesPermissions } from '@/lib/permissions';
import { cn } from '@/components/ui/cn';
import { LancementHorsLigne, nouvelleCleIdempotence, texteRefus, useGestesCampagne, type Campagne, type PreparationCampagne } from '../api';
import { LienDoubleAuth } from '../../composants/LienDoubleAuth';
import { CaseDejaRecus } from './CaseDejaRecus';
import { useResteAnnulation } from '../../creation/annulation';
import { ajouterJours, dateRelative, heureDe, jourDe, parisVersIso, prochainLundi } from './libelles';

type Dialogue = 'pause' | 'reprise' | 'date' | 'dupliquer' | 'terminer' | 'arreter' | null;

/** Clés de rejeu : une par clic, gardées seulement tant que la réponse est perdue (on rejoue alors la même). */
type Geste = 'lancer' | 'arreter';
interface Cles {
  prendre: (geste: Geste) => string;
  oublier: (geste: Geste) => void;
}

export interface GestesCampagneProps {
  campagne: Campagne;
  /** Heure du serveur : « Demain 9:00 » s'en déduit. */
  maintenant: string;
  /** Instant local où `maintenant` a été reçu ; absent : l'ouverture de l'écran. Sert au décompte du délai d'annulation. */
  recuLe?: number | undefined;
  /** `ligne` : libellés courts dans un tableau ; `entete` : libellés complets en haut du suivi. */
  variante: 'ligne' | 'entete';
  /** Un lien d'ouverture placé avant les gestes (« Relire et valider », « Ouvrir »). */
  avant?: React.ReactNode;
  /** Préparation de la fiche : sert au texte du refus « préparation pas terminée ». Absente dans la liste. */
  preparation?: PreparationCampagne;
  /** UI-CAMP : campagne bloquée côté serveur. « Lancer » est désactivé et décrit par l'élément d'id `idRaison`. */
  blocage?: { idRaison: string } | null | undefined;
}

/** Quels gestes chaque statut permet. */
export function gestesPermis(statut: Campagne['statut']) {
  return {
    lancer: statut === 'programmee',
    pause: statut === 'en_cours',
    reprise: statut === 'en_pause',
    // Le serveur ne change la date que d'une campagne programmée.
    date: statut === 'programmee',
    // Même matrice que le serveur : une campagne programmée ne se termine pas (elle se lance ou s'arrête).
    terminer: statut === 'en_cours' || statut === 'en_pause',
    arreter: statut === 'programmee' || statut === 'en_cours' || statut === 'en_pause',
    dupliquer: true,
  };
}

const RESERVE = 'Réservé au propriétaire de l’espace.';
const REPLI_GESTE = 'Le geste n’a pas abouti. Rien n’a changé : réessayez dans un instant.';
const PERDU = `${GESTE_PERDU} Regardez l’état de la campagne : s’il n’a pas changé, recommencez.`;
const LANCER_HORS_LIGNE = 'Vous êtes hors ligne : rien n’est parti et la campagne n’est pas lancée. Cliquez de nouveau sur « Lancer » au retour de la connexion.';
const messageErreur = (e: unknown): string => (e instanceof LancementHorsLigne ? LANCER_HORS_LIGNE : reponsePerdue(e) ? PERDU : messageErreurServeur(e, REPLI_GESTE));

const TACTILE = 'max-md:h-11 max-md:text-sm';

export function GestesCampagne({ campagne, maintenant, recuLe, variante, avant, preparation = null, blocage = null }: GestesCampagneProps) {
  const [dialogue, setDialogue] = useState<Dialogue>(null);
  const [refus, setRefus] = useState<string | null>(null);
  const { lancer } = useGestesCampagne();
  const gardees = useRef<Partial<Record<Geste, string>>>({});
  const cles: Cles = {
    prendre: (g) => (gardees.current[g] ??= nouvelleCleIdempotence()),
    oublier: (g) => void delete gardees.current[g],
  };
  const lancerEnCours = useRef(false);
  const lancerCampagne = () => {
    if (lancerEnCours.current) return;
    lancerEnCours.current = true;
    setRefus(null);
    lancer.mutate(
      { id: String(campagne.id), cle: cles.prendre('lancer') },
      {
        onSuccess: (c) => {
          cles.oublier('lancer');
          toast.success(c.envoi_ferme ? `« ${campagne.nom} » est lancée. L’envoi réel est fermé : rien ne part.` : `« ${campagne.nom} » est lancée.`);
        },
        onError: (e) => {
          if (!reponsePerdue(e)) cles.oublier('lancer');
          setRefus(texteRefus(e, preparation) ?? messageErreur(e));
        },
        onSettled: () => {
          lancerEnCours.current = false;
        },
      },
    );
  };
  const permis = gestesPermis(campagne.statut);
  // Validée à l'instant : rien n'est préparé avant la fin du délai d'annulation, « Lancer » attend et dit jusqu'à quand.
  const [ouverture] = useState(() => Date.now());
  const finAnnulation = permis.lancer ? campagne.annulable_jusqua : null;
  const enDelai = (useResteAnnulation(finAnnulation, maintenant, recuLe ?? ouverture) ?? 0) > 0;
  const idDelai = useId();
  // D11 : le serveur réserve tous ces gestes au propriétaire ; grisés avec la raison, pas refusés après coup.
  const sansDroit = useMesPermissions().refuse('gererEspace');
  const idSansDroit = useId();
  const reserve = sansDroit ? { disabled: true, 'aria-describedby': idSansDroit, title: RESERVE } : {};
  const entete = variante === 'entete';
  const nom = (court: string) => (entete ? undefined : `${court} : ${campagne.nom}`);
  const fermer = () => setDialogue(null);
  // Double clic sur un geste : le second clic tombe sur la fenêtre qui vient de s'ouvrir (son fond, « Annuler »…). Il ne doit rien y faire.
  const ouvertLe = useRef(0);
  const ouvrir = (d: Dialogue) => {
    ouvertLe.current = Date.now();
    setDialogue(d);
  };
  const ignorerSecondClic = (e: React.MouseEvent) => {
    if (e.detail > 1 && Date.now() - ouvertLe.current < 800) {
      e.preventDefault();
      e.stopPropagation();
    }
  };
  const conteneur = useRef<HTMLDivElement>(null);
  // Après « Reprendre », le bouton disparaît : le focus passe à « Pause » (ou au groupe de gestes), jamais au vide.
  const apresReprise = () => {
    requestAnimationFrame(() => {
      const cible = conteneur.current?.querySelector<HTMLElement>('[data-geste="pause"]') ?? conteneur.current;
      cible?.focus();
    });
  };

  return (
    <>
      <div ref={conteneur} tabIndex={-1} className={cn('flex flex-wrap items-center gap-2 outline-none', entete ? 'justify-end' : 'justify-start')}>
        {avant}
        {permis.lancer ? (
          <Button className={TACTILE} iconLeft={<Rocket className="h-4 w-4" aria-hidden />} aria-label={nom('Lancer')} data-geste="lancer" disabled={sansDroit || blocage !== null || enDelai || lancer.isPending || lancer.isSuccess} aria-describedby={sansDroit ? idSansDroit : enDelai ? idDelai : blocage?.idRaison} loading={lancer.isPending} onClick={lancerCampagne}>
            Lancer
          </Button>
        ) : null}
        {permis.pause ? (
          <Button variant="secondary" size="md" className={TACTILE} iconLeft={<Pause className="h-4 w-4" aria-hidden />} aria-label={nom('Pause')} {...reserve} data-geste="pause" onClick={() => ouvrir('pause')}>
            {entete ? 'Mettre en pause' : 'Pause'}
          </Button>
        ) : null}
        {permis.reprise ? (
          <Button
            variant="secondary"
            size="md"
            className={TACTILE}
            iconLeft={<Play className="h-4 w-4" aria-hidden />}
            aria-label={nom('Reprendre')} {...reserve}
            onClick={() => ouvrir('reprise')}
          >
            Reprendre
          </Button>
        ) : null}
        {permis.date ? (
          <Button variant="secondary" size="md" className={TACTILE} iconLeft={<CalendarClock className="h-4 w-4" aria-hidden />} aria-label={nom('Changer la date')} {...reserve} onClick={() => ouvrir('date')}>
            Changer la date
          </Button>
        ) : null}
        <Button variant="secondary" size="md" className={TACTILE} iconLeft={<Copy className="h-4 w-4" aria-hidden />} aria-label={nom('Dupliquer')} {...reserve} onClick={() => ouvrir('dupliquer')}>
          Dupliquer
        </Button>
        {permis.terminer ? (
          <Button variant="ghost" size="md" className={TACTILE} iconLeft={<Square className="h-4 w-4" aria-hidden />} aria-label={nom('Terminer')} {...reserve} onClick={() => ouvrir('terminer')}>
            Terminer
          </Button>
        ) : null}
        {permis.arreter ? (
          <Button variant="ghost" size="md" className={TACTILE} iconLeft={<Ban className="h-4 w-4" aria-hidden />} aria-label={nom('Arrêter')} {...reserve} onClick={() => ouvrir('arreter')}>
            Arrêter
          </Button>
        ) : null}
        {enDelai && !sansDroit && finAnnulation ? (
          <p id={idDelai} className={cn('w-full text-sm text-slate-600', entete && 'text-right')}>
            {`« Lancer » sera possible à ${heureDe(finAnnulation)} : la validation peut encore être annulée jusque-là.`}
          </p>
        ) : null}
        {sansDroit ? <p id={idSansDroit} className={cn('w-full text-sm text-slate-600', entete && 'text-right')}>{RESERVE}</p> : null}
        {refus !== null ? (
          <p role="alert" className="w-full rounded-lg bg-rose-50 px-3 py-2 text-left text-sm text-rose-700">
            {refus}
            <LienDoubleAuth erreur={lancer.error} />
          </p>
        ) : null}
      </div>

      {dialogue !== null
        ? createPortal(
            <div className="contents" onClickCapture={ignorerSecondClic}>
              {dialogue === 'pause' ? <DialoguePause campagne={campagne} onClose={fermer} /> : null}
              {dialogue === 'reprise' ? <DialogueReprise campagne={campagne} onClose={fermer} onFait={apresReprise} /> : null}
              {dialogue === 'date' ? <DialogueDate campagne={campagne} maintenant={maintenant} onClose={fermer} /> : null}
              {dialogue === 'dupliquer' ? <DialogueDupliquer campagne={campagne} onClose={fermer} /> : null}
              {dialogue === 'terminer' ? <DialogueTerminer campagne={campagne} onClose={fermer} /> : null}
              {dialogue === 'arreter' ? <DialogueArreter campagne={campagne} cles={cles} onClose={fermer} /> : null}
            </div>,
            document.body,
          )
        : null}
    </>
  );
}

function PiedDialogue({ annuler, children }: { annuler: () => void; children: React.ReactNode }) {
  return (
    <>
      <Button variant="ghost" className={TACTILE} onClick={annuler}>
        Annuler
      </Button>
      {children}
    </>
  );
}

function Erreur({ erreur, perdu = PERDU }: { erreur: unknown; perdu?: string }) {
  if (!erreur) return null;
  return (
    <p role="alert" className="mt-3 rounded-lg bg-rose-50 px-3 py-2 text-sm text-rose-700">
      {reponsePerdue(erreur) ? perdu : texteRefus(erreur) ?? messageErreur(erreur)}
      <LienDoubleAuth erreur={erreur} />
    </p>
  );
}

function DialoguePause({ campagne, onClose }: { campagne: Campagne; onClose: () => void }) {
  const { pause } = useGestesCampagne();
  const retenue = useFermetureRetenue(pause.isPending, onClose, pause.isPaused);
  useConfirmeParRelecture(pause, campagne.statut === 'en_pause', () => { toast.success('C’est confirmé : la campagne est en pause.'); onClose(); });
  return (
    <Modal
      open
      onClose={retenue.fermer}
      size="sm"
      title="Mettre en pause ?"
      footer={
        <PiedDialogue annuler={retenue.fermer}>
          <Button className={TACTILE} loading={pause.isPending} onClick={() => pause.mutate(String(campagne.id), {
                onSuccess: () => {
                  toast.success(`« ${campagne.nom} » est en pause.`);
                  onClose();
                },
              })}>
            Mettre en pause
          </Button>
        </PiedDialogue>
      }
    >
      <p className="text-sm text-slate-700">
        <strong className="font-semibold text-slate-900">{campagne.nom}</strong> s’arrête tout de suite. Rien n’est perdu : reprise quand vous voulez.
      </p>
      <Erreur erreur={pause.error} />
      {retenue.avis}
    </Modal>
  );
}

function DialogueReprise({ campagne, onClose, onFait }: { campagne: Campagne; onClose: () => void; onFait: () => void }) {
  const { reprise } = useGestesCampagne();
  const retenue = useFermetureRetenue(reprise.isPending, onClose, reprise.isPaused);
  useConfirmeParRelecture(reprise, campagne.statut === 'en_cours', () => { toast.success('C’est confirmé : la campagne a repris.'); onClose(); onFait(); });
  return (
    <Modal
      open
      onClose={retenue.fermer}
      size="sm"
      title="Reprendre la campagne ?"
      footer={
        <PiedDialogue annuler={retenue.fermer}>
          <Button
            className={TACTILE}
            loading={reprise.isPending}
            onClick={() =>
              reprise.mutate(String(campagne.id), {
                onSuccess: () => {
                  toast.success(`« ${campagne.nom} » a repris : les envois repartent.`);
                  onClose();
                  onFait();
                },
              })
            }
          >
            Reprendre la campagne
          </Button>
        </PiedDialogue>
      }
    >
      <p className="text-sm text-slate-700">
        Les envois de <strong className="font-semibold text-slate-900">{campagne.nom}</strong> repartent dès que possible, dans les limites du jour.
      </p>
      {campagne.frein ? <p className="mt-2 rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-900">{campagne.frein.message}</p> : null}
      {campagne.pauses_frein ? <p className="mt-2 text-sm font-medium text-slate-900">Déjà mise en pause {campagne.pauses_frein} fois par le frein.</p> : null}
      <Erreur erreur={reprise.error} />
      {retenue.avis}
    </Modal>
  );
}

function DialogueTerminer({ campagne, onClose }: { campagne: Campagne; onClose: () => void }) {
  const { terminer } = useGestesCampagne();
  const retenue = useFermetureRetenue(terminer.isPending, onClose, terminer.isPaused);
  useConfirmeParRelecture(terminer, campagne.statut === 'terminee', () => { toast.success('C’est confirmé : la campagne est terminée.'); onClose(); });
  return (
    <Modal
      open
      onClose={retenue.fermer}
      size="sm"
      title="Terminer définitivement ?"
      footer={
        <PiedDialogue annuler={retenue.fermer}>
          <Button variant="destructive" className={TACTILE} loading={terminer.isPending} onClick={() => terminer.mutate(String(campagne.id), {
                onSuccess: () => {
                  toast.success(`« ${campagne.nom} » est terminée.`);
                  onClose();
                },
              })}>
            Terminer la campagne
          </Button>
        </PiedDialogue>
      }
    >
      <p className="text-sm text-slate-700">
        Plus aucun message ne partira pour <strong className="font-semibold text-slate-900">{campagne.nom}</strong>, relances comprises. Les réponses restent traitées.
      </p>
      <p className="mt-2 text-sm font-medium text-slate-900">
        Irréversible : les personnes déjà prévues ne recevront rien. <span className="font-normal text-slate-600">On ne peut pas la relancer (mais on peut la dupliquer).</span>
      </p>
      <Erreur erreur={terminer.error} />
      {retenue.avis}
    </Modal>
  );
}

function DialogueArreter({ campagne, cles, onClose }: { campagne: Campagne; cles: Cles; onClose: () => void }) {
  const { arreter } = useGestesCampagne();
  const retenue = useFermetureRetenue(arreter.isPending, onClose, arreter.isPaused);
  useConfirmeParRelecture(arreter, campagne.statut === 'arretee', () => { toast.success('C’est confirmé : la campagne est arrêtée.'); onClose(); });
  const enCours = useRef(false);
  const confirmer = () => {
    if (enCours.current) return;
    enCours.current = true;
    arreter.mutate(
      { id: String(campagne.id), cle: cles.prendre('arreter') },
      {
        onSuccess: () => {
          cles.oublier('arreter');
          toast.success(`« ${campagne.nom} » est arrêtée.`);
          onClose();
        },
        onError: (e) => {
          if (!reponsePerdue(e)) cles.oublier('arreter');
        },
        onSettled: () => {
          enCours.current = false;
        },
      },
    );
  };
  return (
    <Modal
      open
      onClose={retenue.fermer}
      size="sm"
      title="Arrêter définitivement ?"
      footer={
        <PiedDialogue annuler={retenue.fermer}>
          <Button variant="destructive" className={TACTILE} loading={arreter.isPending} onClick={confirmer}>
            Arrêter la campagne
          </Button>
        </PiedDialogue>
      }
    >
      <p className="text-sm text-slate-700">
        Plus aucun message ne partira pour <strong className="font-semibold text-slate-900">{campagne.nom}</strong>, relances comprises. Personne n’est supprimé : les inscriptions sont seulement fermées.
      </p>
      <p className="mt-2 text-sm font-medium text-slate-900">
        Irréversible : les personnes déjà prévues ne recevront rien. <span className="font-normal text-slate-600">On ne peut pas la relancer (mais on peut la dupliquer).</span>
      </p>
      <Erreur erreur={arreter.error} />
      {retenue.avis}
    </Modal>
  );
}

type ChoixDate = 'demain' | 'lundi' | 'autre';

/** Au niveau du module : défini dans le rendu, il serait recréé à chaque changement d'état et le clavier perdrait le focus. */
function OptionDate({ id, choix, onChoisir, children }: { id: ChoixDate; choix: ChoixDate; onChoisir: (c: ChoixDate) => void; children: React.ReactNode }) {
  return (
    <Button variant={choix === id ? 'primary' : 'secondary'} className={TACTILE} aria-pressed={choix === id} onClick={() => onChoisir(id)}>
      {children}
    </Button>
  );
}

/** Au niveau du module, pour la même raison que `OptionDate`. */
function Case({ valeur, onChange, children }: { valeur: boolean; onChange: (v: boolean) => void; children: React.ReactNode }) {
  return (
    <label className="flex min-h-9 items-center gap-2 text-sm text-slate-700 max-md:min-h-11">
      <input type="checkbox" checked={valeur} onChange={(e) => onChange(e.target.checked)} className="h-4 w-4 rounded border-slate-300" />
      {children}
    </label>
  );
}

function DialogueDate({ campagne, maintenant, onClose }: { campagne: Campagne; maintenant: string; onClose: () => void }) {
  const { date } = useGestesCampagne();
  const retenue = useFermetureRetenue(date.isPending, onClose, date.isPaused);
  const aujourdhui = jourDe(maintenant);
  const demain = parisVersIso(ajouterJours(aujourdhui, 1), '09:00');
  const lundi = parisVersIso(prochainLundi(aujourdhui), '09:00');
  const [choix, setChoix] = useState<ChoixDate>('demain');
  const [jour, setJour] = useState(ajouterJours(aujourdhui, 2));
  const [heure, setHeure] = useState('09:00');
  // `le` est nul tant que le jour ou l'heure est vidé : on calcule `valide` d'abord, rien ne plante.
  const le = choix === 'demain' ? demain : choix === 'lundi' ? lundi : parisVersIso(jour, heure);
  // Mêmes bornes que le serveur : à venir, et 90 jours au plus.
  const dernierJour = ajouterJours(aujourdhui, 90);
  const ecart = le === null ? null : new Date(le).getTime() - new Date(maintenant).getTime();
  const valide = ecart !== null && (choix !== 'autre' || (ecart > 0 && ecart <= 90 * 86_400_000));

  return (
    <Modal
      open
      onClose={retenue.fermer}
      size="sm"
      title="Changer la date"
      description={`${campagne.nom} · liste et messages inchangés.`}
      footer={
        <PiedDialogue annuler={retenue.fermer}>
          <Button
            className={TACTILE}
            disabled={!valide}
            loading={date.isPending}
            onClick={() =>
              le !== null &&
              date.mutate(
                { id: String(campagne.id), le },
                {
                  onSuccess: () => {
                    toast.success(`Nouvelle date enregistrée : ${dateRelative(le, maintenant)}.`);
                    onClose();
                  },
                },
              )
            }
          >
            Reprogrammer
          </Button>
        </PiedDialogue>
      }
    >
      <div className="flex flex-wrap gap-2">
        <OptionDate id="demain" choix={choix} onChoisir={setChoix}>
          Demain 9:00
        </OptionDate>
        <OptionDate id="lundi" choix={choix} onChoisir={setChoix}>
          Lundi 9:00
        </OptionDate>
        <OptionDate id="autre" choix={choix} onChoisir={setChoix}>
          Autre…
        </OptionDate>
      </div>
      {choix === 'autre' ? (
        <div className="mt-3 grid grid-cols-2 gap-3">
          <label className="text-sm font-medium text-slate-700">
            Jour
            <input type="date" value={jour} min={aujourdhui} max={dernierJour} onChange={(e) => setJour(e.target.value)} className="mt-1 h-9 w-full rounded-lg border border-slate-300 bg-white px-2 text-base md:text-sm max-md:h-11" />
          </label>
          <label className="text-sm font-medium text-slate-700">
            Heure
            <input type="time" value={heure} onChange={(e) => setHeure(e.target.value)} className="mt-1 h-9 w-full rounded-lg border border-slate-300 bg-white px-2 text-base md:text-sm max-md:h-11" />
          </label>
        </div>
      ) : le !== null ? (
        <p className="mt-3 text-sm text-slate-600">Date demandée : {dateRelative(le, maintenant)}.</p>
      ) : null}
      {choix === 'autre' && !valide ? (
        <p className="mt-2 text-sm text-slate-500">Choisissez un jour et une heure à venir, 90 jours au plus.</p>
      ) : null}
      <Erreur erreur={date.error} />
      {retenue.avis}
    </Modal>
  );
}

function DialogueDupliquer({ campagne, onClose }: { campagne: Campagne; onClose: () => void }) {
  const { dupliquer } = useGestesCampagne();
  const retenue = useFermetureRetenue(dupliquer.isPending, onClose, dupliquer.isPaused);
  const naviguer = useNavigate();
  const [nom, setNom] = useState(`${campagne.nom} (copie)`);
  const [garderCible, setGarderCible] = useState(true);
  const [garderMessages, setGarderMessages] = useState(true);
  const [exclure, setExclure] = useState(true);
  // Sans choix du pilote, la même cible propose « la même campagne ».
  const [choix, setChoix] = useState<boolean | null>(null);
  const meme = choix ?? garderCible;
  const groupe = useId();
  const choisir = (valeur: boolean, libelle: string) => (
    <label className="flex min-h-9 items-center gap-2 text-sm text-slate-700 max-md:min-h-11">
      <input type="radio" name={groupe} checked={meme === valeur} onChange={() => setChoix(valeur)} className="h-4 w-4 border-slate-300" />
      {libelle}
    </label>
  );

  return (
    <Modal
      open
      onClose={retenue.fermer}
      size="sm"
      title="Dupliquer la campagne"
      footer={
        <PiedDialogue annuler={retenue.fermer}>
          <Button
            className={TACTILE}
            disabled={nom.trim() === ''}
            loading={dupliquer.isPending}
            onClick={() =>
              dupliquer.mutate(
                { id: String(campagne.id), corps: { nom: nom.trim(), garder_cible: garderCible, garder_messages: garderMessages, exclure_deja_recus: exclure, meme_campagne: meme } },
                {
                  onSuccess: (copie) => {
                    toast.success(`La copie « ${copie.nom} » est créée en brouillon.`);
                    onClose();
                    void naviguer({ to: '/envoi/campagnes/$campagneId', params: { campagneId: String(copie.id) } });
                  },
                },
              )
            }
          >
            Créer la copie (brouillon)
          </Button>
        </PiedDialogue>
      }
    >
      <label className="block text-sm font-medium text-slate-700">
        Nom de la copie
        <input value={nom} onChange={(e) => setNom(e.target.value)} className="mt-1 h-9 w-full rounded-lg border border-slate-300 bg-white px-3 text-base md:text-sm max-md:h-11" />
      </label>
      <fieldset className="mt-3">
        <legend className="text-sm font-medium text-slate-700">Cette copie est…</legend>
        {choisir(true, 'La même campagne, pour les nouveaux')}
        {choisir(false, 'Une autre campagne')}
        <p className="text-sm text-slate-500">
          {meme ? 'Les entreprises qui ont déjà reçu cette campagne ne la recevront pas une seconde fois.' : 'Elle pourra écrire aux entreprises qui ont déjà reçu la campagne d’origine, une fois passé le délai entre deux campagnes.'}
        </p>
      </fieldset>
      <div className="mt-3 space-y-1">
        <Case valeur={garderCible} onChange={setGarderCible}>
          Garder la même cible (recalculée)
        </Case>
        <Case valeur={garderMessages} onChange={setGarderMessages}>
          Garder les messages
        </Case>
        <CaseDejaRecus libelle="Exclure ceux qui ont déjà reçu" valeur={exclure} onChange={setExclure} />
      </div>
      <Erreur erreur={dupliquer.error} perdu={`${GESTE_PERDU} Regardez la liste des campagnes avant de recommencer.`} />
      {retenue.avis}
    </Modal>
  );
}
