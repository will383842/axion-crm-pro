import { useEffect, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Link } from '@tanstack/react-router';
import { LogOut, ShieldCheck, ShieldOff, UserMinus, UserPlus, Users as UsersIcon } from 'lucide-react';
import {
  Avatar,
  Button,
  Card,
  CompaniesTableSkeleton,
  EmptyState,
  Input,
  Modal,
  PageHeader,
  QueryErrorState,
  StatusPill,
  cn,
  TableScroll,
  useFermetureRetenue, useAvantDePerdre } from '@/components/ui';
import { useUneFois } from '@/hooks/useUneFois';
import { CREATION_PERDUE, api, messageApiLisible, qualifierErreur, reponsePerdue } from '@/lib/api';
import { refuserDegrade } from '@/lib/lecture';
import { P, useMesPermissions } from '@/lib/permissions';
import { ConfirmerDeconnexion } from '@/features/auth/sessions/ConfirmerDeconnexion';
import { useConsoleFeatures } from '@/features/crm-console/useConsoleFeatures';
import { toast } from 'sonner';
import { ConnexionsCompte } from './ConnexionsCompte';

interface UserRow {
  id: string;
  email: string;
  name: string;
  current_workspace_id?: string | null;
  /** Rendu par le serveur ; la démo donne encore la date (`totp_enabled_at`). */
  two_factor_enabled?: boolean;
  totp_enabled_at?: string | null;
  first_login_completed_at?: string | null;
  last_login_at?: string | null;
  roles?: string[];
  /** Accès par produit (DM1-COM). Absent : le serveur ne gère pas encore ces accès, les cases ne s'affichent pas. */
  acces_produits?: { crm: boolean; envoi: boolean };
}

const ROLE_OPTIONS = [
  { value: 'viewer', label: 'Lecteur (lecture seule)' },
  { value: 'operator', label: 'Opérateur (peut créer et modifier, sans supprimer)' },
  { value: 'admin', label: 'Administrateur (gère l’équipe)' },
  { value: 'owner', label: 'Propriétaire (accès total)' },
];

// 🔴 X39-038 — SIXIEME COLONNE : les actions. Les routes `PUT /users/{user}` et
// `DELETE /users/{user}` existaient depuis le 2026-08-23 et AUCUN ecran ne les
// appelait — meme motif que le lien de mot de passe (X39-037) et que le bouton
// d'invitation (X39-027) : le serveur savait faire, la console ne demandait
// jamais.
//
// 🔴 X39-039 — ET CETTE COLONNE A FAIT DEBORDER LE TABLEAU.
//
// Signale par Will : « il y a comme un curseur pour aller de gauche a droite,
// ca depasse de l'ecran ». Mesure : les minima valaient
// 200+200+150+130+170+210 = 1060 px, plus 5 gouttieres de 12 et 2 rembourrages
// de 16, soit 1152 px imposes. Sur un portable de 1366 px, la barre laterale et
// les marges laissent environ 1050 px : le tableau debordait de 100 px.
//
// `TableScroll` (D30-002) rendait ce debordement ATTEIGNABLE — sans lui les
// colonnes de droite auraient ete coupees en silence. Mais rendre un
// debordement navigable n'est pas la meme chose que ne pas deborder.
//
// DEUX GABARITS PLUTOT QU'UN. Au large, les six colonnes. A l'etroit, on retire
// les deux qui informent sans servir a agir — « 2FA » et « Derniere connexion »
// — et le tableau tient sans defilement. On ne retire JAMAIS la colonne
// d'actions : c'est celle qui permet de faire quelque chose, et le constat
// D30-002 raconte precisement ce que coute une colonne d'actions hors d'atteinte.
export const GRID_COMPLET =
  'minmax(140px,1.3fr) minmax(160px,1.5fr) minmax(100px,0.9fr) 100px 130px 175px';

/** Sans « 2FA » ni « Derniere connexion » : 593 px imposes au lieu de 897. */
export const GRID_COMPACT = 'minmax(120px,1.3fr) minmax(150px,1.5fr) minmax(90px,0.8fr) 165px';

/** Au-dessus de cette largeur de FENETRE, les six colonnes tiennent. */
const SEUIL_LARGE_PX = 1180;

