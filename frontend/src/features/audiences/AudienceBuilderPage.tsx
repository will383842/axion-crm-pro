/**
 * Sprint Pipeline 360° — AudienceBuilderPage.
 *
 * Builder visuel 2 colonnes : critères à gauche, preview live (debounced 500ms) à droite.
 * À chaque changement, on POST /audiences/preview et on affiche {companies, contacts}.
 * Création : POST /audiences → redirect /audiences/:id.
 */
import { useEffect, useId, useMemo, useRef, useState } from 'react';
import { useMatch, useNavigate } from '@tanstack/react-router';
import { useForm } from 'react-hook-form';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { toast } from 'sonner';
import {
  ChevronLeft, ChevronUp, Sparkles, X, MapPin, Building, Tag, Mail, Users2, Layers, ListChecks, Send,
  Newspaper, Ban,
} from 'lucide-react';
import { api, messageApiLisible } from '@/lib/api';
import { criteresLisibles } from './criteres-lisibles';
import { ConfirmerSegment } from './ConfirmerSegment';
import { ApporteursSegmentCarte } from './apporteurs/ApporteursSegmentCarte';
import {
  JOIGNABILITES,
  NATURES,
  REGIONS,
  TAILLES,
  type EntreeReferentiel,
} from '@/lib/referentiels.generated';
import {
  Button,
  Card,
  cn,
  CompteurDeSaisie,
  Input,
  PageHeader,
  QueryErrorState,
  StatusPill,
  EmptyState,
  FicheModifieeAilleurs,
  Spinner, useAvantDePerdre } from '@/components/ui';
import type {
  AudienceCriteria,
  EmailAudience,
} from './AudiencesListPage';
import { METIER_PRESETS, correspondAuMetier } from './metiers';
import { TRANCHES_EFFECTIF } from './effectifs';
import { useLieux } from './lieux';
import { ChoixVille } from './ChoixVille';
import { PUCES_DE_DEPART, criteresDesPuces, erreurDeSaisie, memesCriteres, pucesDepuis, reunir, type Puces } from './puces';
import { enteteVersion, estConflitDeVersion } from '@/lib/version';
import { FR_DEPARTMENTS } from '@/features/collectes/fr-zones';
import { chargerListesEtAnnonce, compte } from '@/features/listes/listes';
import { PROSPECTION_STATUS_OPTIONS, type ReferentielsGeo } from '@/lib/prospection-referentiels';
import {
  REGLAGE_PAR_DEFAUT,
  reglageVersApi,
  type ApercuDestinataires,
  type ReglageDestinataires,
} from './destinataires';
import { ReglageDestinatairesChamps } from './ReglageDestinatairesChamps';
import { ApercuDestinatairesCarte } from './ApercuDestinatairesCarte';
import { secteursAvecChoisis, useSecteurs } from '@/lib/secteurs';
import { EditeurCriteres, etatVide, versCriteres, type EtatEditeur } from './EditeurCriteres';
import {
  FORMAT_MEDIA_PRESETS,
  PUBLIC_MEDIA_PRESETS,
  SECTEUR_MEDIA_PRESETS,
  THEME_MEDIA_PRESETS,
  TYPE_MEDIA_PRESETS,
  ZONE_MEDIA_PRESETS,
  MOTIFS_PRESSE_ECARTEE,
} from './presse';
import {
  RELATIONS_EXCLUES_PAR_DEFAUT,
  SANS_TAILLE,
  aUnCriterePositif,
  type ChoixPays,
} from './criteres-relation';
import {
  LIFECYCLE_LABELS,
  RELATION_TYPE_LABELS,
} from '@/features/crm-console/types';
import { useMesPermissions } from '@/lib/permissions';
import { useMedia } from '@/hooks/useMedia';
import { useEtatListe } from '@/hooks/useEtatListe';
import { demanderAvantDePerdre } from '@/components/ui/useAvantDePerdre';

// ---------------------------------------------------------------------------
// Presets
// ---------------------------------------------------------------------------
// Régions, tailles, secteurs, natures : le référentiel unique, GÉNÉRÉ depuis
// le serveur (`Taxonomy`). Les listes recopiées qui vivaient ici ne
// connaissaient que 10 secteurs sur 15, et des tailles (`micro`, `grande`,
// libellées « TPE (10-49) », faux au sens INSEE) que la collecte ne
// produisait pas : une audience « Micro » ne trouvait aucune fiche collectée.
const enPresets = (liste: readonly EntreeReferentiel[]): Array<{ code: string; label: string }> =>
  liste.map((e) => ({ code: e.code, label: e.libelle }));

const REGION_PRESETS = enPresets(REGIONS);
// « Taille non renseignée » : effectif inconnu OU organisation (association,
// fédération…), pour qui la taille d'entreprise ne s'applique pas. Aucun
// effectif n'est deviné : on cible ou on exclut ces fiches EN CONNAISSANCE
// de cause (chantier C).
const SIZE_PRESETS = [
  ...enPresets(TAILLES),
  { code: SANS_TAILLE, label: 'Taille non renseignée (effectif inconnu ou organisation)' },
];
const EFFECTIF_PRESETS = TRANCHES_EFFECTIF.map((t) => ({ code: t.code, label: t.libelle }));
const RELATION_PRESETS = Object.entries(RELATION_TYPE_LABELS).map(([code, label]) => ({ code, label }));
const ETAPE_PRESETS = Object.entries(LIFECYCLE_LABELS).map(([code, label]) => ({ code, label }));
const JOIGNABILITE_PRESETS = enPresets(JOIGNABILITES);
const PAYS_OPTIONS: Array<{ code: ChoixPays; label: string }> = [
  { code: 'tous', label: 'Tous pays' },
  { code: 'france', label: 'France' },
  { code: 'etranger', label: 'Étranger (hors France)' },
];
const NATURE_PRESETS = enPresets(NATURES);

// Le référentiel PARTAGÉ (`prospection-referentiels.ts`) : un même statut
// porte le même libellé ici, dans la liste des contacts, dans le hub et dans
// le résumé lisible d'une audience. L'option vide (« Tous statuts ») n'a pas
// de sens dans une liste à cocher.
const STATUS_PRESETS: Array<{ code: string; label: string }> = PROSPECTION_STATUS_OPTIONS
  .filter((o) => o.value !== '')
  .map((o) => ({ code: o.value, label: o.label }));

// ---------------------------------------------------------------------------
// Form
// ---------------------------------------------------------------------------
interface BuilderForm {
  name: string;
  description: string;
}

interface PreviewResponse {
  companies: number;
  contacts: number;
  /** De quoi sont faits les contacts (hors segment presse) : chaque entreprise est dans une seule case. */
  personnes?: number;
  entreprises_avec_personne?: number;
  adresses_generales_seules?: number;
  sans_adresse_utilisable?: number;
  /** Audience presse : adresses écartées par leur provenance, par motif. */
  presse_ecartees?: Record<string, number>;
}

/** Le panneau d'aperçu : la barre du bas (petit écran) y ramène. */
const ID_APERCU = 'apercu-segment';
const TITRE_APERCU = 'Aperçu en direct';
const PETIT_ECRAN = '(max-width: 1024px)';

