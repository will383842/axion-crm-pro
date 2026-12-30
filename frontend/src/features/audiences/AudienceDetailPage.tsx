/**
 * Sprint Pipeline 360° — AudienceDetailPage.
 *
 * Détail d'une audience : header + KPI + tabs (Membres / Critères / Préparation campagne).
 * Mettre à jour, Supprimer.
 */
import { useEffect, useState } from 'react';
import { useEtatListe } from '@/hooks/useEtatListe';
import { Link, useParams, useNavigate } from '@tanstack/react-router';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { toast } from 'sonner';
import {
  Pencil, RefreshCw, Trash2, Users2, Zap, Mail, Building, Send,
} from 'lucide-react';
import { api, messageApiLisible } from '@/lib/api';
import { enteteVersion, estConflitDeVersion } from '@/lib/version';
import { RESERVE_AU_PROPRIETAIRE, useMesPermissions } from '@/lib/permissions';
import { libelleReferentiel } from '@/lib/prospection-referentiels';
import { TAILLES } from '@/lib/referentiels.generated';
import { useSecteurs } from '@/lib/secteurs';
import {
  Button,
  Card,
  Confirmation,
  EmptyState,
  FicheModifieeAilleurs,
  KpiCard,
  PageHeader,
  QueryErrorState,
  ReponseVideState,
  Spinner,
  StatusPill,
  Tabs,
  type TabItem, useAvantDePerdre } from '@/components/ui';
import { AlerteMiseAJour } from './AlerteMiseAJour';
import { ConfirmerSegment, type GesteSegment } from './ConfirmerSegment';
import { derniereConnue, libelleMembres, messageApresClic, messageEchecSegment } from './listeAudiences';
import type { EmailAudience } from './AudiencesListPage';
import { criteresLisibles } from './criteres-lisibles';
import { useLieux } from './lieux';
import { useProduitsVisibles } from '@/features/socle/produits/useProduits';
import type { ListeManuelle } from '@/features/listes/listes';
import {
  REGLAGE_PAR_DEFAUT,
  reglageVersApi,
  MOTIFS_EXCLUSION,
  type ApercuDestinataires,
  type ReglageDestinataires,
} from './destinataires';
import { ReglageDestinatairesChamps } from './ReglageDestinatairesChamps';
import { ApercuDestinatairesCarte } from './ApercuDestinatairesCarte';
import { demanderAvantDePerdre, oublierSaisies } from '@/components/ui/useAvantDePerdre';
import { useEcranQuitte } from '@/components/ui/useFermetureRetenue';

// ---------------------------------------------------------------------------
// Types
// ---------------------------------------------------------------------------
interface AudienceMember {
  id: number;
  added_at: string;
  company_id: number;
  denomination: string;
  department_code: string | null;
  size_category: string | null;
  sector_main: string | null;
  contact_id: number | null;
  first_name: string | null;
  last_name: string | null;
  email: string | null;
}

interface MembersResponse {
  data: AudienceMember[];
}

type DetailTab = 'members' | 'destinataires' | 'criteria' | 'campaign';

const TABS: Array<TabItem<DetailTab>> = [
  { id: 'members',  label: 'Membres',               icon: <Users2 className="h-3.5 w-3.5" /> },
  // 2026-09-30 — à qui l'audience écrirait : réglage et aperçu chiffré.
  { id: 'destinataires', label: 'Destinataires',    icon: <Mail className="h-3.5 w-3.5" /> },
  { id: 'criteria', label: 'Critères',              icon: <Zap className="h-3.5 w-3.5" /> },
  { id: 'campaign', label: 'Préparation campagne',  icon: <Send className="h-3.5 w-3.5" /> },
];

/**
 * Ouvre l'enveloppe `{ data: … }` de l'API SANS SUPPOSER qu'elle est là.
 *
 * D25-004 — un corps de réponse vide (200 sans contenu, cache intermédiaire,
 * ressource filtrée par une portée) laisse `response.data` à `null`. Le code
 * écrivait `.data.data` : cela lève, et l'écran se met alors à raconter une
 * panne réseau qui n'a pas eu lieu.
 *
 * Rend `null` — jamais `undefined`, que React Query v5 refuse.
 */
