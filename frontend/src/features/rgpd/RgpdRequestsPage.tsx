import { useRef, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useMatch } from '@tanstack/react-router';
import { ClipboardList, Download, FilePlus2, ShieldCheck } from 'lucide-react';
import {
  Button,
  Card,
  CompaniesTableSkeleton,
  EmptyState,
  Input,
  Modal,
  PageHeader,
  QueryErrorState,
  SegmentedControl,
  StatusPill,
  mapStatusToTone,
  cn,
  TableScroll,
  useAvantDePerdre,
  useFermetureRetenue,
} from '@/components/ui';
import { CREATION_PERDUE, DELAI_EXPORT, api, messageApiLisible, messageExport, qualifierErreur, reponsePerdue } from '@/lib/api';
import { useEtatListe, usePageBornee } from '@/hooks/useEtatListe';
import { useCleDeGeste } from '@/hooks/useCleDeGeste';
import { RESERVE_AU_PROPRIETAIRE } from '@/lib/permissions';
import { exporterRegistre } from '@/features/envoi/conformite/composants/api';
import { useDroits } from '@/features/origines/droits';
import { Pagination } from '@/features/companies/components/Pagination';
import { LiensAVerifier, LignesAVerifier, lignesDuBilan } from '@/features/contacts-a-valider/LignesAVerifier';
import { EXPLICATION_EFFACEMENT, STATUTS_RGPD, TYPES_RGPD } from './mots';
import { FichesAVerifier, useFichesAVerifier } from './FichesAVerifier';
import { LiensFichesEntreprise, NumeroSurFiches, fichesDuBilan } from './NumeroSurFiches';
import { DossierRemis, avecDossier, leJour, lienRemis, type LienRemis } from './DossierRemis';
import { toast } from 'sonner';
import { SiDroit } from '@/components/ui/SiDroit';

type RgpdType = 'access' | 'portability' | 'erasure' | 'rectification' | 'opposition';
type RgpdStatus = 'pending' | 'processing' | 'done' | 'rejected' | 'expired';

const translateRgpdStatus = (statut: string): string => STATUTS_RGPD[statut.toLowerCase()] ?? statut;
const translateRgpdType = (type: string): string => TYPES_RGPD[type.toLowerCase()] ?? type;

interface RgpdRequest {
  id: number;
  type: RgpdType;
  status: RgpdStatus;
  subject_email: string;
  requested_at: string;
  processed_at?: string | null;
  note?: string | null;
  /** Fin de validité du lien du dossier (accès, portabilité) ; le lien lui-même n'est rendu qu'une fois. */
  export_expires_at?: string | null;
  /**
   * Verdict de la preuve DIFFÉRÉE d'un effacement (`VerifierEffacementRgpd`) :
   * `en_attente` tant qu'elle n'a pas tourné, `incomplete` si des coordonnées
   * restent, `echec` si elle a échoué — la demande reste alors « En traitement », avec le motif.
   */
  metadata?: { verification?: string; motif?: string; result?: unknown; prospection_arretee_le?: string; apporteurs_a_verifier_le?: string } | null;
}

/** Page de Laravel ; `degraded` : le serveur n'a pas pu lire la base (réponse 200, liste vide). */
interface ReponseListe {
  data: RgpdRequest[];
  last_page?: number;
  total?: number;
  degraded?: boolean;
  export_oppositions?: boolean;
}

function verificationEffacement(r: RgpdRequest): string | null {
  if (r.type !== 'erasure') return null;
  if (r.status === 'pending' && r.metadata?.prospection_arretee_le) return 'Prospection arrêtée. L’effacement attend un autre propriétaire.';
  if (r.status === 'pending' && r.metadata?.apporteurs_a_verifier_le) return 'Prospection arrêtée. Apporteurs à vérifier, puis à traiter avec une note.';
  const verification = r.metadata?.verification;
  if (verification === 'incomplete') {
    return r.metadata?.motif ?? 'Effacement incomplet : coordonnées encore présentes.';
  }
  if (verification === 'echec') {
    return r.metadata?.motif ?? 'La vérification de l’effacement a échoué.';
  }
  if (verification === 'en_attente') return 'Vérification de l’effacement en attente.';
  return null;
}

