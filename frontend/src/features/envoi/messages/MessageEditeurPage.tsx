/**
 * Éditeur d'un message type : objet, texte simple, blocs
 * réutilisables, aperçu réel, contrôleur de contenu, versions. Lot DM2-ASS.
 *
 * On n'écrase jamais : « Enregistrer la version » ajoute une version, les
 * anciennes restent. Une version doit être validée pour servir en campagne.
 */
import { useEffect, useRef, useState } from 'react';
import { flushSync } from 'react-dom';
import { Link, useBlocker, useNavigate, useParams } from '@tanstack/react-router';
import { Send } from 'lucide-react';
import { toast } from 'sonner';
import { Button, Modal, PageHeader, QueryErrorState, RelecturePerdue, Skeleton } from '@/components/ui';
import { CREATION_PERDUE, GESTE_PERDU, qualifierErreur, reponsePerdue } from '@/lib/api';
import { NOM_DU_PRODUIT, useProduitCourant } from '@/features/socle/produit/useProduitCourant';
import { Bloc, BoutonRaisonne, CHAMP } from '../creation/composants';
import { ESSAIS_FERMES } from '../composants/EssaisFermes';
import { NoteProprietaire } from '../composants/NoteProprietaire';
import { useContexte, useGestesMessages, useMessagesTypes, useMessageType, type MessageTypeEtat } from '../creation/api';
import { ApercuMessage } from './composants/ApercuMessage';
import { BlocsReutilisables } from './composants/BlocsReutilisables';
import { ControlesMessage } from './composants/ControlesMessage';
import { StatutMessage } from './composants/StatutMessage';
import { ListeACorriger } from './composants/ListeACorriger';
import { VersionsMessage } from './composants/VersionsMessage';

interface Brouillon {
  nom: string;
  objet: string;
  corps: string;
}

function depuisMessage(m: MessageTypeEtat | null, corpsPropose: string): Brouillon {
  if (m === null) return { nom: 'Nouveau message', objet: '', corps: corpsPropose };
  const v = m.versions.find((x) => x.numero === m.version_courante) ?? m.versions[m.versions.length - 1]!;
  return { nom: m.nom, objet: v.objet, corps: v.corps };
}

const QUITTER = 'Ce message n’est pas enregistré. Si vous quittez cette page, votre texte sera perdu. Quitter quand même ?';