// ---------------------------------------------------------------------------
// Page
// ---------------------------------------------------------------------------
/** R6 — en lecture seule, le serveur refuse l'aperçu ET la création : un seul message, aucun appel. */
export function AudienceBuilderPage() {
  const { enAttente, refuse } = useMesPermissions();
  const { search } = useMatch({ strict: false });
  const { modifier } = search as { modifier?: unknown };
  const aModifier = (typeof modifier === 'number' || typeof modifier === 'string') && /^[1-9]\d{0,17}$/.test(`${modifier}`) ? Number(modifier) : null;
  if (!refuse('modifier')) return aModifier === null ? <ChoixDuType droitsAttendus={enAttente} /> : <ModifierSegment id={aModifier} droitsAttendus={enAttente} />;
  return (
    <div>
      <PageHeader title="Nouveau segment" breadcrumbs={[{ label: 'Segments', to: '/audiences' }, { label: 'Nouveau' }]} />
      <EmptyState title="Création réservée" description="Votre compte est en lecture seule : vous pouvez consulter les segments, pas en créer." />
    </div>
  );
}

/** « Modifier » un segment (`/audiences/new?modifier=<numéro>`) : le même constructeur, rempli. Relu à chaque ouverture, jamais pendant la saisie. */
function ModifierSegment({ id, droitsAttendus }: { id: number; droitsAttendus: boolean }) {
  const [lecture, setLecture] = useState(0);
  const { data, error, isFetching, refetch } = useQuery({
    queryKey: ['audience-a-modifier', id, lecture],
    queryFn: async () => (await api.get<{ data: EmailAudience }>(`/audiences/${id}`)).data.data,
    gcTime: 0,
    staleTime: Infinity,
  });
  return (
    <div>
      <PageHeader
        title="Modifier le segment"
        breadcrumbs={[{ label: 'Segments', to: '/audiences' }, { label: data?.name ?? 'Segment', to: `/audiences/${id}` }, { label: 'Modifier' }]}
      />
      {data ? (
        <CreationAudience key={lecture} droitsAttendus={droitsAttendus} modele={data} onRecharger={() => { setLecture((n) => n + 1); }} />
      ) : isFetching ? (
        <div className="flex h-40 items-center justify-center"><Spinner /></div>
      ) : (
        <QueryErrorState error={error} contexte="le segment à modifier" onRetry={() => void refetch()} />
      )}
    </div>
  );
}

type TypeSegment = 'entreprises' | 'apporteurs';

const TYPES: ReadonlyArray<{ id: TypeSegment; titre: string; aide: string }> = [
  { id: 'entreprises', titre: 'Des entreprises', aide: 'Et leurs contacts, par zone, taille, secteur…' },
  // Gardé ici : hors d'Envoi, ou sans le droit de créer une campagne, ce compte n'existe nulle part ailleurs.
  { id: 'apporteurs', titre: 'Des apporteurs', aide: 'Un compte par critères : rien n’est enregistré' },
];

/** Le type d'abord, puis un seul formulaire. Changer de type avec une saisie en cours pose la question. */
function ChoixDuType({ droitsAttendus }: { droitsAttendus: boolean }) {
  const { etat, filtrer } = useEtatListe({ type: 'entreprises' }, { permis: { type: TYPES.map((t) => t.id) } });
  return (
    <div>
      <PageHeader
        title="Nouveau segment"
        subtitle="Choisissez d’abord ce que vous voulez regrouper."
        breadcrumbs={[
          { label: 'Segments', to: '/audiences' },
          { label: 'Nouveau' },
        ]}
      />
      <div role="radiogroup" aria-label="Que voulez-vous regrouper ?" className="mb-6 grid gap-3 sm:grid-cols-2">
        {TYPES.map((t) => (
          <label
            key={t.id}
            className={cn(
              'flex cursor-pointer items-start gap-3 rounded-xl bg-white p-4 ring-1 transition dark:bg-slate-900',
              etat.type === t.id ? 'ring-2 ring-brand-600' : 'ring-slate-200 hover:ring-slate-300 dark:ring-slate-700',
            )}
          >
            <input
              type="radio"
              name="type-segment"
              className="mt-0.5 h-4 w-4"
              checked={etat.type === t.id}
              onChange={() => { if (demanderAvantDePerdre()) filtrer({ type: t.id }); }}
            />
            <span className="min-w-0">
              <span className="block text-sm font-semibold text-slate-900 dark:text-white">{t.titre}</span>
              <span className="block text-sm text-slate-600 dark:text-slate-300">{t.aide}</span>
            </span>
          </label>
        ))}
      </div>
      {etat.type === 'apporteurs' ? <ApporteursSegmentCarte /> : <CreationAudience droitsAttendus={droitsAttendus} />}
    </div>
  );
}