/** En dessous, une carte par personne : un tableau qui se glisse au doigt cachait le rôle et les gestes. */
const TELEPHONE = '(max-width: 767px)';

/**
 * ⚠️ `matchMedia` et non `window.innerWidth` : une media query ne notifie qu'au FRANCHISSEMENT du seuil. Dans le banc,
 * `tests/setup.ts` rend toujours `matches: false` : les essais voient le tableau étroit, jamais les cartes.
 */
function useMedia(requete: string, avantMesure: boolean): boolean {
  const [vrai, setVrai] = useState(avantMesure);

  useEffect(() => {
    if (typeof window.matchMedia !== 'function') return;

    const mq = window.matchMedia(requete);
    const appliquer = () => setVrai(mq.matches);
    appliquer();
    mq.addEventListener('change', appliquer);

    return () => mq.removeEventListener('change', appliquer);
  }, [requete]);

  return vrai;
}

function roleToneFor(role: string) {
  if (role === 'owner') return 'danger';
  if (role === 'admin') return 'warning';
  if (role === 'operator') return 'info';
  return 'neutral';
}

function roleLabelFor(role: string): string {
  const map: Record<string, string> = {
    owner: 'Propriétaire',
    admin: 'Administrateur',
    operator: 'Opérateur',
    viewer: 'Lecteur',
  };
  return map[role.toLowerCase()] ?? role;
}

const aLaDoubleAuth = (u: UserRow): boolean => u.two_factor_enabled ?? Boolean(u.totp_enabled_at);

interface MoiReponse {
  user: { id: string; name: string; email: string };
  roles?: string[];
}