const TYPE_OPTIONS: Array<{ id: RgpdType | 'all'; label: string; article?: string }> = [
  { id: 'all', label: 'Toutes' },
  { id: 'access', label: 'Accès', article: 'art. 15' },
  { id: 'portability', label: 'Portabilité', article: 'art. 20' },
  { id: 'erasure', label: 'Effacement', article: 'art. 17' },
  { id: 'rectification', label: 'Rectification', article: 'art. 16' },
  { id: 'opposition', label: 'Opposition', article: 'art. 21' },
];

/** Le message du serveur quand aucun dossier n'a été fabriqué : la demande n'a pas changé. */
function dossierNonFabrique(e: unknown): string | null {
  const recu = (e as { response?: { data?: { error?: string; message?: string } } } | null)?.response?.data;
  return recu?.error === 'dossier_non_fabrique' || recu?.error === 'fiche_hors_demande' ? recu.message ?? 'Le dossier n’a pas pu être fabriqué.' : null;
}

/**
 * La demande que désigne l'adresse (`?demande=N`, lien d'une notification), mise en avant au-dessus de la liste.
 * Introuvable, hors de ce compte ou illisible : rien, la liste reste telle quelle.
 */
function DemandeSignalee() {
  const brute = (useMatch({ strict: false }).search as { demande?: unknown }).demande;
  const voulue = typeof brute === 'string' || typeof brute === 'number' ? String(brute) : '';
  const valide = /^[1-9]\d{0,17}$/.test(voulue);
  const lue = useQuery({
    queryKey: ['rgpd-requests', 'signalee', voulue],
    enabled: valide,
    queryFn: async () => (await api.get<ReponseListe>('/rgpd/requests', { params: { demande: voulue } })).data,
  });
  const d = lue.data?.data.find((r) => String(r.id) === voulue);
  if (!valide || d === undefined) return null;
  return (
    <section aria-label="Demande signalée" className="mb-4 rounded-lg bg-amber-50 px-4 py-3 text-sm text-amber-900 ring-2 ring-amber-300">
      <h2 className="titre-section font-semibold">Demande signalée</h2>
      <p className="break-words">
        {translateRgpdType(d.type)} · {d.subject_email} · {translateRgpdStatus(d.status)} · reçue le {new Date(d.requested_at).toLocaleString('fr-FR')}
      </p>
      <LiensFichesEntreprise {...fichesDuBilan(d.metadata?.result)} />
    </section>
  );
}

const GRID = 'minmax(110px,1fr) minmax(220px,1.4fr) 130px 150px 150px 130px';

