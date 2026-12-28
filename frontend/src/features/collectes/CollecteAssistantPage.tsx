/**
 * Sprint 19.7 — CollecteAssistantPage.
 *
 * Wizard 4 étapes :
 *   1. Identité (nom + description + schedule maintenant/plus tard)
 *   2. Zones cibles (départements / régions ; le moteur ne sait pas collecter une ville seule)
 *   3. Sources (cards toggle)
 *   4. Limites
 *
 * À la fin : "Créer en brouillon" ou "Créer et lancer maintenant".
 */
import { useMemo, useRef, useState } from 'react';
import { useBlocker, useNavigate } from '@tanstack/react-router';
import { useMutation, useQuery } from '@tanstack/react-query';
import { toast } from 'sonner';
import {
  ChevronLeft, ChevronRight, Check, X, Search,
  Building2, Clock, Gauge, Calendar, Sparkles, ShieldAlert,
  Database, Briefcase, Lock, Info,
} from 'lucide-react';
import type { ComponentType, SVGProps } from 'react';
import { api, messageApiLisible } from '@/lib/api';
import { useCleDeGeste } from '@/hooks/useCleDeGeste';
import { useSaisieInscrite } from '@/components/ui/useAvantDePerdre';
import {
  Button,
  Card,
  cn,
  CompteurDeSaisie,
  EmptyState,
  Input,
  PageHeader,
  QueryErrorState,
  SegmentedControl,
  SiDroit,
  StatusPill,
} from '@/components/ui';
import {
  ALL_SOURCES,
  type Campaign,
  type CampaignSource,
  type CampaignZone,
  type ZoneType,
} from './types';
import { getReferentialZones } from './fr-zones';

type Step = 1 | 2 | 3 | 4;
const QUITTER = 'Votre collecte n’est pas enregistrée. Quitter cette page et perdre votre saisie ?';
type ScheduleMode = 'now' | 'later';

interface CoverageCell { code: string; name: string; total?: number; region_code?: string }
type Niveau = Exclude<ZoneType, 'city'>;

/** Entreprises déjà connues, par zone d'un niveau. */
function useCouverture(level: Niveau, enabled: boolean) {
  return useQuery({
    queryKey: ['coverage-wizard', level],
    queryFn: async () => {
      const { cells } = (await api.get<{ cells: CoverageCell[] }>('/coverage', { params: { level } })).data;
      return new Map(cells.map((c) => [c.code, c]));
    },
    staleTime: 60_000,
    retry: false,
    enabled,
  });
}

type DiscoverySourceStatus = 'api_key' | 'proxies_required';

interface DiscoverySource {
  id: CampaignSource;
  label: string;
  description: string;
  status: DiscoverySourceStatus;
  activable: boolean;
  icon: ComponentType<SVGProps<SVGSVGElement>>;
  unavailableHint?: string;
}

/**
 * Sources de DÉCOUVERTE (créent des companies).
 * Les sources d'ENRICHISSEMENT (annuaire-entreprises, bodacc, ban, mentions légales, LLM Mistral)
 * sont appliquées automatiquement par WaterfallOrchestrator — pas exposées dans le wizard.
 */
/**
 * Sprint H11 (2026-05-18) — Sources de découverte réellement activables.
 * INSEE + France Travail couvrent >99% du périmètre B2B FR.
 *
 * Google Maps + Pages Jaunes (Phase B) sont retirés du wizard tant que
 * Webshare proxy n'est pas configuré — pas la peine d'exposer des cases
 * grisées impossible à cocher. Quand Will activera Webshare un jour,
 * on remet ces 2 sources dans cette liste.
 */
const DISCOVERY_SOURCES: DiscoverySource[] = [
  {
    id: 'insee',
    label: 'INSEE Sirene',
    description: 'Base officielle entreprises FR (~30M entreprises légales)',
    status: 'api_key',
    activable: true,
    icon: Database,
  },
  {
    id: 'france_travail',
    label: 'France Travail',
    description: 'Entreprises qui recrutent dans la zone : signe d’un besoin',
    status: 'api_key',
    activable: true,
    icon: Briefcase,
  },
];

const SOURCE_STATUS_LABEL: Record<DiscoverySourceStatus, string> = {
  api_key: 'Clé d’accès requise',
  proxies_required: 'Serveurs relais requis',
};

const SOURCE_STATUS_TONE: Record<DiscoverySourceStatus, 'success' | 'warning' | 'info'> = {
  api_key: 'info',
  proxies_required: 'warning',
};

/** R6 — sans le droit de lancer une collecte, le serveur refuse la création : un message, pas de formulaire. */
export function CollecteAssistantPage({ modele }: { modele?: Campaign }) {
  return (
    <SiDroit droit="lancerCollecte" sinon={<EmptyState title="Création réservée" description="Votre compte est en lecture seule : vous pouvez consulter les collectes, pas en lancer." />}>
      <AssistantCollecte modele={modele} />
    </SiDroit>
  );
}

