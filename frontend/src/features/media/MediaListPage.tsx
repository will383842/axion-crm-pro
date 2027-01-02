import { Newspaper } from 'lucide-react';
import { useId, useMemo, useState } from "react";
import { useQuery } from "@tanstack/react-query";
import { Link } from "@tanstack/react-router";
import { Button, Card, Champ, Chiffre, EmptyState, KpiCard, PageHeader, QueryErrorState, SearchInput, cn } from "@/components/ui";
import { api, messageExport } from "@/lib/api";
import { REGIONS } from "@/lib/referentiels.generated";
import { useAntiRebond } from "@/hooks/useAntiRebond";
import { TELEPHONE_COMPACT, useMedia } from "@/hooks/useMedia";
import { useEtatListe, usePageBornee } from "@/hooks/useEtatListe";
import { toast } from "sonner";
import { misAJour } from "@/lib/fraicheur";
import { refuserDegrade } from "@/lib/lecture";
import {
  ACTIF_OPTIONS, COORDONNEE_OPTIONS, DOMAINE_OPTIONS, LISTES_PRETES, NOTE_OPTIONS, NOUVEAU_OPTIONS, RADIO_OPTIONS, TRI_OPTIONS, VIDEO_OPTIONS, OPTION_SANS_VIDEO,
  TableauPodcasts, type LiensPublies, type RelevePodcast,
} from "./Podcasts";

export interface MediaItem {
  id: number;
  name: string;
  media_type: string | null;
  media_family: string | null;
  periodicity: string | null;
  editorial_theme: string | null;
  diffusion_zone: string | null;
  department_code: string | null;
  region_code: string | null;
  city: string | null;
  publisher: string | null;
  website: string | null;
  email: string | null;
  email_confidence: string | null;
  phone: string | null;
  cppap_number: string | null;
  arcom_id: string | null;
  enrich_status: string | null;
  /** Lot 3 — l'URL VÉRIFIÉE (`crm:presse:verifier-sites`), sinon null. */
  site_verifie?: string | null;
  /** Lot 3 — statut du contrôle du site (`verifie`, `a-confirmer`, `non-conforme`…). */
  site_statut?: string | null;
  /** Le relevé d’un podcast (dates, nombre, note), absent des autres médias. */
  podcast?: RelevePodcast | null;
  /** La chaîne et le profil publiés d’un podcast, si le compte peut les voir. */
  liens_publies?: LiensPublies;
}

/** Réponse de `GET /media/stats` : indicateurs sur TOUTE la sélection filtrée. */
interface MediaStats {
  total: number;
  avec_site_fiable: number;
  avec_email: number;
  top_type: { media_type: string; n: number } | null;
  computed_at?: string | null;
}

interface MediaResponse {
  degraded?: boolean;
  data: MediaItem[];
  meta: { total: number; last_page: number; current_page?: number; per_page?: number; liens_masques?: boolean };
}

export const MEDIA_TYPE_OPTIONS = [
  { value: "", label: "Tous types" },
  { value: "presse_quotidien", label: "Presse quotidienne" },
  { value: "presse_hebdo", label: "Presse hebdomadaire" },
  { value: "presse_mensuel", label: "Presse mensuelle" },
  { value: "presse_journal", label: "Journal" },
  { value: "presse_revue", label: "Revue / périodique" },
  { value: "presse_autre", label: "Autre presse" },
  { value: "radio", label: "Radio" },
  { value: "tv", label: "Télévision" },
  { value: "tv_emission", label: "Émission de télévision" },
  { value: "agence_presse", label: "Agence de presse" },
  { value: "portail_web", label: "Portail / site d’information" },
  { value: "blog", label: "Blog" },
  { value: "podcast", label: "Podcast" },
  { value: "production_audiovisuelle", label: "Production audiovisuelle" },
];

