/**
 * ÉVÉNEMENTS PROFESSIONNELS — la liste, les organisateurs, les relances.
 *
 * Trois onglets sur une seule page, parce qu'ils répondent à la même question
 * (« où aller, qui contacter, qui relancer ») :
 *  - Événements : `GET /evenements` avec ses filtres ;
 *  - Organisateurs : la liste Entreprises PRÉ-FILTRÉE sur le tag de provenance
 *    (même principe que le filtre Pays : aucun endpoint en double) ;
 *  - Relances à faire : `GET /evenements?relance=a_faire`.
 */
import { useQuery } from "@tanstack/react-query";
import { Link, useNavigate, useSearch } from "@tanstack/react-router";

import { CalendarDays } from "lucide-react";
import { Chiffre } from "@/components/ui/Chiffre";
import { EmptyState } from "@/components/ui/EmptyState";
import { flechesOnglets } from "@/components/ui/flechesOnglets";
import { PageHeader } from "@/components/ui/PageHeader";
import { QueryErrorState } from "@/components/ui/QueryErrorState";
import { useAntiRebond } from "@/hooks/useAntiRebond";
import { useEtatListe, usePageBornee } from "@/hooks/useEtatListe";
import { useAttente } from "@/hooks/useAttente";
import { api } from "@/lib/api";
import { refuserDegrade, relireSiBesoin, totalARelire, type MetaDatee } from "@/lib/lecture";

import { Pastille } from "./Pastille";
import {
  APPELS,
  INTERVENTIONS,
  NATURES,
  PARTICIPATIONS,
  PERIODES,
  REGIONS,
  TAG_ORGANISATEURS,
  TYPES,
  libelle,
  quand,
  jour,
  lienSite,
  tonIntervention,
  type Option,
} from "./libelles";

type Organisateur = { id: number; denomination: string | null; entity_nature: string | null };

export type EvenementResume = {
  id: number;
  nom: string;
  type: string;
  date_debut: string | null;
  date_fin: string | null;
  recurrence: string | null;
  heure: string | null;
  ville: string | null;
  departement_code: string | null;
  region: string | null;
  appel_intervenants: string;
  verifie: boolean;
  participation: string;
  intervention: string;
  prochaine_relance_at: string | null;
  organisateurs: Organisateur[];
};

type ListeEvenements = {
  data: EvenementResume[];
  meta: { total: number; page: number; per_page: number };
};

type Onglet = "evenements" | "organisateurs" | "relances";

const PAR_PAGE = 50;

function Select(props: {
  label: string;
  value: string;
  options: Option[];
  onChange: (v: string) => void;
  tous?: string;
}) {
  return (
    <label className="flex flex-col gap-1 text-xs font-medium text-slate-600">
      {props.label}
      <select
        value={props.value}
        onChange={(e) => props.onChange(e.target.value)}
        className="rounded-md border border-slate-300 bg-white px-2 py-1.5 text-base md:text-sm text-slate-800"
      >
        {props.tous !== undefined && <option value="">{props.tous}</option>}
        {props.options.map((o) => (
          <option key={o.value || "tous"} value={o.value}>
            {o.label}
          </option>
        ))}
      </select>
    </label>
  );
}