function AssistantCollecte({ modele }: { modele: Campaign | undefined }) {
  const navigate = useNavigate();
  const [step, setStep] = useState<Step>(1);

  // --- Étape 1 ---
  const [name, setName] = useState(modele ? `Copie de ${modele.name}`.slice(0, 120) : '');
  const [description, setDescription] = useState(modele?.description ?? '');
  const [scheduleMode, setScheduleMode] = useState<ScheduleMode>('now');
  const [scheduledAt, setScheduledAt] = useState<string>('');

  // --- Étape 2 ---
  const [zoneType, setZoneType] = useState<Niveau>('department');
  const [zoneSearch, setZoneSearch] = useState('');
  const [selectedZones, setSelectedZones] = useState<CampaignZone[]>(() => (modele?.zones ?? []).filter((z) => z.type !== 'city'));

  // Source référentielle (hardcodée FR, toujours dispo) — base canonique des zones.
  const referentialZones = useMemo(() => getReferentialZones(zoneType), [zoneType]);

  // Entreprises déjà connues par zone. P0-3 — si la lecture échoue, l'échec est DIT à l'étape « Zones » (sinon chaque zone
  // afficherait un faux « 0 »). Deux niveaux, deux lectures : le code 75 est Paris d'un côté, la Nouvelle-Aquitaine de l'autre.
  const parDepartement = useCouverture('department', true);
  const parRegion = useCouverture('region', zoneType === 'region' || selectedZones.some((z) => z.type === 'region'));
  const coverageQuery = zoneType === 'region' ? parRegion : parDepartement;
  const coverageEchec = coverageQuery.error !== null && coverageQuery.data === undefined;
  const coverageMap = coverageQuery.data;

  const cells = useMemo<CoverageCell[]>(
    () => referentialZones.map((z) => ({ code: z.code, name: z.name, total: coverageMap?.get(z.code)?.total ?? 0 })),
    [referentialZones, coverageMap],
  );

  const filteredCells = useMemo(() => {
    const q = zoneSearch.trim().toLowerCase();
    if (!q) return cells; // afficher TOUS les départements (96+) par défaut
    return cells.filter((c) =>
      c.name?.toLowerCase().includes(q) || c.code?.toLowerCase().includes(q),
    );
  }, [cells, zoneSearch]);

  // `null` : pas (encore) connu. Un département déjà dans une région choisie n'est compté qu'une fois, comme il est collecté une fois.
  const estimatedCompanies = useMemo<number | null>(() => {
    const regions = new Set(selectedZones.filter((z) => z.type === 'region').map((z) => z.code));
    let somme = 0;
    for (const z of selectedZones) {
      const connues = (z.type === 'region' ? parRegion : parDepartement).data;
      if (connues === undefined) return null;
      const cellule = connues.get(z.code);
      if (z.type === 'department' && cellule?.region_code !== undefined && regions.has(cellule.region_code)) continue;
      somme += cellule?.total ?? 0;
    }
    return somme;
  }, [selectedZones, parRegion, parDepartement]);

  // --- Étape 3 ---
  const [sources, setSources] = useState<CampaignSource[]>(() => modele ? modele.sources.filter((s) => DISCOVERY_SOURCES.some((d) => d.id === s)) : ['insee']);
  // Ce que la copie laisse de côté : dit à l'étape 1, jamais en silence.
  const nonRepris = [
    ...(modele?.zones ?? []).filter((z) => z.type === 'city').map((z) => z.label ?? `ville ${z.code}`),
    ...(modele?.sources ?? []).filter((s) => !sources.includes(s) && !DISCOVERY_SOURCES.some((d) => d.id === s)).map((s) => ALL_SOURCES.find((m) => m.id === s)?.label ?? s),
  ];

  // --- Étape 4 ---
  const [maxCompanies, setMaxCompanies] = useState<number>(modele?.max_companies ?? 1000);
  const [maxDuration, setMaxDuration] = useState<number>(modele?.max_duration_minutes ?? 180);
  const [maxRpm, setMaxRpm] = useState<number>(modele?.max_requests_per_minute ?? 30);
  const [showPerSource, setShowPerSource] = useState(false);
  const [perSourceLimits, setPerSourceLimits] = useState<Record<string, { rpm?: number; daily?: number }>>(() => modele?.per_source_limits ?? {});

  // --- Quitter sans avoir créé : « Précédent » du navigateur, menu, rechargement ou fermeture demandent avant de perdre la saisie. ---
  const [saisieInitiale] = useState(() => JSON.stringify(buildPayload()));
  const creee = useRef(false);
  const aPerdre = () => !creee.current && JSON.stringify(buildPayload()) !== saisieInitiale;
  const consenti = useSaisieInscrite(aPerdre(), QUITTER);
  useBlocker({
    shouldBlockFn: ({ current, next }) => current.pathname !== next.pathname && !consenti() && aPerdre() && !window.confirm(QUITTER),
    enableBeforeUnload: () => !consenti() && aPerdre(),
  });
  const ouvrir = (id: number) => {
    creee.current = true;
    void navigate({ to: '/collectes/$collecteId', params: { collecteId: String(id) } });
  };

  // --- Mutation ---
  const creation = useCleDeGeste();
  const depart = useCleDeGeste();
  const createMutation = useMutation({
    mutationFn: async (payload: Record<string, unknown>) =>
      (await api.post<Campaign>('/collectes', payload, creation.pour(payload))).data,
  });
  const startMutation = useMutation({
    mutationFn: async (id: number) => (await api.post<Campaign>(`/collectes/${id}/start`, {}, depart.pour(id))).data,
  });

  function buildPayload(): Record<string, unknown> {
    const payload: Record<string, unknown> = {
      name: name.trim(),
      description: description.trim() || undefined,
      sources,
      zones: selectedZones.map(({ type, code }) => ({ type, code })),
      max_companies: maxCompanies,
      max_duration_minutes: maxDuration,
      max_requests_per_minute: maxRpm,
    };
    // D26-008 — on n'envoie QUE les limites des sources retenues.
    //
    // Le défaut, mesuré le 2026-08-22 : `toggleSource` ne touche que `sources`
    // et ne purge jamais `perSourceLimits`. Le panneau, lui, n'affiche que les
    // sources retenues. Une limite saisie pour une source ensuite désélectionnée
    // n'avait donc PLUS AUCUN affichage — et partait quand même au serveur, où
    // elle était persistée. Une valeur transmise que personne ne peut voir est
    // le pire des deux mondes.
    //
    // Filtrer à l'envoi plutôt que purger au désélectionnement : purger ferait
    // perdre la saisie à qui déselectionne une source par erreur, et la
    // resélectionner ramène ici la valeur qu'il avait tapée.
    const limitesEnvoyees = Object.fromEntries(
      Object.entries(perSourceLimits).filter(([source]) => sources.includes(source as CampaignSource)),
    );
    if (Object.keys(limitesEnvoyees).length > 0) {
      payload.per_source_limits = limitesEnvoyees;
    }
    if (scheduleMode === 'later' && scheduledAt) {
      // Calculée à chaque rendu : une année à cinq chiffres, en cours de frappe, ne doit pas faire tomber l'écran.
      payload.scheduled_at = dateLisible(scheduledAt) ? new Date(scheduledAt).toISOString() : scheduledAt;
    }
    return payload;
  }

  async function handleCreateDraft() {
    const payload = buildPayload();
    try {
      const c = await createMutation.mutateAsync(payload);
      toast.success('Collecte créée en brouillon');
      ouvrir(c.id);
    } catch (err) {
      toast.error(extractApiMessage(err) ?? 'Création impossible');
    }
  }

  async function handleCreateAndStart() {
    let c: Campaign;
    try {
      c = await createMutation.mutateAsync(buildPayload());
    } catch (err) {
      toast.error(extractApiMessage(err) ?? 'Création impossible');
      return;
    }
    // La collecte existe : quoi qu'il arrive au démarrage, on ouvre sa fiche. Rester ici en créerait une autre au clic suivant.
    try {
      if (scheduleMode === 'now') await startMutation.mutateAsync(c.id);
      toast.success(scheduleMode === 'now' ? 'Collecte lancée' : 'Collecte créée et planifiée');
    } catch (err) {
      const surementPasLancee = demarrageSurementRefuse(err);
      toast.error(surementPasLancee ? 'Collecte créée, mais pas lancée' : 'Démarrage non confirmé', {
        description: extractApiMessage(err) ?? (surementPasLancee
          ? 'Vérifiez son état sur cette fiche, puis démarrez-la d’ici.'
          : 'La collecte est créée, mais elle a peut-être démarré. Vérifiez son état sur cette fiche avant de la relancer.'),
        duration: 10_000,
      });
    }
    ouvrir(c.id);
  }

  // --- Validation par étape ---
  const canContinue: Record<Step, boolean> = {
    1: name.trim().length > 0 && (scheduleMode === 'now' || dateAVenir(scheduledAt)),
    2: selectedZones.length > 0,
    3: sources.length > 0,
    4: maxCompanies > 0 && maxDuration >= 5 && maxRpm >= 1,
  };

  function toggleZone(cell: CoverageCell) {
    setSelectedZones((cur) => {
      const exists = cur.find((z) => z.code === cell.code && z.type === zoneType);
      if (exists) return cur.filter((z) => !(z.code === cell.code && z.type === zoneType));
      return [...cur, { type: zoneType, code: cell.code, label: cell.name }];
    });
  }
  function removeZone(z: CampaignZone) {
    setSelectedZones((cur) => cur.filter((x) => !(x.code === z.code && x.type === z.type)));
  }
  function toggleSource(s: CampaignSource) {
    const meta = DISCOVERY_SOURCES.find((m) => m.id === s);
    if (!meta || !meta.activable) return;
    setSources((cur) => cur.includes(s) ? cur.filter((x) => x !== s) : [...cur, s]);
  }

  return (
    <div>
      <PageHeader
        title="Nouvelle collecte"
        subtitle="Quatre étapes : nom, zones, sources, limites."
        breadcrumbs={[
          { label: 'Collectes d’entreprises', to: '/collectes' },
          { label: 'Nouvelle' },
        ]}
      />

      <Stepper step={step} />

      <Card padding="lg" className="mt-6">
        {step === 1 ? (
          <>
          {nonRepris.length > 0 ? (
            <p role="status" className="mb-5 rounded-lg bg-amber-50 p-3 text-sm text-amber-900 ring-1 ring-amber-200">
              Copie de « {modele?.name} », non repris car l’assistant ne le propose pas : {nonRepris.join(', ')}.
            </p>
          ) : null}
          <StepIdentity
            name={name} setName={setName}
            description={description} setDescription={setDescription}
            scheduleMode={scheduleMode} setScheduleMode={setScheduleMode}
            scheduledAt={scheduledAt} setScheduledAt={setScheduledAt}
          />
          </>
        ) : null}
        {step === 2 ? (
          <StepZones
            zoneType={zoneType} setZoneType={setZoneType}
            zoneSearch={zoneSearch} setZoneSearch={setZoneSearch}
            filteredCells={filteredCells}
            selectedZones={selectedZones}
            toggleZone={toggleZone}
            removeZone={removeZone}
            estimatedCompanies={estimatedCompanies}
            coverageError={coverageEchec ? coverageQuery.error : null}
            onRetryCoverage={() => void coverageQuery.refetch()}
          />
        ) : null}
        {step === 3 ? (
          <StepSources sources={sources} toggleSource={toggleSource} />
        ) : null}
        {step === 4 ? (
          <StepBudget
            maxCompanies={maxCompanies} setMaxCompanies={setMaxCompanies}
            maxDuration={maxDuration} setMaxDuration={setMaxDuration}
            maxRpm={maxRpm} setMaxRpm={setMaxRpm}
            sources={sources}
            showPerSource={showPerSource} setShowPerSource={setShowPerSource}
            perSourceLimits={perSourceLimits} setPerSourceLimits={setPerSourceLimits}
          />
        ) : null}

        {/* Navigation */}
        <div className="mt-8 flex flex-wrap items-center justify-between gap-2 border-t border-slate-100 pt-5 dark:border-slate-800">
          <Button
            variant="ghost"
            size="md"
            iconLeft={<ChevronLeft className="h-4 w-4" />}
            onClick={() => {
              if (step > 1) setStep((step - 1) as Step);
              else void navigate({ to: '/collectes' });
            }}
          >
            {step === 1 ? 'Annuler' : 'Précédent'}
          </Button>

          <div className="flex items-center gap-2">
            {step < 4 ? (
              <Button
                variant="primary"
                size="md"
                iconRight={<ChevronRight className="h-4 w-4" />}
                disabled={!canContinue[step]}
                onClick={() => setStep(((step as number) + 1) as Step)}
              >
                Continuer
              </Button>
            ) : (
              <>
                <Button
                  variant="secondary"
                  size="md"
                  loading={createMutation.isPending && !startMutation.isPending}
                  disabled={!canContinue[4] || !canContinue[1] || !canContinue[2] || !canContinue[3]}
                  onClick={() => { void handleCreateDraft(); }}
                >
                  Créer en brouillon
                </Button>
                <Button
                  variant="primary"
                  size="md"
                  iconLeft={<Sparkles className="h-4 w-4" />}
                  loading={createMutation.isPending || startMutation.isPending}
                  disabled={!canContinue[4] || !canContinue[1] || !canContinue[2] || !canContinue[3]}
                  onClick={() => { void handleCreateAndStart(); }}
                >
                  {scheduleMode === 'later' ? 'Créer et planifier' : 'Créer et lancer'}
                </Button>
              </>
            )}
          </div>
        </div>
      </Card>
    </div>
  );
}