const PERIODICITY_OPTIONS = [
  { value: "", label: "Toute périodicité" },
  { value: "quotidien", label: "Quotidien" },
  { value: "hebdomadaire", label: "Hebdomadaire" },
  { value: "mensuel", label: "Mensuel" },
  { value: "bimensuel", label: "Bimensuel" },
  { value: "bimestriel", label: "Bimestriel" },
  { value: "trimestriel", label: "Trimestriel" },
  { value: "semestriel", label: "Semestriel" },
  { value: "annuel", label: "Annuel" },
  { value: "autre", label: "Autre" },
];

const REGION_OPTIONS = [{ value: "", label: "Toutes les régions" }, ...REGIONS.map((r) => ({ value: r.code, label: r.libelle }))];

// Lot 3 — « site fiable » = site VÉRIFIÉ, pas une colonne remplie : beaucoup
// de sites avaient été DEVINÉS depuis le nom (« agence.com », « paris.fr »).
const SITE_OPTIONS = [
  { value: "", label: "Site : tous" },
  { value: "true", label: "Avec site vérifié" },
  { value: "false", label: "Sans site vérifié" },
];

// Lot 3 — par DÉFAUT, les médias seulement : les ≈ 25 000 sociétés de
// production audiovisuelle (`production_audiovisuelle`) étaient mêlées aux
// médias et s'affichaient en premier. Elles restent accessibles ici.
export const FAMILLE_PAR_DEFAUT = "editorial";
const FAMILY_OPTIONS = [
  { value: "editorial", label: "Médias" },
  { value: "audiovisual_production", label: "Sociétés de production" },
  { value: "tous", label: "Médias et sociétés de production" },
];

/** Types rangés hors de la famille « Médias » : les choisir en gardant cette famille ne rendrait jamais rien. */
const TYPES_HORS_FAMILLE_MEDIAS = ["tv_emission", "production_audiovisuelle"];

const EMAIL_OPTIONS = [
  { value: "", label: "Email : tous" },
  { value: "true", label: "Avec email" },
  { value: "false", label: "Sans email" },
];

const CONFIDENCE_OPTIONS = [
  { value: "", label: "Confiance : toutes" },
  { value: "A", label: "A · email = domaine du site" },
  { value: "B", label: "B · domaine pro" },
  { value: "C", label: "C · boîte grand public" },
];

type Filter = {
  search: string;
  media_type: string;
  media_family: string;
  periodicity: string;
  department_code: string;
  region_code: string;
  has_website: string;
  has_email: string;
  email_confidence: string;
  theme: string;
  note_min: string;
  actif: string;
  coordonnee: string;
  nouveau: string;
  video: string;
  activite: string;
  radio: string;
  youtube: string;
  linkedin: string;
  tri: string;
};

const EMPTY_FILTER: Filter = {
  search: "",
  media_type: "",
  media_family: FAMILLE_PAR_DEFAUT,
  periodicity: "",
  department_code: "",
  region_code: "",
  has_website: "",
  has_email: "",
  email_confidence: "",
  theme: "",
  note_min: "",
  actif: "",
  coordonnee: "",
  nouveau: "",
  video: "",
  activite: "",
  radio: "",
  youtube: "",
  linkedin: "",
  tri: "",
};

const valeurs = (options: ReadonlyArray<{ value: string }>) => options.map((o) => o.value);
const FILTRES_PERMIS = {
  media_type: valeurs(MEDIA_TYPE_OPTIONS), media_family: valeurs(FAMILY_OPTIONS), periodicity: valeurs(PERIODICITY_OPTIONS), region_code: valeurs(REGION_OPTIONS),
  has_website: valeurs(SITE_OPTIONS), has_email: valeurs(EMAIL_OPTIONS), email_confidence: valeurs(CONFIDENCE_OPTIONS),
  note_min: valeurs(NOTE_OPTIONS), actif: valeurs(ACTIF_OPTIONS), coordonnee: valeurs(COORDONNEE_OPTIONS), tri: valeurs(TRI_OPTIONS),
  nouveau: valeurs(NOUVEAU_OPTIONS), video: valeurs([...VIDEO_OPTIONS, OPTION_SANS_VIDEO]), youtube: ["", "true"], linkedin: ["", "true"], activite: valeurs(DOMAINE_OPTIONS), radio: valeurs(RADIO_OPTIONS),
};