function enveloppe<T>(corps: unknown): T | null {
  if (corps === null || corps === undefined || typeof corps !== 'object') return null;
  const contenu = (corps as { data?: unknown }).data;
  return contenu === undefined || contenu === null ? null : (contenu as T);
}

// ---------------------------------------------------------------------------
// Page
// ---------------------------------------------------------------------------
export function AudienceDetailPage() {
  const params = useParams({ strict: false });
  const audienceId = (params as { audienceId?: string }).audienceId;
  const id = Number(audienceId);
  const navigate = useNavigate();
  const qc = useQueryClient();
  // L'onglet vit dans l'adresse : recharger, ou revenir d'une fiche, ramène au même.
  const { etat, filtrer } = useEtatListe({ onglet: 'members' }, { permis: { onglet: TABS.map((t) => t.id) } });
  const envoiVisible = useProduitsVisibles().envoi;
  const [aSupprimer, setASupprimer] = useState(false);

  const idLisible = Number.isFinite(id) && id > 0;

  const { data: audience, isLoading, error, refetch } = useQuery({
    queryKey: ['audience', id],
    // ⚠️ `.data.data` NU EST UN PIÈGE, et il était posé ici. Sur une réponse
    // 200 au corps vide, axios laisse `response.data` à `null` : lire `.data`
    // dessus LÈVE un `TypeError`, React Query le range en erreur, et l'écran
    // affichait « Erreur inattendue — aucune réponse du serveur ». C'est FAUX
    // deux fois : le serveur a répondu, et il a répondu 200. Mesuré le
    // 2026-08-21 (`tests/screens/sablier-eternel.test.tsx`).
    //
    // On rend `null` — et surtout PAS `undefined` : React Query v5 lève
    // « data is undefined » sur un `queryFn` qui rend `undefined`, ce qui
    // ramènerait exactement le faux message d'erreur qu'on vient d'ôter.
    queryFn: async () => enveloppe<EmailAudience>((await api.get(`/audiences/${id}`)).data),
    enabled: idLisible,
    // Un grand segment se calcule en file : on relit tant que le serveur le dit en cours.
    refetchInterval: (q) => (q.state.data?.calcul_en_cours_depuis ? 30_000 : false),
  });
  const enCours = Boolean(audience?.calcul_en_cours_depuis);
  // À la fin du calcul, les membres affichés sont ceux d'avant : on les relit.
  useEffect(() => (enCours ? () => { void qc.invalidateQueries({ queryKey: ['audience-members', id] }); } : undefined), [enCours, id, qc]);

  const {
    data: members,
    isLoading: membersLoading,
    error: membersError,
    refetch: membersRefetch,
  } = useQuery({
    queryKey: ['audience-members', id],
    // Même piège, même parade que ci-dessus.
    queryFn: async () =>
      enveloppe<AudienceMember[]>(
        (await api.get<MembersResponse>(`/audiences/${id}/members`, { params: { limit: 100 } })).data,
      ),
    enabled: idLisible,
  });

  const refreshMutation = useMutation({
    mutationFn: async (version: string | undefined) =>
      (await api.post<{ data: EmailAudience }>(`/audiences/${id}/refresh`, undefined, enteteVersion(version))).data.data,
    onSuccess: (r) => {
      toast.success(messageApresClic(r));
      void qc.invalidateQueries({ queryKey: ['audience', id] });
      void qc.invalidateQueries({ queryKey: ['audience-members', id] });
    },
    onError: (e) => {
      toast.error(messageEchecSegment(e, 'Mise à jour impossible'));
      void qc.invalidateQueries({ queryKey: ['audience', id] });
    },
  });

  const reglerNuit = useMutation({
    mutationFn: async ({ auto_refresh, version }: { auto_refresh: boolean; version: string | undefined }) =>
      api.put<unknown>(`/audiences/${id}`, { auto_refresh }, enteteVersion(version)),
    onSuccess: (_r, { auto_refresh: oui }) => {
      toast.success(oui ? 'Segment mis à jour chaque nuit' : 'Liste figée');
      void qc.invalidateQueries({ queryKey: ['audience', id] });
      void qc.invalidateQueries({ queryKey: ['audiences'] });
    },
    onError: (e) => {
      toast.error(messageEchecSegment(e, 'Réglage impossible'));
      void qc.invalidateQueries({ queryKey: ['audience', id] });
    },
  });
  // Un segment figé ne se recalcule qu'après confirmation : sa liste gardée serait remplacée.
  // La version est celle lue à l'ouverture de la fenêtre.
  const [aConfirmer, setAConfirmer] = useState<{ geste: Extract<GesteSegment, 'remplacer' | 'chaque-nuit'>; version: string | undefined } | null>(null);
  const lectureSeule = useMesPermissions().refuse('modifier');
  const fermer = () => setAConfirmer(null);

  const quitte = useEcranQuitte();
  const deleteMutation = useMutation({
    mutationFn: async () => api.delete(`/audiences/${id}`),
    onSuccess: () => {
      toast.success('Segment supprimé');
      void qc.invalidateQueries({ queryKey: ['audiences'] });
      // Réponse arrivée après un départ : les saisies à l'écran sont celles d'une autre page.
      if (!quitte()) {
        oublierSaisies();
        void navigate({ to: '/audiences' });
      }
    },
    onError: (e) => toast.error(extractApiMessage(e) ?? 'Suppression impossible'),
  });

  // ═══ D25-004 — LE SABLIER QUI NE S'ARRÊTAIT JAMAIS ══════════════════════
  //
  // Cet écran écrivait `if (isLoading || !audience) return <Spinner/>`, la même
  // faute que `CampaignDetailPage`. React Query v5 : sur un échec, `isLoading`
  // retombe à `false` et `audience` reste `undefined` — le second terme restait
  // vrai indéfiniment, le sablier ne pouvait plus disparaître.
  //
  // Les trois façons de n'avoir pas de donnée sont désormais distinguées, parce
  // qu'elles appellent trois gestes différents : lien faux, panne/refus du
  // serveur, ou réponse 200 au corps vide (ce dernier cas n'a AUCUNE erreur à
  // montrer — c'est celui qu'un correctif « `error !== null` » laisse ouvert).
  //
  // ⚠️ `audience === undefined` fait partie de la condition d'échec : React
  // Query conserve la dernière réponse réussie quand un rafraîchissement
  // échoue, et l'effacer ferait perdre à l'écran ce qu'il affichait déjà.
  const echecLecture = error !== null && audience === undefined;

  if (!idLisible) {
    return (
      <div>
        <EmptyState
          title="Adresse de segment invalide"
          description={`L’adresse ne contient pas d’identifiant de segment lisible (« ${String(audienceId ?? '')} »). Le lien est probablement tronqué.`}
          action={<Link to="/audiences"><Button variant="secondary" size="sm">Retour aux segments</Button></Link>}
        />
      </div>
    );
  }
  if (echecLecture) {
    return (
      <div>
        <QueryErrorState error={error} contexte="ce segment" onRetry={() => void refetch()} />
      </div>
    );
  }
  if (isLoading) {
    return <div className="flex h-[60vh] items-center justify-center"><Spinner /></div>;
  }
  if (!audience) {
    return (
      <div>
        <ReponseVideState contexte="ce segment" onRetry={() => void refetch()} />
      </div>
    );
  }

  const derniere = derniereConnue(audience);
  // Sans Envoi, aucune campagne à préparer : l'onglet n'existe pas.
  const campagne = envoiVisible || audience.gestes_ciblage === true;
  const onglets = TABS.filter((t) => t.id !== 'campaign' || campagne);
  const tab: DetailTab = onglets.find((t) => t.id === etat.onglet)?.id ?? 'members';

  return (
    <div>
      <PageHeader
        breadcrumbs={[
          { label: 'Segments', to: '/audiences' },
          { label: audience.name },
        ]}
        title={audience.name}
        subtitle={audience.description ?? undefined}
        badge={
          <div className="flex items-center gap-2">
            <StatusPill tone={audience.is_active ? 'success' : 'neutral'} pulse={audience.is_active}>
              {audience.is_active ? 'Actif' : 'Inactif'}
            </StatusPill>
            {audience.auto_refresh ? <StatusPill tone="info">Mise à jour auto</StatusPill> : <StatusPill tone="neutral">Liste figée</StatusPill>}
          </div>
        }
        actions={
          <>
            <Button
              droit="modifier"
              variant="secondary"
              size="md"
              iconLeft={<Pencil className="h-4 w-4" />}
              onClick={() => { if (demanderAvantDePerdre()) { oublierSaisies(); void navigate({ to: '/audiences/new', search: { modifier: id } as never }); } }}
            >
              Modifier
            </Button>
            <Button
              droit="modifier"
              variant="secondary"
              size="md"
              iconLeft={<RefreshCw className="h-4 w-4" />}
              loading={refreshMutation.isPending}
              onClick={() => { if (audience.auto_refresh) refreshMutation.mutate(audience.version); else setAConfirmer({ geste: 'remplacer', version: audience.version }); }}
            >
              Mettre à jour
            </Button>
            <Button
              droit="supprimer"
              variant="destructive"
              size="md"
              iconLeft={<Trash2 className="h-4 w-4" />}
              loading={deleteMutation.isPending}
              onClick={() => setASupprimer(true)}
            >
              Supprimer
            </Button>
          </>
        }
      />

      {aConfirmer ? (
        <ConfirmerSegment
          geste={aConfirmer.geste}
          segment={audience}
          enCours={refreshMutation.isPending || reglerNuit.isPending}
          horsLigne={refreshMutation.isPaused || reglerNuit.isPaused}
          onFermer={fermer}
          onConfirmer={() => {
            if (aConfirmer.geste === 'remplacer') refreshMutation.mutate(aConfirmer.version, { onSettled: fermer });
            else reglerNuit.mutate({ auto_refresh: true, version: aConfirmer.version }, { onSettled: fermer });
          }}
        />
      ) : null}
      {aSupprimer ? (
        <Confirmation
          titre="Supprimer ce segment ?"
          libelle="Supprimer"
          enCours={deleteMutation.isPending}
          horsLigne={deleteMutation.isPaused}
          onFermer={() => setASupprimer(false)}
          onConfirmer={() => deleteMutation.mutate(undefined, { onSettled: () => setASupprimer(false) })}
        >
          <p>« {audience.name} » ({libelleMembres(audience)}). Les fiches elles-mêmes ne sont pas touchées.</p>
        </Confirmation>
      ) : null}

      <div className="mb-4 empty:hidden"><AlerteMiseAJour segment={audience} /></div>

      {/* KPIs */}
      <div className="mb-6 grid grid-cols-2 gap-3 md:grid-cols-4">
        <KpiCard
          tone="sky"
          label="Membres"
          value={<span className="text-lg">{libelleMembres(audience)}</span>}
        />
        <KpiCard
          tone="violet"
          label="Dernière mise à jour"
          value={derniere ? formatRelative(derniere) : 'Date inconnue'}
          sublabel={
            derniere
              ? new Date(derniere).toLocaleString('fr-FR')
              : audience.auto_refresh
                ? 'mise à jour automatique chaque nuit à 4 h'
                : '—'
          }
        />
        <KpiCard
          tone={audience.is_active ? 'emerald' : 'slate'}
          label="Statut"
          value={audience.is_active ? 'Actif' : 'Inactif'}
          sublabel={audience.is_active && audience.auto_refresh ? 'mis à jour chaque nuit' : 'jamais mis à jour seul'}
        />
        <KpiCard
          tone={audience.auto_refresh ? 'amber' : 'slate'}
          label="Mise à jour auto"
          value={audience.auto_refresh ? 'Oui' : 'Non'}
          sublabel={audience.auto_refresh ? 'chaque jour' : 'à la main seulement'}
        />
      </div>

      {campagne ? (
        <p className="mb-4 text-sm text-slate-700 dark:text-slate-300">
          Pour connaître le nombre exact qui partira, créez la campagne : les types d’entreprises non ouverts, les oppositions et les personnes déjà contactées y sont retirés.
        </p>
      ) : null}

      <Card padding="md" className="mb-4">
        <label className="inline-flex items-center gap-2 text-sm font-medium text-slate-800 dark:text-slate-200">
          <input
            type="checkbox"
            className="h-4 w-4 rounded"
            aria-describedby="aide-nuit"
            checked={audience.auto_refresh}
            disabled={lectureSeule || reglerNuit.isPending}
            onChange={(e) => { if (e.target.checked) setAConfirmer({ geste: 'chaque-nuit', version: audience.version }); else reglerNuit.mutate({ auto_refresh: false, version: audience.version }); }}
          />
          Mise à jour chaque nuit
        </label>
        <p id="aide-nuit" className="mt-1 text-sm text-slate-600 dark:text-slate-300">
          {audience.auto_refresh
            ? audience.is_active ? 'La liste suit les critères : elle est recalculée chaque nuit.' : 'Le segment est inactif : la liste n’est plus recalculée tant qu’il n’est pas réactivé.'
            : 'Liste figée : elle ne change que si vous cliquez sur « Mettre à jour ».'}
        </p>
      </Card>

      {/* Tabs */}
      <div className="mb-4">
        <Tabs items={onglets} value={tab} onChange={(t) => { if (t !== tab && demanderAvantDePerdre()) filtrer({ onglet: t }); }} variant="underline" />
      </div>

      {tab === 'members' ? (
        <MembersTab
          members={members ?? []}
          calcule={audience.refreshed_at !== null}
          enCours={enCours}
          loading={membersLoading}
          // Mesure du 2026-08-21 : la fiche pouvait arriver et les MEMBRES
          // échouer. L'onglet affichait alors « Aucun membre pour l'instant.
          // Lance un refresh » — une affirmation sur un segment qu'il n'avait
          // pas pu lire, et une invitation à un geste qui ne sert à rien.
          error={membersError}
          onRetry={() => void membersRefetch()}
        />
      ) : null}
      {tab === 'destinataires' ? (
        <DestinatairesTab audience={audience} />
      ) : null}
      {tab === 'criteria' ? (
        <CriteriaTab audience={audience} />
      ) : null}
      {tab === 'campaign' ? (
        <PreparationCampagneTab audience={audience} />
      ) : null}
    </div>
  );
}