// ---------------------------------------------------------------------------
// Stepper
// ---------------------------------------------------------------------------
function Stepper({ step }: { step: Step }) {
  const items: Array<{ id: Step; label: string }> = [
    { id: 1, label: 'Identité' },
    { id: 2, label: 'Zones' },
    { id: 3, label: 'Sources' },
    { id: 4, label: 'Limites' },
  ];
  return (
    <ol className="flex flex-wrap items-center gap-2">
      {items.map((it, i) => {
        const done = step > it.id;
        const active = step === it.id;
        return (
          <li key={it.id} className="flex items-center gap-2">
            <span
              className={cn(
                'inline-flex h-6 w-6 items-center justify-center rounded-full text-xs font-semibold ring-1',
                done
                  ? 'bg-emerald-500 text-white ring-emerald-500'
                  : active
                  ? 'bg-slate-900 text-white ring-slate-900 dark:bg-white dark:text-slate-900 dark:ring-white'
                  : 'bg-white text-slate-500 ring-slate-200 dark:bg-slate-800 dark:text-slate-400 dark:ring-slate-700',
              )}
            >
              {done ? <Check className="h-3 w-3" /> : it.id}
            </span>
            <span className={cn(
              'text-xs font-medium',
              active ? 'text-slate-900 dark:text-white' : done ? 'text-emerald-600 dark:text-emerald-400' : 'text-slate-500 dark:text-slate-400',
            )}>{it.label}</span>
            {i < items.length - 1 ? (
              <span aria-hidden className="mx-1 h-px w-8 bg-slate-200 dark:bg-slate-700" />
            ) : null}
          </li>
        );
      })}
    </ol>
  );
}

