/**
 * FÉDÉRATIONS ET ORGANISATIONS PROFESSIONNELLES — la liste filtrable
 * (chantier 3, 2026-09-29).
 *
 * `GET /federations` : fédérations, confédérations, ordres, chambres,
 * syndicats, associations de métiers… Filtres : famille, niveau, secteur
 * REPRÉSENTÉ, région, département, taille des adhérents, pertinence,
 * contactabilité, démarche « partenariat », événement à venir, recherche.
 * Aucune coordonnée ici : elles vivent sur la fiche, masquées selon le rôle.
 */
import { useQuery } from "@tanstack/react-query";
import { Link } from "@tanstack/react-router";
import { useMemo } from "react";

import { Landmark } from "lucide-react";
import { Chiffre } from "@/components/ui/Chiffre";
import { EmptyState } from "@/components/ui/EmptyState";
import { PageHeader } from "@/components/ui/PageHeader";
import { QueryErrorState } from "@/components/ui/QueryErrorState";
import { Pastille } from "@/features/evenements/Pastille";
import { api } from "@/lib/api";
import { useSecteurs } from "@/lib/secteurs";
import { misAJour } from "@/lib/fraicheur";
import { useAntiRebond } from "@/hooks/useAntiRebond";
import { useAttente } from "@/hooks/useAttente";
import { useEtatListe, usePageBornee } from "@/hooks/useEtatListe";
import { relireSiBesoin, totalARelire } from "@/lib/lecture";

import {
  CONTACTABILITE,
  EVENEMENT_A_VENIR,
  FAMILLES,
  NIVEAUX,
  PARTENARIATS,
  PERTINENCE,
  REGIONS_FR,
  secteursRepresentes,
  TAILLES_ADHERENTS,
  libelle,
  libelleContactabilite,
  libelles,
  tonPartenariat,
  tonPertinence,
  type Option,
} from "./libelles";

export type FederationResume = {
  id: number;
  denomination: string | null;
  sigle: string | null;
  entity_nature: string | null;
  city: string | null;
  department_code: string | null;
  region_code: string | null;
  famille: string;
  niveau: string;
  secteurs: string[];
  tailles_adherents: string[];
  pertinence: string;
  contactabilite: string;
  /** Le verdict du serveur sur les oppositions d'adresse. Absent : ancienne API. */
  etat_email?: "ouvert" | "oppose" | "inconnu" | null;
  certitude: string | null;
  partenariat: string;
  partenariat_relance_at: string | null;
  tete: { id: number; denomination: string | null } | null;
  nb_antennes: number;
  evenement_a_venir: boolean;
};

type Liste = {
  data: FederationResume[];
  /** `total` : `null` tant que le serveur ne l'a pas compté ; `suite` dit alors s'il y a une page d'après. */
  meta: { total: number | null; page: number; per_page: number; suite?: boolean; calcule_le?: string | null; a_relire?: boolean };
};

const PAR_PAGE = 50;

type Filtres = {
  famille: string;
  niveau: string;
  secteur: string;
  region: string;
  departement: string;
  taille_adherents: string;
  pertinence: string;
  contactabilite: string;
  partenariat: string;
  evenement_a_venir: string;
  q: string;
};

const VIDES: Filtres = {
  famille: "",
  niveau: "",
  secteur: "",
  region: "",
  departement: "",
  taille_adherents: "",
  pertinence: "",
  contactabilite: "",
  partenariat: "",
  evenement_a_venir: "",
  q: "",
};

const codes = (options: Option[]) => ["", ...options.map((o) => o.value)];
/** `secteur` n'est pas ici : la liste des secteurs vient du serveur. */
const PERMIS = {
  famille: codes(FAMILLES), niveau: codes(NIVEAUX), region: codes(REGIONS_FR), taille_adherents: codes(TAILLES_ADHERENTS), pertinence: codes(PERTINENCE),
  contactabilite: codes(CONTACTABILITE), partenariat: codes(PARTENARIATS), evenement_a_venir: codes(EVENEMENT_A_VENIR),
};
const DEPARTEMENT = /^(\d{2,3}|2[AB])$/;

function Choix(props: {
  label: string;
  value: string;
  options: Option[];
  tous: string;
  onChange: (v: string) => void;
}) {
  return (
    <label className="flex flex-col gap-1 text-xs font-medium text-slate-600">
      {props.label}
      <select
        value={props.value}
        onChange={(e) => props.onChange(e.target.value)}
        className="rounded-md border border-slate-300 bg-white px-2 py-1.5 text-base md:text-sm text-slate-800"
      >
        <option value="">{props.tous}</option>
        {props.options.map((o) => (
          <option key={o.value} value={o.value}>
            {o.label}
          </option>
        ))}
      </select>
    </label>
  );
}