/** `droitsAttendus` : aucun aperçu demandé tant qu'on ne sait pas si le compte y a droit. */
function CreationAudience({ droitsAttendus, modele, onRecharger }: { droitsAttendus: boolean; modele?: EmailAudience; onRecharger?: () => void }) {
  const navigate = useNavigate();
  const client = useQueryClient();
  const { register, handleSubmit, watch, formState: { errors } } = useForm<BuilderForm>({
    defaultValues: { name: modele?.name ?? '', description: modele?.description ?? '' },
  });

  // Un segment neuf part des réglages par défaut ; un segment à modifier, de ses propres critères (`puces.ts` : rien n'est perdu).
  const [depart] = useState(() => (modele ? pucesDepuis(modele.criteria) : { puces: PUCES_DE_DEPART, reste: {} }));
  const [puces, setPuces] = useState<Puces>(depart.puces);
  const poser = <K extends keyof Puces>(cle: K) => (valeur: Puces[K]) => { setPuces((p) => ({ ...p, [cle]: valeur })); };
  /** Conditions du segment modifié que les puces ne savent pas montrer : gardées telles quelles, retirables une à une. */
  const [reste, setReste] = useState<AudienceCriteria>(depart.reste);
  const [chaqueNuit, setChaqueNuit] = useState(modele?.auto_refresh ?? false);
  const panneau = useRef<HTMLElement>(null);
  /** 1024 px et moins : l'aperçu est loin des critères, une barre le rappelle en bas d'écran. */
  const petitEcran = useMedia(PETIT_ECRAN, false);
  /** Un segment figé garde une liste : la faire suivre les critères la remplace dès cette nuit, on le dit avant (comme sur sa fiche). */
  const [nuitAConfirmer, setNuitAConfirmer] = useState(false);
  const secteurs = useSecteurs();
  // Tous les départements, servis par l'API (même lecture que la liste Entreprises) ; en attendant, ou en panne, la liste des collectes.
  // Un code déjà choisi reste visible quoi qu'il arrive.
  const geo = useQuery<ReferentielsGeo>({
    queryKey: ['referentiels', 'geo'],
    queryFn: async () => (await api.get<ReferentielsGeo>('/referentiels/geo')).data,
    staleTime: 60 * 60 * 1000,
  });
  const departements = useMemo(() => {
    const connus = (geo.data?.departments?.length ? geo.data.departments : FR_DEPARTMENTS).map((d) => ({ code: d.code, label: d.name }));
    return [...connus, ...depart.puces.departments.filter((c) => !connus.some((d) => d.code === c)).map((code) => ({ code, label: '' }))];
  }, [geo.data, depart]);
  // 2026-09-30 — à qui écrire dans chaque organisation. Sur un segment existant, ce réglage se change dans son onglet « Destinataires ».
  const [reglage, setReglage] = useState<ReglageDestinataires>(modele?.destinataires ?? REGLAGE_PAR_DEFAUT);
  // Même appel qu'avant (`GET /listes-manuelles`) ; il porte aussi l'annonce
  // `gestes_ciblage` qui fait paraître l'éditeur ET / OU / SAUF (DM1-CIB).
  const listes = useQuery({ queryKey: ['listes-manuelles', 'avec-annonce'], queryFn: chargerListesEtAnnonce });
  const editeurVisible = listes.data?.gestes === true;
  const LISTE_PRESETS = useMemo(
    () => (listes.data?.listes ?? []).map((l) => ({ code: String(l.id), label: l.nom })),
    [listes.data],
  );

  // DM1-CIB — éditeur ET / OU / SAUF : ses lignes s'ajoutent aux puces.
  const [editeur, setEditeur] = useState<EtatEditeur>(etatVide);

  // Éditeur caché (serveur qui ne l'annonce pas) : ses lignes ne comptent pas.
  const criteria = useMemo<AudienceCriteria>(
    () => reunir(criteresDesPuces(puces), reste, editeurVisible ? versCriteres(editeur) : {}),
    [puces, reste, editeur, editeurVisible],
  );
  const aDesCriteres = aUnCriterePositif(criteria);
  const saisieIncomplete = erreurDeSaisie(criteria);
  const lieux = useLieux(criteria);
  const conditionsRecap = criteresLisibles(criteria, {}, secteurs.connus, lieux);

  // Aperçus en direct (500 ms d'anti-rebond). Chaque réponse est rangée avec les critères qui l'ont demandée : tant que
  // ceux de l'écran n'ont pas la leur, on dit « calcul en cours » — jamais un nombre ni une alerte périmés.
  const calculable = aDesCriteres && saisieIncomplete === null;

  // 2026-09-30 — aperçu des DESTINATAIRES (adresses distinctes, exclues par motif).
  const cleDest = useMemo(() => JSON.stringify([criteria, reglage]), [criteria, reglage]);
  const [reponseDest, setReponseDest] = useState<{ cle: string; apercu: ApercuDestinataires | null; erreur: string | null } | null>(null);
  useEffect(() => {
    if (!calculable || droitsAttendus) return;
    const annulation = new AbortController();
    const timer = setTimeout(() => {
      api
        .post<{ data: ApercuDestinataires }>('/audiences/apercu-destinataires', { criteria, ...reglageVersApi(reglage) }, { signal: annulation.signal })
        .then((r) => {
          if (annulation.signal.aborted) return;
          setReponseDest({ cle: cleDest, apercu: r.data.data, erreur: null });
        })
        .catch((err: unknown) => {
          if (annulation.signal.aborted) return;
          setReponseDest({ cle: cleDest, apercu: null, erreur: extractApiMessage(err) ?? 'Aperçu des destinataires indisponible' });
        });
    }, 500);
    return () => { clearTimeout(timer); annulation.abort(); };
  }, [criteria, reglage, cleDest, calculable, droitsAttendus]);
  const destAJour = calculable && reponseDest?.cle === cleDest ? reponseDest : null;
  const apercuDest = destAJour?.apercu ?? null;
  const apercuDestErreur = destAJour?.erreur ?? null;

  const cle = useMemo(() => JSON.stringify(criteria), [criteria]);
  const [reponse, setReponse] = useState<{ cle: string; preview: PreviewResponse | null; erreur: string | null } | null>(null);
  useEffect(() => {
    if (!calculable || droitsAttendus) return;
    const annulation = new AbortController();
    const timer = setTimeout(() => {
      api
        .post<PreviewResponse>('/audiences/preview', { criteria }, { signal: annulation.signal })
        .then((r) => {
          if (annulation.signal.aborted) return;
          setReponse({ cle, preview: r.data, erreur: null });
        })
        .catch((err: unknown) => {
          if (annulation.signal.aborted) return;
          setReponse({ cle, preview: null, erreur: extractApiMessage(err) ?? 'Aperçu indisponible' });
        });
    }, 500);
    return () => { clearTimeout(timer); annulation.abort(); };
  }, [criteria, cle, calculable, droitsAttendus]);
  const aJour = calculable && reponse?.cle === cle ? reponse : null;
  const preview = aJour?.preview ?? null;
  const previewError = aDesCriteres ? (saisieIncomplete ?? aJour?.erreur ?? null) : null;
  const enCalcul = calculable && aJour === null;

  // La barre du bas ne doit jamais cacher ce qu'on atteint au clavier : le navigateur juge « visible » un bouton passé dessous.
  const barre = useRef<HTMLDivElement>(null);
  const avecBarre = petitEcran && aDesCriteres;
  useEffect(() => {
    if (!avecBarre) return;
    const degager = (e: FocusEvent) => {
      const ici = e.target;
      if (!(ici instanceof HTMLElement)) return;
      requestAnimationFrame(() => {
        const bas = barre.current;
        if (!bas || bas.contains(ici) || ici.getBoundingClientRect().bottom <= bas.getBoundingClientRect().top) return;
        // Au clic, rien ne bouge sous le pointeur.
        if (ici.matches(':focus-visible')) ici.scrollIntoView({ block: 'center' });
      });
    };
    document.addEventListener('focusin', degager);
    return () => { document.removeEventListener('focusin', degager); };
  }, [avecBarre]);

  const ecran = JSON.stringify([puces, reste, chaqueNuit, editeur, reglage, watch('name'), watch('description')]);
  const [vierge] = useState(ecran);
  const saisie = useAvantDePerdre(ecran !== vierge);

  // Create mutation
  const createMutation = useMutation({
    mutationFn: async (payload: Record<string, unknown>) =>
      (await api.post<{ data: EmailAudience; avertissement?: string }>('/audiences', payload)).data,
  });

  // Seuls les champs changés partent, avec la version lue à l'ouverture : l'enregistrement d'un autre n'est jamais écrasé.
  const criteresChanges = modele !== undefined && !memesCriteres(criteria, modele.criteria);
  const nom = watch('name').trim();
  const description = watch('description').trim();
  const changements = modele === undefined ? {} : {
    ...(nom !== modele.name ? { name: nom } : {}),
    ...(description !== (modele.description ?? '') ? { description: description === '' ? null : description } : {}),
    ...(criteresChanges ? { criteria } : {}),
    ...(chaqueNuit !== modele.auto_refresh ? { auto_refresh: chaqueNuit } : {}),
  };
  const enregistrement = useMutation({
    mutationFn: async (corps: object) => (await api.put<unknown>(`/audiences/${modele?.id}`, corps, enteteVersion(modele?.version))).data,
  });
  const partir = () => {
    void (modele ? navigate({ to: '/audiences/$audienceId', params: { audienceId: String(modele.id) } }) : navigate({ to: '/audiences' }));
  };

  const onSubmit = handleSubmit(async (form) => {
    if (!aDesCriteres) {
      toast.error('Ajoutez au moins un critère.');
      return;
    }
    if (modele) {
      try {
        await enregistrement.mutateAsync(changements);
        toast.success(!criteresChanges || chaqueNuit ? 'Segment modifié' : 'Segment modifié. La liste gardée n’a pas changé.');
        await Promise.all([client.invalidateQueries({ queryKey: ['audience', modele.id] }), client.invalidateQueries({ queryKey: ['audiences'] })]);
        saisie.oublier();
        partir();
      } catch (err) {
        if (!estConflitDeVersion(err)) toast.error(extractApiMessage(err) ?? 'Modification impossible');
      }
      return;
    }
    try {
      const res = await createMutation.mutateAsync({
        name: form.name.trim(),
        description: form.description.trim() || undefined,
        criteria,
        is_active: true,
        auto_refresh: chaqueNuit,
        ...reglageVersApi(reglage),
      });
      // Créé, mais son calcul n'a pas démarré : la phrase du serveur dit quoi faire.
      if (res.avertissement) toast.warning(`Segment créé. ${res.avertissement}`, { duration: 15_000 });
      else toast.success('Segment créé');
      saisie.oublier();
      void navigate({ to: '/audiences/$audienceId', params: { audienceId: String(res.data.id) } });
    } catch (err) {
      toast.error(extractApiMessage(err) ?? 'Création impossible');
    }
  });

  const watchedName = watch('name');
  // D26-010 — le compteur a besoin de la valeur COURANTE, pas seulement de
  // celle qui sera soumise : la troncature se produit pendant la frappe.
  const watchedDescription = watch('description');
  const nomme = watchedName.trim().length > 0;
  const canCreate = nomme && aDesCriteres && saisieIncomplete === null && (modele === undefined || Object.keys(changements).length > 0);
  // Un nom ou une description déjà plus longs que la saisie d'ici (le serveur admet 160 et 1 000) ne sont pas coupés.
  const nomMax = Math.max(120, modele?.name.length ?? 0);
  const descriptionMax = Math.max(500, modele?.description?.length ?? 0);
  const nomsDeListes = Object.fromEntries((listes.data?.listes ?? []).map((l) => [l.id, l.nom]));
  const lignesGardees = (['all', 'any', 'not'] as const).flatMap((bloc) => (reste[bloc] ?? []).map((c, rang) => {
    const [ligne] = criteresLisibles({ [bloc]: [c] }, nomsDeListes, secteurs.connus, lieux);
    return { bloc, rang, texte: ligne ? `${bloc === 'all' ? '' : `${ligne.bloc} : `}${ligne.libelle} : ${ligne.valeur}` : c.field };
  }));

  return (
    <div>
      <form onSubmit={onSubmit} className="grid grid-cols-1 gap-6 max-[1025px]:pb-20 lg:grid-cols-[minmax(0,2fr)_minmax(280px,1fr)]">
        {/* Colonne gauche : builder */}
        <div className="space-y-5">
          {/* DM1-CIB — éditeur des critères ET / OU / SAUF, seulement si le serveur l'annonce. */}
          {editeurVisible ? (
            <Card padding="md" className="space-y-4">
              <EditeurCriteres valeur={editeur} onChange={setEditeur} />
            </Card>
          ) : null}

          {/* Identité */}
          <Card padding="md" className="space-y-4">
            <SectionHeading icon={<Sparkles className="h-4 w-4" />} title="Informations" />
            {/*
              D26-012 — UN SEUL MÉCANISME DE BORNE PAR CHAMP.
              Ces deux champs en portaient DEUX qui s'annulaient : l'attribut
              HTML `maxLength` tronque à 120 (resp. 500), et une règle
              react-hook-form `maxLength` prétendait rougir à 121 (resp. 501) —
              une longueur que la valeur ne pouvait jamais atteindre. Le message
              « Max 120 caractères » était donc INATTEIGNABLE par construction.
              On garde l'attribut HTML — le retirer laisserait partir vers l'API
              une valeur plus longue que la colonne — et on retire les règles
              mortes. La borne cesse d'être silencieuse par le compteur
              (D26-010), pas par un message qui ne s'affiche jamais.

              `required` RESTE : contrairement aux règles de longueur, ce n'est
              pas un doublon d'un attribut HTML, et il tient si `canCreate`
              (plus bas) change un jour de forme.
            */}
            <Field label="Nom" required error={errors.name?.message}>
              <Input
                placeholder="Ex : PME Île-de-France IT — prêtes à démarcher"
                {...register('name', { required: 'Nom requis' })}
                invalid={!!errors.name}
                maxLength={nomMax}
                aria-describedby="compteur-nom-audience"
              />
              <CompteurDeSaisie id="compteur-nom-audience" valeur={watchedName ?? ''} max={nomMax} />
            </Field>
            <Field label="Description (optionnel)">
              <textarea
                className="min-h-[70px] w-full rounded-lg bg-white px-3 py-2 text-base md:text-sm text-slate-900 ring-1 ring-slate-200 transition placeholder:text-slate-500 focus:outline-none focus:ring-2 focus:ring-slate-300 dark:bg-slate-900 dark:text-white dark:ring-slate-700"
                placeholder="Pour quelle campagne ? Quel objectif ?"
                maxLength={descriptionMax}
                aria-describedby="compteur-description-audience"
                {...register('description')}
              />
              <CompteurDeSaisie id="compteur-description-audience" valeur={watchedDescription ?? ''} max={descriptionMax} />
            </Field>
            <div>
              <label className="inline-flex cursor-pointer items-center gap-2 text-sm font-medium text-slate-800 dark:text-slate-200">
                <input type="checkbox" checked={chaqueNuit} onChange={(e) => { if (e.target.checked && modele && !modele.auto_refresh) setNuitAConfirmer(true); else setChaqueNuit(e.target.checked); }} aria-describedby="aide-chaque-nuit" className="h-4 w-4 rounded" />
                Mise à jour chaque nuit
              </label>
              <p id="aide-chaque-nuit" className="mt-1 text-sm text-slate-600 dark:text-slate-300">
                {chaqueNuit
                  ? 'La liste suit les critères : elle est recalculée chaque nuit.'
                  : 'Liste figée : elle ne change que si vous cliquez sur « Mettre à jour ».'}
              </p>
            </div>
          </Card>

          {lignesGardees.length > 0 ? (
            <Card padding="md" className="space-y-2">
              <SectionHeading icon={<ListChecks className="h-4 w-4" />} title="Autres critères de ce segment" />
              <p className="text-sm text-slate-600 dark:text-slate-300">Cet écran ne sait pas les modifier : ils sont gardés tels quels. Vous pouvez les retirer.</p>
              <ul aria-label="Critères gardés tels quels" className="space-y-1">
                {lignesGardees.map(({ bloc, rang, texte }) => (
                  <li key={`${bloc}-${rang}`} className="flex items-center justify-between gap-2 rounded-md bg-slate-50 px-3 py-1.5 text-sm text-slate-800 dark:bg-slate-800/60 dark:text-slate-200">
                    <span className="min-w-0 break-words">{texte}</span>
                    <Button type="button" variant="ghost" size="sm" aria-label={`Retirer le critère ${texte}`} onClick={() => { setReste((r) => reunir({ ...r, [bloc]: (r[bloc] ?? []).filter((_c, i) => i !== rang) })); }}>Retirer</Button>
                  </li>
                ))}
              </ul>
            </Card>
          ) : null}

          {/* Géographie */}
          <Card padding="md" className="space-y-4">
            <SectionHeading icon={<MapPin className="h-4 w-4" />} title="Géographie" />
            <ChoixVille commune={puces.commune} km={puces.km} onChange={(commune, km) => { setPuces((p) => ({ ...p, commune, km })); }} />
            <Field groupe label="Départements">
              <ChipsMultiSelect
                options={departements}
                selected={puces.departments}
                onChange={poser('departments')}
                placeholder="Aucun département"
                filtre="Filtrer les départements"
                exempleFiltre="ex : 69, Rhône"
              />
            </Field>
            <Field groupe label="Régions">
              <ChipsMultiSelect
                options={REGION_PRESETS}
                selected={puces.regions}
                onChange={poser('regions')}
                placeholder="Aucune région"
              />
            </Field>
            <Field label="Pays">
              <select
                aria-label="Pays"
                value={puces.pays}
                onChange={(e) => poser('pays')(e.target.value as ChoixPays)}
                className="w-full rounded-lg bg-white px-3 py-2 text-base md:text-sm text-slate-900 ring-1 ring-slate-200 focus:outline-none focus:ring-2 focus:ring-slate-300 dark:bg-slate-900 dark:text-white dark:ring-slate-700"
              >
                {PAYS_OPTIONS.map((o) => (
                  <option key={o.code} value={o.code}>{o.label}</option>
                ))}
              </select>
            </Field>
          </Card>

          {/* Relation et joignabilité (chantiers B et D) */}
          <Card padding="md" className="space-y-4">
            <SectionHeading icon={<Users2 className="h-4 w-4" />} title="Relation et joignabilité" />
            <Field groupe label="Types de relation visés">
              <ChipsMultiSelect
                options={RELATION_PRESETS}
                selected={puces.relationsVisees}
                onChange={poser('relationsVisees')}
                placeholder="Tous types"
                masquerCode
              />
            </Field>
            <Field groupe label="Types de relation EXCLUS">
              <p className="mb-2 text-sm text-slate-500 dark:text-slate-400">
                Clients, partenaires, presse, fournisseurs et investisseurs sont exclus par défaut d’une prospection, décochez pour les inclure.
              </p>
              <ChipsMultiSelect
                options={RELATION_PRESETS}
                selected={puces.relationsExclues}
                onChange={poser('relationsExclues')}
                placeholder="Aucune exclusion"
                masquerCode
              />
            </Field>
            <Field groupe label="Étapes visées">
              <ChipsMultiSelect
                options={ETAPE_PRESETS}
                selected={puces.etapesVisees}
                onChange={poser('etapesVisees')}
                placeholder="Toutes étapes"
                masquerCode
              />
            </Field>
            <Field groupe label="Étapes exclues">
              <ChipsMultiSelect
                options={ETAPE_PRESETS}
                selected={puces.etapesExclues}
                onChange={poser('etapesExclues')}
                placeholder="Aucune exclusion"
                masquerCode
              />
            </Field>
            <Field groupe label="Joignabilité visée">
              <ChipsMultiSelect
                options={JOIGNABILITE_PRESETS}
                selected={puces.joignabilitesVisees}
                onChange={poser('joignabilitesVisees')}
                placeholder="Toutes"
                masquerCode
              />
            </Field>
            <Field groupe label="Joignabilité exclue">
              <ChipsMultiSelect
                options={JOIGNABILITE_PRESETS}
                selected={puces.joignabilitesExclues}
                onChange={poser('joignabilitesExclues')}
                placeholder="Aucune exclusion"
                masquerCode
              />
            </Field>
          </Card>

          {/* Taille / Secteur */}
          <Card padding="md" className="space-y-4">
            <SectionHeading icon={<Building className="h-4 w-4" />} title="Taille et secteur" />
            <Field groupe label="Tailles d'entreprise">
              <ChipsMultiSelect
                options={SIZE_PRESETS}
                masquerCode
                selected={puces.sizes}
                onChange={poser('sizes')}
                placeholder="Toutes tailles"
              />
            </Field>
            <Field groupe label="Nombre de salariés (plus précis que la taille)">
              <ChipsMultiSelect
                options={EFFECTIF_PRESETS}
                selected={puces.effectifs}
                onChange={poser('effectifs')}
                placeholder="Toutes tranches"
                masquerCode
              />
            </Field>
            <Field groupe label="Secteurs">
              <ChipsMultiSelect
                options={enPresets(secteursAvecChoisis(secteurs, puces.sectors))}
                masquerCode
                selected={puces.sectors}
                onChange={poser('sectors')}
                placeholder="Tous secteurs"
              />
            </Field>
            <Field groupe label="Natures d'organisation">
              <ChipsMultiSelect
                options={NATURE_PRESETS}
                masquerCode
                selected={puces.natures}
                onChange={poser('natures')}
                placeholder="Toutes natures"
              />
            </Field>
          </Card>

          {/* Presse et médias : étiquettes `media-type:` / `media-zone:` / `media-sujet:` / `media-public:` / `media-format:` */}
          <Card padding="md" className="space-y-4">
            <SectionHeading icon={<Newspaper className="h-4 w-4" />} title="Presse et médias" />
            <label className="inline-flex cursor-pointer items-center gap-2 text-sm font-medium text-slate-800 dark:text-slate-200">
              <input
                type="checkbox"
                checked={puces.audiencePresse}
                onChange={(e) => { poser('audiencePresse')(e.target.checked); }}
                className="h-4 w-4 rounded"
                aria-describedby="aide-audience-presse"
              />
              Segment presse
            </label>
            <p id="aide-audience-presse" className="text-sm text-slate-500 dark:text-slate-400">
              {puces.audiencePresse
                ? 'Ce segment vise uniquement la presse : seuls la géographie, les étiquettes et les critères ci-dessous s’appliquent. Seules les adresses de provenance fiable sont retenues (jamais une adresse tirée d’un site deviné).'
                : 'Sans cette case, aucune fiche de presse n’entre dans le segment : ces critères visent alors les fiches de média non protégées (production audiovisuelle…).'}
            </p>
            <Field groupe label="Types de média">
              <ChipsMultiSelect
                options={TYPE_MEDIA_PRESETS}
                selected={puces.typesMedia}
                onChange={poser('typesMedia')}
                placeholder="Tous types"
                masquerCode
              />
            </Field>
            <Field groupe label="Zones de diffusion">
              <ChipsMultiSelect
                options={ZONE_MEDIA_PRESETS}
                selected={puces.zonesMedia}
                onChange={poser('zonesMedia')}
                placeholder="Toutes zones"
                masquerCode
              />
            </Field>
            <Field groupe label="Thèmes (lecture du site)">
              <ChipsMultiSelect
                options={THEME_MEDIA_PRESETS}
                selected={puces.themesMedia}
                onChange={poser('themesMedia')}
                placeholder="Tous thèmes"
                masquerCode
              />
            </Field>
            <Field groupe label="Secteur couvert">
              <ChipsMultiSelect
                options={SECTEUR_MEDIA_PRESETS}
                selected={puces.secteursMedia}
                onChange={poser('secteursMedia')}
                placeholder="Tous secteurs"
                masquerCode
              />
            </Field>
            <Field groupe label="Publics visés">
              <ChipsMultiSelect
                options={PUBLIC_MEDIA_PRESETS}
                selected={puces.publicsMedia}
                onChange={poser('publicsMedia')}
                placeholder="Tous publics"
                masquerCode
              />
            </Field>
            <Field groupe label="Formats TV">
              <ChipsMultiSelect
                options={FORMAT_MEDIA_PRESETS}
                selected={puces.formatsMedia}
                onChange={poser('formatsMedia')}
                placeholder="Tous formats"
                masquerCode
              />
            </Field>
          </Card>

          {/* Exclusions de nature et de type de média (bloc `not`) */}
          <Card padding="md" className="space-y-4">
            <SectionHeading icon={<Ban className="h-4 w-4" />} title="Exclusions (nature, type de média)" />
            <Button
              type="button"
              variant="ghost"
              size="sm"
              onClick={() => { poser('relationsExclues')([...new Set([...puces.relationsExclues, ...RELATIONS_EXCLUES_PAR_DEFAUT])]); }}
            >
              Prospection : rétablir l’exclusion des relations établies
            </Button>
            <Field groupe label="Natures exclues">
              <ChipsMultiSelect
                options={NATURE_PRESETS}
                masquerCode
                selected={puces.exclNatures}
                onChange={poser('exclNatures')}
                placeholder="Aucune nature exclue"
              />
            </Field>
            <Field groupe label="Types de média exclus">
              <ChipsMultiSelect
                options={TYPE_MEDIA_PRESETS}
                selected={puces.exclTypesMedia}
                onChange={poser('exclTypesMedia')}
                placeholder="Aucun type exclu"
                masquerCode
              />
            </Field>
          </Card>

          {/* Métiers (chantier 2) */}
          <Card padding="md" className="space-y-4">
            <SectionHeading icon={<Building className="h-4 w-4" />} title="Métiers" />
            <Field groupe label="Métiers (d’après l’activité déclarée)">
              <ChipsMultiSelect
                options={METIER_PRESETS}
                selected={puces.metiers}
                onChange={poser('metiers')}
                placeholder="Tous métiers"
                masquerCode
                filtre="Filtrer les métiers"
                correspond={correspondAuMetier}
                exempleFiltre="ex : boulanger, plombier, resto"
              />
            </Field>
            <Field label="Le nom contient (mots séparés par une virgule)">
              <Input placeholder="ex : boulangerie" value={puces.nomContient} onChange={(e) => poser('nomContient')(e.target.value)} />
            </Field>
            <Field label="Sauf si le nom contient">
              <Input placeholder="ex : notaire, office notarial" value={puces.nomExclu} onChange={(e) => poser('nomExclu')(e.target.value)} />
            </Field>
            <p className="text-sm text-slate-600 dark:text-slate-300">3 lettres au moins par mot.</p>
            <details open={puces.naf !== '' ? true : undefined}>
              <summary className="cursor-pointer text-sm font-medium text-slate-800 dark:text-slate-200">Réglage avancé</summary>
              <div className="mt-2">
                <Field label="Code d’activité (NAF) : code entier ou premiers chiffres">
                  <Input placeholder="ex : 43, 10.71C" value={puces.naf} onChange={(e) => poser('naf')(e.target.value)} />
                </Field>
              </div>
            </details>
          </Card>

          {/* Qualité */}
          <Card padding="md" className="space-y-4">
            <SectionHeading icon={<Layers className="h-4 w-4" />} title="Qualité et statut" />
            <Field groupe label="Statuts prospection">
              <ChipsMultiSelect
                options={STATUS_PRESETS}
                masquerCode
                selected={puces.statuses}
                onChange={poser('statuses')}
                placeholder="Tous statuts"
              />
              <p className="mt-2 text-sm text-slate-600 dark:text-slate-300">
                « Contactables » : une adresse a été trouvée. Elle n’est pas forcément vérifiée, et seule une adresse vérifiée reçoit un message.
              </p>
            </Field>
            <Field label={`Score qualité minimum : ${puces.qualityMin}`}>
              <input
                type="range"
                min={0}
                max={100}
                step={5}
                value={puces.qualityMin}
                onChange={(e) => poser('qualityMin')(Number(e.target.value))}
                className="w-full"
              />
              <div className="flex justify-between text-xs text-slate-500">
                <span>0</span><span>25</span><span>50</span><span>75</span><span>100</span>
              </div>
            </Field>
            <label className="inline-flex cursor-pointer items-center gap-2 text-sm text-slate-700 dark:text-slate-300">
              <input
                type="checkbox"
                checked={puces.hasEmail}
                onChange={(e) => poser('hasEmail')(e.target.checked)}
                className="h-4 w-4 rounded"
              />
              <Mail className="h-4 w-4 text-slate-500" />
              A au moins un contact avec email
            </label>
          </Card>

          {/* Listes manuelles (2026-09-30) */}
          <Card padding="md" className="space-y-4">
            <SectionHeading icon={<ListChecks className="h-4 w-4" />} title="Listes manuelles" />
            {/* P0-3 — sans ce message, un échec de chargement se lisait « aucune liste ». */}
            {listes.error !== null && listes.data === undefined ? (
              <QueryErrorState error={listes.error} contexte="vos listes" onRetry={() => void listes.refetch()} />
            ) : null}
            <Field groupe label="Membres de ces listes (au moins une)">
              <ChipsMultiSelect
                options={LISTE_PRESETS}
                selected={puces.listesIncluses}
                onChange={poser('listesIncluses')}
                placeholder="Aucune liste exigée"
                masquerCode
              />
            </Field>
            <Field groupe label="Sauf les membres de ces listes">
              <ChipsMultiSelect
                options={LISTE_PRESETS}
                selected={puces.listesExclues}
                onChange={poser('listesExclues')}
                placeholder="Aucune liste exclue"
                masquerCode
              />
            </Field>
          </Card>

          {/* Destinataires (2026-09-30) */}
          {modele ? null : (
          <Card padding="md" className="space-y-4">
            <SectionHeading icon={<Send className="h-4 w-4" />} title="Destinataires" />
            <ReglageDestinatairesChamps
              valeur={reglage}
              onChange={setReglage}
              listeExigee={puces.listesIncluses.length > 0}
            />
          </Card>
          )}

          {/* Tags */}
          <Card padding="md" className="space-y-4">
            <SectionHeading icon={<Tag className="h-4 w-4" />} title="Étiquettes personnalisées" />
            <Field label="Étiquettes, séparées par une virgule ou une espace">
              <Input
                placeholder="ex : decisionnaire, growth, fintech"
                value={puces.tagsInput}
                onChange={(e) => poser('tagsInput')(e.target.value)}
              />
            </Field>
          </Card>
        </div>

        {/* Colonne droite : l'aperçu. Sur écran large il suit le défilement (`apercu-collant`, voir `index.css`), sous l'en-tête,
            sans dépasser la fenêtre. */}
        <aside
          id={ID_APERCU}
          ref={panneau}
          tabIndex={-1}
          aria-label={TITRE_APERCU}
          className="apercu-collant scroll-mt-20 lg:self-start min-[1025px]:sticky min-[1025px]:top-20 min-[1025px]:max-h-[calc(100dvh-6rem)] min-[1025px]:overflow-y-auto"
        >
          <Card padding="md" variant="glass" className="space-y-4 border border-sky-200/60 dark:border-sky-900/40">
            <div className="flex items-center gap-2">
              <Users2 className="h-4 w-4 text-sky-600 dark:text-sky-400" />
              <h2 className="titre-section text-slate-900 dark:text-white">{TITRE_APERCU}</h2>
              {enCalcul ? <Spinner size="sm" /> : null}
            </div>

            {previewError ? (
              <div className="rounded-lg bg-rose-50 p-3 text-sm text-rose-700 ring-1 ring-rose-200 dark:bg-rose-950/40 dark:text-rose-300 dark:ring-rose-900/40">
                {previewError}
              </div>
            ) : enCalcul ? (
              <div role="status" className="rounded-lg bg-slate-50 p-4 text-center text-sm text-slate-700 dark:bg-slate-800/40 dark:text-slate-300">
                Calcul en cours…
              </div>
            ) : preview ? (
              <div className="grid grid-cols-2 gap-3">
                <PreviewStat label="Entreprises" value={preview.companies} tone="sky" precision="dans le segment" />
                <PreviewStat label="Contacts"    value={preview.contacts}  tone="violet" precision="personnes et adresses générales" />
                <DetailContacts preview={preview} />
                {preview.presse_ecartees === undefined ? (
                  <p className="col-span-2 text-sm text-slate-500 dark:text-slate-400">Estimation d’après le dernier calcul des adresses. Le segment peut compter plus de personnes ; chaque adresse est revérifiée avant l’envoi.</p>
                ) : null}
                {preview.presse_ecartees !== undefined ? (
                  <ul className="col-span-2 space-y-1 text-sm text-slate-600 dark:text-slate-300" aria-label="Adresses de presse écartées">
                    {Object.entries(preview.presse_ecartees).map(([motif, n]) => (
                      <li key={motif}>
                        {MOTIFS_PRESSE_ECARTEE[motif] ?? motif} : {n.toLocaleString('fr-FR')} {n > 1 ? 'adresses écartées' : 'adresse écartée'}
                      </li>
                    ))}
                  </ul>
                ) : null}
              </div>
            ) : (
              <div className="rounded-lg bg-slate-50 p-4 text-center text-sm text-slate-500 dark:bg-slate-800/40 dark:text-slate-400">
                Ajoutez au moins un critère pour voir l’aperçu.
              </div>
            )}

            {apercuDestErreur !== null ? (
              <div className="rounded-lg bg-rose-50 p-3 text-sm text-rose-700 ring-1 ring-rose-200 dark:bg-rose-950/40 dark:text-rose-300 dark:ring-rose-900/40">
                {apercuDestErreur}
              </div>
            ) : apercuDest !== null ? (
              <div className="border-t border-slate-100 pt-3 dark:border-slate-800">
                <div className="mb-2 text-xs font-semibold uppercase tracking-wider text-slate-500 dark:text-slate-400">
                  Destinataires (rien n’est envoyé)
                </div>
                <p className="mb-2 text-sm text-slate-600 dark:text-slate-300">
                  Vérifiés adresse par adresse, selon votre réglage « Destinataires » : ils peuvent différer des nombres ci-dessus.
                </p>
                <ApercuDestinatairesCarte apercu={apercuDest} />
              </div>
            ) : calculable && destAJour === null && !enCalcul ? (
              <p role="status" className="text-sm text-slate-700 dark:text-slate-300">Calcul des destinataires en cours…</p>
            ) : null}

            {/* Recap critères */}
            {conditionsRecap.length > 0 ? (
              <div className="space-y-1.5">
                <div className="text-xs font-semibold uppercase tracking-wider text-slate-500 dark:text-slate-400">
                  Critères ({conditionsRecap.length})
                </div>
                <ul className="space-y-1">
                  {conditionsRecap.map(({ bloc, libelle, valeur }, i) => (
                    <li key={i} className="rounded-md bg-slate-50 px-2 py-1 text-xs text-slate-600 dark:bg-slate-800/60 dark:text-slate-400">
                      {bloc} : <span className="text-slate-900 dark:text-white">{libelle} : {valeur}</span>
                    </li>
                  ))}
                </ul>
              </div>
            ) : null}

            <div className="space-y-2 border-t border-slate-100 pt-3 dark:border-slate-800">
              <Button
                type="submit"
                variant="primary"
                size="md"
                full
                iconLeft={<Sparkles className="h-4 w-4" />}
                loading={createMutation.isPending || enregistrement.isPending}
                disabled={!canCreate}
              >
                {modele ? 'Enregistrer' : 'Créer le segment'}
              </Button>
              <Button
                type="button"
                variant="ghost"
                size="sm"
                full
                iconLeft={<ChevronLeft className="h-3.5 w-3.5" />}
                onClick={partir}
              >
                Annuler
              </Button>
              {!nomme || !aDesCriteres ? (
                <p className="text-sm text-slate-600 dark:text-slate-400">
                  Donnez un nom et au moins un critère.
                </p>
              ) : modele && criteresChanges ? (
                <p className="text-sm text-amber-800">
                  {chaqueNuit
                    ? 'La liste suivra ces critères cette nuit, ou tout de suite avec « Mettre à jour » sur la fiche.'
                    : 'La liste gardée ne change pas : elle suivra ces critères quand vous cliquerez sur « Mettre à jour » sur la fiche.'}
                </p>
              ) : null}
              {estConflitDeVersion(enregistrement.error) ? <FicheModifieeAilleurs onRecharger={() => onRecharger?.()} /> : null}
            </div>
          </Card>
        </aside>
      </form>
      {avecBarre ? (
        <div ref={barre} className="barre-apercu fixed inset-x-0 bottom-0 z-20 border-t border-slate-200 bg-white p-2 lg:left-[18.5rem] dark:border-slate-800 dark:bg-slate-900">
          <button
            type="button"
            aria-controls={ID_APERCU}
            onClick={() => { panneau.current?.scrollIntoView({ block: 'start' }); panneau.current?.focus({ preventScroll: true }); }}
            className="w-full rounded-lg px-3 py-2 text-sm font-semibold text-brand-600 focus-visible:outline focus-visible:outline-2 focus-visible:outline-brand-600 dark:text-white"
          >
            {preview
              ? `${compte(preview.companies, 'entreprise', 'entreprises')} · ${compte(preview.contacts, 'contact', 'contacts')}`
              : enCalcul ? 'Calcul en cours…' : 'Aperçu indisponible'}
            <span className="sr-only"> : revenir à l’aperçu</span>
            <ChevronUp className="ml-2 inline h-4 w-4" aria-hidden="true" />
          </button>
        </div>
      ) : null}
      {modele && nuitAConfirmer ? (
        <ConfirmerSegment
          geste="chaque-nuit"
          segment={modele}
          enCours={false}
          horsLigne={false}
          onFermer={() => { setNuitAConfirmer(false); }}
          onConfirmer={() => { setChaqueNuit(true); setNuitAConfirmer(false); }}
        />
      ) : null}
    </div>
  );
}