// ---------------------------------------------------------------------------
// Étape 1
// ---------------------------------------------------------------------------
function StepIdentity({
  name, setName, description, setDescription,
  scheduleMode, setScheduleMode, scheduledAt, setScheduledAt,
}: {
  name: string; setName: (v: string) => void;
  description: string; setDescription: (v: string) => void;
  scheduleMode: ScheduleMode; setScheduleMode: (v: ScheduleMode) => void;
  scheduledAt: string; setScheduledAt: (v: string) => void;
}) {
  return (
    <div className="space-y-5">
      <SectionHeading title="Identité" hint="Nom et description visibles dans la liste des collectes." />
      {/* D26-010 — `maxLength` tronque un collage sans rien dire. Le compteur
          n'apparaît qu'aux abords de la borne (cf. `CompteurDeSaisie`) et
          bascule au rouge quand la limite est atteinte : la coupure se VOIT. */}
      <Field label="Nom de la collecte" required>
        <Input
          placeholder="Ex : Prospection PME Paris IT — semaine 21"
          value={name}
          onChange={(e) => setName(e.target.value)}
          maxLength={120}
          aria-describedby="compteur-nom-campagne"
        />
        <CompteurDeSaisie id="compteur-nom-campagne" valeur={name} max={120} />
      </Field>
      <Field label="Description (optionnel)">
        <textarea
          className="min-h-[80px] w-full rounded-lg bg-white px-3 py-2 text-sm text-slate-900 ring-1 ring-slate-200 transition placeholder:text-slate-500 focus:outline-none focus:ring-2 focus:ring-slate-300 dark:bg-slate-900 dark:text-white dark:ring-slate-700"
          placeholder="Notes internes pour l’équipe"
          value={description}
          onChange={(e) => setDescription(e.target.value)}
          maxLength={500}
          aria-describedby="compteur-description-campagne"
        />
        <CompteurDeSaisie id="compteur-description-campagne" valeur={description} max={500} />
      </Field>

      {/* Pas de `Field` ici : son `<label>` enverrait tout clic sur un texte au premier bouton. */}
      <div role="group" aria-labelledby="titre-planification">
        <span id="titre-planification" className="mb-1 block text-xs font-semibold uppercase tracking-wider text-slate-600 dark:text-slate-400">
          Planification
        </span>
        <SegmentedControl
          value={scheduleMode}
          onChange={setScheduleMode}
          options={[
            { id: 'now',   label: 'Lancer maintenant' },
            { id: 'later', label: 'Planifier plus tard', icon: <Calendar className="h-3.5 w-3.5" /> },
          ]}
        />
        {scheduleMode === 'later' ? (
          <div className="mt-3 max-w-xs">
            <input
              type="datetime-local"
              aria-label="Date et heure de démarrage"
              className="h-9 w-full rounded-lg bg-white px-3 text-sm text-slate-900 ring-1 ring-slate-200 focus:outline-none focus:ring-2 focus:ring-slate-300 dark:bg-slate-900 dark:text-white dark:ring-slate-700"
              value={scheduledAt}
              min={heureLocale(new Date(Date.now() + 60_000))}
              max="9999-12-31T23:59"
              onChange={(e) => setScheduledAt(e.target.value)}
            />
            <p className="mt-1 text-xs text-slate-500 dark:text-slate-400">
              Démarrage automatique à la date choisie.
            </p>
            {dateLisible(scheduledAt) && !dateAVenir(scheduledAt) ? (
              <p role="alert" className="mt-1 text-sm font-medium text-rose-700 dark:text-rose-300">Cette date est déjà passée : choisissez une date à venir.</p>
            ) : null}
          </div>
        ) : null}
      </div>
    </div>
  );
}

