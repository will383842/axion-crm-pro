/**
 * ENV-L5B (écran) — messages retenus par le contrôle des liens : pourquoi (en français simple), quels sites, le geste
 * « Autoriser ces liens » et la trace des autorisations. Le serveur décide de tout (`peut_autoriser`, `autorisable`, hôtes
 * exacts) : l'écran n'en recalcule rien. La confirmation forte est la fenêtre commune, ouverte par `api.ts`.
 */
import { useId, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { toast } from 'sonner';
import { ShieldCheck } from 'lucide-react';
import { isAxiosError } from 'axios';
import { Button, Card, EmptyState, Modal, QueryErrorState, Skeleton, StatusPill } from '@/components/ui';
import { useMesPermissions } from '@/lib/permissions';
import { MESSAGE_REFUS } from '@/lib/api';
import { messageErreur } from '../../infrastructure/composants/format';
import { useAutoriserLiens, type LiensCampagne, type LiensRetenus as Groupe, type useLiensCampagne } from '../api';
import { dateRelative, nombre } from './libelles';

const TACTILE = 'max-md:h-11 max-md:text-sm';
const MOTIF_MIN = 10;
const MOTIF_MAX = 500;

type Motif = Groupe['motifs'][number];
type Raison = NonNullable<Groupe['raison_refus']>;

const entre = (hote: string | null) => (hote === null ? '' : ` (${hote})`);

/** Une phrase par code de motif ; le code brut ne s'affiche jamais. Un code ajouté au contrat sans phrase ici ne compile pas. */
const PHRASE_MOTIF: Record<Motif['code'], (hote: string | null) => string> = {
  premier_message: () => 'Il y a un lien dans le premier message envoyé à une personne qui ne vous connaît pas encore.',
  hors_domaine: (h) => `Un lien mène vers ${h ?? 'un site'}, qui n’est pas votre domaine d’envoi.`,
  site_principal: (h) => `Le message renvoie vers votre site principal${entre(h)}.`,
  raccourcisseur: (h) => `${h ?? 'Un site'} raccourcit les liens : la vraie destination est cachée.`,
  traqueur: (h) => `Un lien passe par un outil de suivi${entre(h)} au lieu d’aller droit au but.`,
  liste_noire: (h) => `${h ?? 'Un site'} est signalé sur une liste noire.`,
  illisible: (h) => `Un lien est illisible ou ne donne qu’une adresse en chiffres${entre(h)}.`,
  variable: () => 'Un champ personnalisé du message fabrique un lien.',
  hote_suspendu: (h) => `${h ?? 'Un site'} est sur une liste noire.`,
  lien_injoignable: (h) => `${h ?? 'Un site'} ne répond pas.`,
  controle_en_attente: (h) => `${h ?? 'Un site'} n’a pas de contrôle récent.`,
  champ_a_corriger: () => 'Un champ du message est mal écrit (par exemple une accolade seule) : il n’est pas parti pour ne pas arriver tel quel.',
  autre: () => 'Le message a aussi un défaut qui ne vient pas de ses liens.',
};

const PHRASE_REFUS: Record<Raison, (site: string) => string> = {
  site_principal: (site) => `Un lien vers le site principal (${site}) reste refusé, même autorisé. Retirez-le du message.`,
  hotes_incertains: () => 'Les sites visés changent d’un destinataire à l’autre ou ne se lisent pas : ces liens ne peuvent pas être autorisés. Écrivez une adresse fixe.',
  motif_interdit: () => 'Ces liens ne peuvent jamais être autorisés. Corrigez le message.',
  hote_suspendu: () => 'Départs suspendus. Une fois le site sorti de la liste noire, un opérateur de la plateforme lève la suspension à la main.',
  lien_injoignable: () => 'Rien à autoriser : les messages repartiront seuls dès que le site répondra. Si cela dure, vérifiez son adresse.',
  controle_en_attente: () => 'Rien à corriger : les messages repartiront seuls dès que le site aura été contrôlé.',
};

/**
 * La phrase de refus d'un groupe. La raison ne dit que l'état du site : un motif de contenu présent À CÔTÉ retiendra encore les
 * messages quand le site ira mieux, et une surveillance éteinte empêche la reprise.
 */
function phraseRefus(g: Groupe, liens: LiensCampagne): string {
  const a = (...codes: Array<Motif['code']>) => g.motifs.some((m) => codes.includes(m.code));
  if (g.raison_refus === 'hote_suspendu' && !liens.surveillance_active) {
    return 'Départs suspendus. La surveillance des listes noires est éteinte : la reprise attend qu’elle soit rallumée et qu’un contrôle montre le site sorti de la liste. Un opérateur de la plateforme lève ensuite la suspension à la main.';
  }
  if (g.raison_refus === 'lien_injoignable' || g.raison_refus === 'controle_en_attente') {
    if (a('site_principal')) return PHRASE_REFUS.site_principal(liens.site_principal);
    if (a('hors_domaine', 'premier_message')) {
      const attente = g.raison_refus === 'lien_injoignable' ? 'que le site réponde' : 'que le site ait été contrôlé';
      return `Les messages ne repartiront pas seuls. Attendez ${attente} : une fois cela fait, il faudra encore autoriser ces liens.`;
    }
  }
  if (a('champ_a_corriger')) return 'Ces messages ne partiront pas. Corrigez le message type, puis créez une nouvelle campagne.';
  return PHRASE_REFUS[g.raison_refus ?? 'motif_interdit'](liens.site_principal);
}

/** L'étiquette du groupe : attendre n'est pas « non autorisable ». */
function Etat({ groupe: g }: { groupe: Groupe }) {
  if (g.autorise) return <StatusPill tone="success">Autorisés</StatusPill>;
  if (g.autorisable) return <StatusPill tone="warning">À décider</StatusPill>;
  if (g.raison_refus === 'hote_suspendu') return <StatusPill tone="danger">Suspendus</StatusPill>;
  if (g.raison_refus === 'lien_injoignable' || g.raison_refus === 'controle_en_attente') return <StatusPill tone="warning">En attente</StatusPill>;
  return <StatusPill tone="danger">Non autorisables</StatusPill>;
}

/** Refus 403 que le serveur écrit en français pour CE geste ; tout autre 403 (droits, parfois en anglais) devient la phrase commune. */
const REFUS_DU_GESTE = new Set(['operateur_requis', 'jeton_refuse', 'double_auth_requise', 'confirmation_requise', 'confirmation_refusee']);

function messageAutorisation(erreur: unknown): string {
  const code = isAxiosError(erreur) ? (erreur.response?.data as { error?: unknown } | undefined)?.error : undefined;
  if (isAxiosError(erreur) && erreur.response?.status === 403 && !(typeof code === 'string' && REFUS_DU_GESTE.has(code))) return MESSAGE_REFUS;
  return messageErreur(erreur, 'L’autorisation n’a pas abouti. Rechargez la page avant de réessayer.');
}

const messages = (n: number) => `${nombre(n)} ${n > 1 ? 'messages retenus' : 'message retenu'}`;
const nomEtape = (etape: number) => (etape === 1 ? 'Premier message' : `Message ${etape}`);

/** Mention imposée, écrite une seule fois : le nom du fichier est celui que l'exploitant ouvre sur le serveur d'envoi. */
function SansEffet() {
  return <>Une autorisation est sans effet tant que l’hôte n’est pas autorisé sur le serveur d’envoi (limites.json).</>;
}

function Sites({ hotes }: { hotes: string[] }) {
  if (hotes.length === 0) return <span>non lisibles</span>;
  return <span className="[overflow-wrap:anywhere] font-medium text-slate-900">{hotes.join(', ')}</span>;
}

/** Au-dessus des onglets : dit combien de messages attendent encore une décision sur leurs liens. */
export function BandeauLiens({ liens, onVoir }: { liens: LiensCampagne | undefined; onVoir: () => void }) {
  const n = liens?.retenus.filter((g) => !g.autorise).reduce((somme, g) => somme + g.messages, 0) ?? 0;
  if (n === 0) return null;
  return (
    <div data-testid="bandeau-liens" role="status" className="mb-4 flex flex-wrap items-center justify-between gap-2 rounded-lg bg-amber-50 px-4 py-2 text-sm text-amber-900">
      <p>
        <strong className="font-semibold">{messages(n)}</strong> à cause de leurs liens. Personne n’est écarté.
      </p>
      <Button variant="secondary" size="sm" className={TACTILE} onClick={onVoir}>
        Voir les liens
      </Button>
    </div>
  );
}

function CarteGroupe({ groupe: g, liens, onAutoriser }: { groupe: Groupe; liens: LiensCampagne; onAutoriser: () => void }) {
  const sansDroit = useMesPermissions().refuse('gererEspace');
  return (
    <li aria-label={`${nomEtape(g.etape)} : ${messages(g.messages)}`}>
      <Card className="p-4">
        <div className="flex flex-wrap items-start justify-between gap-3">
          <div className="min-w-0">
            <h3 className="flex flex-wrap items-center gap-2 text-sm font-semibold text-slate-900">
              {nomEtape(g.etape)} · {messages(g.messages)}
              <Etat groupe={g} />
            </h3>
            <p className="mt-1 text-xs text-slate-500">
              Depuis : {dateRelative(g.retenu_depuis, liens.maintenant)} · nouvel essai : {dateRelative(g.prochain_essai_le, liens.maintenant)}
            </p>
          </div>
          {liens.peut_autoriser && g.autorisable && !g.autorise ? (
            <Button disabled={sansDroit} title={sansDroit ? 'Réservé au propriétaire de l’espace.' : undefined} className={TACTILE} iconLeft={<ShieldCheck className="h-4 w-4" aria-hidden />} aria-label={`Autoriser ces liens : ${g.hotes.join(', ')}`} onClick={onAutoriser}>
              Autoriser ces liens
            </Button>
          ) : null}
        </div>
        <ul className="mt-3 list-disc space-y-1 break-words pl-5 text-sm text-slate-700" aria-label="Pourquoi">
          {g.motifs.map((m) => (
            <li key={`${m.code}|${m.hote ?? ''}`}>{PHRASE_MOTIF[m.code](m.hote)}</li>
          ))}
        </ul>
        <p className="mt-3 text-sm text-slate-700">
          Sites concernés (hôtes) : <Sites hotes={g.hotes} />
        </p>
        {!g.autorisable ? <p className="mt-2 text-sm text-rose-800">{phraseRefus(g, liens)}</p> : null}
        {g.autorise ? <p className="mt-2 text-sm text-slate-700">Le contrôle est refait au prochain essai, une fois l’hôte autorisé sur le serveur d’envoi.</p> : null}
      </Card>
    </li>
  );
}

function DialogueAutoriser({ campagneId, groupe, site, onClose, onFait }: { campagneId: string; groupe: Groupe; site: string; onClose: () => void; onFait: () => void }) {
  const autoriser = useAutoriserLiens(campagneId);
  const [motif, setMotif] = useState('');
  const enCours = useRef(false);
  const idAide = useId();
  const taille = motif.trim().length;
  const abandon = isAxiosError(autoriser.error) && (autoriser.error.response?.data as { error?: unknown } | undefined)?.error === 'confirmation_requise';
  // La fenêtre du code s'ouvre par-dessus : Échap n'y ferme qu'elle, le motif saisi reste.
  const fermer = () => {
    if (!enCours.current) onClose();
  };
  const confirmer = () => {
    if (enCours.current) return;
    enCours.current = true;
    autoriser.mutate(
      { motif: motif.trim(), hotes: groupe.hotes },
      {
        onSuccess: () => {
          toast.success('Liens autorisés. Pensez à autoriser aussi l’hôte sur le serveur d’envoi.');
          onClose();
          onFait();
        },
        onSettled: () => {
          enCours.current = false;
        },
      },
    );
  };
  return createPortal(
    <Modal
      open
      onClose={fermer}
      title="Autoriser ces liens ?"
      footer={
        <>
          <Button variant="ghost" className={TACTILE} disabled={autoriser.isPending} onClick={fermer}>
            Annuler
          </Button>
          <Button className={TACTILE} disabled={taille < MOTIF_MIN} loading={autoriser.isPending} onClick={confirmer}>
            Autoriser ces liens
          </Button>
        </>
      }
    >
      <div className="max-h-[55vh] space-y-3 overflow-y-auto text-sm text-slate-700">
        <p>
          {groupe.messages > 1 ? `${messages(groupe.messages)} pourront` : `${messages(groupe.messages)} pourra`} repartir avec des liens vers : <Sites hotes={groupe.hotes} />.
        </p>
        <ul className="list-disc space-y-1 pl-5">
          <li>
            <SansEffet />
          </li>
          <li>Un lien vers le site principal ({site}) reste refusé, même autorisé.</li>
          <li>Vaut pour cette campagne, son contenu actuel et ces sites seulement. La trace ne s’efface pas.</li>
        </ul>
        <label className="block font-medium text-slate-700">
          Pourquoi autoriser ces liens ?
          <textarea
            value={motif}
            onChange={(e) => setMotif(e.target.value)}
            maxLength={MOTIF_MAX}
            rows={3}
            required
            aria-describedby={idAide}
            className="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-base md:text-sm font-normal"
          />
        </label>
        <p id={idAide} className="text-xs text-slate-500">
          De {MOTIF_MIN} à {MOTIF_MAX} caractères, gardé dans la trace. Un code de double authentification vous sera demandé ensuite.
        </p>
        {autoriser.error !== null ? (
          <p role="alert" className="rounded-lg bg-rose-50 px-3 py-2 text-sm text-rose-700">
            {abandon ? 'Code non saisi. Rien n’a été autorisé.' : messageAutorisation(autoriser.error)}
          </p>
        ) : null}
      </div>
    </Modal>,
    document.body,
  );
}

function Trace({ liens }: { liens: LiensCampagne }) {
  return (
    <section aria-labelledby="titre-autorisations" className="space-y-3">
      <h2 id="titre-autorisations" className="text-lg font-bold text-slate-900">Autorisations passées</h2>
      {liens.autorisations.length === 0 ? (
        <p className="text-sm text-slate-600">Aucune autorisation donnée pour cette campagne.</p>
      ) : (
        <Card className="overflow-hidden">
          <ul aria-labelledby="titre-autorisations" className="divide-y divide-slate-100">
            {liens.autorisations.map((a) => (
              <li key={a.id} className="space-y-1 px-4 py-3 text-sm text-slate-700">
                <p className="flex flex-wrap items-center gap-2">
                  <Sites hotes={a.hotes} />
                  {a.en_vigueur ? <StatusPill tone="success">En vigueur</StatusPill> : <StatusPill>Ne vaut plus</StatusPill>}
                </p>
                <p className="break-words">« {a.motif} »</p>
                <p className="text-xs text-slate-500">
                  {a.par} · {dateRelative(a.le, liens.maintenant)}
                  {a.en_vigueur ? '' : ' · campagne modifiée depuis, ou droit retiré'}
                </p>
              </li>
            ))}
          </ul>
        </Card>
      )}
    </section>
  );
}

export function LiensRetenus({ campagneId, requete }: { campagneId: string; requete: ReturnType<typeof useLiensCampagne> }) {
  const [choisi, setChoisi] = useState<Groupe | null>(null);
  const titre = useRef<HTMLHeadingElement>(null);
  if (requete.isPending) {
    return (
      <div role="status" aria-busy="true" aria-label="Chargement des liens" className="space-y-3">
        <Skeleton className="h-6 w-1/2" />
        <Skeleton className="h-32 w-full" />
      </div>
    );
  }
  if (requete.isError) return <QueryErrorState error={requete.error} contexte="les liens de cette campagne" onRetry={() => void requete.refetch()} />;

  const liens = requete.data;
  const aDecider = liens.retenus.some((g) => g.autorisable && !g.autorise);
  return (
    <div className="space-y-6">
      <section aria-labelledby="titre-liens" className="space-y-3">
        <h2 id="titre-liens" ref={titre} tabIndex={-1} className="text-lg font-bold text-slate-900 outline-none">
          Messages retenus à cause de leurs liens
        </h2>
        {liens.mode === 'avertir' ? (
          <p className="rounded-lg bg-slate-100 px-4 py-2 text-sm text-slate-800">Le contrôle signale les liens à risque sans retenir les messages (mode « avertir »), sauf un site sur liste noire ou un lien de désinscription qui ne répond pas.</p>
        ) : null}
        {liens.retenus.length === 0 ? (
          <EmptyState title="Aucun message retenu" description="Aucun message de cette campagne n’attend à cause de ses liens." />
        ) : (
          <>
            <div className="space-y-1 rounded-lg bg-slate-50 px-4 py-3 text-sm text-slate-800">
              <p>Les personnes restent dans la campagne : un nouvel essai est fait plus tard.</p>
              <p>
                <strong className="font-semibold">
                  <SansEffet />
                </strong>{' '}
                Un lien vers le site principal ({liens.site_principal}) reste refusé, même autorisé.
              </p>
              {aDecider && !liens.peut_autoriser ? <p>Seul le propriétaire de l’espace, s’il est aussi opérateur de la plateforme, peut autoriser ces liens.</p> : null}
            </div>
            <ul aria-labelledby="titre-liens" className="space-y-3">
              {liens.retenus.map((g) => (
                <CarteGroupe key={JSON.stringify([g.etape, g.hotes, g.motifs])} groupe={g} liens={liens} onAutoriser={() => setChoisi(g)} />
              ))}
            </ul>
          </>
        )}
      </section>
      <Trace liens={liens} />
      {choisi !== null ? (
        <DialogueAutoriser
          campagneId={campagneId}
          groupe={choisi}
          site={liens.site_principal}
          onClose={() => setChoisi(null)}
          // Le bouton d'origine disparaît une fois les liens autorisés : le focus passe au titre.
          onFait={() => requestAnimationFrame(() => titre.current?.focus())}
        />
      ) : null}
    </div>
  );
}
