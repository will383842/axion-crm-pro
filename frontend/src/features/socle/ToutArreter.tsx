/**
 * DM0-COQ — « TOUT ARRÊTER », LE BOUTON DE SÉCURITÉ D'ENVOI (maquettes M2).
 *
 *  - Bouton en CONTOUR rouge dans l'en-tête de l'espace Envoi (maquette
 *    `campagnes.html`, `btn btn-danger` ; dans l'en-tête foncé, contour rose
 *    clair : `.entete .bouton-arret` de `style.css`). Le rouge PLEIN est
 *    réservé à la fenêtre de confirmation : l'écran garde un seul bouton plein.
 *  - DEUX clics : le bouton, puis « Arrêter tous les envois » dans la
 *    confirmation (« Tout arrêter · <espace> ? »). Un clic seul n'arrête rien.
 *  - `POST /envoi/arret-general` : plus aucun message ne part pour l'espace.
 *    Rien n'est perdu.
 *  - Arrêt lu depuis moins d'une minute : le bouton dit « Arrêté » ; un clic relit l'état avant de ne rien faire.
 *  - Tant que les envois sont arrêtés (`GET /envoi/etat` → `arrete`), un
 *    bandeau rouge PERSISTANT le dit. D1 : AUCUN bouton de reprise ; la reprise
 *    est une commande locale journalisée (`COMMANDE_REPRISE`), jamais une route.
 *
 * Point ouvert du test de Will : le bouton doit-il AUSSI être dans le CRM ?
 * L'ADR-14 dit « dans les deux espaces », les maquettes validées le montrent
 * dans Envoi seulement. La constante ci-dessous tranche, fausse par défaut.
 */
import { useEffect, useId, useState, type ReactNode } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Power } from 'lucide-react';
import { toast } from 'sonner';
import { Button, useConfirmeParRelecture, useFermetureRetenue, usePiegeFocus } from '@/components/ui';
import { api, GESTE_PERDU, reponsePerdue } from '@/lib/api';
import { libelleEspace, type MeAvecEspace } from '@/components/layout/WorkspaceSelector';
import { useMesPermissions } from '@/lib/permissions';
import { CLE_ME } from './produits/useProduits';
import { CLE_COMPTEURS_ENVOI, CLE_ETAT_ENVOIS, useEtatEnvois, type EtatEnvois } from './EtatEnvois';

/** « Tout arrêter » aussi dans l'espace CRM (décision du responsable du projet : à portée dès que l'espace Envoi est visible). */
export const TOUT_ARRETER_AUSSI_DANS_LE_CRM = true;

/** Où montrer « Tout arrêter », le feu et le bandeau : dans Envoi, et dans le CRM si la constante le dit. */
export function montrerToutArreter(produit: string, envoiVisible: boolean): boolean {
  if (!envoiVisible) return false;
  return produit === 'envoi' || TOUT_ARRETER_AUSSI_DANS_LE_CRM;
}

/** La reprise reste une commande locale journalisée : le stop gagne, aucun clic ne le lève. */
export const COMMANDE_REPRISE = 'envoi:reprendre <espace> --auteur=<nom>';

function useArretGeneral() {
  const queryClient = useQueryClient();
  return useMutation({
    // Appel littéral : le relevé NR-20 le voit (pas de chemin en variable).
    mutationFn: async () => (await api.post<EtatEnvois>('/envoi/arret-general')).data,
    onSuccess: (etat) => {
      queryClient.setQueryData(CLE_ETAT_ENVOIS, etat);
      void queryClient.invalidateQueries({ queryKey: CLE_COMPTEURS_ENVOI });
    },
    onError: (e) => {
      // Réponse perdue : la fenêtre le dit, et l'état relu montre si les envois sont arrêtés.
      if (reponsePerdue(e)) {
        void queryClient.invalidateQueries({ queryKey: CLE_ETAT_ENVOIS });
        return;
      }
      toast.error(
        'Les envois n’ont pas pu être arrêtés. Réessayez ; si cela persiste, suspendez les boîtes une à une ou demandez à un administrateur.',
      );
    },
  });
}

const SANS_DROIT_ARRET = 'Réservé au propriétaire et aux administrateurs. Pour arrêter les envois, prévenez-les tout de suite.';
const HORS_LIGNE = 'Vous êtes hors ligne : l’arrêt n’est pas encore demandé, les envois continuent. Il sera demandé au retour de la connexion ; gardez cette page ouverte.';