function TableEvenements({ rows }: { rows: EvenementResume[] }) {
  // Finitions P2 — l'état vide est un bloc `EmptyState`, comme partout.
  if (rows.length === 0) {
    return (
      <EmptyState
        icon={<CalendarDays />}
        title="Aucun événement"
        description="Aucun événement ne correspond à ces filtres."
      />
    );
  }
  return (
    <div role="group" aria-label="Tableau des événements" tabIndex={0} className="overflow-x-auto rounded-lg border border-slate-200">
      <table className="tableau-en-fiches min-w-full text-sm">
        <thead className="bg-slate-50 text-left text-xs text-slate-500 uppercase">
          <tr>
            <th className="px-2 py-2">Quand</th>
            <th className="px-2 py-2">Événement</th>
            <th className="px-2 py-2">Type</th>
            <th className="px-2 py-2">Où</th>
            <th className="px-2 py-2">Organisateur</th>
            <th className="px-2 py-2">Appel à intervenants</th>
            <th className="px-2 py-2">Ma participation</th>
            <th className="px-2 py-2">Intervention</th>
            <th className="px-2 py-2">Relance</th>
          </tr>
        </thead>
        <tbody>
          {rows.map((e) => (
            <tr key={e.id} className="border-t border-slate-100 align-top">
              <td data-label="Quand" className="px-2 py-2 whitespace-nowrap text-slate-700">
                {quand(e)}
                {e.heure ? <div className="text-xs text-slate-500">{e.heure}</div> : null}
              </td>
              <td data-label="Événement" className="px-2 py-2">
                <Link
                  to="/evenements/$eventId"
                  params={{ eventId: String(e.id) }}
                  className="font-medium text-brand-600 hover:underline"
                >
                  {e.nom}
                </Link>
                {!e.verifie && <div className="text-xs text-amber-700">À vérifier</div>}
              </td>
              <td data-label="Type" className="px-2 py-2 text-slate-600">{libelle(TYPES, e.type)}</td>
              <td data-label="Où" className="px-2 py-2 text-slate-600">
                {e.ville ?? "—"}
                {e.region ? <div className="text-xs text-slate-500">{libelle(REGIONS, e.region)}</div> : null}
              </td>
              <td data-label="Organisateur" className="px-2 py-2">
                {e.organisateurs.length === 0 ? (
                  <span className="text-slate-500">—</span>
                ) : (
                  e.organisateurs.map((o) => (
                    <div key={o.id}>
                      <Link
                        to="/companies/$companyId"
                        params={{ companyId: String(o.id) }}
                        className="text-brand-600 hover:underline"
                      >
                        {o.denomination ?? `Organisateur #${o.id}`}
                      </Link>
                    </div>
                  ))
                )}
              </td>
              <td data-label="Appel à intervenants" className="px-2 py-2">
                {e.appel_intervenants === "oui" ? (
                  <Pastille ton="bleu">Oui</Pastille>
                ) : (
                  libelle(APPELS, e.appel_intervenants)
                )}
              </td>
              <td data-label="Ma participation" className="px-2 py-2 text-slate-700">
                {libelle(PARTICIPATIONS, e.participation)}
              </td>
              <td data-label="Intervention" className="px-2 py-2">
                <Pastille ton={tonIntervention(e.intervention)}>
                  {libelle(INTERVENTIONS, e.intervention)}
                </Pastille>
              </td>
              <td data-label="Relance" className="px-2 py-2 whitespace-nowrap text-slate-600">
                {jour(e.prochaine_relance_at)}
              </td>
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}

function Pagination({
  page,
  total,
  suite = false,
  onPage,
}: {
  page: number;
  /** `null` : pas encore compté ; `suite` dit alors s'il y a une page d'après. */
  total: number | null;
  suite?: boolean;
  onPage: (p: number) => void;
}) {
  const pages = total === null ? null : Math.max(1, Math.ceil(total / PAR_PAGE));
  return (
    <div className="mt-4 flex items-center gap-2">
      <button
        type="button"
        disabled={page <= 1}
        onClick={() => onPage(page - 1)}
        className="rounded-md border border-slate-300 px-3 py-1.5 text-sm disabled:opacity-40"
      >
        Précédent
      </button>
      <span className="text-sm text-slate-600">
        Page {page}{pages === null ? null : <> / {pages}</>}
      </span>
      <button
        type="button"
        disabled={pages === null ? !suite : page >= pages}
        onClick={() => onPage(page + 1)}
        className="rounded-md border border-slate-300 px-3 py-1.5 text-sm disabled:opacity-40"
      >
        Suivant
      </button>
    </div>
  );
}

const codes = (options: Option[], ...plus: string[]) => [...plus, ...options.map((o) => o.value)];
const PERMIS_EVENEMENTS = {
  periode: codes(PERIODES, ""), region: codes(REGIONS, ""), type: codes(TYPES, ""), participation: codes(PARTICIPATIONS, ""),
  intervention: codes(INTERVENTIONS, ""), appel_intervenants: codes(APPELS, ""),
};

function OngletEvenements({ relancesSeulement }: { relancesSeulement: boolean }) {
  // Filtres et page dans l'adresse : ouvrir une fiche puis revenir ne perd rien. Changer un filtre ramène en page 1.
  const { etat, page, filtrer, allerPage } = useEtatListe(
    { periode: relancesSeulement ? "" : "a_venir", region: "", type: "", participation: "", intervention: "", appel_intervenants: "", q: "" },
    { permis: PERMIS_EVENEMENTS, ...(relancesSeulement ? { avec: { onglet: "relances" } } : {}) },
  );
  const { periode, region, type, participation, intervention, appel_intervenants: appel, q } = etat;
  const filtres = { periode, region, type, participation, intervention, appel_intervenants: appel, q: useAntiRebond(q) };

  const { data, error, refetch, isLoading, isError } = useQuery({
    queryKey: ["evenements", relancesSeulement, filtres, page],
    queryFn: async () => {
      const params = new URLSearchParams({ page: String(page), per_page: String(PAR_PAGE) });
      for (const [cle, valeur] of Object.entries(filtres)) {
        if (valeur) params.set(cle, valeur);
      }
      if (relancesSeulement) params.set("relance", "a_faire");
      return (await api.get<ListeEvenements>(`/evenements?${params.toString()}`)).data;
    },
  });

  const poser = (cle: keyof typeof filtres) => (v: string) => filtrer({ [cle]: v });

  const rows = data?.data ?? [];
  const total = data?.meta.total ?? 0;
  usePageBornee(page, data === undefined ? undefined : Math.ceil(total / PAR_PAGE), allerPage);

  return (
    <>
      <div className="mb-4 grid grid-cols-2 gap-3 md:grid-cols-4 lg:grid-cols-7">
        {!relancesSeulement && (
          <Select label="Période" value={periode} options={PERIODES} onChange={poser("periode")} />
        )}
        <Select label="Région" value={region} options={REGIONS} onChange={poser("region")} />
        <Select
          label="Type"
          value={type}
          options={TYPES}
          onChange={poser("type")}
          tous="Tous types"
        />
        <Select
          label="Ma participation"
          value={participation}
          options={PARTICIPATIONS}
          onChange={poser("participation")}
          tous="Toutes"
        />
        <Select
          label="Intervention"
          value={intervention}
          options={INTERVENTIONS}
          onChange={poser("intervention")}
          tous="Toutes"
        />
        <Select
          label="Appel à intervenants"
          value={appel}
          options={APPELS}
          onChange={poser("appel_intervenants")}
          tous="Tous"
        />
        <label className="flex flex-col gap-1 text-xs font-medium text-slate-600">
          Recherche
          <input
            type="search"
            value={q}
            onChange={(e) => poser("q")(e.target.value)}
            placeholder="Nom, ville, organisateur"
            className="rounded-md border border-slate-300 px-2 py-1.5 text-base md:text-sm"
          />
        </label>
      </div>

      {isLoading && <p className="text-sm text-slate-500">Chargement…</p>}
      {isError && <QueryErrorState error={error} contexte="les événements" onRetry={() => void refetch()} />}
      {!isLoading && !isError && (
        <>
          <p className="mb-3 text-sm text-slate-600">
            {total} événement{total > 1 ? "s" : ""}
          </p>
          <TableEvenements rows={rows} />
          <Pagination page={page} total={total} onPage={allerPage} />
        </>
      )}
    </>
  );
}

type Entreprise = {
  id: number;
  denomination: string | null;
  city: string | null;
  entity_nature: string | null;
  email_generic: string | null;
  website: string | null;
};

function OngletOrganisateurs() {
  const { etat, page, filtrer, allerPage } = useEtatListe({ nature: "" }, { permis: { nature: NATURES.map((n) => n.value) }, avec: { onglet: "organisateurs" } });
  const { nature } = etat;

  const { data, error, refetch, isLoading, isError } = useQuery({
    queryKey: ["organisateurs-evenements", nature, page],
    queryFn: async () => {
      const params = new URLSearchParams({
        "filter[tag]": TAG_ORGANISATEURS,
        page: String(page),
        per_page: String(PAR_PAGE),
        ...(nature ? { "filter[entity_nature]": nature } : {}),
      });
      return refuserDegrade((
        await api.get<{ data: Entreprise[]; meta?: MetaDatee & { suite?: boolean } }>(
          `/companies?${params.toString()}`,
        )
      ).data);
    },
    refetchInterval: (q) => relireSiBesoin(q, totalARelire(q.state.data?.meta)),
  });

  const rows = data?.data ?? [];
  // Pas encore compté par le serveur : inconnu, et non le nombre de lignes reçues.
  const total = data?.meta?.total ?? null;
  const totalAttendu = useAttente(["organisateurs-evenements", nature, page]);
  usePageBornee(page, total === null ? undefined : Math.ceil(total / PAR_PAGE), allerPage);

  return (
    <>
      <div
        className="mb-4 flex flex-wrap gap-2"
        role="tablist"
        onKeyDown={flechesOnglets}
        aria-label="Nature de l'organisateur"
      >
        {NATURES.map((n) => (
          <button
            key={n.value || "tous"}
            type="button"
            role="tab"
            aria-selected={nature === n.value}
            onClick={() => filtrer({ nature: n.value })}
            className={
              nature === n.value
                ? "rounded-md bg-slate-900 px-3 py-1.5 text-sm font-medium text-white"
                : "rounded-md bg-slate-100 px-3 py-1.5 text-sm text-slate-700 hover:bg-slate-200"
            }
          >
            {n.label}
          </button>
        ))}
      </div>

      {isLoading && <p className="text-sm text-slate-500">Chargement…</p>}
      {isError && <QueryErrorState error={error} contexte="les organisateurs" onRetry={() => void refetch()} />}
      {!isLoading && !isError && (
        <>
          <p className="mb-3 text-sm text-slate-600">
            <Chiffre valeur={total} enAttente={totalAttendu} /> organisateur{total !== null && total <= 1 ? "" : "s"}
          </p>
          {rows.length === 0 ? (
            // Finitions P2 — l'état vide est un bloc `EmptyState`, comme partout.
            <EmptyState
              icon={<CalendarDays />}
              title="Aucun organisateur"
              description="Aucun organisateur pour cette nature."
            />
          ) : (
          <div role="group" aria-label="Tableau des organisateurs" tabIndex={0} className="overflow-x-auto rounded-lg border border-slate-200">
            <table className="min-w-full text-sm">
              <thead className="bg-slate-50 text-left text-xs text-slate-500 uppercase">
                <tr>
                  <th className="px-3 py-2">Organisateur</th>
                  <th className="px-3 py-2">Nature</th>
                  <th className="px-3 py-2">Ville</th>
                  <th className="px-3 py-2">E-mail</th>
                  <th className="px-3 py-2">Site</th>
                </tr>
              </thead>
              <tbody>
                {rows.map((r) => (
                  <tr key={r.id} className="border-t border-slate-100">
                    <td className="px-3 py-2">
                      <Link
                        to="/companies/$companyId"
                        params={{ companyId: String(r.id) }}
                        className="text-brand-600 hover:underline"
                      >
                        {r.denomination ?? `Organisateur #${r.id}`}
                      </Link>
                    </td>
                    <td className="px-3 py-2 text-slate-600">
                      {libelle(NATURES, r.entity_nature)}
                    </td>
                    <td className="px-3 py-2 text-slate-600">{r.city ?? "—"}</td>
                    <td className="px-3 py-2 text-slate-600">{r.email_generic ?? "—"}</td>
                    <td className="px-3 py-2">
                      {lienSite(r.website) ? (
                        <a
                          href={lienSite(r.website) ?? undefined}
                          target="_blank"
                          rel="noreferrer noopener"
                          className="text-brand-600 hover:underline"
                        >
                          Voir
                        </a>
                      ) : (
                        "—"
                      )}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
          )}
          <Pagination page={page} total={total} suite={data?.meta?.suite === true} onPage={allerPage} />
        </>
      )}
    </>
  );
}

const ONGLETS: { value: Onglet; label: string }[] = [
  { value: "evenements", label: "Événements" },
  { value: "organisateurs", label: "Organisateurs" },
  { value: "relances", label: "Relances à faire" },
];

/** L'onglet demandé par l'adresse (`?onglet=relances`), vérifié : l'URL n'est pas sûre. */
function ongletDeLAdresse(recherche: Record<string, unknown>): Onglet {
  return recherche["onglet"] === "relances" || recherche["onglet"] === "organisateurs" ? recherche["onglet"] : "evenements";
}

export function EvenementsPage() {
  const recherche: Record<string, unknown> = useSearch({ strict: false });
  const navigate = useNavigate();
  const onglet = ongletDeLAdresse(recherche);

  return (
    <div>
      <PageHeader
        title="Événements"
        subtitle="Salons, clubs d'affaires, ateliers CCI : où aller, qui contacter pour proposer une intervention, qui relancer."
      />

      <div
        className="mb-5 flex flex-wrap gap-2 border-b border-slate-200"
        role="tablist"
        onKeyDown={flechesOnglets}
        aria-label="Vue"
      >
        {ONGLETS.map((o) => (
          <button
            key={o.value}
            type="button"
            role="tab"
            aria-selected={onglet === o.value}
            // L'onglet va dans l'adresse (il survit au rechargement) ; les filtres d'un onglet ne valent pas pour l'autre.
            onClick={() => { if (o.value !== onglet) void navigate({ to: "/evenements", search: (o.value === "evenements" ? {} : { onglet: o.value }) as never, replace: true }); }}
            className={
              onglet === o.value
                ? "border-b-2 border-produit px-3 py-2 text-sm font-medium text-produit"
                : "border-b-2 border-transparent px-3 py-2 text-sm font-medium text-slate-500 hover:text-slate-900"
            }
          >
            {o.label}
          </button>
        ))}
      </div>

      {onglet === "evenements" && <OngletEvenements key="evenements" relancesSeulement={false} />}
      {onglet === "organisateurs" && <OngletOrganisateurs />}
      {onglet === "relances" && <OngletEvenements key="relances" relancesSeulement />}
    </div>
  );
}