// ---------------------------------------------------------------------------
// Étape 2 — Zones
// ---------------------------------------------------------------------------
function StepZones({
  zoneType, setZoneType, zoneSearch, setZoneSearch,
  filteredCells, selectedZones, toggleZone, removeZone, estimatedCompanies,
  coverageError, onRetryCoverage,
}: {
  zoneType: Niveau; setZoneType: (v: Niveau) => void;
  zoneSearch: string; setZoneSearch: (v: string) => void;
  filteredCells: CoverageCell[];
  selectedZones: CampaignZone[];
  toggleZone: (c: CoverageCell) => void;
  removeZone: (z: CampaignZone) => void;
  estimatedCompanies: number | null;
  coverageError: unknown;
  onRetryCoverage: () => void;
}) {
  return (
    <div className="space-y-5">
      <SectionHeading title="Zones cibles" hint="Choisissez les zones à couvrir." />
      {coverageError !== null ? (
        <QueryErrorState
          error={coverageError}
          contexte="le nombre d’entreprises déjà connues par zone"
          onRetry={onRetryCoverage}
        />
      ) : null}

      <div className="flex flex-wrap items-center gap-3">
        <SegmentedControl
          value={zoneType}
          onChange={setZoneType}
          options={[
            { id: 'department', label: 'Départements' },
            { id: 'region',     label: 'Régions' },
          ]}
        />
        <div className="ml-auto w-full max-w-xs">
          <Input
            iconLeft={<Search className="h-4 w-4" />}
            placeholder={`Rechercher ${zoneType === 'department' ? 'un dépt' : 'une région'}…`}
            value={zoneSearch}
            onChange={(e) => setZoneSearch(e.target.value)}
          />
        </div>
      </div>

      {zoneType === 'region' || selectedZones.some((z) => z.type === 'region') ? (
        <p className="flex items-start gap-2 text-sm text-slate-600 dark:text-slate-300">
          <Info className="mt-0.5 h-4 w-4 shrink-0" aria-hidden />
          Une région est collectée département par département. Un département choisi en plus de sa région n’est collecté qu’une fois.
        </p>
      ) : null}

      {/* Panier sélection */}
      {selectedZones.length > 0 ? (
        <Card variant="flat" padding="sm">
          <div className="mb-2 flex items-center justify-between gap-2">
            <span className="text-xs font-semibold uppercase tracking-wider text-slate-600 dark:text-slate-400">
              {selectedZones.length} zone{selectedZones.length > 1 ? 's' : ''} sélectionnée{selectedZones.length > 1 ? 's' : ''}
            </span>
            <span className="text-xs text-slate-500 dark:text-slate-400">
              {estimatedCompanies === null ? 'estimation indisponible' : estimatedCompanies === 0 ? 'aucune entreprise connue' : `~${estimatedCompanies.toLocaleString('fr-FR')} entreprise${estimatedCompanies > 1 ? 's connues' : ' connue'}`}
            </span>
          </div>
          <div className="flex flex-wrap gap-1.5">
            {selectedZones.map((z) => (
              <button
                key={`${z.type}-${z.code}`}
                type="button"
                onClick={() => removeZone(z)}
                className="inline-flex items-center gap-1.5 rounded-full bg-sky-100 px-2 py-0.5 text-xs font-medium text-sky-700 hover:bg-sky-200 dark:bg-sky-950/40 dark:text-sky-300 dark:hover:bg-sky-900/40"
              >
                <span>{z.label ?? z.code}</span>
                <X className="h-3 w-3" />
              </button>
            ))}
          </div>
        </Card>
      ) : null}

      <div className="flex items-center justify-between text-xs text-slate-500 dark:text-slate-400">
        <span>
          {filteredCells.length} {zoneType === 'department' ? 'département' : 'région'}{filteredCells.length > 1 ? 's' : ''}
          {zoneSearch ? <> pour « <span className="font-medium text-slate-700 dark:text-slate-300">{zoneSearch}</span> »</> : null}
        </span>
        <span className="text-slate-500">Clic = ajouter / retirer</span>
      </div>

      {/* Liste */}
      <div className="grid max-h-[420px] grid-cols-1 gap-1.5 overflow-y-auto rounded-xl bg-slate-50 p-3 dark:bg-slate-800/40 md:grid-cols-2 lg:grid-cols-3">
        {filteredCells.length === 0 ? (
          <div className="col-span-full px-4 py-8 text-center text-sm text-slate-500 dark:text-slate-400">
            Aucune zone ne correspond à « {zoneSearch} ». Efface la recherche pour voir toutes les zones disponibles.
          </div>
        ) : (
          filteredCells.map((cell) => {
            const selected = selectedZones.find((z) => z.code === cell.code && z.type === zoneType);
            return (
              <button
                key={cell.code}
                type="button"
                onClick={() => toggleZone(cell)}
                className={cn(
                  'flex items-center justify-between gap-2 rounded-lg px-3 py-1.5 text-left text-sm transition',
                  selected
                    ? 'bg-sky-700 text-white shadow-sm ring-1 ring-sky-700'
                    : 'bg-white text-slate-700 ring-1 ring-slate-200 hover:bg-slate-100 hover:ring-slate-300 dark:bg-slate-900 dark:text-slate-300 dark:ring-slate-700 dark:hover:bg-slate-800',
                )}
              >
                <span className="min-w-0 truncate">
                  <span className="font-mono text-xs">{cell.code}</span>{' '}
                  <span className="font-medium">{cell.name}</span>
                </span>
                <span className={cn(
                  'shrink-0 text-xs tabular-nums',
                  selected ? 'text-white' : 'text-slate-500',
                )}>
                  {cell.total ? `~${cell.total}` : ''}
                </span>
              </button>
            );
          })
        )}
      </div>
    </div>
  );
}