function Editeur({
  message,
  onModifie,
  corpsPropose,
  occupe,
  fige,
  onEnregistrer,
  onRestaurer,
  onValider,
  onArchiver,
  onCopier,
  retourInfo,
}: {
  message: MessageTypeEtat | null;
  /** Du texte tapé n'est pas enregistré : quitter la page demande confirmation. */
  onModifie: (modifie: boolean) => void;
  /** Texte d'un nouveau message, écrit par le serveur ; vide s'il n'a pas pu être lu. */
  corpsPropose: string;
  occupe: boolean;
  /** Envoi ou relecture de CE message en cours : ce qui serait tapé serait perdu à la réponse. */
  fige: boolean;
  onEnregistrer: (b: Brouillon) => void;
  onRestaurer: (numero: number) => void;
  onValider: (numero: number) => void;
  onArchiver: () => void;
  /** Repartir d'un message archivé : un nouveau message, avec son dernier texte. */
  onCopier: () => void;
  retourInfo: string | null;
}) {
  const [b, setB] = useState<Brouillon>(() => depuisMessage(message, corpsPropose));
  const [aArchiver, setAArchiver] = useState(false);
  const archive = message?.statut === 'archive';
  const zoneTexte = useRef<HTMLTextAreaElement>(null);
  const blocs = useMessagesTypes(false);
  const propre = depuisMessage(message, corpsPropose);
  const touche = JSON.stringify(b) !== JSON.stringify(propre);
  const modifie = message === null || touche;
  useEffect(() => { onModifie(touche); return () => { onModifie(false); }; }, [touche, onModifie]);
  const maj = (patch: Partial<Brouillon>) => { setB((x) => ({ ...x, ...patch })); };

  const inserer = (texte: string) => {
    const z = zoneTexte.current;
    const debut = z?.selectionStart ?? b.corps.length;
    const fin = z?.selectionEnd ?? debut;
    // Rendu tout de suite : le curseur se place après le texte inséré, prêt pour la suite.
    flushSync(() => { maj({ corps: `${b.corps.slice(0, debut)}${texte}${b.corps.slice(fin)}` }); });
    z?.focus();
    z?.setSelectionRange(debut + texte.length, debut + texte.length);
  };

  const saisie = { nom: b.nom, objet: b.objet, objet_b: null, corps: b.corps, bloc_information: true };
  const numeroSuivant = message ? message.version_courante + 1 : 1;

  return (
    <div>
      <div className="mb-4 flex flex-wrap items-center gap-2" role="group" aria-label="Actions du message">
        <BoutonRaisonne variant="secondary" raison={ESSAIS_FERMES} iconLeft={<Send className="h-4 w-4" aria-hidden />}>M’envoyer un test</BoutonRaisonne>
        {archive ? null : <Button droit="gererEspace" variant="primary" loading={occupe} disabled={!modifie || b.objet.trim() === ''} onClick={() => { onEnregistrer(b); }}>
          Enregistrer la version
        </Button>}
        {message && !archive ? (
          <Button droit="gererEspace" variant="ghost" loading={occupe} onClick={() => { setAArchiver(true); }}>Archiver</Button>
        ) : null}
        {message && archive ? (
          <Button droit="gererEspace" variant="primary" loading={occupe} onClick={onCopier}>Créer une copie</Button>
        ) : null}
        {modifie && message ? <span className="text-sm text-slate-600">Version {numeroSuivant} à enregistrer (la v{message.version_courante} est gardée).</span> : null}
      </div>
      {retourInfo ? <p role="status" className="mb-3 rounded-lg bg-emerald-50 p-3 text-sm text-slate-900 ring-1 ring-emerald-200">{retourInfo}</p> : null}
      <NoteProprietaire quoi="Seul le propriétaire de l’espace peut écrire, valider ou archiver un message." />
      {archive ? <p role="note" className="mb-3 rounded-lg bg-slate-50 p-3 text-sm text-slate-800 ring-1 ring-slate-200">Ce message est archivé : il ne se modifie plus et ne revient pas. Pour le réutiliser, créez une copie.</p> : null}

      {message ? <ListeACorriger motifs={message.a_corriger} titre={`La version ${message.version_courante} ne peut pas partir. Elle n’a pas été changée : corrigez le texte, puis enregistrez une nouvelle version.`} /> : null}

      <div className="grid gap-4 lg:grid-cols-2">
        <fieldset disabled={fige || archive} className="min-w-0 space-y-4">
          <Bloc titre={message ? `Message · v${message.version_courante}` : 'Nouveau message'} etiquette="Message">
            <div className="space-y-4">
              <div>
                <label htmlFor="msg-nom" className="mb-1 block text-xs font-medium text-slate-600">Nom du message type</label>
                <input id="msg-nom" type="text" className={CHAMP} value={b.nom} readOnly={message !== null} aria-describedby={message ? 'msg-nom-aide' : undefined} onChange={(e) => { maj({ nom: e.target.value }); }} />
                {message ? <span id="msg-nom-aide" className="mt-1 block text-sm text-slate-600">Le nom ne change plus une fois le message créé.</span> : null}
              </div>
              <div>
                <label htmlFor="msg-objet" className="mb-1 block text-xs font-medium text-slate-600">Objet</label>
                <input id="msg-objet" type="text" className={CHAMP} value={b.objet} onChange={(e) => { maj({ objet: e.target.value }); }} />
              </div>
              <div>
                <label htmlFor="msg-texte" className="mb-1 block text-xs font-medium text-slate-600">Texte</label>
                <textarea
                  id="msg-texte"
                  ref={zoneTexte}
                  rows={10}
                  aria-describedby="msg-texte-aide"
                  className="w-full rounded-lg bg-white px-3 py-2 text-base md:text-sm text-slate-900 ring-1 ring-slate-200 focus:outline-none focus:ring-2 focus:ring-produit"
                  value={b.corps}
                  onChange={(e) => { maj({ corps: e.target.value }); }}
                />
                <span id="msg-texte-aide" className="mt-1 block text-sm text-slate-600">Texte simple. Pas de pièce jointe en prospection : elle est refusée.</span>
              </div>
              <p role="note" className="rounded-xl bg-slate-50 p-3 text-sm text-slate-600 ring-1 ring-slate-200">
                <strong className="block text-sm font-semibold text-slate-900">Bloc d’information (art. 14) et lien de désinscription</strong>
                Toujours ajoutés sous le message, sans exception : ils disent qui écrit, pourquoi, et comment ne plus recevoir de messages.
              </p>
            </div>
          </Bloc>
          <BlocsReutilisables blocs={blocs.data?.blocs ?? []} onInserer={inserer} />
        </fieldset>

        <div className="min-w-0 space-y-4">
          <ApercuMessage objet={b.objet} corps={b.corps} blocInformation />
          <ControlesMessage saisie={saisie} />
          {message && !archive ? <VersionsMessage message={message} occupe={occupe} onRestaurer={onRestaurer} onValider={onValider} /> : null}
        </div>
      </div>

      {message ? (
        <Modal
          open={aArchiver}
          onClose={() => { setAArchiver(false); }}
          size="sm"
          title="Archiver ce message ?"
          footer={
            <>
              <Button variant="ghost" onClick={() => { setAArchiver(false); }}>Annuler</Button>
              <Button variant="destructive" onClick={() => { setAArchiver(false); onArchiver(); }}>Archiver le message</Button>
            </>
          }
        >
          <p className="text-sm text-slate-700">
            <strong className="font-semibold text-slate-900">{message.nom}</strong> ne servira plus dans les nouvelles campagnes. L’archivage ne peut pas être annulé.{touche ? ' Votre texte non enregistré sera perdu.' : ''}
          </p>
        </Modal>
      ) : null}
    </div>
  );
}