// ---------------------------------------------------------------------------
// ChipsMultiSelect — sélecteur chips toggle
// ---------------------------------------------------------------------------
function ChipsMultiSelect({
  options,
  selected,
  onChange,
  placeholder,
  masquerCode = false,
  filtre,
  exempleFiltre = 'ex : comptable, plombier, coiffure',
  correspond,
}: {
  options: ReadonlyArray<{ code: string; label: string }>;
  selected: string[];
  onChange: (next: string[]) => void;
  placeholder?: string;
  /** N'afficher que le libellé (le code d'un métier n'apprend rien au lecteur). */
  masquerCode?: boolean;
  /** Nom accessible d'un champ qui filtre les puces par libellé (longues listes). */
  filtre?: string;
  exempleFiltre?: string;
  /** Une autre façon de chercher que le libellé (les mots usuels d'un métier). */
  correspond?: (code: string, libelle: string, saisie: string) => boolean;
}) {
  const [recherche, setRecherche] = useState('');
  const terme = recherche.trim().toLocaleLowerCase('fr');
  // Une puce CHOISIE reste toujours visible : on ne cache pas ce qui cible.
  const visibles = terme === ''
    ? options
    : options.filter((o) => selected.includes(o.code) || correspond?.(o.code, o.label, terme) || o.label.toLocaleLowerCase('fr').includes(terme) || (!masquerCode && o.code.toLocaleLowerCase('fr').startsWith(terme)));
  function toggle(code: string) {
    if (selected.includes(code)) {
      onChange(selected.filter((c) => c !== code));
    } else {
      onChange([...selected, code]);
    }
  }
  return (
    <div className="space-y-2">
      {selected.length === 0 && placeholder ? (
        <div className="text-sm italic text-slate-500">{placeholder}</div>
      ) : null}
      {filtre !== undefined ? (
        <Input
          aria-label={filtre}
          placeholder={exempleFiltre}
          value={recherche}
          onChange={(e) => setRecherche(e.target.value)}
        />
      ) : null}
      <div className="flex flex-wrap gap-1.5">
        {visibles.map((opt) => {
          const active = selected.includes(opt.code);
          const codeVisible = !masquerCode && !opt.code.startsWith('__');
          return (
            <button
              key={opt.code}
              type="button"
              aria-pressed={active}
              aria-label={codeVisible ? `${opt.code} ${opt.label}` : opt.label}
              onClick={() => toggle(opt.code)}
              className={cn(
                'inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-medium transition',
                active
                  ? 'bg-brand-600 text-white ring-1 ring-brand-600 shadow-sm'
                  : 'bg-slate-100 text-slate-700 ring-1 ring-slate-200 hover:bg-slate-200 dark:bg-slate-800 dark:text-slate-300 dark:ring-slate-700 dark:hover:bg-slate-700',
              )}
            >
              {!codeVisible ? null : <span className="font-mono text-xs">{opt.code}</span>}
              <span>{opt.label}</span>
              {active ? <X className="h-3 w-3" /> : null}
            </button>
          );
        })}
      </div>
    </div>
  );
}