// ---------------------------------------------------------------------------
// Étape 3 — Sources
// ---------------------------------------------------------------------------
function StepSources({
  sources, toggleSource,
}: {
  sources: CampaignSource[];
  toggleSource: (s: CampaignSource) => void;
}) {
  return (
    <div className="space-y-5">
      <SectionHeading
        title="Sources de découverte"
        hint="Au moins une source obligatoire. Ces sources trouvent des entreprises ; les fiches peuvent être complétées ensuite."
      />

      <div className="grid grid-cols-1 gap-3 md:grid-cols-2">
        {DISCOVERY_SOURCES.map((src) => {
          const active = sources.includes(src.id);
          const disabled = !src.activable;
          const Icon = src.icon;
          return (
            <button
              key={src.id}
              type="button"
              onClick={() => toggleSource(src.id)}
              disabled={disabled}
              aria-disabled={disabled}
              title={disabled ? src.unavailableHint : undefined}
              className={cn(
                'group relative flex flex-col items-start gap-2 rounded-2xl p-4 text-left transition',
                disabled
                  ? 'cursor-not-allowed bg-white opacity-60 ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-800'
                  : active
                  ? 'bg-gradient-to-br from-sky-50 to-blue-50 ring-2 ring-sky-500 dark:from-sky-950/40 dark:to-blue-950/40'
                  : 'bg-white ring-1 ring-slate-200 hover:ring-slate-300 dark:bg-slate-900 dark:ring-slate-800',
              )}
            >
              {disabled ? (
                <span
                  aria-hidden
                  className="absolute right-3 top-3 inline-flex h-6 w-6 items-center justify-center rounded-full bg-slate-100 text-slate-500 ring-1 ring-slate-200 dark:bg-slate-800 dark:text-slate-400 dark:ring-slate-700"
                >
                  <Lock className="h-3.5 w-3.5" />
                </span>
              ) : null}
              <div className="flex w-full items-start justify-between gap-2">
                <div className={cn(
                  'flex h-9 w-9 items-center justify-center rounded-lg',
                  active && !disabled
                    ? 'bg-sky-500 text-white'
                    : 'bg-slate-100 text-slate-500 group-hover:bg-slate-200 dark:bg-slate-800 dark:text-slate-400',
                )}>
                  <Icon className="h-4.5 w-4.5" aria-hidden />
                </div>
                {disabled ? null : active ? (
                  <Check className="h-5 w-5 text-sky-600 dark:text-sky-400" />
                ) : (
                  <span className="h-5 w-5 rounded-full ring-2 ring-slate-200 dark:ring-slate-700" />
                )}
              </div>
              <div>
                <div className="text-sm font-semibold text-slate-900 dark:text-white">{src.label}</div>
                <div className="mt-0.5 text-xs text-slate-600 dark:text-slate-400">{src.description}</div>
              </div>
              <StatusPill tone={SOURCE_STATUS_TONE[src.status]}>{SOURCE_STATUS_LABEL[src.status]}</StatusPill>
              {disabled && src.unavailableHint ? (
                <div className="mt-1 inline-flex items-center gap-1 text-xs text-slate-500 dark:text-slate-400">
                  <Lock className="h-3 w-3" aria-hidden />
                  <span>{src.unavailableHint}</span>
                </div>
              ) : null}
            </button>
          );
        })}
      </div>

      <div className="flex items-start gap-3 rounded-xl border border-sky-200 bg-sky-50/60 p-3 text-xs text-slate-700 dark:border-sky-900/40 dark:bg-sky-950/30 dark:text-slate-200">
        <Info className="mt-0.5 h-4 w-4 shrink-0 text-sky-600 dark:text-sky-400" aria-hidden />
        <div className="space-y-1">
          <p>
            <strong className="font-semibold">Et ensuite ?</strong>{' '}
            Chaque fiche trouvée peut être complétée, selon ce qui est allumé sur le serveur, par :
          </p>
          <ul className="ml-4 list-disc space-y-0.5">
            <li><strong>Annuaire Entreprises</strong> — CA, bilans, dirigeants (gratuit)</li>
            <li><strong>BODACC</strong> — signaux légaux : création, redressement (gratuit)</li>
            <li><strong>BAN géocodage</strong> — coordonnées GPS précises (gratuit)</li>
            <li><strong>Mentions légales des sites</strong> — e-mail et téléphone publics</li>
            <li><strong>Google Places</strong> — téléphone, horaires, note Google</li>
            <li><strong>IA Mistral</strong> — classement, priorité, étiquettes d’intérêt</li>
          </ul>
          <p className="mt-1 text-slate-500 dark:text-slate-400">Rien à choisir ici : une source éteinte est simplement passée.</p>
        </div>
      </div>

      <div className="flex items-start gap-3 rounded-xl border border-slate-200 bg-slate-50/60 p-3 text-xs text-slate-600 dark:border-slate-700 dark:bg-slate-900/40 dark:text-slate-400">
        <Lock className="mt-0.5 h-4 w-4 shrink-0 text-slate-500" aria-hidden />
        <p>
          <strong className="font-semibold text-slate-700 dark:text-slate-300">Sources à venir.</strong>{' '}
          Google Maps et Pages Jaunes demandent un serveur relais payant (Webshare, ~30 $/mois) :
          utile seulement pour les très petites entreprises peu présentes à l’INSEE. La base INSEE
          couvre déjà plus de 99 % des entreprises françaises.
        </p>
      </div>
    </div>
  );
}