export function FederationsPage() {
  // Filtres et page dans l'adresse : ouvrir une fiche puis revenir ne perd rien. Changer un filtre ramène en page 1.
  const { etat, page, filtrer, allerPage } = useEtatListe<Filtres>(VIDES, { permis: PERMIS });
  const q = useAntiRebond(etat.q);
  const departement = useAntiRebond(etat.departement);
  // Un code de département a au moins deux caractères : au premier, rien n'est encore demandé au serveur (il répondrait 422).
  const filtres = useMemo<Filtres>(
    () => ({ ...VIDES, ...Object.fromEntries(Object.entries(etat).filter(([cle]) => cle !== "page")), q, departement: DEPARTEMENT.test(departement) ? departement : "" }),
    [etat, q, departement],
  );
  const secteurs = useSecteurs();

  const { data, error, refetch, isLoading, isError } = useQuery({
    queryKey: ["federations", filtres, page],
    queryFn: async () => {
      const params = new URLSearchParams({ page: String(page), per_page: String(PAR_PAGE) });
      for (const [cle, valeur] of Object.entries(filtres)) {
        if (valeur) params.set(cle, valeur);
      }
      return (await api.get<Liste>(`/federations?${params.toString()}`)).data;
    },
    refetchInterval: (q) => relireSiBesoin(q, totalARelire(q.state.data?.meta)),
  });
  const totalAttendu = useAttente(["federations", filtres, page]);
  const compteLe = typeof data?.meta.total === "number" ? misAJour(data.meta.calcule_le) : null;

  const poser = (cle: keyof Filtres) => (v: string) => filtrer({ [cle]: v });

  const rows = data?.data ?? [];
  const total = data?.meta.total ?? null;
  const pages = total === null ? (data?.meta.suite === true ? page + 1 : page) : Math.max(1, Math.ceil(total / PAR_PAGE));
  usePageBornee(page, total === null ? undefined : pages, allerPage);

  return (
    <div>
      <PageHeader
        title="Fédérations et ordres"
        subtitle="Fédérations, ordres, chambres, syndicats, associations de métiers : qui représente qui, où, et où en est le partenariat."
      />

      <div className="mb-4 grid grid-cols-2 gap-3 md:grid-cols-4 lg:grid-cols-6">
        <Choix label="Famille" value={filtres.famille} options={FAMILLES} tous="Toutes" onChange={poser("famille")} />
        <Choix label="Niveau" value={filtres.niveau} options={NIVEAUX} tous="Tous" onChange={poser("niveau")} />
        <Choix
          label="Secteur représenté"
          value={filtres.secteur}
          options={secteursRepresentes(secteurs.proposes)}
          tous="Tous"
          onChange={poser("secteur")}
        />
        <Choix label="Région" value={filtres.region} options={REGIONS_FR} tous="Toutes" onChange={poser("region")} />
        <label className="flex flex-col gap-1 text-xs font-medium text-slate-600">
          Département
          <input
            type="text"
            inputMode="text"
            maxLength={3}
            value={etat.departement}
            onChange={(e) => poser("departement")(e.target.value.trim().toUpperCase())}
            placeholder="69, 2A, 974"
            className="rounded-md border border-slate-300 px-2 py-1.5 text-base md:text-sm"
          />
        </label>
        <Choix
          label="Taille des adhérents"
          value={filtres.taille_adherents}
          options={TAILLES_ADHERENTS}
          tous="Toutes"
          onChange={poser("taille_adherents")}
        />
        <Choix
          label="Pertinence"
          value={filtres.pertinence}
          options={PERTINENCE}
          tous="Toutes"
          onChange={poser("pertinence")}
        />
        <Choix
          label="Contactabilité"
          value={filtres.contactabilite}
          options={CONTACTABILITE}
          tous="Toutes"
          onChange={poser("contactabilite")}
        />
        <Choix
          label="Partenariat"
          value={filtres.partenariat}
          options={PARTENARIATS}
          tous="Tous"
          onChange={poser("partenariat")}
        />
        <Choix
          label="Événement à venir"
          value={filtres.evenement_a_venir}
          options={EVENEMENT_A_VENIR}
          tous="Peu importe"
          onChange={poser("evenement_a_venir")}
        />
        <label className="col-span-2 flex flex-col gap-1 text-xs font-medium text-slate-600">
          Recherche
          <input
            type="search"
            value={etat.q}
            onChange={(e) => poser("q")(e.target.value)}
            placeholder="Nom, sigle, ville"
            className="rounded-md border border-slate-300 px-2 py-1.5 text-base md:text-sm"
          />
        </label>
      </div>

      {isLoading && <p className="text-sm text-slate-500">Chargement…</p>}
      {isError && <QueryErrorState error={error} contexte="les fédérations" onRetry={() => void refetch()} />}
      {!isLoading && !isError && (
        <>
          <p className="mb-3 text-sm text-slate-600">
            <Chiffre valeur={total} enAttente={totalAttendu} /> organisme{total !== null && total <= 1 ? "" : "s"}
            {compteLe === null ? null : <span className="text-xs text-slate-600"> · {compteLe}</span>}
          </p>
          {rows.length === 0 ? (
            // Finitions P2 — l'état vide est un bloc `EmptyState`, comme partout.
            <EmptyState
              icon={<Landmark />}
              title="Aucun organisme"
              description="Aucun organisme ne correspond à ces filtres."
            />
          ) : (
          <div role="group" aria-label="Tableau des fédérations" tabIndex={0} className="overflow-x-auto rounded-lg border border-slate-200">
            <table className="tableau-en-fiches min-w-full text-sm">
              <thead className="bg-slate-50 text-left text-xs text-slate-500 uppercase">
                <tr>
                  <th className="px-3 py-2">Organisme</th>
                  <th className="px-3 py-2">Famille</th>
                  <th className="px-3 py-2">Niveau</th>
                  <th className="px-3 py-2">Secteurs représentés</th>
                  <th className="px-3 py-2">Où</th>
                  <th className="px-3 py-2">Tête de réseau</th>
                  <th className="px-3 py-2">Pertinence</th>
                  <th className="px-3 py-2">Contact</th>
                  <th className="px-3 py-2">Partenariat</th>
                </tr>
              </thead>
              <tbody>
                {rows.map((f) => (
                  <tr key={f.id} className="border-t border-slate-100 align-top">
                    <td data-label="Organisme" className="px-3 py-2">
                      <Link
                        to="/federations/$companyId"
                        params={{ companyId: String(f.id) }}
                        className="font-medium text-brand-600 hover:underline"
                      >
                        {f.denomination ?? `Organisme #${f.id}`}
                      </Link>
                      {f.sigle ? <div className="text-xs text-slate-500">{f.sigle}</div> : null}
                      {f.nb_antennes > 0 ? (
                        <div className="text-xs text-slate-500">
                          {f.nb_antennes} antenne{f.nb_antennes > 1 ? "s" : ""}
                        </div>
                      ) : null}
                      {f.evenement_a_venir ? (
                        <div className="text-xs text-emerald-700">Événement à venir</div>
                      ) : null}
                    </td>
                    <td data-label="Famille" className="px-3 py-2 text-slate-600">{libelle(FAMILLES, f.famille)}</td>
                    <td data-label="Niveau" className="px-3 py-2 text-slate-600">{libelle(NIVEAUX, f.niveau)}</td>
                    <td data-label="Secteurs représentés" className="px-3 py-2 text-slate-600">{libelles(secteursRepresentes(secteurs.connus), f.secteurs)}</td>
                    <td data-label="Où" className="px-3 py-2 text-slate-600">
                      {f.city ?? "—"}
                      {f.department_code ? (
                        <div className="text-xs text-slate-500">
                          {f.department_code}
                          {f.region_code ? ` · ${libelle(REGIONS_FR, f.region_code)}` : ""}
                        </div>
                      ) : null}
                    </td>
                    <td data-label="Tête de réseau" className="px-3 py-2">
                      {f.tete ? (
                        <Link
                          to="/federations/$companyId"
                          params={{ companyId: String(f.tete.id) }}
                          className="text-brand-600 hover:underline"
                        >
                          {f.tete.denomination ?? `Organisme #${f.tete.id}`}
                        </Link>
                      ) : (
                        <span className="text-slate-500">—</span>
                      )}
                    </td>
                    <td data-label="Pertinence" className="px-3 py-2">
                      <Pastille ton={tonPertinence(f.pertinence)}>{libelle(PERTINENCE, f.pertinence)}</Pastille>
                    </td>
                    <td data-label="Contact" className="px-3 py-2 text-slate-600">{libelleContactabilite(f)}</td>
                    <td data-label="Partenariat" className="px-3 py-2">
                      <Pastille ton={tonPartenariat(f.partenariat)}>{libelle(PARTENARIATS, f.partenariat)}</Pastille>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
          )}
          <div className="mt-4 flex items-center gap-2">
            <button
              type="button"
              disabled={page <= 1}
              onClick={() => allerPage(page - 1)}
              className="rounded-md border border-slate-300 px-3 py-1.5 text-sm disabled:opacity-40"
            >
              Précédent
            </button>
            <span className="text-sm text-slate-600">
              Page {page} / {pages}
            </span>
            <button
              type="button"
              disabled={page >= pages}
              onClick={() => allerPage(page + 1)}
              className="rounded-md border border-slate-300 px-3 py-1.5 text-sm disabled:opacity-40"
            >
              Suivant
            </button>
          </div>
        </>
      )}
    </div>
  );
}