// ---------------------------------------------------------------------------
// PreviewStat
// ---------------------------------------------------------------------------
function PreviewStat({ label, value, tone, precision }: { label: string; value: number; tone: 'sky' | 'violet'; precision: string }) {
  const chip = tone === 'sky'
    ? 'bg-sky-50 text-sky-700 dark:bg-sky-950/40 dark:text-sky-300'
    : 'bg-violet-50 text-violet-700 dark:bg-violet-950/40 dark:text-violet-300';
  return (
    <div className="rounded-xl bg-white p-3 ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-800">
      <span className={cn('inline-flex rounded-full px-2 py-0.5 text-xs font-semibold uppercase tracking-wider', chip)}>
        {label}
      </span>
      <div className="mt-1 text-2xl font-semibold tabular-nums text-slate-900 dark:text-white">
        {value.toLocaleString('fr-FR')}
      </div>
      <div className="text-sm text-slate-600 dark:text-slate-300">{precision}</div>
    </div>
  );
}

/** De quoi sont faits les « contacts », en phrases : chaque entreprise du segment est comptée dans une seule. */
function DetailContacts({ preview }: { preview: PreviewResponse }) {
  const { personnes, entreprises_avec_personne: avec, adresses_generales_seules: generales, sans_adresse_utilisable: sans } = preview;
  if (personnes === undefined || avec === undefined || generales === undefined || sans === undefined || preview.companies === 0) return null;
  return (
    <ul className="col-span-2 space-y-1 text-sm text-slate-700 dark:text-slate-300" aria-label="Détail des contacts">
      <li>{compte(personnes, 'personne nommée', 'personnes nommées')} avec une adresse, dans {compte(avec, 'entreprise', 'entreprises')}</li>
      <li>{compte(generales, 'entreprise', 'entreprises')} avec une adresse générale seulement, aucune adresse de personne</li>
      <li>{compte(sans, 'entreprise', 'entreprises')} sans adresse à qui écrire (aucune, pas encore vérifiée, ou refusée)</li>
    </ul>
  );
}