// ---------------------------------------------------------------------------
// Étape 4 — Budget
// ---------------------------------------------------------------------------
function StepBudget({
  maxCompanies, setMaxCompanies, maxDuration, setMaxDuration, maxRpm, setMaxRpm,
  sources, showPerSource, setShowPerSource, perSourceLimits, setPerSourceLimits,
}: {
  maxCompanies: number; setMaxCompanies: (v: number) => void;
  maxDuration: number; setMaxDuration: (v: number) => void;
  maxRpm: number; setMaxRpm: (v: number) => void;
  sources: CampaignSource[];
  showPerSource: boolean; setShowPerSource: (v: boolean) => void;
  perSourceLimits: Record<string, { rpm?: number; daily?: number }>;
  setPerSourceLimits: (v: Record<string, { rpm?: number; daily?: number }>) => void;
}) {
  return (
    <div className="space-y-5">
      <SectionHeading
        title="Limites de la collecte"
        hint="Un nombre d’entreprises, une durée, un rythme. Quand le nombre ou la durée est atteint, la collecte se met en pause."
      />

      <div className="grid grid-cols-1 gap-4 md:grid-cols-3">
        <NumberField
          icon={<Building2 className="h-4 w-4" />}
          label="Entreprises max"
          hint="1 — 50 000"
          min={1}
          max={50000}
          step={50}
          value={maxCompanies}
          onChange={setMaxCompanies}
        />
        <NumberField
          icon={<Clock className="h-4 w-4" />}
          label="Durée max (minutes)"
          hint="5 — 1440 (24h)"
          min={5}
          max={1440}
          step={5}
          value={maxDuration}
          onChange={setMaxDuration}
        />
        <div className="rounded-xl bg-slate-50 p-3 ring-1 ring-slate-200 dark:bg-slate-800/40 dark:ring-slate-700">
          <div className="mb-1.5 flex items-center justify-between text-xs">
            <span className="inline-flex items-center gap-1.5 font-semibold text-slate-700 dark:text-slate-300">
              <Gauge className="h-4 w-4" /> Rythme max
            </span>
            <span className="font-mono tabular-nums text-slate-900 dark:text-white">{maxRpm} demandes/min</span>
          </div>
          <input
            type="range"
            min={1}
            max={100}
            step={1}
            value={maxRpm}
            onChange={(e) => setMaxRpm(Number(e.target.value))}
            className="w-full accent-sky-600"
          />
          <p className="mt-1.5 text-xs text-slate-500 dark:text-slate-400">
            Plus c’est bas, moins une source risque de nous bloquer.
          </p>
        </div>
      </div>

      {/* Recap final */}
      <Card variant="glass" padding="md" className="border border-emerald-200 bg-emerald-50/60 dark:border-emerald-900/40 dark:bg-emerald-950/30">
        <div className="flex flex-wrap items-center gap-3 text-sm">
          <Sparkles className="h-5 w-5 text-emerald-600 dark:text-emerald-400" />
          <div className="text-slate-800 dark:text-slate-100">
            <strong className="font-semibold">Budget estimé</strong> : jusqu’à{' '}
            <span className="font-mono tabular-nums">{maxCompanies.toLocaleString('fr-FR')}</span> entreprises sur{' '}
            <span className="font-mono tabular-nums">{Math.floor(maxDuration / 60)}h{(maxDuration % 60).toString().padStart(2, '0')}</span>,
            à <span className="font-mono tabular-nums">{maxRpm} demandes/min</span>.
          </div>
        </div>
      </Card>

      {/* Avancé */}
      <button
        type="button"
        onClick={() => setShowPerSource(!showPerSource)}
        className="inline-flex items-center gap-1.5 text-xs font-medium text-slate-600 hover:text-slate-900 dark:text-slate-400 dark:hover:text-white"
      >
        <ShieldAlert className="h-3.5 w-3.5" />
        Limites par source {showPerSource ? '(cacher)' : '(avancé)'}
      </button>

      {showPerSource ? (
        <div className="space-y-2 rounded-xl bg-slate-50 p-3 dark:bg-slate-800/40">
          {sources.map((s) => {
            const meta = ALL_SOURCES.find((m: { id: CampaignSource }) => m.id === s);
            const lim = perSourceLimits[s] ?? {};
            return (
              <div key={s} className="grid grid-cols-1 items-center gap-2 md:grid-cols-[1fr_120px_120px]">
                <span className="text-sm font-medium text-slate-700 dark:text-slate-300">{meta?.label ?? s}</span>
                <div>
                  <label className="text-xs uppercase tracking-wider text-slate-500">Demandes / min</label>
                  <Input
                    type="number"
                    // Le `<label>` ci-dessus n'est rattaché à rien (ni `htmlFor`
                    // ni englobement) et dit la même chose pour toutes les sources :
                    // sans nom accessible propre, ces champs sont
                    // indiscernables.
                    aria-label={`Demandes par minute — ${meta?.label ?? s}`}
                    min={1}
                    max={100}
                    value={lim.rpm ?? ''}
                    onChange={(e) => {
                      const raw = e.target.value;
                      const next: { rpm?: number; daily?: number } = { ...lim };
                      if (raw === '') delete next.rpm;
                      else next.rpm = Number(raw);
                      setPerSourceLimits({ ...perSourceLimits, [s]: next });
                    }}
                  />
                </div>
                <div>
                  <label className="text-xs uppercase tracking-wider text-slate-500">Demandes / jour</label>
                  <Input
                    type="number"
                    aria-label={`Demandes par jour — ${meta?.label ?? s}`}
                    min={1}
                    max={50000}
                    value={lim.daily ?? ''}
                    onChange={(e) => {
                      const raw = e.target.value;
                      const next: { rpm?: number; daily?: number } = { ...lim };
                      if (raw === '') delete next.daily;
                      else next.daily = Number(raw);
                      setPerSourceLimits({ ...perSourceLimits, [s]: next });
                    }}
                  />
                </div>
              </div>
            );
          })}
        </div>
      ) : null}
    </div>
  );
}

