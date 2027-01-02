import { Newspaper } from 'lucide-react';
import { useParams, Link } from "@tanstack/react-router";
import { useQuery } from "@tanstack/react-query";
import { useState } from "react";
import { Card, EmptyState, QueryErrorState, Spinner, Tabs, cn, type TabItem } from "@/components/ui";
import { api, qualifierErreur } from "@/lib/api";
import { rechercheDeLaListe } from "@/hooks/useEtatListe";
import { MEDIA_TYPE_OPTIONS, SiteMedia, type MediaItem } from "./MediaListPage";
import { FichePodcast } from "./Podcasts";
import { motPeriodicite, motRegion, motSource, motZone } from "./libelles";
import { ConsignerEchange, HistoriqueEchanges, type TimelineItem } from "./JournalPresse";

interface JournalistItem {
  id: number;
  first_name: string | null;
  last_name: string | null;
  role: string | null;
  beat: string | null;
  email: string | null;
  opt_out: boolean;
}

/**
 * La fiche CRM qui porte ce média depuis l'harmonisation de la presse
 * (`crm:presse:harmoniser`, 2026-09-30) : nature « média », relation « presse
 * et médias », journalistes devenus ses contacts. `GET /media/{id}` la charge
 * déjà (`company`) ; absente tant que le média n'est pas harmonisé.
 */
interface FicheHarmonisee {
  id: number;
  denomination: string | null;
}

interface MediaDetail extends MediaItem {
  company_id?: number | null;
  company?: FicheHarmonisee | null;
  siren: string | null;
  region_code: string | null;
  postcode: string | null;
  source: string | null;
  socials: Record<string, string> | null;
  journalists?: JournalistItem[];
  children?: MediaItem[];
  parent?: MediaItem | null;
}

/**
 * ⚠️ `GET /media/{id}` ne renvoie plus le média à la racine : il renvoie
 * `{ data, timeline }`. La fiche part avec ses échanges dans le MÊME appel,
 * parce qu'une fiche rendue sans eux laisse croire qu'il n'y en a pas — cf.
 * `MediaController::show()`.
 */
interface ShowResponse {
  data: MediaDetail;
  timeline: TimelineItem[];
}

/** État de la recherche de coordonnées (`media.enrich_status`). */
const ETAT_RECHERCHE: Record<string, string> = { pending: "à faire", enriched: "faite" };

function typeLabel(v: string | null): string {
  return MEDIA_TYPE_OPTIONS.find((o) => o.value === v)?.label ?? v ?? "—";
}

export type OngletFiche = "tout" | "fiche" | "journalistes" | "echanges";