export function MessageEditeurPage() {
  const produit = useProduitCourant();
  const { messageId } = useParams({ strict: false });
  const navigate = useNavigate();
  const nouveau = messageId === undefined || messageId === 'nouveau';
  const lecture = useMessageType(nouveau ? null : (messageId ?? null));
  const contexte = useContexte();
  // L'éditeur relit ce contexte à chaque ouverture : une panne ne doit plus le refermer, sinon il se rouvre et redemande sans fin.
  const interdit = contexte.isError && qualifierErreur(contexte.error).nature === 'refus';
  const [contexteRepondu, setContexteRepondu] = useState(false);
  if (!contexteRepondu && !contexte.isPending && !interdit) setContexteRepondu(true);
  const gestes = useGestesMessages();
  // L'écran n'est pas remonté d'un message à l'autre : chaque annonce porte son message, et se perd quand on en ouvre un autre.
  const ici = nouveau ? 'nouveau' : messageId;
  const affiche = useRef<string | null>(ici);
  useEffect(() => { affiche.current = ici; return () => { affiche.current = null; }; }, [ici]);
  const [annonce, setAnnonce] = useState<{ de: string; ton: 'info' | 'erreur'; texte: string } | null>(null);
  const [vu, setVu] = useState(ici);
  if (vu !== ici) {
    setVu(ici);
    if (annonce !== null && annonce.de !== ici) setAnnonce(null);
  }
  const info = annonce?.de === ici && annonce.ton === 'info' ? annonce.texte : null;
  const erreur = annonce?.de === ici && annonce.ton === 'erreur' ? annonce.texte : null;
  const occupe = gestes.creer.isPending || gestes.enregistrer.isPending || gestes.restaurer.isPending || gestes.valider.isPending || gestes.archiver.isPending;
  const message = nouveau ? null : (lecture.data ?? null);
  const [perdu, setPerdu] = useState<string | null>(null);
  const envoiDici = nouveau ? gestes.creer.isPending : [gestes.enregistrer, gestes.restaurer, gestes.valider, gestes.archiver].some((g) => g.isPending && g.variables?.id === messageId);
  const fige = envoiDici || (perdu === ici && lecture.isFetching);

  // Texte tapé et pas enregistré : le retour arrière ou un lien demande avant de le perdre. Pendant un envoi, il est déjà parti.
  const aPerdre = useRef(false);
  const [noterModifie] = useState(() => (modifie: boolean) => { aPerdre.current = modifie; });
  useBlocker({
    enableBeforeUnload: () => aPerdre.current,
    shouldBlockFn: ({ current, next }) => current.pathname !== next.pathname && aPerdre.current && !envoiDici && !window.confirm(QUITTER),
  });

  const effacerErreur = () => { setPerdu(null); setAnnonce((a) => (a?.ton === 'erreur' ? null : a)); };
  /** Réponse arrivée quand un autre message est affiché : elle se dit à part, avec le nom du sien. */
  const dire = (de: string, nom: string, ton: 'info' | 'erreur', texte: string) => {
    if (affiche.current === de) setAnnonce({ de, ton, texte });
    else (ton === 'erreur' ? toast.error : toast.success)(`« ${nom} » : ${texte}`);
  };
  const surErreur = (de: string, nom: string) => (e: unknown) => {
    if (reponsePerdue(e)) {
      setPerdu(de);
      dire(de, nom, 'erreur', de === 'nouveau' ? CREATION_PERDUE.replace('la liste', '« Tous les messages types »') : `${GESTE_PERDU} Regardez les versions et l’état du message avant de recommencer.`);
      return;
    }
    const corps = (e as { response?: { data?: { message?: string; details?: { contenu?: string[] } } } }).response?.data;
    dire(de, nom, 'erreur', corps?.details?.contenu?.join(' ') ?? corps?.message ?? 'Le geste n’a pas pu être fait. Réessayez dans un instant.');
  };

  const enregistrer = (b: Brouillon) => {
    effacerErreur();
    const saisie = { nom: b.nom, objet: b.objet, objet_b: null, corps: b.corps, bloc_information: true };
    if (message === null) {
      gestes.creer.mutate(saisie, {
        onSuccess: (m) => {
          const texte = 'Version 1 enregistrée. Validez-la pour pouvoir l’utiliser dans une campagne.';
          // Parti sur un autre message entre-temps : on ne l'en retire pas.
          if (affiche.current !== 'nouveau') { dire(m.id, b.nom, 'info', texte); return; }
          setAnnonce({ de: m.id, ton: 'info', texte });
          aPerdre.current = false;
          void navigate({ to: '/envoi/campagnes/messages/$messageId', params: { messageId: m.id }, replace: true });
        },
        onError: surErreur('nouveau', b.nom),
      });
      return;
    }
    gestes.enregistrer.mutate(
      { id: message.id, saisie },
      {
        onSuccess: (m) => { dire(message.id, message.nom, 'info', `Version ${m.version_courante} enregistrée (la version ${m.version_courante - 1} est gardée).`); },
        onError: surErreur(message.id, message.nom),
      },
    );
  };

  const entete = (
    <PageHeader
      title={message ? message.nom : nouveau ? 'Nouveau message' : 'Message type'}
      surTitre={NOM_DU_PRODUIT[produit]}
      badge={message ? <StatutMessage statut={message.statut} /> : undefined}
      subtitle={<>Objet, texte, aperçu réel, <strong className="font-semibold text-slate-700">contrôles au vert</strong>. <Link to="/envoi/campagnes/messages" className="text-produit underline">Tous les messages types</Link></>}
    />
  );

  // Relecture perdue : l'éditeur reste, avec le texte tapé.
  if (!nouveau && lecture.isError && (lecture.data === undefined || !reponsePerdue(lecture.error))) {
    return (
      <div>
        {entete}
        <QueryErrorState error={lecture.error} contexte="ce message type" onRetry={() => { void lecture.refetch(); }} />
      </div>
    );
  }
  if (nouveau && interdit) {
    return (
      <div>
        {entete}
        <QueryErrorState error={contexte.error} contexte="la création d’un message" onRetry={() => { void contexte.refetch(); }} />
      </div>
    );
  }
  if (nouveau ? !contexteRepondu : lecture.isPending) {
    return (
      <div>
        {entete}
        <div role="status" aria-label="Chargement en cours" className="grid gap-4 lg:grid-cols-2">
          <Skeleton className="h-96 w-full" />
          <Skeleton className="h-96 w-full" />
        </div>
      </div>
    );
  }

  return (
    <div>
      {entete}
      {!nouveau && lecture.isError ? <RelecturePerdue onRetry={() => { void lecture.refetch(); }} /> : null}
      {erreur ? <p role="alert" className="mb-3 rounded-lg bg-rose-50 p-3 text-sm text-rose-800 ring-1 ring-rose-200">{erreur}</p> : null}
      <Editeur
        key={`${message?.id ?? 'nouveau'}:${message?.version_courante ?? 0}:${message?.versions.length ?? 0}`}
        message={message}
        onModifie={noterModifie}
        corpsPropose={contexte.data?.corps_propose ?? ''}
        occupe={occupe || fige}
        fige={fige}
        retourInfo={info}
        onEnregistrer={enregistrer}
        onRestaurer={(numero) => {
          effacerErreur();
          if (message) gestes.restaurer.mutate({ id: message.id, numero }, { onSuccess: (m) => { dire(message.id, message.nom, 'info', `La version ${numero} est restaurée : c’est la version ${m.version_courante}.`); }, onError: surErreur(message.id, message.nom) });
        }}
        onValider={(numero) => {
          effacerErreur();
          if (message) gestes.valider.mutate({ id: message.id, numero }, { onSuccess: () => { dire(message.id, message.nom, 'info', `La version ${numero} est validée : elle peut servir dans une campagne.`); }, onError: surErreur(message.id, message.nom) });
        }}
        onArchiver={() => {
          effacerErreur();
          if (message) gestes.archiver.mutate({ id: message.id, archive: true }, { onSuccess: () => { dire(message.id, message.nom, 'info', 'Message archivé : il n’apparaît plus dans les choix, mais rien n’est perdu.'); }, onError: surErreur(message.id, message.nom) });
        }}
        onCopier={() => {
          effacerErreur();
          if (message === null) return;
          const v = message.versions.find((x) => x.numero === message.version_courante) ?? message.versions[message.versions.length - 1]!;
          const nom = `${message.nom.slice(0, 190)} (copie)`;
          gestes.creer.mutate({ nom, objet: v.objet, objet_b: null, corps: v.corps, bloc_information: true }, {
            onSuccess: (m) => {
              toast.success(`« ${nom} » est créé. Validez-le pour l’utiliser dans une campagne.`);
              if (affiche.current === message.id) void navigate({ to: '/envoi/campagnes/messages/$messageId', params: { messageId: m.id } });
            },
            onError: surErreur(message.id, message.nom),
          });
        }}
      />
    </div>
  );
}