export function RgpdRequestsPage() {
  const qc = useQueryClient();
  // V1-29 — agir sur une demande (créer, traiter) = droit rgpd.handle, propriétaire seul : le geste reste visible, grisé, avec sa raison.
  const peutTraiter = useDroits().traiter;
  const { etat, page, filtrer, allerPage } = useEtatListe({ type: 'all' }, { permis: { type: TYPE_OPTIONS.map((t) => t.id) } });
  const typeFilter = etat.type as RgpdType | 'all';
  const [newOpen, setNewOpen] = useState(false);
  const [processOpen, setProcessOpen] = useState<RgpdRequest | null>(null);
  const [newType, setNewType] = useState<RgpdType | ''>('');
  const [newEmail, setNewEmail] = useState('');
  const [emailQuitte, setEmailQuitte] = useState(false);
  const emailComplet = /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(newEmail.trim());
  const [processNote, setProcessNote] = useState('');
  /** U4 : le lien du dossier, rendu une seule fois, et la demande dont on veut refaire le lien. */
  const [remis, setRemis] = useState<LienRemis | null>(null);
  const [aRefaire, setARefaire] = useState<RgpdRequest | null>(null);
  /** MC-07 — ce que le dernier effacement traité laisse à vérifier. */
  const [aVerifier, setAVerifier] = useState({ total: 0, ids: [] as number[] });
  /** Les fiches entreprise qui portent encore un numéro de la dernière personne traitée. */
  const [surFiches, setSurFiches] = useState(fichesDuBilan(null));

  // Registre des oppositions : un fichier CSV (la liste de ceux à qui on n'écrit plus). Route du produit Envoi : deux par heure.
  const exportMut = useMutation({
    mutationFn: exporterRegistre,
    onSuccess: () => toast.success('Registre des oppositions exporté'),
    onError: (e) => toast.error(messageExport(e, 'L’export n’a pas pu aboutir. Réessayez dans un instant.')),
  });

  // Le serveur rend 25 demandes par page et filtre lui-même par type : filtrer ici ne lirait que la page reçue.
  const list = useQuery({
    queryKey: ['rgpd-requests', 'liste', typeFilter, page],
    queryFn: async () =>
      (await api.get<ReponseListe>('/rgpd/requests', { params: { page, ...(typeFilter === 'all' ? {} : { type: typeFilter }) } })).data,
  });

  // Dernières bornes lues pour ce filtre : la pagination reste pendant un chargement ou une panne de page.
  const [bornes, setBornes] = useState<{ type: RgpdType | 'all'; derniere: number; total: number | undefined } | null>(null);
  if (list.data !== undefined && list.data.degraded !== true) {
    const derniere = list.data.last_page ?? 1;
    const total = list.data.total;
    if (bornes?.type !== typeFilter || bornes.derniere !== derniere || bornes.total !== total) setBornes({ type: typeFilter, derniere, total });
  }
  const connues = bornes?.type === typeFilter ? bornes : null;
  usePageBornee(page, connues?.derniere, allerPage);

  // DM1-COM : le bouton n'existe que si le serveur l'annonce (`export_oppositions: true`), c'est-à-dire quand la route
  // d'export servirait ce compte : produit Envoi actif, propriétaire ET droit d'export.
  const exportAnnonce = list.data?.export_oppositions === true;

  // H46-008 — la forme des reponses de MUTATION est declaree, comme elle l'est
  // deja en lecture ligne 78.
  //
  // Sans parametre generique, `axios` rend `any` : le `.data` traversait le
  // `mutationFn`, `useMutation` en heritait, et tout ce qu'on en aurait fait
  // ensuite echappait a `tsc`. Cinq mutations du produit etaient dans ce cas,
  // et les cinq `no-unsafe-return` correspondants etaient GELES dans
  // `eslint-suppressions.json` — un defaut qui ne rougissait plus.
  //
  // ⚠️ Mesure du 2026-08-22, lue dans le controleur et non supposee :
  // `RgpdRequestsController::store()` fait `return $this->ok($req, 201)` et
  // `ApiController::ok()` fait `response()->json($data)` — la demande est
  // rendue A LA RACINE, sans clef `data`. C'est `index()` qui passe par un
  // paginateur, d'ou le `{ data: … }` de la lecture. Les deux formes different
  // pour de vrai : les confondre etait le piege de ce correctif.
  const geste = useCleDeGeste();
  const createMut = useMutation({
    onSettled: () => { enVol.current.delete('creer'); },
    mutationFn: async () =>
      (await api.post<RgpdRequest>('/rgpd/requests', { type: newType, subject_email: newEmail }, geste.pour([newType, newEmail])))
        .data,
    onSuccess: () => {
      toast.success('Demande RGPD créée');
      fermerCreation();
      qc.invalidateQueries({ queryKey: ['rgpd-requests'] });
    },
    onError: (e) => {
      toast.error(reponsePerdue(e) ? CREATION_PERDUE : (qualifierErreur(e).status === 422 ? messageApiLisible(e) : null) ?? 'La demande n’a pas pu être créée.');
      if (reponsePerdue(e)) void qc.invalidateQueries({ queryKey: ['rgpd-requests'] });
    },
  });

  /** La réponse de la demande A ne ferme pas la fenêtre ouverte depuis sur B. */
  // Lu au moment de la réponse, pas à l'envoi. La note est vidée à l'ouverture suivante.
  const fermerTraitement = (id: number) => setProcessOpen((ouverte) => (ouverte?.id === id ? null : ouverte));
  const fermerCreation = () => { geste.terminer(); setNewOpen(false); setNewEmail(''); setNewType(''); setEmailQuitte(false); };
  const aPerdre = useAvantDePerdre((newOpen && (newEmail !== '' || newType !== '')) || (processOpen !== null && processNote.trim() !== ''));
  const creation = useFermetureRetenue(createMut.isPending, aPerdre.garder(fermerCreation), createMut.isPaused);
  const quitterTraitement = aPerdre.garder(() => { setProcessOpen(null); setProcessNote(''); });
  /** La demande dont on prépare le dossier : ses fiches sont relues à chaque ouverture. */
  const enPreparation = aRefaire ?? (processOpen !== null && avecDossier(processOpen.type) ? processOpen : null);
  const choix = useFichesAVerifier(remis === null ? enPreparation?.id ?? null : null);
  /** Un second clic peut arriver avant que le bouton ne se grise : un seul envoi à la fois par geste et par demande. */
  const enVol = useRef(new Set<string>());
  const uneFois = (cle: string, envoyer: () => void) => {
    if (enVol.current.has(cle)) return;
    enVol.current.add(cle);
    envoyer();
  };
  const processMut = useMutation({
    // H46-008 — mesure du 2026-08-22, `RgpdRequestsController::process()` :
    // `return $this->ok(['request' => $req->fresh(), 'result' => $result])`.
    // `result` est volontairement `unknown` : sa forme depend du TYPE de la
    // demande (effacement, portabilite, opposition…) et lui inventer ici une
    // structure commune serait affirmer sans mesure. `unknown` oblige a
    // qualifier avant de lire — c'est exactement ce qu'on veut de ce champ.
    mutationFn: async (id: number) =>
      (
        await api.post<{ request: RgpdRequest; result: unknown }>(
          `/rgpd/requests/${id}/process`,
          { note: processNote, ...choix.corps },
          { timeout: DELAI_EXPORT },
        )
      ).data,
    onSuccess: (rendu, id) => {
      setAVerifier(rendu.request.type === 'erasure' ? lignesDuBilan(rendu.result) : { total: 0, ids: [] });
      setSurFiches(fichesDuBilan(rendu.result));
      toast.success('Demande traitée');
      if (avecDossier(rendu.request.type)) setRemis(lienRemis(rendu.request.subject_email, rendu.result));
      fermerTraitement(id);
      qc.invalidateQueries({ queryKey: ['rgpd-requests'] });
    },
    onSettled: (_rendu, _erreur, id) => { enVol.current.delete(`traiter-${id}`); },
    onError: (e, id) => {
      if ((e as { response?: { data?: { prospection_arretee?: boolean } } }).response?.data?.prospection_arretee === true) {
        toast.warning(messageApiLisible(e), { duration: 15_000 });
        setSurFiches(fichesDuBilan((e as { response?: { data?: unknown } }).response?.data));
        fermerTraitement(id);
        void qc.invalidateQueries({ queryKey: ['rgpd-requests'] });
        return;
      }
      if (dossierNonFabrique(e) !== null) { void choix.lecture.refetch(); return; } // dit dans la fenêtre, qui reste ouverte
      if (!reponsePerdue(e)) { toast.error((qualifierErreur(e).status === 422 ? messageApiLisible(e) : null) ?? 'La demande n’a pas pu être traitée. Réessayez dans un instant.'); return; }
      toast.error('La réponse du serveur s’est perdue : la demande est peut-être traitée. Vérifiez son statut dans la liste avant de recommencer.');
      fermerTraitement(id);
      void qc.invalidateQueries({ queryKey: ['rgpd-requests'] });
    },
  });

  const lienMut = useMutation({
    mutationFn: async (id: number) =>
      (await api.post<{ request: RgpdRequest; result: unknown }>(`/rgpd/requests/${id}/lien`, choix.corps, { timeout: DELAI_EXPORT })).data,
    onSuccess: (rendu) => {
      setARefaire(null);
      setRemis(lienRemis(rendu.request.subject_email, rendu.result));
    },
    onError: (e) => { if (dossierNonFabrique(e) !== null) void choix.lecture.refetch(); }, // sinon chaque nouvel essai repartirait avec les fiches d'avant
    onSettled: (_rendu, _erreur, id) => {
      enVol.current.delete(`lien-${id}`);
      return qc.invalidateQueries({ queryKey: ['rgpd-requests'] });
    },
  });
  const refaire = useFermetureRetenue(lienMut.isPending, () => setARefaire(null), lienMut.isPaused);

  // Pendant l'envoi, la fenêtre reste : un échec ne se perd pas. L'envoi lui-même n'attend rien.
  const traitement = useFermetureRetenue(processMut.isPending, quitterTraitement, processMut.isPaused);

  const rows = list.data?.data ?? [];
  /** Rectification : rien n'est automatique, le serveur refuse sans la trace de ce qui a été fait. */
  const noteObligatoire = processOpen?.type === 'rectification';

  return (
    <div>
      <PageHeader
        surTitre="Commun"
        title="Demandes RGPD"
        subtitle="Demandes des personnes sur leurs données (accès, effacement…)"
        actions={
          <>
            <SiDroit droit="gererUtilisateurs">
              <a href="/rgpd/sans-contact" className="self-center text-sm font-medium text-produit underline">Sans contact depuis plus de 3 ans</a>
            </SiDroit>
            {exportAnnonce ? (
              <Button
                variant="secondary"
                iconLeft={<Download className="h-3.5 w-3.5" />}
                loading={exportMut.isPending}
                onClick={() => exportMut.mutate()}
              >
                Exporter le registre des oppositions
              </Button>
            ) : null}
            <Button
              variant="primary"
              iconLeft={<FilePlus2 className="h-3.5 w-3.5" />}
              disabled={!peutTraiter}
              title={peutTraiter ? undefined : RESERVE_AU_PROPRIETAIRE}
              onClick={() => setNewOpen(true)}
            >
              Nouvelle demande
            </Button>
            {!peutTraiter && <span className="self-center text-xs text-slate-600">{RESERVE_AU_PROPRIETAIRE}</span>}
          </>
        }
      />

      <div className="mb-4 flex flex-wrap items-center gap-2">
        <SegmentedControl
          className="max-w-full flex-wrap max-md:rounded-2xl"
          options={TYPE_OPTIONS.map((t) => ({
            id: t.id,
            label: t.article ? `${t.label} · ${t.article}` : t.label,
          }))}
          value={typeFilter}
          onChange={(v) => { filtrer({ type: v }); }}
        />
      </div>

      <DemandeSignalee />
      <div role="status" className={aVerifier.total > 0 ? 'mb-4' : undefined}><LignesAVerifier {...aVerifier} /></div>
      <div role="status" className="mb-4 empty:mb-0"><NumeroSurFiches {...surFiches} /></div>
      {list.isRefetchError ? (
        <div role="alert" className="mb-4 rounded-lg bg-amber-50 px-4 py-3 text-sm text-amber-900 ring-1 ring-amber-200">
          La liste n’a pas pu être relue : ce qui est affiché peut dater d’avant. <Button size="sm" variant="secondary" onClick={() => void list.refetch()}>Relire les demandes</Button>
        </div>
      ) : null}
      {list.error !== null && list.data === undefined ? (
        <QueryErrorState error={list.error} contexte="les demandes RGPD" onRetry={() => void list.refetch()} />
      ) : list.isLoading ? (
        <CompaniesTableSkeleton rows={5} />
      ) : list.data?.degraded === true ? (
        <div role="alert" className="flex flex-wrap items-center gap-3 rounded-lg bg-amber-50 px-4 py-3 text-sm text-amber-900 ring-1 ring-amber-200">
          <span>Le serveur n’a pas pu lire les demandes : il y en a peut-être. Réessayez dans un instant.</span>
          <Button size="sm" variant="secondary" loading={list.isFetching} onClick={() => void list.refetch()}>Réessayer</Button>
        </div>
      ) : rows.length === 0 && typeFilter !== 'all' ? (
        <EmptyState
          icon={<ClipboardList className="h-10 w-10" />}
          title="Aucune demande de ce type"
          description="Choisissez « Toutes » pour voir les autres demandes."
        />
      ) : rows.length === 0 ? (
        <EmptyState
          icon={<ClipboardList className="h-10 w-10" />}
          title="Aucune demande RGPD"
          description="Les demandes apparaîtront ici dès qu’une personne en fera une."
          action={
            <Button
              variant="primary"
              iconLeft={<FilePlus2 className="h-3.5 w-3.5" />}
              disabled={!peutTraiter}
              title={peutTraiter ? undefined : RESERVE_AU_PROPRIETAIRE}
              onClick={() => setNewOpen(true)}
            >
              Créer une demande
            </Button>
          }
        />
      ) : (
        <Card padding="none" className="overflow-hidden">
          {/* D30-002 — conteneur a defilement horizontal. Sans lui, les 1102 px
              de largeur minimale de ce tableau etaient coupes net par le
              `overflow-hidden` de la Card, sans aucun moyen de les atteindre. */}
          <TableScroll aria-label="Demandes RGPD" tableau template={GRID}>
          <div
            role="row"
            className={cn(
              'sticky top-0 z-10 grid items-center gap-3 border-b border-slate-200 bg-slate-50/80 px-4 py-3 text-xs font-semibold uppercase tracking-wider text-slate-600 backdrop-blur',
              'dark:border-slate-800 dark:bg-slate-900/80 dark:text-slate-400',
            )}
            style={{ gridTemplateColumns: GRID }}
          >
            <div role="columnheader">Type</div>
            <div role="columnheader">Personne</div>
            <div role="columnheader">Statut</div>
            <div role="columnheader">Demande</div>
            <div role="columnheader">Traitement</div>
            <div role="columnheader" className="text-right">Actions</div>
          </div>
          <div role="rowgroup" className="divide-y divide-slate-100 dark:divide-slate-800">
            {rows.map((r) => (
              <div
                key={r.id}
                role="row"
                className="grid items-center gap-3 px-4 py-3 text-sm transition hover:bg-slate-50/70 dark:hover:bg-slate-800/30"
                style={{ gridTemplateColumns: GRID }}
              >
                <div role="cell" className="font-medium text-slate-900 dark:text-white">
                  {translateRgpdType(r.type)}
                </div>
                <div role="cell" className="truncate text-slate-700 dark:text-slate-200">{r.subject_email}</div>
                <div role="cell">
                  <StatusPill tone={mapStatusToTone(r.status)} pulse={r.status === 'processing'}>
                    {translateRgpdStatus(r.status)}
                  </StatusPill>
                  {verificationEffacement(r) !== null ? (
                    <p className="mt-1 text-sm text-amber-700 dark:text-amber-300">
                      {verificationEffacement(r)}
                    </p>
                  ) : null}
                  {r.type === 'erasure' ? <LiensAVerifier {...lignesDuBilan(r.metadata?.result)} /> : null}
                  <LiensFichesEntreprise {...fichesDuBilan(r.metadata?.result)} />
                </div>
                <div role="cell" className="text-xs text-slate-500">
                  {new Date(r.requested_at).toLocaleString('fr-FR')}
                </div>
                <div role="cell" className="text-xs text-slate-500">
                  {r.processed_at ? new Date(r.processed_at).toLocaleString('fr-FR') : '—'}
                </div>
                <div role="cell" className="text-right">
                  {r.status === 'pending' ? (
                    <>
                    <Button
                      variant="primary"
                      size="sm"
                      disabled={!peutTraiter}
                      title={peutTraiter ? undefined : RESERVE_AU_PROPRIETAIRE}
                      onClick={() => { processMut.reset(); choix.oublier(); setProcessNote(''); setProcessOpen(r); }}
                    >
                      Traiter
                    </Button>
                    {!peutTraiter && <span className="mt-1 block text-xs text-slate-600">{RESERVE_AU_PROPRIETAIRE}</span>}
                    </>
                  ) : r.status === 'done' && avecDossier(r.type) ? (
                    <>
                      <Button
                        variant="secondary"
                        size="sm"
                        disabled={!peutTraiter}
                        title={peutTraiter ? undefined : RESERVE_AU_PROPRIETAIRE}
                        onClick={() => { lienMut.reset(); choix.oublier(); setARefaire(r); }}
                      >
                        Refaire le lien
                      </Button>
                      {!peutTraiter && <span className="mt-1 block text-xs text-slate-600">{RESERVE_AU_PROPRIETAIRE}</span>}
                      {r.export_expires_at ? (
                        <span className="mt-1 block text-xs text-slate-600 dark:text-slate-300">
                          {new Date(r.export_expires_at) > new Date() ? `Lien valable jusqu’au ${leJour(r.export_expires_at)}` : 'Lien expiré'}
                        </span>
                      ) : null}
                    </>
                  ) : (
                    <span className="text-xs text-slate-500">—</span>
                  )}
                </div>
              </div>
            ))}
          </div>
          </TableScroll>
        </Card>
      )}
      <Pagination page={page} lastPage={connues?.derniere ?? 1} total={connues?.total} onChange={allerPage} />

      {/* Modal nouvelle demande */}
      <Modal
        open={newOpen}
        onClose={creation.fermer}
        title="Nouvelle demande RGPD"
        description="Enregistrer à la main une demande faite par une personne."
        footer={
          <>
            <Button variant="secondary" onClick={creation.fermer}>
              Annuler
            </Button>
            <Button
              variant="primary"
              onClick={() => uneFois('creer', () => createMut.mutate())}
              loading={createMut.isPending}
              disabled={newType === '' || !emailComplet}
            >
              Créer
            </Button>
          </>
        }
      >
        <fieldset disabled={createMut.isPending} className="min-w-0 space-y-4">
          <label className="block text-sm">
            <span className="mb-1 block font-medium text-slate-700 dark:text-slate-300">Type</span>
            <select
              value={newType}
              onChange={(e) => setNewType(e.target.value as RgpdType | '')}
              required
              className="h-9 w-full rounded-lg bg-white px-3 text-sm text-slate-900 ring-1 ring-slate-200 transition focus:outline-none focus:ring-2 focus:ring-slate-300 dark:bg-slate-900 dark:text-white dark:ring-slate-700"
            >
              <option value="">Choisir un type…</option>
              <option value="access">Accès (art. 15)</option>
              <option value="portability">Portabilité (art. 20)</option>
              <option value="erasure">Effacement (art. 17)</option>
              <option value="rectification">Rectification (art. 16)</option>
              <option value="opposition">Opposition (art. 21)</option>
            </select>
          </label>
          <label className="block text-sm">
            <span className="mb-1 block font-medium text-slate-700 dark:text-slate-300">
              Adresse e-mail de la personne
            </span>
            <Input
              type="email"
              value={newEmail}
              onChange={(e) => setNewEmail(e.target.value)}
              onBlur={() => setEmailQuitte(true)}
              aria-invalid={emailQuitte && newEmail !== '' && !emailComplet}
              placeholder="personne.concernee@exemple.com"
              required
            />
          </label>
          {emailQuitte && newEmail !== '' && !emailComplet ? (
            <p role="alert" className="text-sm text-rose-700">Saisissez une adresse e-mail complète (exemple : nom@domaine.fr).</p>
          ) : null}
        </fieldset>
        {creation.avis}
      </Modal>

      {/* Modal process */}
      <Modal
        open={!!processOpen && remis === null}
        onClose={traitement.fermer}
        title="Traiter la demande"
        description={
          processOpen ? `${translateRgpdType(processOpen.type)} · ${processOpen.subject_email}` : undefined
        }
        footer={
          <>
            <Button
              variant="secondary"
              onClick={traitement.fermer}
            >
              Annuler
            </Button>
            <Button
              variant="primary"
              iconLeft={<ShieldCheck className="h-3.5 w-3.5" />}
              onClick={() => processOpen && uneFois(`traiter-${processOpen.id}`, () => processMut.mutate(processOpen.id))}
              loading={processMut.isPending}
              disabled={!choix.pret || (noteObligatoire && processNote.trim() === '')}
            >
              Marquer comme traitée
            </Button>
          </>
        }
      >
        <label className="block text-sm">
          <span className="mb-1 block font-medium text-slate-700 dark:text-slate-300">
            {noteObligatoire ? 'Ce qui a été corrigé, et sur quelle fiche (obligatoire)' : 'Note interne (facultative)'}
          </span>
          <textarea
            value={processNote}
            onChange={(e) => setProcessNote(e.target.value)}
            rows={5}
            className="w-full rounded-lg bg-white px-3 py-2 text-sm text-slate-900 ring-1 ring-slate-200 transition focus:outline-none focus:ring-2 focus:ring-slate-300 dark:bg-slate-900 dark:text-white dark:ring-slate-700"
            required={noteObligatoire}
            placeholder={noteObligatoire ? 'Exemple : numéro de téléphone corrigé sur la fiche de cette personne' : 'Ce qui a été fait, ou pourquoi la demande est refusée…'}
          />
        </label>
        {noteObligatoire ? <p className="mt-2 text-sm text-slate-600 dark:text-slate-300">Le CRM ne corrige rien tout seul : faites la correction sur la fiche, puis notez-la ici.</p> : null}
        {processOpen?.type === 'erasure' ? <p className="mt-3 text-sm text-slate-700 dark:text-slate-200">{EXPLICATION_EFFACEMENT}</p> : null}
        {processOpen && avecDossier(processOpen.type) ? (
          <>
            <p className="mt-3 text-sm text-slate-700 dark:text-slate-200">Le CRM fabrique le dossier de cette personne, puis vous montre le lien à lui donner.</p>
            <FichesAVerifier {...choix} bloque={processMut.isPending} />
          </>
        ) : null}
        {processMut.variables === processOpen?.id && dossierNonFabrique(processMut.error) !== null ? (
          <p role="alert" className="mt-3 text-sm text-rose-700 dark:text-rose-300">{dossierNonFabrique(processMut.error)}</p>
        ) : null}
        {traitement.avis}
      </Modal>

      <Modal
        open={aRefaire !== null}
        onClose={refaire.fermer}
        title="Refaire le lien du dossier"
        description={aRefaire?.subject_email}
        footer={
          <>
            <Button variant="secondary" onClick={refaire.fermer}>Annuler</Button>
            <Button variant="primary" loading={lienMut.isPending} disabled={!choix.pret} onClick={() => aRefaire && uneFois(`lien-${aRefaire.id}`, () => lienMut.mutate(aRefaire.id))}>Fabriquer un nouveau lien</Button>
          </>
        }
      >
        <p className="text-sm text-slate-700 dark:text-slate-200">Un nouveau dossier est fabriqué avec les données d’aujourd’hui. L’ancien lien cessera de marcher.</p>
        {aRefaire !== null ? <FichesAVerifier {...choix} bloque={lienMut.isPending} /> : null}
        {refaire.avis}
        {lienMut.isError ? (
          <p role="alert" className="mt-3 text-sm text-rose-700 dark:text-rose-300">
            {dossierNonFabrique(lienMut.error) ?? (reponsePerdue(lienMut.error)
              ? 'La réponse du serveur s’est perdue : l’ancien lien ne marche peut-être plus. Recommencez pour avoir un lien.'
              : 'Le lien n’a pas pu être refait. Réessayez dans un instant.')}
          </p>
        ) : null}
      </Modal>
      <DossierRemis remis={remis} onClose={() => setRemis(null)} />
    </div>
  );
}