const DEJA_ARRETE = 'Les envois sont déjà arrêtés.';
/** Au-delà, un « arrêté » lu ne prouve plus rien : la reprise se fait hors de l’écran. */
const ETAT_RECENT_MS = 60_000;

/** Vrai seulement si un « arrêté » a été lu récemment et sans panne. Dans le doute, le bouton reste. */
function useArretSur(etat: EtatEnvois | undefined, luLe: number, doute: boolean): boolean {
  const [, relire] = useState(0);
  const reste = luLe + ETAT_RECENT_MS - Date.now();
  const arrete = etat?.etat === 'arrete' && !doute && reste > 0;
  useEffect(() => {
    if (!arrete) return undefined;
    // Sans ce minuteur, « Arrêté » resterait à l'écran après la minute, faute de nouveau rendu.
    const minuteur = setTimeout(() => relire((n) => n + 1), Math.max(0, luLe + ETAT_RECENT_MS - Date.now()));
    return () => clearTimeout(minuteur);
  }, [arrete, luLe]);
  return arrete;
}

/** Le bouton rouge de l'en-tête et sa confirmation. */
export function ToutArreter() {
  const [confirmation, setConfirmation] = useState(false);
  const arreter = useArretGeneral();
  // D11 : `users.manage` au serveur. Droits inconnus : le bouton de sécurité reste actif, le serveur tranche.
  const sansDroit = useMesPermissions().refuse('gererUtilisateurs');
  const idRaison = useId();
  // Aucune requête de plus : le feu de l'en-tête et le bandeau lisent déjà cet état ; le bouton le partage.
  const { data: etat, dataUpdatedAt: luLe, isError, fetchStatus, refetch } = useEtatEnvois(confirmation);
  const arrete = useArretSur(etat, luLe, isError || fetchStatus === 'paused');
  const fermer = () => { setConfirmation(false); arreter.reset(); };
  // Les envois ont pu reprendre depuis la lecture : l'état est relu au clic, et tout ce qui n'est pas « arrêté » mène à la confirmation.
  const relireAvantDeRefuser = async () => {
    const relu = await refetch();
    if (relu.data?.etat === 'arrete' && !relu.isError) toast.info(DEJA_ARRETE);
    else setConfirmation(true);
  };
  const retenue = useFermetureRetenue(arreter.isPending, fermer, arreter.isPaused, HORS_LIGNE);
  // Un « arrêté » lu AVANT la demande ne prouve rien : les envois ont pu reprendre depuis.
  useConfirmeParRelecture(arreter, etat?.etat === 'arrete' && arreter.submittedAt > 0 && luLe > arreter.submittedAt, () => { toast.success('C’est confirmé : les envois sont arrêtés.'); fermer(); });

  return (
    <>
      {/* Contour, pas plein : un seul bouton plein par écran (le bouton
          principal de la page). Couleurs de `.entete .bouton-arret`. */}
      <button
        type="button"
        data-variante="contour-danger"
        onClick={() => {
          if (sansDroit) {
            if (arrete) toast.info(DEJA_ARRETE);
            else toast.error(SANS_DROIT_ARRET);
          } else if (arrete) void relireAvantDeRefuser();
          else setConfirmation(true);
        }}
        aria-disabled={arrete || sansDroit || undefined}
        aria-describedby={sansDroit && !arrete ? idRaison : undefined}
        title={arrete ? DEJA_ARRETE : sansDroit ? SANS_DROIT_ARRET : undefined}
        aria-label={arrete ? 'Arrêté' : 'Tout arrêter'}
        className={
          'inline-flex h-8 shrink-0 items-center justify-center gap-1.5 rounded-lg bg-transparent px-3 text-xs font-medium ' +
          'text-rose-200 ring-1 ring-inset ring-rose-400 transition-colors hover:bg-rose-500/15 hover:text-white ' +
          'focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rose-300' +
          (arrete || sansDroit ? ' cursor-not-allowed opacity-50' : '')
        }
      >
        <Power className="h-3.5 w-3.5" aria-hidden />
        <span className="hidden sm:inline">{arrete ? 'Arrêté' : 'Tout arrêter'}</span>
      </button>
      {sansDroit && !arrete ? <span id={idRaison} className="sr-only">{SANS_DROIT_ARRET}</span> : null}
      {confirmation ? (
        <ConfirmationToutArreter
          enCours={arreter.isPending}
          avis={<>{reponsePerdue(arreter.error) ? <p role="alert" className="mt-3 text-sm text-rose-700">{GESTE_PERDU} Demandez de nouveau l’arrêt : le demander deux fois est sans risque.</p> : null}{retenue.avis}</>}
          onAnnuler={retenue.fermer}
          onConfirmer={() => arreter.mutate(undefined, { onSuccess: () => setConfirmation(false) })}
        />
      ) : null}
    </>
  );
}