export function MediaDetailPage() {
  const { mediaId } = useParams({ strict: false });
  const [onglet, setOnglet] = useState<OngletFiche>("tout");

  const { data: reponse, isLoading, error, refetch } = useQuery<ShowResponse>({
    queryKey: ["media", mediaId],
    queryFn: async () => {
      const r = await api.get<ShowResponse>(`/media/${mediaId}`);
      return r.data;
    },
    enabled: !!mediaId,
  });

  if (isLoading) {
    return (
      <div className="flex h-64 items-center justify-center">
        <Spinner />
      </div>
    );
  }
  // Une panne ou un refus ne prouve pas que la fiche n'existe pas : « introuvable » est réservé au vrai 404.
  if (!reponse?.data && error !== null && qualifierErreur(error).nature !== "introuvable") {
    return <QueryErrorState error={error} contexte="la fiche de ce média" onRetry={() => void refetch()} />;
  }
  if (!reponse?.data) {
    return (
      <div>
        <EmptyState icon={<Newspaper />} title="Média introuvable" description="Ce média n'existe pas ou a été supprimé." />
      </div>
    );
  }

  const data = reponse.data;
  const timeline = reponse.timeline ?? [];
  const onglets: Array<TabItem<OngletFiche>> = [
    { id: "tout", label: "Vue d’ensemble" },
    { id: "fiche", label: "Fiche" },
    { id: "journalistes", label: "Journalistes", ...(data.journalists?.length ? { count: data.journalists.length } : {}) },
    { id: "echanges", label: "Échanges", ...(timeline.length ? { count: timeline.length } : {}) },
  ];

  const familyLabel =
    data.media_family === "audiovisual_production"
      ? "Production audiovisuelle"
      : data.media_family === "editorial"
        ? "Rédactionnel"
        : null;

  const rows: Array<[string, string | null | undefined]> = [
    ["Type", typeLabel(data.media_type)],
    ["Famille", familyLabel],
    ["Périodicité", motPeriodicite(data.periodicity)],
    ["Thème éditorial", data.editorial_theme],
    ["Zone de diffusion", motZone(data.diffusion_zone)],
    ["Éditeur", data.publisher],
    ["Département", data.department_code],
    ["Région", motRegion(data.region_code)],
    ["Ville", data.city],
    ["Code postal", data.postcode],
    ["SIREN", data.siren],
    ["N° CPPAP", data.cppap_number],
    ["N° ARCOM", data.arcom_id],
    ["Source", motSource(data.source)],
  ];

  return (
    <div>
      <div className="mb-4 text-sm text-slate-500">
        {data.media_type === "podcast" ? (
          <Link to="/podcasts" search={rechercheDeLaListe("/podcasts")} className="hover:text-slate-900 dark:hover:text-white">Podcasts</Link>
        ) : (
          <Link to="/medias" search={rechercheDeLaListe("/media")} className="hover:text-slate-900 dark:hover:text-white">
            Médias
          </Link>
        )}{" "}
        / <span className="text-slate-700 dark:text-slate-200">{data.name}</span>
      </div>

      <h1 className="mb-1 text-2xl font-bold tracking-tight text-slate-900 dark:text-white">{data.name}</h1>
      <div className="mb-6 flex flex-wrap items-center gap-2 text-sm text-slate-500">
        <span className="rounded-full bg-slate-100 px-2.5 py-0.5 text-xs font-medium text-slate-700 dark:bg-slate-800 dark:text-slate-200">
          {typeLabel(data.media_type)}
        </span>
        {data.parent ? (
          <span className="text-xs">
            Chaîne :{" "}
            <Link
              to="/media/$mediaId"
              params={{ mediaId: String(data.parent.id) }}
              className="font-medium text-brand-600 hover:underline dark:text-brand-400"
            >
              {data.parent.name}
            </Link>
          </span>
        ) : null}
        {data.enrich_status ? <span className="text-xs">recherche des coordonnées : {ETAT_RECHERCHE[data.enrich_status] ?? data.enrich_status}</span> : null}
        {data.company ? (
          <span className="text-xs">
            Fiche CRM :{" "}
            <Link
              to="/companies/$companyId"
              params={{ companyId: String(data.company.id) }}
              className="font-medium text-brand-600 hover:underline dark:text-brand-400"
            >
              {data.company.denomination ?? "voir la fiche"}
            </Link>
          </span>
        ) : null}
      </div>

      <Tabs items={onglets} value={onglet} onChange={setOnglet} className="mb-4" />

      {onglet === "fiche" || onglet === "tout" ? (
      <div className="grid gap-6 lg:grid-cols-3">
        {/* Fiche */}
        <Card className="lg:col-span-2">
          <h2 className="titre-section mb-3 text-slate-900 dark:text-white">Informations</h2>
          <dl className="grid grid-cols-1 gap-x-6 gap-y-2 sm:grid-cols-2">
            {rows.map(([k, v]) => (
              <div key={k} className="flex justify-between border-b border-slate-100 py-1.5 dark:border-slate-800">
                <dt className="text-xs text-slate-500">{k}</dt>
                <dd className="text-sm font-medium text-slate-800 dark:text-slate-200">{v || "—"}</dd>
              </div>
            ))}
          </dl>
        </Card>

        {/* Contacts */}
        <Card>
          <h2 className="titre-section mb-3 text-slate-900 dark:text-white">Contact rédaction</h2>
          <ul className="space-y-2 text-sm">
            <li>
              <span className="text-xs text-slate-500">Site web</span>
              <br />
              <SiteMedia media={data} />
            </li>
            <li>
              <span className="text-xs text-slate-500">Adresse e-mail de la rédaction</span>
              <br />
              <span className="text-slate-800 dark:text-slate-200">{data.email || "—"}</span>
              {data.email_confidence ? (
                <span
                  className={cn(
                    "ml-2 rounded px-1.5 py-0.5 text-xs font-semibold",
                    data.email_confidence === "A"
                      ? "bg-emerald-100 text-emerald-700 dark:bg-emerald-900/40 dark:text-emerald-300"
                      : data.email_confidence === "B"
                        ? "bg-sky-100 text-sky-700 dark:bg-sky-900/40 dark:text-sky-300"
                        : "bg-amber-100 text-amber-700 dark:bg-amber-900/40 dark:text-amber-300",
                  )}
                  title="Confiance : A = email sur le domaine du site, B = domaine pro, C = boîte grand public"
                >
                  Confiance {data.email_confidence}
                </span>
              ) : null}
            </li>
            <li>
              <span className="text-xs text-slate-500">Téléphone</span>
              <br />
              <span className="text-slate-800 dark:text-slate-200">{data.phone || "—"}</span>
            </li>
          </ul>
        </Card>
      </div>
      ) : null}

      {data.podcast && (onglet === "fiche" || onglet === "tout") ? <FichePodcast releve={data.podcast} /> : null}

      {/* Journalistes */}
      {onglet === "journalistes" || onglet === "tout" ? (
      <Card className="mt-6">
        <h2 className="titre-section mb-3 text-slate-900 dark:text-white">
          Journalistes {data.journalists?.length ? `(${data.journalists.length})` : ""}
        </h2>
        {data.journalists && data.journalists.length > 0 ? (
          <div role="group" aria-label="Tableau des journalistes" tabIndex={0} className="overflow-x-auto">
          <table className="w-full min-w-[520px] text-sm">
            <thead>
              <tr className="border-b border-slate-200 text-xs uppercase text-slate-500 dark:border-slate-800">
                <th className="py-2 pr-4 text-left">Nom</th>
                <th className="py-2 pr-4 text-left">Rôle</th>
                <th className="py-2 pr-4 text-left">Rubrique</th>
                <th className="py-2 text-left">Adresse e-mail</th>
              </tr>
            </thead>
            <tbody>
              {data.journalists.map((j) => (
                <tr key={j.id} className={cn("border-b border-slate-100 dark:border-slate-800", j.opt_out && "opacity-50")}>
                  <td className="py-2 pr-4">{[j.first_name, j.last_name].filter(Boolean).join(" ") || "—"}</td>
                  <td className="py-2 pr-4 text-slate-500">{j.role || "—"}</td>
                  <td className="py-2 pr-4 text-slate-500">{j.beat || "—"}</td>
                  <td className="py-2 text-slate-500">{j.opt_out ? "opposé aux envois" : j.email || "—"}</td>
                </tr>
              ))}
            </tbody>
          </table>
          </div>
        ) : (
          <p className="text-sm text-slate-500">
            Aucun journaliste rattaché. Le contact presse fiable reste l'email rédaction ci-dessus (+ le
            directeur de publication en mentions légales).
          </p>
        )}
      </Card>
      ) : null}

      {/* ── Suivi presse ────────────────────────────────────────────────
          « Qu'est-ce qu'on leur a envoyé, et quand ». L'historique agrège les
          échanges de la rédaction ET ceux de ses journalistes : un communiqué
          envoyé à un journaliste du Mémorial est un échange avec Le Mémorial.
          Chaque ligne dit « via Untel » quand elle est passée par une personne. */}
      {onglet === "echanges" || onglet === "tout" ? (
      <div className="mt-6 grid gap-6 lg:grid-cols-2">
        <ConsignerEchange endpoint={`/media/${mediaId}/activities`} queryKey={["media", mediaId]} />
        <HistoriqueEchanges
          timeline={timeline}
          vide="Aucun échange consigné avec cette rédaction — ni avec ses journalistes. Le premier communiqué envoyé apparaîtra ici."
        />
      </div>
      ) : null}

      {/* Émissions / médias enfants */}
      {(onglet === "fiche" || onglet === "tout") && data.children && data.children.length > 0 ? (
        <Card className="mt-6">
          <h2 className="titre-section mb-3 text-slate-900 dark:text-white">Émissions / médias liés ({data.children.length})</h2>
          <ul className="flex flex-wrap gap-2">
            {data.children.map((c) => (
              <li key={c.id}>
                <Link
                  to="/media/$mediaId"
                  params={{ mediaId: String(c.id) }}
                  className="rounded-lg bg-slate-100 px-3 py-1 text-sm text-slate-700 hover:bg-slate-200 dark:bg-slate-800 dark:text-slate-200"
                >
                  {c.name}
                </Link>
              </li>
            ))}
          </ul>
        </Card>
      ) : null}
    </div>
  );
}
