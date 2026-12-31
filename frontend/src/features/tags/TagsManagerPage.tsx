/**
 * C13 — TagsManagerPage.
 *
 * Manager des tags multi-axes (geo / sector / size / intent / custom).
 * Lecture seule pour kind=auto|llm, création/suppression possible pour kind=manual.
 * Card-based, KPIs en haut, sections groupées par catégorie, modal de création.
 */
import { useMemo, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import { z } from 'zod';
import { Link } from '@tanstack/react-router';
import { Download, Hash, Megaphone, Pencil, Plus, Trash2 } from 'lucide-react';
import { toast } from 'sonner';
import { misAJour } from '@/lib/fraicheur';
import { nomEtiquette } from '@/lib/etiquettes';
import { api, CREATION_PERDUE, GESTE_PERDU, messageApiLisible, messageExport, reponsePerdue } from '@/lib/api';
import { telechargerBlob } from '@/features/listes/listes';
import { useProduitsVisibles } from '@/features/socle/produits/useProduits';
import {
  Button,
  Card,
  Chiffre,
  EmptyState,
  FormField,
  KpiCard,
  Modal,
  PageHeader,
  QueryErrorState,
  SearchInput,
  Skeleton,
  Tabs,
  type TabItem,
  useFermetureRetenue, useAvantDePerdre } from '@/components/ui';
import { useMesPermissions } from '@/lib/permissions';
import { refuserDegrade, relireSiBesoin } from '@/lib/lecture';
import { useAntiRebond } from '@/hooks/useAntiRebond';
import { usePageBornee } from '@/hooks/useEtatListe';
import { Pagination } from '@/features/companies/components/Pagination';

// ---------------------------------------------------------------------------
// Types & constantes
// ---------------------------------------------------------------------------
type TagCategory = 'geo' | 'sector' | 'size' | 'intent' | 'custom' | 'ia';
type TagKind = 'auto' | 'manual' | 'llm';
type Nature = 'toutes' | TagKind;

const PAR_PAGE = 100;

interface ReponseTags {
  data: Tag[];
  meta?: {
    total?: number;
    last_page?: number;
    /** Les vrais nombres de TOUT l'espace, comptés par le serveur. */
    par_nature?: Record<TagKind, number>;
    par_rubrique?: Partial<Record<string, number>>;
    comptes_calcules_le?: string | null;
    gestes_ciblage?: boolean;
  };
}

type Tag = {
  id: number;
  slug: string;
  name: string;
  color: string;
  category: TagCategory;
  kind: TagKind;
  description: string | null;
  /** `null` : pas encore compté par le serveur (ce n'est pas zéro). */
  companies_count: number | null;
  /** Fiches de l'étiquette qu'on peut joindre par e-mail (absent : inconnu). */
  joignables_count?: number;
  created_at?: string;
  updated_at?: string;
};

// Catégories qu'on peut CHOISIR en créant un tag à la main.
const CATEGORIES: ReadonlyArray<{ key: TagCategory; label: string; description: string }> = [
  { key: 'geo', label: 'Géographie', description: 'Région et département (auto)' },
  { key: 'sector', label: 'Secteur et métier', description: 'Secteur et métier, depuis le code métier (auto)' },
  { key: 'size', label: 'Taille', description: 'Effectif (auto)' },
  { key: 'intent', label: 'Provenance et intérêt', description: 'Origine de la fiche et service demandé' },
  { key: 'custom', label: 'Personnalisées', description: 'Étiquettes créées à la main' },
];

// Catégories AFFICHÉES : les précédentes, plus celle des étiquettes proposées
// par l'IA (chantier 2, 2026-09-29) — elles étaient mêlées à « intent ». On ne
// crée pas une étiquette IA à la main : elle n'est pas proposée au formulaire.
//
// La rubrique « custom » n'est PAS « créées à la main » : le système y range aussi des étiquettes automatiques. Qui a créé
// une étiquette se lit dans sa NATURE (`kind`), comptée en haut de page ; l'écran disait les deux à la fois.
const CATEGORIES_AFFICHEES: ReadonlyArray<{ key: TagCategory | 'candidate'; label: string; description: string }> = [
  ...CATEGORIES.map((c) => (c.key === 'custom' ? { ...c, label: 'Autres étiquettes', description: 'Hors zone, secteur, taille et intérêt : les vôtres, et celles posées automatiquement' } : c)),
  { key: 'candidate', label: 'Candidats', description: 'Étiquettes du vivier de candidats' },
  { key: 'ia', label: 'Proposées par l’IA', description: 'Étiquettes suggérées par la classification IA' },
];

type ColorName = 'slate' | 'sky' | 'violet' | 'emerald' | 'amber' | 'rose' | 'indigo';
const COLORS: ReadonlyArray<ColorName> = ['slate', 'sky', 'violet', 'emerald', 'amber', 'rose', 'indigo'];

const NOM_COULEUR: Record<ColorName, string> = {
  slate: 'Blanc', sky: 'Sable', violet: 'Brun', emerald: 'Vert', amber: 'Or', rose: 'Rouge', indigo: 'Pêche',
};

// Tailwind ne peut pas générer des classes dynamiques `bg-${color}-100`, on mappe explicitement.
const COLOR_PILL: Record<ColorName, string> = {
  slate:   'border border-slate-300 bg-white text-slate-700 dark:bg-slate-800 dark:text-slate-300',
  sky:     'bg-sky-100 text-sky-700 dark:bg-sky-950/40 dark:text-sky-300',
  violet:  'bg-violet-100 text-violet-700 dark:bg-violet-950/40 dark:text-violet-300',
  emerald: 'bg-emerald-100 text-emerald-700 dark:bg-emerald-950/40 dark:text-emerald-300',
  amber:   'bg-amber-100 text-amber-700 dark:bg-amber-950/40 dark:text-amber-300',
  rose:    'bg-rose-100 text-rose-700 dark:bg-rose-950/40 dark:text-rose-300',
  indigo:  'bg-indigo-100 text-indigo-700 dark:bg-indigo-950/40 dark:text-indigo-300',
};

function pillClass(color: string): string {
  return (COLORS as readonly string[]).includes(color)
    ? COLOR_PILL[color as ColorName]
    : COLOR_PILL.slate;
}

// ---------------------------------------------------------------------------
// Form schema
// ---------------------------------------------------------------------------
const tagSchema = z.object({
  name: z.string().min(1, 'Nom requis').max(120, '120 caractères max'),
  slug: z
    .string()
    .regex(/^[a-z0-9-]*$/, 'a-z, 0-9, - uniquement')
    .max(64, '64 caractères max')
    .optional()
    .or(z.literal('')),
  category: z.enum(['geo', 'sector', 'size', 'intent', 'custom']),
  color: z.enum(['slate', 'sky', 'violet', 'emerald', 'amber', 'rose', 'indigo']),
  description: z.string().max(500, '500 caractères max').optional().or(z.literal('')),
});

type TagFormValues = z.infer<typeof tagSchema>;

// ---------------------------------------------------------------------------
// Page
// ---------------------------------------------------------------------------
export function TagsManagerPage() {
  const [modalOpen, setModalOpen] = useState(false);
  const [choisieSlug, setChoisieSlug] = useState<string | null>(null);
  // DM1-CIB — le bouton « Campagne vers cette étiquette » n'existe qu'avec Envoi.
  const envoiVisible = useProduitsVisibles().envoi;
  const qc = useQueryClient();

  const [nature, setNature] = useState<Nature>('toutes');
  const [recherche, setRecherche] = useState('');
  const [page, setPage] = useState(1);
  const rechercheDifferee = useAntiRebond(recherche.trim());

  const { data, isLoading, error, refetch } = useQuery({
    queryKey: ['tags', 'gestion', { nature, q: rechercheDifferee, page }],
    // Une PAGE d'étiquettes, et les nombres de tout l'espace dans `meta` : l'écran comptait les lignes reçues, plafonnées
    // à 5 000, et en déduisait « 5000 automatiques, 0 personnalisée ».
    queryFn: async () =>
      refuserDegrade((await api.get<ReponseTags>('/tags', {
        params: { per_page: PAR_PAGE, page, ...(nature === 'toutes' ? {} : { kind: nature }), ...(rechercheDifferee === '' ? {} : { q: rechercheDifferee }) },
      })).data),
    placeholderData: (avant) => avant,
    refetchInterval: (q) => relireSiBesoin(q, q.state.data?.data.some((t) => t.companies_count === null) === true),
  });

  const tags = useMemo<Tag[]>(() => data?.data ?? [], [data]);
  const comptesMisAJour = misAJour(data?.meta?.comptes_calcules_le ?? null);
  // DM1-CIB — l'étiquette choisie, son export et ses liens de campagne ne
  // paraissent que si le serveur les annonce (`meta.gestes_ciblage`). Le vrai
  // serveur ne l'envoie pas : en production, la page reste celle d'avant.
  const gestes = data?.meta?.gestes_ciblage === true;
  // La campagne exige en plus Envoi dans l'offre et le droit d'en créer (`workspaces.manage`).
  const { refuse } = useMesPermissions();
  const campagne = gestes && envoiVisible && !refuse('gererEspace');

  // L'étiquette choisie : celle qu'on a cliquée, sinon la première étiquette
  // créée à la main (le salon de la démo en tête).
  const choisie = useMemo<Tag | null>(() => {
    if (!gestes) return null;
    const manuelles = tags.filter((t) => t.kind === 'manual');
    return manuelles.find((t) => t.slug === choisieSlug) ?? manuelles.find((t) => t.slug === 'salon-artisans-2026') ?? manuelles[0] ?? null;
  }, [tags, choisieSlug, gestes]);

  const exporter = useMutation({
    // La route réelle de l'export des entreprises, filtrée par étiquette.
    mutationFn: async (tag: Tag) => {
      const r = await api.get<Blob>('/companies/export', { params: { 'filter[tag]': tag.slug }, responseType: 'blob' });
      telechargerBlob(`etiquette-${tag.slug}.csv`, r.data);
      return tag.companies_count;
    },
    onSuccess: (n) => toast.success(n === null ? 'Fiches exportées.' : `${n} fiche${n > 1 ? 's' : ''} exportée${n > 1 ? 's' : ''}.`),
    onError: (err: unknown) => toast.error(messageExport(err, 'Export impossible')),
  });

  const parNature = data?.meta?.par_nature;
  const filtree = nature !== 'toutes' || rechercheDifferee !== '';
  const totalEspace = parNature === undefined ? undefined : parNature.auto + parNature.manual + parNature.llm;
  const enAttente = data === undefined && error === null;
  const dernierePage = data?.meta?.last_page ?? 1;
  usePageBornee(page, data?.meta?.last_page, setPage);
  const choisirNature = (n: Nature) => { setNature(n); setPage(1); };
  const onglets: Array<TabItem<Nature>> = [
    { id: 'toutes', label: 'Toutes', ...(totalEspace === undefined ? {} : { count: totalEspace }) },
    { id: 'manual', label: 'Personnalisées', ...(parNature === undefined ? {} : { count: parNature.manual }) },
    { id: 'auto', label: 'Automatiques', ...(parNature === undefined ? {} : { count: parNature.auto }) },
    { id: 'llm', label: 'Proposées par l’IA', ...(parNature === undefined ? {} : { count: parNature.llm }) },
  ];

  const createMutation = useMutation({
    mutationFn: async (payload: TagFormValues) => {
      const body: Record<string, unknown> = {
        name: payload.name,
        category: payload.category,
        color: payload.color,
      };
      if (payload.slug && payload.slug.length > 0) body['slug'] = payload.slug;
      if (payload.description && payload.description.length > 0) body['description'] = payload.description;
      return (await api.post<{ data: Tag }>('/tags', body)).data.data;
    },
    onSuccess: () => {
      void qc.invalidateQueries({ queryKey: ['tags'] });
      toast.success('Étiquette créée');
      setModalOpen(false);
    },
    onError: (err: unknown) => {
      if (reponsePerdue(err)) { toast.error(CREATION_PERDUE); void qc.invalidateQueries({ queryKey: ['tags'] }); return; }
      const status = extractStatus(err);
      if (status === 409) {
        toast.error('Une étiquette porte déjà ce nom');
        return;
      }
      toast.error(extractApiMessage(err) ?? 'Création de l’étiquette impossible');
    },
  });


  const deleteMutation = useMutation({
    mutationFn: async (id: number) => api.delete(`/tags/${id}`),
    onSuccess: () => {
      void qc.invalidateQueries({ queryKey: ['tags'] });
      toast.success('Étiquette supprimée');
    },
    onError: (err: unknown) => {
      if (reponsePerdue(err)) { toast.error(`${GESTE_PERDU} Regardez la liste avant de recommencer.`); void qc.invalidateQueries({ queryKey: ['tags'] }); return; }
      const status = extractStatus(err);
      if (status === 403) {
        toast.error('Impossible : les étiquettes automatiques ou proposées par l’IA sont protégées');
        return;
      }
      toast.error(extractApiMessage(err) ?? 'Suppression impossible');
    },
  });

  const [aRenommer, setARenommer] = useState<Tag | null>(null);
  const [aSupprimer, setASupprimer] = useState<Tag | null>(null);
  const suppression = useFermetureRetenue(deleteMutation.isPending, () => setASupprimer(null), deleteMutation.isPaused);

  const form = useForm<TagFormValues>({
    resolver: zodResolver(tagSchema),
    defaultValues: { name: '', slug: '', category: 'custom', color: 'slate', description: '' },
  });

  const aPerdre = useAvantDePerdre(modalOpen && form.formState.isDirty);
  const creation = useFermetureRetenue(createMutation.isPending, aPerdre.garder(() => setModalOpen(false)), createMutation.isPaused);

  const onSubmit = (values: TagFormValues) => {
    createMutation.mutate(values);
  };

  const openCreateModal = () => {
    form.reset({ name: '', slug: '', category: 'custom', color: 'slate', description: '' });
    setModalOpen(true);
  };

  return (
    <div>
      <PageHeader
        title="Étiquettes"
        subtitle="Pour classer les entreprises : zone, secteur, taille, intérêt, et les vôtres."
        actions={
          <Button droit="modifier" variant={campagne ? 'secondary' : 'primary'} size="md" iconLeft={<Plus className="h-4 w-4" />} onClick={openCreateModal}>
            Nouvelle étiquette
          </Button>
        }
        {...(comptesMisAJour ? { badge: <span className="text-xs text-slate-500">Nombre de fiches {comptesMisAJour}</span> } : {})}
      />

      {/* KPIs */}
      <div className="mb-6 grid grid-cols-2 gap-3 md:grid-cols-4">
        <KpiCard tone="sky"     label="Total" value={<Chiffre valeur={totalEspace} enAttente={enAttente} />} sublabel="toutes les étiquettes" />
        <KpiCard tone="emerald" label="Automatiques" value={<Chiffre valeur={parNature?.auto} enAttente={enAttente} />} sublabel="géographie, secteur, taille" />
        <KpiCard tone="violet"  label="Personnalisées" value={<Chiffre valeur={parNature?.manual} enAttente={enAttente} />} sublabel="créées à la main" />
        <KpiCard tone="amber"   label="Proposées par l’IA" value={<Chiffre valeur={parNature?.llm} enAttente={enAttente} />} sublabel="suggérées automatiquement" />
      </div>

      {/* DM1-CIB — l'étiquette choisie : ses fiches, ses joignables, la campagne. */}
      {choisie !== null ? (
        <Card padding="md" className="mb-6 border-brand-200 bg-brand-50" aria-label="Étiquette choisie">
          <div className="mb-2 flex flex-wrap items-center gap-2">
            <Hash className="h-4 w-4 text-brand-700" aria-hidden="true" />
            <h2 className="text-lg font-bold text-slate-900">{choisie.slug}</h2>
            <span className="rounded-full bg-brand-100 px-2 py-0.5 text-xs font-medium text-brand-700">Choisie</span>
          </div>
          <p className="mb-3 text-sm text-slate-700">
            <strong><Chiffre valeur={choisie.companies_count} enAttente /> fiche{(choisie.companies_count ?? 0) > 1 ? 's' : ''}</strong>
            {choisie.joignables_count !== undefined ? <> · {choisie.joignables_count} joignable{choisie.joignables_count > 1 ? 's' : ''}</> : null}
          </p>
          {choisie.joignables_count !== undefined && choisie.companies_count !== null && choisie.companies_count > 0 ? (
            <div
              role="meter"
              aria-valuemin={0}
              aria-valuemax={choisie.companies_count}
              aria-valuenow={choisie.joignables_count}
              aria-label={`Joignables : ${choisie.joignables_count} sur ${choisie.companies_count}`}
              className="mb-4"
            >
              <div className="mb-1 flex justify-between text-xs text-slate-600">
                <span>Joignables</span>
                <span>{choisie.joignables_count} sur {choisie.companies_count}</span>
              </div>
              <div className="h-2 overflow-hidden rounded-full bg-slate-200">
                <div className="h-full rounded-full bg-emerald-600" style={{ width: `${Math.round((choisie.joignables_count / choisie.companies_count) * 100)}%` }} />
              </div>
            </div>
          ) : null}
          <div className="flex flex-wrap gap-2">
            {campagne ? (
              <Link
                to="/envoi/campagnes/nouvelle"
                search={{ etiquette: choisie.slug } as never}
                className="inline-flex h-11 items-center justify-center gap-2 rounded-lg bg-produit px-4 text-sm font-medium text-white shadow-produit transition hover:bg-produit-fonce focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-produit focus-visible:ring-offset-1 sm:h-9"
              >
                <Megaphone className="h-4 w-4" aria-hidden="true" />
                Campagne vers cette étiquette
              </Link>
            ) : null}
            <Button droit="exporter" variant="secondary" size="md" className="h-11 sm:h-9" iconLeft={<Download className="h-4 w-4" />} loading={exporter.isPending} onClick={() => exporter.mutate(choisie)}>
              Exporter (CSV)
            </Button>
          </div>
        </Card>
      ) : null}

      <div className="mb-4 flex flex-wrap items-center gap-3">
        <Tabs items={onglets} value={nature} onChange={choisirNature} variant="pills" />
        <SearchInput label="Rechercher une étiquette par son nom" value={recherche} onChange={(v) => { setRecherche(v); setPage(1); }} placeholder="Rechercher une étiquette…" className="w-full sm:ml-auto sm:w-72" />
      </div>

      {/* Body — P0-3 : une panne n'est jamais « Aucun tag ». */}
      {error !== null && data === undefined ? (
        <QueryErrorState error={error} contexte="les étiquettes" onRetry={() => void refetch()} />
      ) : isLoading ? (
        <div className="space-y-4">
          {Array.from({ length: 3 }).map((_, i) => (
            <Skeleton key={i} className="h-32 w-full" />
          ))}
        </div>
      ) : tags.length === 0 && filtree ? (
        <EmptyState
          icon={<Hash className="h-8 w-8" />}
          title="Aucune étiquette ne correspond"
          description="Changez la recherche ou l’onglet."
          action={<Button variant="secondary" size="sm" onClick={() => { setRecherche(''); choisirNature('toutes'); }}>Tout afficher</Button>}
        />
      ) : tags.length === 0 ? (
        <EmptyState
          icon={<Hash className="h-8 w-8" />}
          title="Aucune étiquette"
          description="Aucune étiquette pour l’instant."
          action={
            <Button droit="modifier" variant="primary" size="md" iconLeft={<Plus className="h-4 w-4" />} onClick={openCreateModal}>
              Créer une étiquette
            </Button>
          }
        />
      ) : (
        <div className="space-y-6">
          {CATEGORIES_AFFICHEES.map((cat) => {
            const items = tags.filter((t) => t.category === cat.key);
            if (items.length === 0) return null;
            return (
              <Card key={cat.key} padding="md">
                <div className="mb-3 flex items-center justify-between">
                  <div>
                    <h3 className="font-medium text-slate-900 dark:text-slate-100">{cat.label}</h3>
                    <p className="text-sm text-slate-500 dark:text-slate-400">{cat.description}</p>
                  </div>
                  <span className="text-xs text-slate-500 dark:text-slate-400">{nombreDeLaRubrique(items.length, filtree ? undefined : data?.meta?.par_rubrique?.[cat.key])}</span>
                </div>
                <div className="flex flex-wrap gap-2">
                  {items.map((t) => (
                    <TagPill
                      key={t.id}
                      tag={t}
                      onRename={() => setARenommer(t)}
                      onDelete={() => setASupprimer(t)}
                      deleting={deleteMutation.isPending}
                      choisie={choisie?.slug === t.slug}
                      onChoose={() => setChoisieSlug(t.slug)}
                      avecChoix={gestes}
                      avecCampagne={campagne}
                    />
                  ))}
                </div>
              </Card>
            );
          })}
          <Pagination page={page} lastPage={dernierePage} total={data?.meta?.total} onChange={setPage} />
        </div>
      )}

      <Modal
        open={aSupprimer !== null}
        onClose={suppression.fermer}
        title={`Supprimer l’étiquette ${aSupprimer?.name ?? ''} ?`}
        description={aSupprimer ? phraseSuppression(aSupprimer.companies_count) : undefined}
        footer={
          <>
            <Button variant="secondary" onClick={suppression.fermer}>Annuler</Button>
            <Button variant="destructive" loading={deleteMutation.isPending} onClick={() => { if (aSupprimer) deleteMutation.mutate(aSupprimer.id, { onSettled: () => setASupprimer(null) }); }}>
              Supprimer
            </Button>
          </>
        }
      >
        {suppression.avis}
      </Modal>

      {aRenommer ? <RenommerEtiquette tag={aRenommer} onFermer={() => setARenommer(null)} /> : null}

      {/* Modal création */}
      <Modal open={modalOpen} onClose={creation.fermer} title="Nouvelle étiquette" size="md">
        <form onSubmit={form.handleSubmit(onSubmit)}>
          <fieldset disabled={createMutation.isPending} className="min-w-0 space-y-1">
          <FormField
            label="Nom"
            placeholder="Ex : VIP Client"
            autoFocus
            required
            error={form.formState.errors.name?.message}
            {...form.register('name')}
          />

          {/* Lot 2 UX — le champ « Slug » n'est plus proposé : l'adresse courte
              se calcule depuis le nom côté serveur quand elle est vide. */}

          <div className="mb-3">
            <label htmlFor="tag-category" className="mb-1 block text-sm font-medium text-slate-700 dark:text-slate-200">
              Catégorie
            </label>
            <select
              id="tag-category"
              {...form.register('category')}
              className="w-full rounded-md border border-slate-300 bg-white px-3 py-2 text-base md:text-sm text-slate-900 focus:outline-none focus:ring-2 focus:ring-slate-300 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100"
            >
              {CATEGORIES.map((c) => (
                <option key={c.key} value={c.key}>{c.label}</option>
              ))}
            </select>
          </div>

          <div className="mb-3">
            <label className="mb-1 block text-sm font-medium text-slate-700 dark:text-slate-200">Couleur</label>
            <div className="flex flex-wrap gap-2">
              {COLORS.map((c) => {
                const checked = form.watch('color') === c;
                return (
                  <label key={c} className="cursor-pointer">
                    <input
                      type="radio"
                      value={c}
                      {...form.register('color')}
                      className="sr-only"
                    />
                    <span
                      className={`inline-flex items-center rounded-full px-3 py-1 text-xs ring-1 ring-offset-1 dark:ring-offset-slate-900 ${
                        checked ? 'ring-slate-900 dark:ring-white' : 'ring-transparent'
                      } ${COLOR_PILL[c]}`}
                    >
                      {NOM_COULEUR[c]}
                    </span>
                  </label>
                );
              })}
            </div>
          </div>

          <div className="mb-3">
            <label htmlFor="tag-description" className="mb-1 block text-sm font-medium text-slate-700 dark:text-slate-200">
              Description (optionnel)
            </label>
            <textarea
              id="tag-description"
              {...form.register('description')}
              className="min-h-[60px] w-full rounded-md border border-slate-300 bg-white px-3 py-2 text-base md:text-sm text-slate-900 focus:outline-none focus:ring-2 focus:ring-slate-300 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100"
              placeholder="Notes internes…"
            />
            {form.formState.errors.description?.message ? (
              <p role="alert" className="mt-1 text-sm text-rose-600">
                {form.formState.errors.description.message}
              </p>
            ) : null}
          </div>

          </fieldset>
          {creation.avis}
          <div className="flex justify-end gap-2 pt-2">
            <Button type="button" variant="ghost" onClick={creation.fermer}>
              Annuler
            </Button>
            <Button type="submit" variant="primary" disabled={createMutation.isPending} loading={createMutation.isPending}>
              {createMutation.isPending ? 'Création…' : 'Créer'}
            </Button>
          </div>
        </form>
      </Modal>
    </div>
  );
}

/** Le nom seul change : l'adresse courte de l'étiquette, sur laquelle s'appuient segments et campagnes, reste la même. */
function RenommerEtiquette({ tag, onFermer }: { tag: Tag; onFermer: () => void }) {
  const qc = useQueryClient();
  const [nom, setNom] = useState(tag.name);
  const propre = nom.trim();
  const change = propre !== tag.name;
  const renommer = useMutation({
    // `updated_at` : la version lue. Modifiée depuis par quelqu'un d'autre, le serveur refuse.
    mutationFn: async () => api.put(`/tags/${tag.id}`, { name: propre, updated_at: tag.updated_at }),
    onSuccess: () => { toast.success('Étiquette renommée'); void qc.invalidateQueries({ queryKey: ['tags'] }); onFermer(); },
  });
  const aPerdre = useAvantDePerdre(change);
  const retenue = useFermetureRetenue(renommer.isPending, aPerdre.garder(onFermer), renommer.isPaused);
  return (
    <Modal open onClose={retenue.fermer} title="Renommer l’étiquette" size="sm">
      <form onSubmit={(e) => { e.preventDefault(); if (change && propre !== '' && !renommer.isPending) renommer.mutate(); }}>
        <FormField label="Nom" value={nom} maxLength={120} autoFocus disabled={renommer.isPending} onChange={(e) => setNom(e.target.value)} />
        <p className="text-sm text-slate-600">Les fiches, segments et campagnes qui l’utilisent ne changent pas.</p>
        {renommer.isError ? <p role="alert" className="mt-2 text-sm text-rose-700">{reponsePerdue(renommer.error) ? `${GESTE_PERDU} Regardez la liste avant de recommencer.` : extractApiMessage(renommer.error) ?? 'L’étiquette n’a pas pu être renommée.'}</p> : null}
        {retenue.avis}
        <div className="mt-4 flex justify-end gap-2">
          <Button type="button" variant="secondary" onClick={retenue.fermer}>Annuler</Button>
          <Button type="submit" loading={renommer.isPending} disabled={!change || propre === ''}>Renommer</Button>
        </div>
      </form>
    </Modal>
  );
}

/** « 40 étiquettes », ou « 40 affichées sur 3 412 » quand la rubrique continue sur d'autres pages. */
function nombreDeLaRubrique(affichees: number, total: number | undefined): string {
  if (total !== undefined && total > affichees) return `${affichees} affichée${affichees > 1 ? 's' : ''} sur ${total.toLocaleString('fr-FR')}`;
  return `${affichees} étiquette${affichees > 1 ? 's' : ''}`;
}

// ---------------------------------------------------------------------------
// TagPill
// ---------------------------------------------------------------------------
function TagPill({
  tag,
  onRename,
  onDelete,
  deleting,
  choisie,
  onChoose,
  avecChoix,
  avecCampagne,
}: {
  tag: Tag;
  onRename: () => void;
  onDelete: () => void;
  deleting: boolean;
  choisie: boolean;
  onChoose: () => void;
  /** Le nom devient un bouton « choisir » seulement si le serveur annonce les gestes du ciblage. */
  avecChoix: boolean;
  avecCampagne: boolean;
}) {
  const canEdit = tag.kind === 'manual';
  // Le vivier de candidats n'est pas dans l'écran Entreprises : le lien y mènerait à une liste vide.
  const dansEntreprises = (tag.category as string) !== 'candidate';
  const affiche = nomEtiquette(tag.slug, tag.name);
  const versFiches = { to: '/companies', search: { tag: tag.slug } as never } as const;
  const { refuse } = useMesPermissions();
  return (
    <span className={`inline-flex items-center gap-2 rounded-full px-3 py-1 text-xs ${pillClass(tag.color)}`}>
      {canEdit && avecChoix ? (
        <button type="button" onClick={onChoose} aria-pressed={choisie} className="font-medium underline-offset-2 hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-slate-400 max-sm:min-h-11">
          {affiche}
        </button>
      ) : dansEntreprises ? (
        <Link {...versFiches} className="font-medium underline-offset-2 hover:underline">{affiche}</Link>
      ) : (
        <span className="font-medium">{affiche}</span>
      )}
      {canEdit && avecChoix && dansEntreprises ? (
        <Link {...versFiches} aria-label={`Voir les fiches ${affiche}`} className="tabular-nums underline-offset-2 hover:underline"><Chiffre valeur={tag.companies_count} enAttente className="w-5" /></Link>
      ) : (
        <span className="tabular-nums"><Chiffre valeur={tag.companies_count} enAttente className="w-5" /></span>
      )}
      {canEdit && avecCampagne ? (
        <Link
          to="/envoi/campagnes/nouvelle"
          search={{ etiquette: tag.slug } as never}
          aria-label={`Campagne vers ${tag.slug}`}
          title="Campagne vers cette étiquette"
          className="-my-1 inline-flex items-center justify-center rounded-full opacity-60 transition hover:opacity-100 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-slate-400 max-sm:h-11 max-sm:w-11"
        >
          <Megaphone className="h-4 w-4" aria-hidden="true" />
        </Link>
      ) : null}
      {canEdit && !refuse('modifier') ? (
        <button type="button" onClick={onRename} className="inline-flex min-h-6 min-w-6 items-center justify-center max-sm:min-h-11 max-sm:min-w-11 opacity-60 transition hover:opacity-100" aria-label={`Renommer l’étiquette ${affiche}`}>
          <Pencil className="h-3 w-3" />
        </button>
      ) : null}
      {canEdit && !refuse('supprimer') ? (
        <button
          type="button"
          onClick={onDelete}
          disabled={deleting}
          className="inline-flex min-h-6 min-w-6 items-center justify-center max-sm:min-h-11 max-sm:min-w-11 opacity-50 transition hover:opacity-100 disabled:cursor-not-allowed disabled:opacity-30"
          aria-label={`Supprimer l’étiquette ${affiche}`}
        >
          <Trash2 className="h-3 w-3" />
        </button>
      ) : null}
    </span>
  );
}

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------
/** `null` : le serveur n'a pas encore compté, on ne dit aucun nombre. */
function phraseSuppression(fiches: number | null): string {
  if (fiches === null) return 'Elle sera retirée des fiches qui la portent. La suppression est définitive.';
  if (fiches === 0) return 'Aucune fiche ne la porte. La suppression est définitive.';
  return `${fiches.toLocaleString('fr-FR')} ${fiches > 1 ? 'fiches la portent' : 'fiche la porte'}. La suppression est définitive.`;
}

/** Lot 2 UX — jamais un code brut à l'écran (voir `messageApiLisible`). */
function extractApiMessage(err: unknown): string | null {
  return messageApiLisible(err);
}

function extractStatus(err: unknown): number | null {
  if (typeof err === 'object' && err !== null) {
    const e = err as { response?: { status?: number } };
    return e.response?.status ?? null;
  }
  return null;
}