// ---------------------------------------------------------------------------
// Form utils
// ---------------------------------------------------------------------------
function SectionHeading({ icon, title }: { icon?: React.ReactNode; title: string }) {
  return (
    <div className="flex items-center gap-2">
      {icon ? <span className="text-slate-500">{icon}</span> : null}
      <h2 className="titre-section tracking-tight text-slate-900 dark:text-white">{title}</h2>
    </div>
  );
}

function Field({
  label, required, error, groupe = false, children,
}: {
  label: string;
  /** Plusieurs boutons (puces) : un groupe nommé. Dans un `<label>`, la première puce prendrait le nom de toutes. */
  groupe?: boolean;
  required?: boolean;
  error?: string | undefined;
  children: React.ReactNode;
}) {
  const id = useId();
  const Cadre = groupe ? 'div' : 'label';
  return (
    <Cadre className="block" {...(groupe ? { role: 'group', 'aria-labelledby': id } : {})}>
      <span id={id} className="mb-1 inline-block text-xs font-semibold uppercase tracking-wider text-slate-600 dark:text-slate-400">
        {label} {required ? <span className="text-rose-500">*</span> : null}
      </span>
      {children}
      {error ? (
        <span className="mt-1 inline-flex items-center gap-1 text-sm text-rose-600 dark:text-rose-400">
          <StatusPill tone="danger">{error}</StatusPill>
        </span>
      ) : null}
    </Cadre>
  );
}

/** Lot 2 UX — jamais un code brut à l'écran (voir `messageApiLisible`). */
function extractApiMessage(err: unknown): string | null {
  return messageApiLisible(err);
}