export function UsersPage() {
  const qc = useQueryClient();
  const large = useMedia(`(min-width: ${SEUIL_LARGE_PX}px)`, true);
  const telephone = useMedia(TELEPHONE, false) && !large;
  const GRID = large ? GRID_COMPLET : GRID_COMPACT;

  // 🔑 QUI SUIS-JE — pour ne pas me proposer de fermer mon propre compte.
  // Le serveur refuse deja ce geste (`destroy()` : « On ne ferme pas son propre
  // compte »), et c'est LUI qui protege. L'ecran ne fait que cesser d'offrir une
  // action vouee au refus : proposer un bouton qui repond toujours non, c'est le
  // motif D25-001 sur lequel cet ecran s'est deja blesse.
  const { data: moi } = useQuery({
    queryKey: ['auth', 'me'],
    queryFn: async () => (await api.get<MoiReponse>('/auth/me')).data,
  });
  const [open, setOpen] = useState(false);
  const [inviteEmail, setInviteEmail] = useState('');
  const [inviteName, setInviteName] = useState('');
  const [inviteRole, setInviteRole] = useState('operator');
  const [erreurEmail, setErreurEmail] = useState<string | null>(null);
  /** Une invitation abandonnée ne revient pas à l'ouverture suivante. */
  const ouvrirInvitation = () => { setInviteEmail(''); setInviteName(''); setInviteRole('operator'); setErreurEmail(null); setOpen(true); };
  /** Un rôle ne change jamais au seul choix dans la liste : on relit de quoi vers quoi. */
  const [aChanger, setAChanger] = useState<{ compte: UserRow; role: string } | null>(null);
  // La confirmation de fermeture : on ne ferme jamais un compte sur un seul clic.
  const [aFermer, setAFermer] = useState<UserRow | null>(null);
  // L8-08 — déconnecter partout : le serveur protège le propriétaire (403) ; ici on n'offre pas le geste.
  const [aDeconnecter, setADeconnecter] = useState<UserRow | null>(null);
  const [aConsulter, setAConsulter] = useState<UserRow | null>(null);
  const peutGerer = useMesPermissions().a(P.gererUtilisateurs);
  // Règle du serveur (`UserPolicy`) : un compte propriétaire, et le rôle « Propriétaire », sont réservés au propriétaire.
  // Rôles non lus : on ne retire rien sur une supposition, le serveur tranche.
  const suisProprietaire = moi?.roles?.includes('owner') === true;
  const nonProprietaire = moi?.roles !== undefined && !suisProprietaire;
  const rolesProposes = ROLE_OPTIONS.filter((o) => o.value !== 'owner' || !nonProprietaire);
  const { console_v2: consoleOuverte } = useConsoleFeatures();

  const { data, isLoading, error, refetch } = useQuery({
    queryKey: ['users'],
    queryFn: async () => refuserDegrade((await api.get<{ data: UserRow[] }>('/users')).data),
  });

  const uneInvitation = useUneFois();
  const inviteMut = useMutation({
    onSettled: () => uneInvitation.liberer(),
    // H46-008 — le generique ferme le `any` que rendait `api.post` sans
    // parametre : `.data` traversait le `mutationFn` et echappait a `tsc`. La
    // suppression `no-unsafe-return` qui gelait ce defaut a ete retiree de
    // `frontend/eslint-suppressions.json` dans le meme geste.
    //
    // 🔴 X39-027 — LE BOUTON TAPAIT A COTE. Cet appel visait
    // `POST /users/invite`, une route qui N'EXISTE PAS : le commentaire qui
    // etait ici le disait lui-meme (« `grep -rn invite backend/routes` ne rend
    // RIEN »), et concluait que le point d'entree manquant etait « un defaut
    // DISTINCT, hors de ce constat ». Il l'etait — et il est referme ICI.
    //
    // Le serveur porte bien la creation, et depuis le 2026-08-23 :
    // `POST /users` (`UsersController::store`), sous `permission:users.manage`.
    // Elle rend `201 { data: <compte> }`, d'ou le type ci-dessous, qui n'est
    // plus `unknown` : la forme est desormais MESUREE, pas supposee.
    //
    // ⚠️ `name` est `required` cote serveur. L'envoyer manquait a l'ancien
    // corps `{ email, role }` : meme en corrigeant la seule URL, l'appel
    // repondrait 422. D'ou le champ ajoute au formulaire.
    mutationFn: async () =>
      (
        await api.post<{ data: UserRow; invitation_envoyee: boolean; rouvert?: boolean }>('/users', {
          email: inviteEmail,
          name: inviteName,
          role: inviteRole,
        })
      ).data,
    onSuccess: (reponse) => {
      // 🔴 D25-001, meme ecran — « l'ecran d'administration ou le mensonge
      // coutait le plus cher ».
      //
      // Ce toast a dit successivement DEUX choses fausses, et pour la meme
      // raison : il affirmait a la place du serveur. D'abord « Invitation
      // envoyee », alors que rien ne partait. Puis, apres correction, « aucun
      // e-mail n'est envoye » — vrai ce jour-la, faux des que le SMTP a ete
      // branche.
      //
      // L'ecran NE PEUT PAS SAVOIR : `MOCK_MODE` et `MAIL_MAILER` sont des
      // reglages serveur, invisibles d'ici. La seule sortie honnete est de
      // RELAYER ce que le serveur rapporte, jamais de le deviner. D'ou
      // `invitation_envoyee`, calcule par `UsersController::remettreInvitation()`
      // d'apres ce qui s'est REELLEMENT passe — envoi reussi, mode maquette, ou
      // transport en echec.
      const fait = reponse.rouvert === true ? 'Compte rouvert' : 'Compte créé';
      if (reponse.invitation_envoyee) {
        toast.success(`${fait} — l’invitation vient de partir par e-mail`);
      } else {
        toast.success(
          `${fait} — aucun e-mail n’est parti : prévenez la personne, elle se connectera via « mot de passe oublié »`,
        );
      }
      setOpen(false);
      setInviteEmail('');
      setInviteName('');
      setInviteRole('operator');
      qc.invalidateQueries({ queryKey: ['users'] });
    },
    // Un 422 dit pourquoi (adresse déjà prise, adresse invalide) ; les autres refus gardent la phrase générique.
    onError: (e) => {
      if (reponsePerdue(e)) void qc.invalidateQueries({ queryKey: ['users'] });
      toast.error(reponsePerdue(e) ? CREATION_PERDUE : (qualifierErreur(e).status === 422 ? messageApiLisible(e) : null) ?? 'Impossible de créer le compte');
    },
  });
  const aPerdre = useAvantDePerdre(open && (inviteEmail !== '' || inviteName !== '' || inviteRole !== 'operator'));
  const invitation = useFermetureRetenue(inviteMut.isPending, aPerdre.garder(() => { setOpen(false); setInviteEmail(''); setInviteName(''); setInviteRole('operator'); }), inviteMut.isPaused);

  // 🔑 CHANGER LE ROLE. `PUT /users/{user}` accepte `name`, `locale`, `timezone`
  // et `role` — jamais `email`, qui est l'identifiant de connexion (le
  // controleur explique pourquoi : le changer sans confirmation des deux cotes
  // revient a prendre le compte).
  //
  // ⚠️ Le verrou optimiste du serveur est OPTIONNEL : sans `If-Match`, il ne
  // rend pas 409. On ne l'envoie donc pas ici — le jour ou deux responsables
  // regleront les memes roles en meme temps, il faudra le poser, et le
  // commentaire de `VerrouOptimiste` dit comment.
  const roleMut = useMutation({
    mutationFn: async (params: { id: string; role: string }) =>
      (await api.put<{ data: UserRow }>(`/users/${params.id}`, { role: params.role })).data,
    onSuccess: (_rendu, { id }) => {
      toast.success('Rôle mis à jour');
      setAChanger((ouverte) => (ouverte?.compte.id === id ? null : ouverte));
      void qc.invalidateQueries({ queryKey: ['users'] });
    },
    // 422 : le serveur dit pourquoi (dernier propriétaire de l'espace).
    onError: (e) => toast.error((qualifierErreur(e).status === 422 ? messageApiLisible(e) : null) ?? 'Impossible de changer le rôle'),
  });

  // Accès par produit (CRM Pro / Envoi) : une case par produit et par personne.
  const accesMut = useMutation({
    mutationFn: async (p: { id: string; acces: { crm: boolean; envoi: boolean } }) =>
      (await api.put<{ data: UserRow }>(`/users/${p.id}`, { acces_produits: p.acces })).data,
    onSuccess: () => {
      toast.success('Accès mis à jour');
      void qc.invalidateQueries({ queryKey: ['users'] });
    },
    onError: () => toast.error('Impossible de changer cet accès'),
  });

  // 🔑 FERMER UN COMPTE. Le serveur REVOQUE l'appartenance (`revoked_at`) et
  // supprime en douceur : rien n'est efface, la trace de qui est passe reste.
  // D'ou « Fermer » et non « Supprimer » — le mot doit dire ce qui se passe.
  const fermerMut = useMutation({
    mutationFn: async (id: string) =>
      (await api.delete<{ closed: string }>(`/users/${id}`)).data,
    onSuccess: (_rendu, id) => {
      toast.success('Compte fermé');
      // La réponse de A ne ferme pas la fenêtre ouverte depuis sur B.
      setAFermer((ouverte) => (ouverte?.id === id ? null : ouverte));
      void qc.invalidateQueries({ queryKey: ['users'] });
    },
    onError: (e) => toast.error((qualifierErreur(e).status === 422 ? messageApiLisible(e) : null) ?? 'Impossible de fermer ce compte'),
  });

  const changement = useFermetureRetenue(roleMut.isPending, () => setAChanger(null), roleMut.isPaused);

  const rows = data?.data ?? [];
  // DM1-COM : l'en-tête ne parle d'accès que si le serveur les renvoie.
  const avecAcces = rows.some((u) => u.acces_produits != null);

  /**
   * 🔴 D25-001 — l'écran d'administration où le mensonge coûtait le plus cher.
   *
   * `/users` est une route ADMIN : un opérateur sans le rôle reçoit 403, et
   * c'est le cas NOMINAL, pas l'exception. Il lisait alors « Aucun utilisateur
   * — Invite ton premier collaborateur », bouton « Inviter » compris : l'écran
   * lui affirmait que l'équipe était vide ET l'invitait à recruter, sur un
   * espace de travail peuplé qu'il n'avait pas le droit de voir. Le POST
   * d'invitation qui aurait suivi serait reparti en 403, sans plus
   * d'explication.
   *
   * ⚠️ `data === undefined` : React Query v5 conserve la dernière liste réussie
   * si un rafraîchissement échoue ; on ne l'efface pas.
   */
  const echec = error !== null && data === undefined;

  const identite = (u: UserRow) => (
    <div className="flex min-w-0 items-center gap-3">
      <Avatar name={u.name} size="sm" className="shrink-0" />
      <div className="min-w-0 truncate font-medium text-slate-900 dark:text-white">
        {u.name}
      </div>
    </div>
  );
  const rolesEtAcces = (u: UserRow) => (
    <div className="space-y-1.5">
    <div className="flex flex-wrap gap-1">
      {(u.roles ?? []).length === 0 ? (
        <span className="text-xs text-slate-500">—</span>
      ) : (
        (u.roles ?? []).map((r) => (
          <StatusPill key={r} tone={roleToneFor(r)}>
            {roleLabelFor(r)}
          </StatusPill>
        ))
      )}
    </div>
    {/* DM1-COM : cases montrées seulement si le serveur renvoie `acces_produits`
        (la démo le fait, le vrai serveur pas encore) ; sans lui, une case
        enverrait un champ ignoré et un faux « Accès mis à jour ». */}
    {u.acces_produits ? (
    <fieldset className="flex flex-wrap gap-x-3 gap-y-1 text-xs text-slate-700">
      <legend className="sr-only">Accès aux produits de {u.name}</legend>
      {(
        [
          ['crm', 'CRM Pro'],
          ['envoi', 'Envoi'],
        ] as const
      ).map(([cle, nom]) => {
        const acces = u.acces_produits ?? { crm: true, envoi: true };
        return (
          <label key={cle} className="flex min-h-11 items-center gap-1.5 md:min-h-0">
            <input
              type="checkbox"
              checked={acces[cle]}
              disabled={moi?.user.id === u.id || accesMut.isPending}
              aria-label={`Accès à ${nom} pour ${u.name}`}
              onChange={(e) => accesMut.mutate({ id: u.id, acces: { ...acces, [cle]: e.target.checked } })}
              className="h-4 w-4 rounded border-slate-300"
            />
            {nom}
          </label>
        );
      })}
    </fieldset>
    ) : null}
    </div>
  );
  /*
   * 🔑 SON PROPRE COMPTE N'EST PAS REGLABLE ICI, et c'est le
   * serveur qui a raison le premier : `destroy()` refuse de
   * fermer le compte de l'appelant, parce qu'un dernier
   * responsable qui se verrouille dehors ne peut plus etre
   * rouvert PAR LE PRODUIT. L'ecran cesse simplement d'offrir
   * une action vouee au refus.
   */
  const gestes = (u: UserRow) => (
    <div className="flex flex-wrap items-center gap-2">
      {moi?.user.id === u.id ? (
        <span className="text-xs text-slate-600">Vous</span>
      ) : nonProprietaire && (u.roles ?? []).includes('owner') ? (
        <span className="text-sm md:text-xs text-slate-600 dark:text-slate-300">Réservé au propriétaire</span>
      ) : (
        <>
          <select
            aria-label={`Rôle de ${u.name}`}
            value={(u.roles ?? [])[0] ?? ''}
            onChange={(e) => { roleMut.reset(); setAChanger({ compte: u, role: e.target.value }); }}
            disabled={roleMut.isPending}
            className="h-11 max-w-full rounded-lg bg-white px-2 text-sm md:h-8 md:text-xs text-slate-900 ring-1 ring-slate-200 transition focus:outline-none focus:ring-2 focus:ring-slate-300 dark:bg-slate-900 dark:text-white dark:ring-slate-700"
          >
            {/* Aucun rôle lu : le dire, plutôt qu'afficher « Lecteur ». */}
            {(u.roles ?? []).length === 0 ? <option value="" disabled>Aucun rôle</option> : null}
            {rolesProposes.map((o) => (
              <option key={o.value} value={o.value}>
                {roleLabelFor(o.value)}
              </option>
            ))}
          </select>
          <Button
            variant="secondary"
            size="sm"
            className="max-md:h-11"
            aria-label={`Fermer le compte de ${u.name}`}
            onClick={() => setAFermer(u)}
            iconLeft={<UserMinus className="h-3.5 w-3.5" />}
          >
            Fermer le compte
          </Button>
          {peutGerer ? (
            <Button
              variant="secondary"
              size="sm"
              className="max-md:h-11"
              aria-label={`Connexions de ${u.name}`}
              onClick={() => setAConsulter(u)}
            >
              Connexions
            </Button>
          ) : null}
          {peutGerer && (suisProprietaire || !(u.roles ?? []).includes('owner')) ? (
            <Button
              variant="secondary"
              size="sm"
              className="max-md:h-11"
              aria-label={`Déconnecter ${u.name} partout`}
              onClick={() => setADeconnecter(u)}
              iconLeft={<LogOut className="h-3.5 w-3.5" />}
            >
              Déconnecter
            </Button>
          ) : null}
        </>
      )}
    </div>
  );

  return (
    <div>
      <PageHeader
        surTitre="Commun"
        title="Utilisateurs"
        subtitle="Qui a accès à votre CRM, et avec quels droits."
        // 🔴 X39-028 — le bouton disparait quand le serveur a REFUSE la vue.
        //
        // Mesure du 2026-08-23 : un compte `viewer` lisait « Vous n'avez pas
        // les droits sur cette vue » et se voyait offrir, juste au-dessus,
        // « Inviter un utilisateur ». Un compte qui ne peut meme pas consulter
        // la liste des membres etait invite a en recruter — et le POST qui
        // aurait suivi serait reparti en 403.
        //
        // On se branche sur `echec`, deja calcule ligne 113 pour le corps de la
        // page : le bandeau et l'action disent enfin la meme chose.
        //
        // ⚠️ Ce n'est PAS une garde de droits. L'interface ne consulte toujours
        // aucune permission (constat D22-006, ouvert) : elle se contente de ne
        // plus proposer une action apres que le serveur a refuse la lecture.
        // La vraie garde est cote serveur, et c'est elle qui protege.
        actions={
          echec ? null : (
            <>
              {consoleOuverte && peutGerer ? <Link to="/console/droits" className="text-sm font-medium text-produit underline">Droits par rôle</Link> : null}
              <Button
                variant="primary"
                iconLeft={<UserPlus className="h-3.5 w-3.5" />}
                onClick={ouvrirInvitation}
              >
                Inviter un utilisateur
              </Button>
            </>
          )
        }
      />

      {echec ? (
        <QueryErrorState
          error={error}
          contexte="la liste des membres de l’espace de travail"
          onRetry={() => void refetch()}
        />
      ) : isLoading ? (
        <CompaniesTableSkeleton rows={5} />
      ) : rows.length === 0 ? (
        <EmptyState
          icon={<UsersIcon className="h-10 w-10" />}
          title="Aucun utilisateur"
          description="Aucun autre utilisateur pour l’instant."
          action={
            <Button variant="primary" iconLeft={<UserPlus className="h-3.5 w-3.5" />} onClick={ouvrirInvitation}>
              Inviter
            </Button>
          }
        />
      ) : telephone ? (
        <ul aria-label="Utilisateurs" className="space-y-3">
          {rows.map((u) => (
            <li key={u.id}>
              <Card className="space-y-3 text-sm">
                {identite(u)}
                <div className="break-all text-slate-600 dark:text-slate-300">{u.email}</div>
                {rolesEtAcces(u)}
                <p className="text-xs text-slate-600 dark:text-slate-300">
                  Double authentification : {aLaDoubleAuth(u) ? 'activée' : 'non activée'} · Dernière connexion : {u.last_login_at ? new Date(u.last_login_at).toLocaleString('fr-FR') : 'jamais'}
                </p>
                {gestes(u)}
              </Card>
            </li>
          ))}
        </ul>
      ) : (
        <Card padding="none" className="overflow-hidden">
          {/* D30-002 — conteneur a defilement horizontal. Sans lui, les 1020 px
              de largeur minimale de ce tableau etaient coupes net par le
              `overflow-hidden` de la Card, sans aucun moyen de les atteindre. */}
          <TableScroll aria-label="Utilisateurs" tableau template={GRID}>
          <div
            role="row"
            className={cn(
              'sticky top-0 z-10 grid items-center gap-3 border-b border-slate-200 bg-slate-50/80 px-4 py-3 text-xs font-semibold uppercase tracking-wider text-slate-600 backdrop-blur',
              'dark:border-slate-800 dark:bg-slate-900/80 dark:text-slate-400',
            )}
            style={{ gridTemplateColumns: GRID }}
          >
            <div role="columnheader">Utilisateur</div>
            <div role="columnheader">Adresse e-mail</div>
            <div role="columnheader">{avecAcces ? 'Rôles et accès' : 'Rôles'}</div>
            {large ? <div role="columnheader">2FA</div> : null}
            {large ? <div role="columnheader">Dernière connexion</div> : null}
            <div role="columnheader">Actions</div>
          </div>
          <div role="rowgroup" className="divide-y divide-slate-100 dark:divide-slate-800">
            {rows.map((u) => (
              <div
                key={u.id}
                role="row"
                className="grid items-center gap-3 px-4 py-3 text-sm transition hover:bg-slate-50/70 dark:hover:bg-slate-800/30"
                style={{ gridTemplateColumns: GRID }}
              >
                <div role="cell" className="min-w-0">{identite(u)}</div>
                <div role="cell" className="truncate text-slate-600 dark:text-slate-300">{u.email}</div>
                <div role="cell">{rolesEtAcces(u)}</div>
                {large ? (
                  <div role="cell">
                    {aLaDoubleAuth(u) ? (
                      <StatusPill tone="success">
                        <ShieldCheck className="-ml-0.5 mr-0.5 h-3 w-3" /> Activé
                      </StatusPill>
                    ) : (
                      <StatusPill tone="warning">
                        <ShieldOff className="-ml-0.5 mr-0.5 h-3 w-3" /> Non activé
                      </StatusPill>
                    )}
                  </div>
                ) : null}
                {large ? (
                  <div role="cell" className="text-xs text-slate-500 dark:text-slate-400">
                    {u.last_login_at
                      ? new Date(u.last_login_at).toLocaleString('fr-FR')
                      : 'Jamais'}
                  </div>
                ) : null}
                <div role="cell">{gestes(u)}</div>
              </div>
            ))}
          </div>
          </TableScroll>
        </Card>
      )}

      <Modal
        open={open}
        onClose={invitation.fermer}
        title="Inviter un utilisateur"
        // 🔴 X39-027 / D25-001 — cette phrase a annonce, tour a tour, un envoi
        // qui n'avait pas lieu (« Un email d'invitation sera envoye ») puis une
        // absence d'envoi qui a cesse d'etre vraie (« Aucun e-mail n'est
        // envoye »). Les deux affirmaient AVANT d'agir, sur un reglage que
        // l'ecran ne voit pas.
        //
        // Elle ne dit donc plus que ce qui est vrai dans TOUS les cas : le
        // compte naît sans mot de passe. Ce qui est arrive au courriel est
        // annonce APRES coup, par le message de succes, d'apres le drapeau
        // `invitation_envoyee` que rend le serveur.
        description="Le compte est créé immédiatement, sans mot de passe. La personne reçoit un lien pour en choisir un — et vous saurez, juste après, s’il est réellement parti."
        footer={
          <>
            <Button variant="secondary" onClick={invitation.fermer}>
              Annuler
            </Button>
            <Button
              variant="primary"
              onClick={() => {
                // Contrôle de forme seulement : le serveur garde le dernier mot (règle `email`).
                if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(inviteEmail.trim())) {
                  setErreurEmail('Saisissez une adresse e-mail complète, par exemple prenom.nom@exemple.com.');
                  return;
                }
                uneInvitation.lancer(() => inviteMut.mutate());
              }}
              loading={inviteMut.isPending}
              // `name` est `required` cote serveur au meme titre que `email` :
              // les deux gardent le bouton, sinon l'appel part pour un 422.
              disabled={!inviteEmail || !inviteName}
            >
              Créer le compte
            </Button>
          </>
        }
      >
        <fieldset disabled={inviteMut.isPending} className="min-w-0 space-y-4">
          <label className="block text-sm">
            <span className="mb-1 block font-medium text-slate-700 dark:text-slate-300">Adresse e-mail</span>
            <Input
              type="email"
              value={inviteEmail}
              onChange={(e) => { setInviteEmail(e.target.value); setErreurEmail(null); }}
              aria-invalid={erreurEmail !== null}
              placeholder="prenom.nom@exemple.com"
              required
            />
          </label>
          {erreurEmail !== null ? <p role="alert" className="text-sm text-rose-700 dark:text-rose-300">{erreurEmail}</p> : null}
          {/* 🔴 X39-027 — champ ABSENT du formulaire alors que le serveur
              l'exige (`'name' => ['required', ...]`). Sans lui, l'appel part
              pour un 422 que l'ecran ne sait pas expliquer. */}
          <label className="block text-sm">
            <span className="mb-1 block font-medium text-slate-700 dark:text-slate-300">Nom</span>
            <Input
              type="text"
              value={inviteName}
              onChange={(e) => setInviteName(e.target.value)}
              placeholder="Prénom Nom"
              required
            />
          </label>
          <label className="block text-sm">
            <span className="mb-1 block font-medium text-slate-700 dark:text-slate-300">Rôle</span>
            <select
              value={inviteRole}
              onChange={(e) => setInviteRole(e.target.value)}
              className="h-9 w-full rounded-lg bg-white px-3 text-sm text-slate-900 ring-1 ring-slate-200 transition focus:outline-none focus:ring-2 focus:ring-slate-300 dark:bg-slate-900 dark:text-white dark:ring-slate-700"
            >
              {rolesProposes.map((o) => (
                <option key={o.value} value={o.value}>
                  {o.label}
                </option>
              ))}
            </select>
          </label>
        </fieldset>
        {invitation.avis}
      </Modal>

      <Modal
        open={aChanger !== null}
        onClose={changement.fermer}
        title="Changer le rôle ?"
        description={aChanger === null ? '' : `${aChanger.compte.name} (${aChanger.compte.email})`}
        footer={
          <>
            <Button variant="secondary" onClick={changement.fermer}>Annuler</Button>
            <Button variant="primary" loading={roleMut.isPending} onClick={() => { if (aChanger !== null) roleMut.mutate({ id: aChanger.compte.id, role: aChanger.role }); }}>Changer le rôle</Button>
          </>
        }
      >
        {aChanger === null ? null : (
          <p className="text-sm text-slate-700 dark:text-slate-200">
            Aujourd’hui : <strong>{aChanger.compte.roles?.[0] === undefined ? 'aucun rôle' : roleLabelFor(aChanger.compte.roles[0])}</strong>. Ensuite : <strong>{ROLE_OPTIONS.find((o) => o.value === aChanger.role)?.label ?? aChanger.role}</strong>.
            {aChanger.role === 'owner' ? ' Cette personne pourra tout faire, y compris changer votre rôle ou fermer votre compte.' : ''}
          </p>
        )}
        {changement.avis}
      </Modal>

      {aConsulter !== null ? <ConnexionsCompte compte={aConsulter} onClose={() => setAConsulter(null)} /> : null}

      {aDeconnecter !== null ? (
        <ConfirmerDeconnexion
          titre="Déconnecter cet utilisateur ?"
          description={`Toutes les sessions de ${aDeconnecter.name} seront fermées, sur tous ses appareils. Son compte reste ouvert : une nouvelle connexion est possible.`}
          succes="Sessions fermées sur tous ses appareils."
          geste={() => api.post(`/users/${aDeconnecter.id}/sessions/fermer`)}
          onClose={() => setADeconnecter(null)}
        />
      ) : null}

      {/* 🔑 UNE FERMETURE NE SE FAIT PAS SUR UN CLIC. Le geste est reversible
          cote base (`revoked_at` + suppression douce), mais il coupe l'acces a
          quelqu'un : il merite une phrase et un second geste. */}
      <Modal
        open={aFermer !== null}
        onClose={() => setAFermer(null)}
        title="Fermer ce compte ?"
        description={
          aFermer
            ? `${aFermer.name} (${aFermer.email}) n'aura plus accès à cet espace de travail.`
            : ''
        }
        footer={
          <>
            <Button variant="secondary" onClick={() => setAFermer(null)}>
              Annuler
            </Button>
            <Button
              variant="primary"
              loading={fermerMut.isPending}
              onClick={() => {
                if (aFermer) fermerMut.mutate(aFermer.id);
              }}
              iconLeft={<UserMinus className="h-3.5 w-3.5" />}
            >
              Fermer le compte
            </Button>
          </>
        }
      >
        <p className="text-sm text-slate-600 dark:text-slate-300">
          Son appartenance est <strong>révoquée</strong>, pas effacée : la trace de son passage
          reste dans l'historique de l'espace. Réinviter la même adresse plus tard n’est pas
          toujours possible. Si l’invitation est acceptée, le compte rouvre avec le rôle choisi ce
          jour-là, et un nouveau mot de passe à créer.
        </p>
      </Modal>
    </div>
  );
}