/**
 * La confirmation. Dialogue NOMMÉ (`aria-labelledby`) : `Modal` ne nomme pas
 * le sien, et une confirmation d'arrêt général doit s'annoncer pour ce qu'elle
 * est. Piège de focus partagé (`usePiegeFocus`), `Échap` annule.
 */
function ConfirmationToutArreter({
  enCours,
  avis,
  onAnnuler,
  onConfirmer,
}: {
  enCours: boolean;
  avis: ReactNode;
  onAnnuler: () => void;
  onConfirmer: () => void;
}) {
  const idTitre = useId();
  // Même clé que la coquille (`['auth', 'me']`) : aucune requête de plus.
  const { data: me } = useQuery<MeAvecEspace>({
    queryKey: CLE_ME,
    queryFn: async () => (await api.get<MeAvecEspace>('/auth/me')).data,
    retry: false,
    staleTime: 5 * 60 * 1000,
  });
  const refDialogue = usePiegeFocus<HTMLDivElement>(true);

  useEffect(() => {
    const auClavier = (e: KeyboardEvent) => {
      if (e.key === 'Escape') onAnnuler();
    };
    document.addEventListener('keydown', auClavier);
    return () => document.removeEventListener('keydown', auClavier);
  }, [onAnnuler]);

  return (
    <div
      ref={refDialogue}
      role="dialog"
      aria-modal="true"
      aria-labelledby={idTitre}
      className="fixed inset-0 z-50 flex items-center justify-center p-4"
    >
      <div className="absolute inset-0 bg-slate-950/40" onClick={onAnnuler} aria-hidden />
      <div className="relative w-full max-w-sm rounded-2xl bg-white p-6 shadow-[var(--shadow-popover)] ring-1 ring-slate-200">
        <h2 id={idTitre} className="text-lg font-semibold tracking-tight text-slate-900">
          Tout arrêter · {libelleEspace(me)} ?
        </h2>
        <p className="mt-2 text-sm text-slate-700">
          Plus aucun message ne part, toutes boîtes et campagnes confondues. Rien n’est perdu. La reprise se
          fait par une commande locale journalisée : <code className="font-mono text-xs">{COMMANDE_REPRISE}</code>, à lancer sur le serveur par l’exploitant de la
          plateforme ; demandez-lui la reprise.
        </p>
        {avis}
        <div className="mt-5 flex justify-end gap-2">
          <Button variant="secondary" onClick={onAnnuler}>
            Ne rien changer
          </Button>
          <Button variant="destructive" loading={enCours} onClick={onConfirmer}>
            Arrêter tous les envois
          </Button>
        </div>
      </div>
    </div>
  );
}

function heure(iso: string): string {
  const d = new Date(iso);
  if (Number.isNaN(d.getTime())) return '';
  return d.toLocaleTimeString('fr-FR', { hour: '2-digit', minute: '2-digit', timeZone: 'Europe/Paris' });
}

/** Le bandeau rouge persistant, tant que les envois sont arrêtés. */
export function BandeauEnvoisArretes() {
  const { data } = useEtatEnvois(true);
  if (data?.etat !== 'arrete') return null;
  const depuis = heure(data.depuis);
  return (
    <div role="alert" className="flex flex-wrap items-center gap-3 bg-rose-700 px-4 py-2 text-sm font-medium text-white md:px-6">
      <Power className="h-4 w-4 shrink-0" aria-hidden />
      <span className="min-w-0 flex-1">
        Envois arrêtés
        {depuis !== '' ? ` depuis ${depuis}` : ''}
        {data.par !== null ? ` par ${data.par}` : ''} : plus aucun message ne part.
      </span>
      <span className="basis-full text-xs font-normal text-rose-100">
        Pour reprendre, lancez la commande locale <code className="font-mono">{COMMANDE_REPRISE}</code> (journalisée), à lancer sur le serveur par l’exploitant de
        la plateforme ; demandez-lui la reprise.
      </span>
    </div>
  );
}