// ---------------------------------------------------------------------------
// Tab — Membres
// ---------------------------------------------------------------------------
function MembersTab({
  members,
  calcule,
  enCours,
  loading,
  error,
  onRetry,
}: {
  members: AudienceMember[];
  /** Le segment a déjà été calculé : une liste vide est alors un résultat, pas une attente. */
  calcule: boolean;
  enCours: boolean;
  loading: boolean;
  error: unknown;
  onRetry: () => void;
}) {
  const secteurs = useSecteurs();
  // D25-001 appliqué à un ONGLET : « la liste est vide » et « je n'ai pas pu
  // lire la liste » ne se disent plus pareil. L'échec passe AVANT le
  // chargement — sur un échec, `loading` est déjà `false`, mais l'ordre rend
  // l'intention lisible et protège d'une inversion future.
  if (error !== null && error !== undefined && members.length === 0) {
    return (
      <QueryErrorState error={error} contexte="les membres de ce segment" onRetry={onRetry} />
    );
  }
  if (loading) {
    return <div className="flex h-40 items-center justify-center"><Spinner /></div>;
  }
  if (members.length === 0) {
    return (
      <Card padding="lg" className="text-center text-sm text-slate-500 dark:text-slate-400">
        {enCours
          ? 'Les membres s’afficheront ici à la fin du calcul.'
          : calcule
          ? 'Aucun membre pour l’instant : aucune fiche ne correspond aux critères de ce segment.'
          : 'Aucun membre pour l\'instant. Cliquez sur « Mettre à jour » pour calculer la liste.'}
      </Card>
    );
  }
  return (
    <Card padding="none" className="overflow-hidden">
      <div role="group" aria-label="Tableau des membres" tabIndex={0} className="overflow-x-auto">
        <table className="w-full text-sm">
          <thead className="bg-slate-50 text-left text-xs font-semibold uppercase tracking-wider text-slate-500 dark:bg-slate-800/60 dark:text-slate-400">
            <tr>
              <th className="px-4 py-2.5">Entreprise</th>
              <th className="px-4 py-2.5">Dépt</th>
              <th className="px-4 py-2.5">Taille</th>
              <th className="px-4 py-2.5">Secteur</th>
              <th className="px-4 py-2.5">Contact email</th>
            </tr>
          </thead>
          <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
            {members.map((m) => (
              <tr key={m.id} className="hover:bg-slate-50 dark:hover:bg-slate-800/40">
                <td className="px-4 py-2.5">
                  <div className="flex items-center gap-1.5">
                    <Building className="h-3.5 w-3.5 text-slate-500" />
                    <Link to="/companies/$companyId" params={{ companyId: String(m.company_id) }} className="font-medium text-slate-900 hover:underline dark:text-white">
                      {m.denomination}
                    </Link>
                  </div>
                </td>
                <td className="px-4 py-2.5 font-mono text-xs tabular-nums text-slate-600 dark:text-slate-400">
                  {m.department_code ?? '—'}
                </td>
                <td className="px-4 py-2.5 text-xs text-slate-600 dark:text-slate-400">
                  {libelleReferentiel(TAILLES, m.size_category) ?? '—'}
                </td>
                <td className="px-4 py-2.5 text-xs text-slate-600 dark:text-slate-400">
                  {libelleReferentiel(secteurs.connus, m.sector_main) ?? '—'}
                </td>
                <td className="px-4 py-2.5">
                  {m.email ? (
                    <div className="flex items-center gap-1.5">
                      <Mail className="h-3.5 w-3.5 text-emerald-500" />
                      <span className="text-xs text-slate-700 dark:text-slate-300">
                        {m.first_name ? `${m.first_name} ${m.last_name ?? ''} · ` : ''}
                        <span className="font-mono">{m.email}</span>
                      </span>
                    </div>
                  ) : (
                    <span className="text-xs italic text-slate-500">aucun email</span>
                  )}
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
      {members.length >= 100 ? (
        <div className="border-t border-slate-100 bg-slate-50 px-4 py-2 text-center text-xs text-slate-500 dark:border-slate-800 dark:bg-slate-800/40 dark:text-slate-400">
          Affichage des 100 premiers membres. Le segment complet contient potentiellement plus.
        </div>
      ) : null}
    </Card>
  );
}

// ---------------------------------------------------------------------------
// Tab — Destinataires (2026-09-30)
// ---------------------------------------------------------------------------
/**
 * Le réglage « à qui écrire dans chaque organisation », enregistré sur
 * l'audience, et l'aperçu chiffré qu'il donne : organisations, adresses
 * DISTINCTES (jamais deux fois la même), exclues par motif. Rien n'est envoyé.
 */
function DestinatairesTab({ audience }: { audience: EmailAudience }) {
  const qc = useQueryClient();
  const lectureSeule = useMesPermissions().refuse('modifier');
  // t3 : la version est celle du premier changement ; une relecture pendant la saisie ne la rajeunit pas.
  const [saisie, setSaisie] = useState<{ reglage: ReglageDestinataires; version: string | undefined } | null>(null);
  const lue = { reglage: audience.destinataires ?? REGLAGE_PAR_DEFAUT, version: audience.version };
  const { reglage, version } = saisie ?? lue;
  const setReglage = (r: ReglageDestinataires) => setSaisie({ reglage: r, version });
  useAvantDePerdre(!lectureSeule && saisie !== null && JSON.stringify(saisie.reglage) !== JSON.stringify(lue.reglage));
  const listeExigee = (audience.criteria.all ?? []).some(
    (c) => c.field === 'liste_manuelle' && c.op === 'in',
  );

  const apercu = useQuery({
    queryKey: ['audience', audience.id, 'destinataires'],
    queryFn: async () =>
      enveloppe<ApercuDestinataires>((await api.get(`/audiences/${audience.id}/destinataires`)).data),
  });

  const enregistrement = useMutation({
    mutationFn: async () => (await api.put<unknown>(`/audiences/${audience.id}`, reglageVersApi(reglage), enteteVersion(version))).data,
    onSuccess: async () => {
      toast.success('Réglage des destinataires enregistré');
      // La version d'après d'abord, la saisie rendue ensuite.
      await qc.invalidateQueries({ queryKey: ['audience', audience.id] });
      setSaisie(null);
    },
    onError: (e) => { if (!estConflitDeVersion(e)) toast.error(extractApiMessage(e) ?? 'Enregistrement impossible'); },
  });
  const recharger = async () => {
    try {
      await qc.refetchQueries({ queryKey: ['audience', audience.id], exact: true }, { throwOnError: true });
    } catch {
      return; // relecture en panne : la saisie et l'alerte restent.
    }
    setSaisie(null);
    enregistrement.reset();
  };

  return (
    <div className="grid grid-cols-1 gap-6 lg:grid-cols-[minmax(0,2fr)_minmax(280px,1fr)]">
      <Card padding="md" className="space-y-4">
        <fieldset disabled={lectureSeule} className="min-w-0" aria-label="Réglage des destinataires">
          <ReglageDestinatairesChamps valeur={reglage} onChange={setReglage} listeExigee={listeExigee} />
        </fieldset>
        {lectureSeule ? <p className="text-sm text-slate-600">Votre compte est en lecture seule : ce réglage n’est pas modifiable.</p> : null}
        {estConflitDeVersion(enregistrement.error) ? <FicheModifieeAilleurs onRecharger={() => void recharger()} /> : null}
        <Button
          droit="modifier"
          variant="primary"
          size="md"
          loading={enregistrement.isPending}
          onClick={() => enregistrement.mutate()}
        >
          Enregistrer le réglage
        </Button>
      </Card>
      <Card padding="md">
        <h3 className="mb-3 text-sm font-semibold text-slate-900 dark:text-white">Aperçu (rien n’est envoyé)</h3>
        {apercu.isLoading ? (
          <div className="flex h-24 items-center justify-center"><Spinner /></div>
        ) : apercu.error !== null ? (
          <QueryErrorState error={apercu.error} contexte="les destinataires de ce segment" onRetry={() => void apercu.refetch()} />
        ) : apercu.data ? (
          <ApercuDestinatairesCarte apercu={apercu.data} />
        ) : (
          <ReponseVideState contexte="les destinataires de ce segment" onRetry={() => void apercu.refetch()} />
        )}
      </Card>
    </div>
  );
}

// ---------------------------------------------------------------------------
// Tab — Critères
// ---------------------------------------------------------------------------
function CriteriaTab({ audience }: { audience: EmailAudience }) {
  const secteurs = useSecteurs();
  // Les noms des listes manuelles, SI l'écran de création les a déjà chargés :
  // lecture du cache seulement, aucun appel ajouté (sinon « une liste manuelle »).
  const qc = useQueryClient();
  const listes = qc.getQueryData<ListeManuelle[]>(['listes-manuelles']) ?? [];
  const lieux = useLieux(audience.criteria);
  const lignes = criteresLisibles(
    audience.criteria,
    Object.fromEntries(listes.map((l) => [l.id, l.nom])),
    secteurs.connus,
    lieux,
  );
  return (
    <div className="space-y-3">
      <Card padding="md">
        <h3 className="mb-3 text-sm font-semibold text-slate-900 dark:text-white">Critères du segment</h3>
        {lignes.length === 0 ? (
          <p className="text-sm text-slate-500 dark:text-slate-400">Aucun critère : toutes les fiches sont retenues, sauf les fiches protégées et la presse.</p>
        ) : (
          <ul className="space-y-1.5" aria-label="Critères du segment">
            {lignes.map((l, i) => (
              <li key={i} className="text-sm text-slate-700 dark:text-slate-300">
                {l.bloc === 'Doit correspondre' ? null : (
                  <span className="mr-1 text-xs font-medium uppercase tracking-wide text-slate-500">{l.bloc}</span>
                )}
                <span className="font-medium text-slate-900 dark:text-white">{l.libelle}</span>
                {l.valeur !== '' ? <> : {l.valeur}</> : null}
              </li>
            ))}
          </ul>
        )}
      </Card>
    </div>
  );
}

// ---------------------------------------------------------------------------
// Tab — Préparation campagne (DM1-CIB), dès qu'Envoi est dans l'offre.
// ---------------------------------------------------------------------------
/**
 * Ce que l'audience donnerait à une campagne : combien d'adresses distinctes
 * on peut joindre, combien sont écartées et POURQUOI, puis le bouton qui
 * mène à l'assistant d'Envoi. Sans Envoi dans l'offre, le bouton n'existe pas.
 * Rien n'est envoyé d'ici.
 */
function PreparationCampagneTab({ audience }: { audience: EmailAudience }) {
  const envoiVisible = useProduitsVisibles().envoi;
  const { refuse } = useMesPermissions();
  // Même clé que l'onglet « Destinataires » : un seul appel pour les deux.
  const apercu = useQuery({
    queryKey: ['audience', audience.id, 'destinataires'],
    queryFn: async () =>
      enveloppe<ApercuDestinataires>((await api.get(`/audiences/${audience.id}/destinataires`)).data),
  });

  if (apercu.isLoading) {
    return <div className="flex h-24 items-center justify-center"><Spinner /></div>;
  }
  if (apercu.error !== null) {
    return <QueryErrorState error={apercu.error} contexte="la préparation de cette campagne" onRetry={() => void apercu.refetch()} />;
  }
  const d = apercu.data;
  if (!d) {
    return <ReponseVideState contexte="la préparation de cette campagne" onRetry={() => void apercu.refetch()} />;
  }
  const motifs = Object.entries(d.exclues).filter(([, n]) => n > 0);

  return (
    <div className="grid grid-cols-1 gap-6 lg:grid-cols-[minmax(0,2fr)_minmax(280px,1fr)]">
      <div className="space-y-4">
        <Card padding="md">
          <h3 className="mb-3 text-lg font-bold text-slate-900">Taille joignable</h3>
          <p className="text-2xl font-bold tabular-nums text-slate-900" aria-label="Adresses joignables">
            {d.destinataires.toLocaleString('fr-FR')}
          </p>
          <p className="mt-1 text-sm text-slate-600">
            adresses distinctes, dans {d.organisations_avec_destinataire.toLocaleString('fr-FR')} entreprise{d.organisations_avec_destinataire > 1 ? 's' : ''} sur{' '}
            {d.organisations.toLocaleString('fr-FR')}. Une adresse n’est jamais comptée deux fois.
          </p>
        </Card>
        <Card padding="md">
          <h3 className="mb-3 text-lg font-bold text-slate-900">Motifs d’exclusion</h3>
          {motifs.length === 0 ? (
            <p className="text-sm text-slate-600">Aucune adresse écartée.</p>
          ) : (
            <ul className="space-y-1.5 text-sm text-slate-700" aria-label="Motifs d’exclusion">
              {motifs.map(([motif, n]) => (
                <li key={motif} className="flex justify-between gap-3">
                  <span>{MOTIFS_EXCLUSION[motif] ?? 'Autre motif'}</span>
                  <span className="font-medium tabular-nums">{n.toLocaleString('fr-FR')}</span>
                </li>
              ))}
            </ul>
          )}
        </Card>
      </div>
      <Card padding="md" className="h-fit space-y-3">
        <div className="flex items-center gap-2">
          <Send className="h-5 w-5 text-produit" aria-hidden="true" />
          <h3 className="text-lg font-bold text-slate-900">Lancer une campagne</h3>
        </div>
        {envoiVisible && refuse('gererEspace') ? (
          <p className="text-sm text-slate-600">{RESERVE_AU_PROPRIETAIRE}.</p>
        ) : envoiVisible ? (
          <>
            <p className="text-sm text-slate-600">
              L’assistant d’Envoi démarre avec ce segment comme cible. Rien ne part avant votre validation.
            </p>
            <Link
              to="/envoi/campagnes/nouvelle"
              search={{ audience: audience.id } as never}
              className="inline-flex h-11 items-center justify-center gap-2 rounded-lg bg-produit px-4 text-sm font-medium text-white shadow-produit transition hover:bg-produit-fonce focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-produit focus-visible:ring-offset-1 sm:h-9"
            >
              <Send className="h-4 w-4" aria-hidden="true" />
              Lancer une campagne
            </Link>
          </>
        ) : (
          <p className="text-sm text-slate-600">
            L’envoi d’e-mails n’est pas activé pour votre espace. Les chiffres ci-contre restent valables le jour où il le sera.
          </p>
        )}
      </Card>
    </div>
  );
}

// ---------------------------------------------------------------------------
// Utils
// ---------------------------------------------------------------------------
function formatRelative(iso: string | null): string {
  if (!iso) return 'jamais';
  const date = new Date(iso);
  const diffSec = Math.floor((Date.now() - date.getTime()) / 1000);
  if (diffSec < 60) return 'à l\'instant';
  if (diffSec < 3600) return `il y a ${Math.floor(diffSec / 60)} min`;
  if (diffSec < 86400) return `il y a ${Math.floor(diffSec / 3600)} h`;
  if (diffSec < 2592000) return `il y a ${Math.floor(diffSec / 86400)} j`;
  return date.toLocaleDateString('fr-FR');
}

/** Lot 2 UX — jamais un code brut à l'écran (voir `messageApiLisible`). */
function extractApiMessage(err: unknown): string | null {
  return messageApiLisible(err);
}