// ---------------------------------------------------------------------------
// Sous-composants utilitaires
// ---------------------------------------------------------------------------
function SectionHeading({ title, hint }: { title: string; hint?: string }) {
  return (
    <div>
      <h2 className="text-base font-semibold text-slate-900 dark:text-white">{title}</h2>
      {hint ? <p className="mt-0.5 text-xs text-slate-500 dark:text-slate-400">{hint}</p> : null}
    </div>
  );
}

function Field({ label, required, children }: { label: string; required?: boolean; children: React.ReactNode }) {
  return (
    <label className="block">
      <span className="mb-1 inline-block text-xs font-semibold uppercase tracking-wider text-slate-600 dark:text-slate-400">
        {label} {required ? <span className="text-rose-500">*</span> : null}
      </span>
      {children}
    </label>
  );
}

function NumberField({
  icon, label, hint, min, max, step, value, onChange,
}: {
  icon: React.ReactNode;
  label: string;
  hint?: string;
  min: number; max: number; step?: number;
  value: number;
  onChange: (v: number) => void;
}) {
  /**
   * D26-005 — LE BORNAGE NE S'APPLIQUE PLUS À CHAQUE FRAPPE.
   *
   * Le défaut, mesuré le 2026-08-22 sur « Durée max (minutes) » (`min={5}`) :
   * `onChange` bornait la valeur à chaque touche. Taper « 12 » produisait
   * d'abord « 1 », aussitôt remonté à 5 — et la frappe suivante donnait « 52 ».
   * Le champ corrigeait l'utilisateur pendant qu'il écrivait. Même mécanique sur
   * « Entreprises max » dès qu'on efface pour ressaisir : `Number('')` vaut 0,
   * borné à 1.
   *
   * La frappe vit donc ici, en CHAÎNE, et n'est bornée qu'à la sortie du champ.
   *
   * ⚠️ Le piège de ce déplacement, et comment il est évité : borner sur `onBlur`
   * laisse normalement transiter une valeur hors bornes dans l'état du parent
   * entre la frappe et la sortie — on troquerait une gêne d'ergonomie contre un
   * envoi invalide. Ici, `onChange` ne remonte au parent QUE des valeurs déjà
   * dans les bornes ; hors bornes ou vide, le parent conserve sa dernière valeur
   * valide. `canContinue[4]` et `buildPayload()` ne voient donc jamais
   * d'invalide, à aucun instant.
   */
  const [saisie, setSaisie] = useState<string>(String(value));
  const [enEdition, setEnEdition] = useState(false);
  // Hors édition, c'est la valeur du parent qui fait foi : elle peut changer
  // sans nous (retour à l'étape 4, réinitialisation…).
  const affichee = enEdition ? saisie : String(value);

  return (
    <div className="rounded-xl bg-slate-50 p-3 ring-1 ring-slate-200 dark:bg-slate-800/40 dark:ring-slate-700">
      <div className="mb-1.5 flex items-center gap-1.5 text-xs font-semibold text-slate-700 dark:text-slate-300">
        {icon}
        <span>{label}</span>
      </div>
      <Input
        type="number"
        // Le libellé vit dans un `<div>` au-dessus, pas dans un `<label>` : sans
        // cet `aria-label`, le champ n'a AUCUN nom accessible — et aucune garde
        // ne pourrait le désigner autrement que par son rang.
        aria-label={label}
        min={min}
        max={max}
        step={step}
        value={affichee}
        onFocus={() => {
          setSaisie(String(value));
          setEnEdition(true);
        }}
        onChange={(e) => {
          const brut = e.target.value;
          setSaisie(brut);
          setEnEdition(true);
          const v = Number(brut);
          if (brut !== '' && !Number.isNaN(v) && v >= min && v <= max) onChange(v);
        }}
        onBlur={() => {
          setEnEdition(false);
          const v = Number(saisie);
          // Champ vidé ou illisible : on ne devine pas ce que l'utilisateur
          // voulait, le parent garde sa dernière valeur valide et le champ la
          // réaffiche.
          if (saisie.trim() === '' || Number.isNaN(v)) return;
          onChange(Math.max(min, Math.min(max, v)));
        }}
      />
      {hint ? <p className="mt-1 text-xs text-slate-500 dark:text-slate-400">{hint}</p> : null}
    </div>
  );
}

/** Lot 2 UX — jamais un code brut à l'écran (voir `messageApiLisible`). */
/**
 * Vrai seulement quand le serveur a répondu qu'il n'a rien démarré : un refus (4xx), ou la mise en file impossible avec la collecte
 * rendue à son état d'avant. Sans réponse (délai dépassé, réseau coupé), sur une autre panne, ou « en cours » : on ne sait pas.
 */
function demarrageSurementRefuse(err: unknown): boolean {
  const reponse = (err as { response?: { status?: number; data?: { error?: unknown; status?: unknown } | null } } | null)?.response;
  const etat = reponse?.data?.status;
  if (reponse?.status === undefined || (etat !== undefined && etat !== 'draft' && etat !== 'scheduled')) return false;
  return (reponse.status >= 400 && reponse.status < 500 && reponse.status !== 408) || reponse.data?.error === 'mise_en_file_impossible';
}

function extractApiMessage(err: unknown): string | null {
  return messageApiLisible(err);
}

function dateLisible(valeur: string): boolean {
  return !Number.isNaN(new Date(valeur).getTime());
}

function dateAVenir(valeur: string): boolean {
  return new Date(valeur).getTime() > Date.now();
}

/** La forme attendue par `datetime-local`, à l'heure d'ici (`toISOString` donnerait l'heure universelle). */
function heureLocale(d: Date): string {
  return new Date(d.getTime() - d.getTimezoneOffset() * 60_000).toISOString().slice(0, 16);
}