/** Sans tri choisi, les nouveaux se lisent du premier épisode le plus récent au plus ancien. */
const triEffectif = (f: Filter): string => f.tri || (f.nouveau === "oui" ? "-anciennete" : "");

function typeLabel(v: string | null): string {
  return MEDIA_TYPE_OPTIONS.find((o) => o.value === v)?.label ?? v ?? "—";
}

const CONFIDENCE_STYLE: Record<string, string> = {
  A: "bg-emerald-100 text-emerald-700 dark:bg-emerald-900/40 dark:text-emerald-300",
  B: "bg-sky-100 text-sky-700 dark:bg-sky-900/40 dark:text-sky-300",
  C: "bg-amber-100 text-amber-700 dark:bg-amber-900/40 dark:text-amber-300",
};

export function MediaListPage() {
  const { etat, page, filtrer: setFilterAndReset, allerPage } = useEtatListe<Filter>(EMPTY_FILTER, { permis: FILTRES_PERMIS, sous: "/media" });
  const filter = useMemo<Filter>(() => ({ ...EMPTY_FILTER, ...Object.fromEntries(Object.entries(etat).filter(([cle]) => cle !== "page")) }), [etat]);
  const [exporting, setExporting] = useState(false);
  const idDepartement = useId();
  const idTheme = useId();
  const vuePodcasts = filter.media_type === "podcast";

  // G42-010 — les DEUX champs de saisie libre de cet ecran (« Rechercher un
  // media » et le code departement) sont differes de 300 ms avant d'atteindre
  // la requete. Les listes deroulantes ne le sont PAS : un choix dans un menu
  // est un geste unique, le retarder se verrait.
  //
  // Mesure du 2026-08-20 sur `/companies`, meme cablage (voir
  // `tests/perf/recherche-anti-rebond.test.tsx`) : 11 caracteres tapes
  // lancaient 11 requetes serveur. Apres : 1.
  const rechercheDifferee = useAntiRebond(filter.search);
  const themeDiffere = useAntiRebond(filter.theme);
  const departementDiffere = useAntiRebond(filter.department_code);
  const filtreInterroge = useMemo<Filter>(
    () => ({ ...filter, search: rechercheDifferee, department_code: departementDiffere, theme: themeDiffere }),
    [filter, rechercheDifferee, departementDiffere, themeDiffere],
  );

  // ⚠️ `source` explicite : la LISTE interroge avec le filtre differe, l'EXPORT
  // avec le filtre immediat. L'export est declenche par un clic delibere, et
  // ce qu'il doit reproduire est ce que l'operateur LIT dans ses champs.
  // Fenetre de divergence : 300 ms au plus.
  function filterParams(source: Filter): Record<string, string> {
    return {
      ...(source.search ? { "filter[name]": source.search } : {}),
      ...(source.media_type ? { "filter[media_type]": source.media_type } : {}),
      ...(source.media_family && source.media_family !== "tous" ? { "filter[media_family]": source.media_family } : {}),
      ...(source.periodicity ? { "filter[periodicity]": source.periodicity } : {}),
      ...(source.department_code ? { "filter[department_code]": source.department_code } : {}),
      // En vue Podcasts, la région vaut aussi par le nom relevé sur le podcast.
      ...(source.region_code ? { [source.media_type === "podcast" ? "filter[region]" : "filter[region_code]"]: source.region_code } : {}),
      ...(source.has_website ? { "filter[site_fiable]": source.has_website } : {}),
      ...(source.has_email ? { "filter[has_email]": source.has_email } : {}),
      ...(source.email_confidence ? { "filter[email_confidence]": source.email_confidence } : {}),
      // Les filtres de la vue Podcasts ne valent que dans cette vue.
      ...(source.media_type === "podcast" && source.theme ? { "filter[theme]": source.theme } : {}),
      ...(source.media_type === "podcast" && source.note_min ? { "filter[note_min]": source.note_min } : {}),
      ...(source.media_type === "podcast" && source.actif ? { "filter[actif]": source.actif } : {}),
      ...(source.media_type === "podcast" && source.coordonnee ? { "filter[coordonnee]": source.coordonnee } : {}),
      ...(source.media_type === "podcast" && source.nouveau ? { "filter[nouveau]": source.nouveau } : {}),
      ...(source.media_type === "podcast" && source.video ? { "filter[video]": source.video } : {}),
      ...(source.media_type === "podcast" && source.activite ? { "filter[activite]": source.activite } : {}),
      ...(source.media_type === "podcast" && source.radio ? { "filter[radio]": source.radio } : {}),
      ...(source.media_type === "podcast" && source.youtube ? { "filter[youtube]": source.youtube } : {}),
      ...(source.media_type === "podcast" && source.linkedin ? { "filter[linkedin]": source.linkedin } : {}),
    };
  }

  async function exportCsv() {
    setExporting(true);
    try {
      const params = new URLSearchParams(filterParams(filter));
      const r = await api.get<Blob>(`/media/export?${params.toString()}`, { responseType: "blob" });
      const url = URL.createObjectURL(r.data);
      const a = document.createElement("a");
      a.href = url;
      a.download = `medias-${new Date().toISOString().slice(0, 10)}.csv`;
      document.body.appendChild(a);
      a.click();
      a.remove();
      URL.revokeObjectURL(url);
      toast.success("Export CSV téléchargé");
    } catch (e) {
      toast.error(messageExport(e, "Erreur lors de l'export"));
    } finally {
      setExporting(false);
    }
  }

  const { data, isLoading, isPlaceholderData, error, refetch } = useQuery<MediaResponse>({
    queryKey: ["media", page, filtreInterroge],
    queryFn: async () => {
      const params = new URLSearchParams({
        page: String(page), per_page: "100", ...filterParams(filtreInterroge),
        ...(filtreInterroge.media_type === "podcast" && triEffectif(filtreInterroge) ? { sort: triEffectif(filtreInterroge) } : {}),
      });
      const r = await api.get<MediaResponse>(`/media?${params.toString()}`);
      return refuserDegrade(r.data);
    },
    placeholderData: (prev) => prev,
  });

  const rows = useMemo(() => data?.data ?? [], [data]);
  const total = data?.meta.total ?? null;
  const totalAttendu = data === undefined && error === null;
  const lastPage = data?.meta.last_page ?? 1;
  // Compte sans droit sur les coordonnées : aucun lien, donc rien à cocher.
  const liensMasques = data?.meta.liens_masques === true;
  const telephone = useMedia(TELEPHONE_COMPACT, false);
  usePageBornee(page, isPlaceholderData ? undefined : data?.meta.last_page, allerPage);

  // Lot 3 — indicateurs sur TOUTE la sélection (serveur), plus sur la page.
  const statsQuery = useQuery<MediaStats>({
    queryKey: ["media-stats", filtreInterroge],
    queryFn: async () => {
      const params = new URLSearchParams(filterParams(filtreInterroge));
      return (await api.get<MediaStats>(`/media/stats?${params.toString()}`)).data;
    },
    staleTime: 5 * 60 * 1000,
  });
  const stats = statsQuery.data;
  // V1-11 — « calcul en cours » ne doit pas masquer un échec de /media/stats.
  const echecStats = statsQuery.error !== null && stats === undefined;
  const kpis = useMemo(() => {
    if (stats === undefined || stats.total === 0) {
      return { sitePct: null, emailPct: null, topType: "—", topTypeN: 0 };
    }
    return {
      sitePct: Math.round((stats.avec_site_fiable / stats.total) * 100),
      emailPct: Math.round((stats.avec_email / stats.total) * 100),
      topType: stats.top_type ? typeLabel(stats.top_type.media_type) : "—",
      topTypeN: stats.top_type?.n ?? 0,
    };
  }, [stats]);

  const hasActiveFilter =
    filter.search ||
    filter.media_type ||
    filter.media_family !== FAMILLE_PAR_DEFAUT ||
    filter.periodicity ||
    filter.department_code ||
    filter.region_code ||
    filter.has_website ||
    filter.has_email ||
    filter.email_confidence ||
    (vuePodcasts && (filter.theme || filter.note_min || filter.actif || filter.coordonnee || filter.tri
      || filter.nouveau || filter.video || filter.activite || filter.radio || filter.youtube || filter.linkedin));

  return (
    <div>
      <PageHeader
        title="Médias"
        subtitle={
          <>
            Base médias & presse ·{" "}
            <span className="font-semibold text-slate-700 tabular-nums dark:text-slate-200">
              <Chiffre valeur={total} enAttente={totalAttendu} />
            </span>{" "}
            médias
          </>
        }
        actions={
          <div className="flex flex-wrap gap-2">
            <Button variant="secondary" size="md" aria-pressed={vuePodcasts} onClick={() => setFilterAndReset(vuePodcasts ? EMPTY_FILTER : { ...EMPTY_FILTER, media_type: "podcast" })}>
              {vuePodcasts ? "Tous les médias" : "Vue Podcasts"}
            </Button>
            <Button droit="exporter" variant="secondary" size="md" onClick={() => void exportCsv()} disabled={exporting}>
              {exporting ? "Export…" : "Exporter CSV"}
            </Button>
          </div>
        }
      />

      {echecStats ? (
        <div className="mb-3">
          <QueryErrorState error={statsQuery.error} contexte="les indicateurs de la sélection" onRetry={() => void statsQuery.refetch()} />
        </div>
      ) : null}
      <div className="mb-6 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
        <KpiCard tone="sky" label="Total" value={<Chiffre valeur={total} enAttente={totalAttendu} />} sublabel={total === null ? `Page ${page}` : `Page ${page} · ${rows.length} affichés`} />
        <KpiCard
          tone="violet"
          label="Avec site vérifié"
          value={kpis.sitePct === null ? "—" : `${kpis.sitePct}%`}
          sublabel={stats ? `${stats.avec_site_fiable.toLocaleString("fr-FR")} sur ${stats.total.toLocaleString("fr-FR")}` : (echecStats ? "indisponible" : "calcul en cours")}
          {...(kpis.sitePct !== null ? { progress: kpis.sitePct } : {})}
        />
        <KpiCard
          tone="emerald"
          label="Avec email"
          value={kpis.emailPct === null ? "—" : `${kpis.emailPct}%`}
          sublabel={stats ? `${stats.avec_email.toLocaleString("fr-FR")} sur ${stats.total.toLocaleString("fr-FR")}` : (echecStats ? "indisponible" : "calcul en cours")}
          {...(kpis.emailPct !== null ? { progress: kpis.emailPct } : {})}
        />
        <KpiCard
          tone="amber"
          label="Type le plus fréquent"
          value={kpis.topType}
          sublabel={
            kpis.topTypeN > 0
              ? [`${kpis.topTypeN.toLocaleString("fr-FR")} ${kpis.topTypeN > 1 ? "médias" : "média"}`, misAJour(stats?.computed_at)].filter(Boolean).join(" · ")
              : "—"
          }
        />
      </div>

      {vuePodcasts ? (
        <div role="group" aria-label="Listes prêtes" className="mb-3 flex flex-wrap gap-2">
          {LISTES_PRETES.map((liste) => {
            const active = (["nouveau", "video", "activite"] as const).every((cle) => filter[cle] === (liste.filtres[cle] ?? ""));
            return (
              <Button
                key={liste.nom}
                variant={active ? "primary" : "secondary"}
                size="sm"
                aria-pressed={active}
                onClick={() => setFilterAndReset({ ...EMPTY_FILTER, media_type: "podcast", ...liste.filtres })}
              >
                {liste.nom}
              </Button>
            );
          })}
        </div>
      ) : null}

      <div className="mb-4 flex flex-wrap items-end gap-2">
        <Champ label="Recherche" htmlFor={null}>
          <SearchInput
            label="Rechercher un média"
            value={filter.search}
            onChange={(v) => setFilterAndReset({ search: v })}
            placeholder="Rechercher un média…"
            className="w-72"
          />
        </Champ>
        <Select value={filter.media_family} onChange={(v) => setFilterAndReset({ media_family: v, ...(v === FAMILLE_PAR_DEFAUT && TYPES_HORS_FAMILLE_MEDIAS.includes(filter.media_type) ? { media_type: "" } : {}) })} options={FAMILY_OPTIONS} label="Famille" />
        <Select value={filter.media_type} onChange={(v) => setFilterAndReset({ media_type: v, ...(TYPES_HORS_FAMILLE_MEDIAS.includes(v) && filter.media_family === FAMILLE_PAR_DEFAUT ? { media_family: "tous" } : {}) })} options={MEDIA_TYPE_OPTIONS} label="Type" />
        <Select value={filter.periodicity} onChange={(v) => setFilterAndReset({ periodicity: v })} options={PERIODICITY_OPTIONS} label="Périodicité" />
        <Select value={filter.has_website} onChange={(v) => setFilterAndReset({ has_website: v })} options={SITE_OPTIONS} label="Site web" />
        <Select value={filter.has_email} onChange={(v) => setFilterAndReset({ has_email: v })} options={EMAIL_OPTIONS} label="E-mail" />
        <Select value={filter.email_confidence} onChange={(v) => setFilterAndReset({ email_confidence: v })} options={CONFIDENCE_OPTIONS} label="Fiabilité de l’e-mail" />
        <Select value={filter.region_code} onChange={(v) => setFilterAndReset({ region_code: v })} options={REGION_OPTIONS} label="Région" />
        <Champ label="Département" htmlFor={idDepartement}>
          <input
            id={idDepartement}
            type="text"
            value={filter.department_code}
            onChange={(e) => setFilterAndReset({ department_code: e.target.value.toUpperCase().slice(0, 3) })}
            placeholder="ex. 75"
            className="h-9 w-24 rounded-lg bg-white px-3 font-mono text-base md:text-sm text-slate-900 ring-1 ring-slate-200 transition placeholder:text-slate-500 focus:ring-2 focus:ring-slate-300 focus:outline-none dark:bg-slate-900 dark:text-white dark:ring-slate-700 dark:focus:ring-slate-600"
          />
        </Champ>
        {vuePodcasts ? (
          <>
            <Champ label="Thème" htmlFor={idTheme}>
              <input
                id={idTheme}
                type="text"
                value={filter.theme}
                onChange={(e) => setFilterAndReset({ theme: e.target.value.slice(0, 120) })}
                className="h-9 w-40 rounded-lg bg-white px-3 text-base md:text-sm text-slate-900 ring-1 ring-slate-200 focus:ring-2 focus:ring-slate-300 focus:outline-none dark:bg-slate-900 dark:text-white dark:ring-slate-700"
              />
            </Champ>
            <Select value={filter.note_min} onChange={(v) => setFilterAndReset({ note_min: v })} options={NOTE_OPTIONS} label="Note minimale" />
            <Select value={filter.actif} onChange={(v) => setFilterAndReset({ actif: v })} options={ACTIF_OPTIONS} label="Activité" />
            <Select value={filter.coordonnee} onChange={(v) => setFilterAndReset({ coordonnee: v })} options={COORDONNEE_OPTIONS} label="Coordonnée" />
            <Select value={filter.nouveau} onChange={(v) => setFilterAndReset({ nouveau: v })} options={NOUVEAU_OPTIONS} label="Nouveau" />
            <Select value={filter.video} onChange={(v) => setFilterAndReset({ video: v })} options={filter.video === OPTION_SANS_VIDEO.value ? [...VIDEO_OPTIONS, OPTION_SANS_VIDEO] : VIDEO_OPTIONS} label="Audio ou vidéo" />
            <Select value={filter.activite} onChange={(v) => setFilterAndReset({ activite: v })} options={DOMAINE_OPTIONS} label="Domaine d’activité" />
            <Select value={filter.radio} onChange={(v) => setFilterAndReset({ radio: v })} options={RADIO_OPTIONS} label="Radio" />
            {liensMasques ? null : (
              <>
                <Coche label="Avec une chaîne YouTube" valeur={filter.youtube} onChange={(v) => setFilterAndReset({ youtube: v })} />
                <Coche label="Avec un LinkedIn" valeur={filter.linkedin} onChange={(v) => setFilterAndReset({ linkedin: v })} />
              </>
            )}
            <Select value={triEffectif(filter)} onChange={(v) => setFilterAndReset({ tri: v })} options={TRI_OPTIONS} label="Trier par" />
          </>
        ) : null}
        {hasActiveFilter ? (
          <Button variant="ghost" size="sm" onClick={() => setFilterAndReset(EMPTY_FILTER)}>
            Réinitialiser
          </Button>
        ) : null}
      </div>

      {/* P0-3 — une panne n'est jamais une liste vide. */}
      {error !== null && data === undefined ? (
        <QueryErrorState error={error} contexte="la liste des médias" onRetry={() => void refetch()} />
      ) : isLoading ? (
        <Card className="p-10 text-center text-sm text-slate-500">Chargement…</Card>
      ) : rows.length === 0 ? (
        <EmptyState
          icon={<Newspaper />}
          title="Aucun média"
          description={
            hasActiveFilter
              ? "Aucun média ne correspond à ces filtres."
              : "Aucun média pour l’instant."
          }
        />
      ) : vuePodcasts ? (
        <TableauPodcasts lignes={rows} liensMasques={liensMasques} />
      ) : telephone ? (
        <ul aria-label="Médias" className="space-y-3">
          {rows.map((m) => (
            <li key={m.id}>
              <Card className="space-y-2 text-sm">
                <Link to="/media/$mediaId" params={{ mediaId: String(m.id) }} className="font-medium text-slate-900 hover:text-brand-600 dark:text-white">
                  {m.name}
                </Link>
                <p className="text-slate-600 dark:text-slate-300">
                  {[typeLabel(m.media_type), m.city, m.department_code].filter(Boolean).join(" · ")}
                </p>
                <p className="break-all">Site : <SiteMedia media={m} /></p>
                <p className="break-words">Adresse e-mail : <span>{m.email ?? "—"}</span></p>
                <p>Fiabilité de l’e-mail : {m.email_confidence ? <Confiance valeur={m.email_confidence} /> : "—"}</p>
                <p>Téléphone : {m.phone ?? "—"}</p>
              </Card>
            </li>
          ))}
        </ul>
      ) : (
        <Card padding="none" className="overflow-hidden">
          <div role="group" aria-label="Tableau des médias" tabIndex={0} className="overflow-x-auto">
            <table className="tableau-en-fiches w-full min-w-[860px] text-sm">
              <thead>
                <tr className="border-b border-slate-200 bg-slate-50/80 text-xs font-semibold tracking-wider text-slate-600 uppercase dark:border-slate-800 dark:bg-slate-900/80 dark:text-slate-400">
                  <th className="px-4 py-3 text-left">Média</th>
                  <th className="px-4 py-3 text-left">Type</th>
                  <th className="px-4 py-3 text-left">Dept</th>
                  <th className="px-4 py-3 text-left">Ville</th>
                  <th className="px-4 py-3 text-left">Site</th>
                  <th className="px-4 py-3 text-left">Adresse e-mail</th>
                  <th className="px-4 py-3 text-left">Conf.</th>
                  <th className="px-4 py-3 text-left">Téléphone</th>
                </tr>
              </thead>
              <tbody>
                {rows.map((m) => (
                  <tr key={m.id} className="border-b border-slate-100 last:border-0 hover:bg-slate-50/60 dark:border-slate-800 dark:hover:bg-slate-800/40">
                    <td data-label="Média" className="px-4 py-2.5">
                      <Link to="/media/$mediaId" params={{ mediaId: String(m.id) }} className="font-medium text-slate-900 hover:text-brand-600 dark:text-white">
                        {m.name}
                      </Link>
                    </td>
                    <td data-label="Type" className="px-4 py-2.5 text-slate-600 dark:text-slate-300">{typeLabel(m.media_type)}</td>
                    <td data-label="Dept" className="px-4 py-2.5 font-mono text-xs text-slate-500">{m.department_code ?? "—"}</td>
                    <td data-label="Ville" className="px-4 py-2.5 text-slate-500 dark:text-slate-400">{m.city ?? "—"}</td>
                    <td data-label="Site" className="px-4 py-2.5">
                      <SiteMedia media={m} />
                    </td>
                    <td data-label="Adresse e-mail" className="px-4 py-2.5 text-slate-500 dark:text-slate-400">{m.email ?? "—"}</td>
                    <td data-label="Conf." className="px-4 py-2.5">
                      {m.email_confidence ? (
                        <Confiance valeur={m.email_confidence} />
                      ) : (
                        <span className="text-slate-500">—</span>
                      )}
                    </td>
                    <td data-label="Téléphone" className="px-4 py-2.5 font-mono text-xs text-slate-500 dark:text-slate-400">{m.phone ?? "—"}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </Card>
      )}

      <div className="mt-4 flex items-center justify-between">
        <span className="text-xs text-slate-500">
          {total === null ? <>Page {page}</> : <>Page {page} / {lastPage} · {total.toLocaleString("fr-FR")} {total > 1 ? "médias" : "média"}</>}
        </span>
        <div className="flex gap-2">
          <Button variant="secondary" size="sm" disabled={page <= 1} onClick={() => allerPage(page - 1)}>
            ← Précédent
          </Button>
          <Button variant="secondary" size="sm" disabled={page >= lastPage} onClick={() => allerPage(page + 1)}>
            Suivant →
          </Button>
        </div>
      </div>
    </div>
  );
}

function Coche({ label, valeur, onChange }: { label: string; valeur: string; onChange: (v: string) => void }) {
  return (
    <label className="flex h-9 items-center gap-2 text-sm text-slate-700 dark:text-slate-200">
      <input type="checkbox" checked={valeur === "true"} onChange={(e) => onChange(e.target.checked ? "true" : "")} className="h-4 w-4 accent-brand-600" />
      {label}
    </label>
  );
}

function Confiance({ valeur }: { valeur: string }) {
  return <span className={cn("rounded px-1.5 py-0.5 text-xs font-semibold", CONFIDENCE_STYLE[valeur] ?? "")}>{valeur}</span>;
}

function Select({
  value,
  onChange,
  options,
  label,
}: {
  value: string;
  onChange: (v: string) => void;
  options: Array<{ value: string; label: string }>;
  /** Étiquette VISIBLE au-dessus du filtre (audit UX lot 18). */
  label: string;
}) {
  const id = useId();
  return (
    <Champ label={label} htmlFor={id}>
      <select
        id={id}
        value={value}
        onChange={(e) => onChange(e.target.value)}
        className={cn(
          "h-9 rounded-lg bg-white px-2 pr-7 text-base md:text-sm text-slate-900 ring-1 ring-slate-200 transition focus:ring-2 focus:ring-slate-300 focus:outline-none",
          "dark:bg-slate-900 dark:text-white dark:ring-slate-700 dark:focus:ring-slate-600",
        )}
      >
        {options.map((o) => (
          <option key={o.value} value={o.value}>
            {o.label}
          </option>
        ))}
      </select>
    </Champ>
  );
}

/**
 * Lot 3 — le site d'un média n'est montré comme LIEN que s'il est VÉRIFIÉ.
 * Un site non vérifié (deviné depuis le nom, jamais contrôlé, ou contrôlé et
 * non conforme) reste visible, grisé et marqué « non vérifié » — rien n'est
 * effacé.
 */
export function SiteMedia({ media }: { media: Pick<MediaItem, "website" | "site_verifie"> }) {
  if (media.site_verifie) {
    return (
      <a href={media.site_verifie} target="_blank" rel="noreferrer" className="[overflow-wrap:anywhere] text-brand-600 hover:underline dark:text-brand-400">
        {media.site_verifie.replace(/^https?:\/\//, "")}
      </a>
    );
  }
  if (media.website) {
    return (
      <span className="text-xs [overflow-wrap:anywhere] text-slate-500" title="Site deviné ou non confirmé : à vérifier avant usage">
        <span className="line-through">{media.website.replace(/^https?:\/\//, "")}</span> · non vérifié
      </span>
    );
  }
  return <span className="text-slate-500">—</span>;
}
