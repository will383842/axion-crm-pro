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
import { messageErreur } from '../../infrastructure/composants/format';
import { useAutoriserLiens, type LiensCampagne, type LiensRetenus as Groupe, type useLiensCampagne } from '../api';
import { dateRelative, nombre } from './libelles';

const TACTILE = 'max-md:h-11 max-md:text-sm';
const MOTIF_MIN = 10;
const MOTIF_MAX = 500;

/** Une phrase par code de motif ; le code brut ne s'affiche jamais. */
function phraseMotif({ code, hote }: Groupe['motifs'][number]): string {
  const site = hote ?? 'un site';
  switch (code) {
    case 'premier_message': return 'Il y a un lien dans le premier message envoyé à une personne qui ne vous connaît pas encore.';
    case 'hors_domaine': return `Un lien mène vers ${site}, qui n’est pas votre domaine d’envoi.`;
    case 'site_principal': return `Le message renvoie vers votre site principal${hote === null ? '' : ` (${hote})`}.`;
    case 'raccourcisseur': return `${site} raccourcit les liens : la vraie destination est cachée.`;
    case 'traqueur': return `Un lien passe par un outil de suivi${hote === null ? '' : ` (${hote})`} au lieu d’aller droit au but.`;
    case 'liste_noire': return `${site} est signalé sur une liste noire.`;
    case 'illisible': return `Un lien est illisible ou ne donne qu’une adresse en chiffres${hote === null ? '' : ` (${hote})`}.`;
    case 'variable': return 'Un champ personnalisé du message fabrique un lien.';
    default: return 'Le message a aussi un défaut qui ne vient pas de ses liens.';
  }
}

function phraseRefus(raison: Groupe['raison_refus'], site: string): string {
  if (raison === 'site_principal') return `Un lien vers le site principal (${site}) reste refusé, même autorisé. Retirez-le du message.`;
  if (raison === 'hotes_incertains') return 'Les sites visés changent d’un destinataire à l’autre ou ne se lisent pas : ces liens ne peuvent pas être autorisés. Écrivez une adresse fixe.';
  return 'Ces liens ne peuvent jamais être autorisés. Corrigez le message.';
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
  return (
    <li aria-label={`${nomEtape(g.etape)} : ${messages(g.messages)}`}>
      <Card className="p-4">
        <div className="flex flex-wrap items-start justify-between gap-3">
          <div className="min-w-0">
            <h3 className="flex flex-wrap items-center gap-2 text-sm font-semibold text-slate-900">
              {nomEtape(g.etape)} · {messages(g.messages)}
              {g.autorise ? <StatusPill tone="success">Autorisés</StatusPill> : g.autorisable ? <StatusPill tone="warning">À décider</StatusPill> : <StatusPill tone="danger">Non autorisables</StatusPill>}
            </h3>
            <p className="mt-1 text-xs text-slate-500">
              Depuis : {dateRelative(g.retenu_depuis, liens.maintenant)} · nouvel essai : {dateRelative(g.prochain_essai_le, liens.maintenant)}
            </p>
          </div>
          {liens.peut_autoriser && g.autorisable && !g.autorise ? (
            <Button className={TACTILE} iconLeft={<ShieldCheck className="h-4 w-4" aria-hidden />} aria-label={`Autoriser ces liens : ${g.hotes.join(', ')}`} onClick={onAutoriser}>
              Autoriser ces liens
            </Button>
          ) : null}
        </div>
        <ul className="mt-3 list-disc space-y-1 break-words pl-5 text-sm text-slate-700" aria-label="Pourquoi">
          {g.motifs.map((m) => (
            <li key={`${m.code}|${m.hote ?? ''}`}>{phraseMotif(m)}</li>
          ))}
        </ul>
        <p className="mt-3 text-sm text-slate-700">
          Sites concernés (hôtes) : <Sites hotes={g.hotes} />
        </p>
        {!g.autorisable ? <p className="mt-2 text-sm text-rose-800">{phraseRefus(g.raison_refus, liens.site_principal)}</p> : null}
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
            className="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-normal"
          />
        </label>
        <p id={idAide} className="text-xs text-slate-500">
          De {MOTIF_MIN} à {MOTIF_MAX} caractères, gardé dans la trace. Un code de double authentification vous sera demandé ensuite.
        </p>
        {autoriser.error !== null ? (
          <p role="alert" className="rounded-lg bg-rose-50 px-3 py-2 text-sm text-rose-700">
            {abandon ? 'Code non saisi. Rien n’a été autorisé.' : messageErreur(autoriser.error, 'L’autorisation n’a pas abouti. Rechargez la page avant de réessayer.')}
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
          <p className="rounded-lg bg-slate-100 px-4 py-2 text-sm text-slate-800">Le contrôle signale les liens à risque sans retenir les messages (mode « avertir »).</p>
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
