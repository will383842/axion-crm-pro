import { libelleFonction } from "@/features/contacts/ajout-rapide/types";
import { Mic } from 'lucide-react';
import { useMemo, useState } from "react";
import { Link } from "@tanstack/react-router";
import { useQuery } from "@tanstack/react-query";
import { Button, Card, Chiffre, EmptyState, KpiCard, PageHeader, QueryErrorState, SearchInput } from "@/components/ui";
import { api, messageExport } from "@/lib/api";
import { refuserDegrade } from "@/lib/lecture";
import { useAntiRebond } from '@/hooks/useAntiRebond';
import { useEtatListe, usePageBornee } from "@/hooks/useEtatListe";
import { toast } from "sonner";
import { FormulaireContactPresse } from "./FormulaireContactPresse";

interface JournalistItem {
  id: number;
  first_name: string | null;
  last_name: string | null;
  role: string | null;
  beat: string | null;
  email: string | null;
  phone: string | null;
  etat_telephone?: "ouvert" | "oppose" | "inconnu";
  opt_out: boolean;
  media?: { id: number; name: string } | null;
  /** Lot 3 — prénom + nom plausibles (et non un nom d'émission ou de chaîne). */
  personne_reelle?: boolean;
}

interface JournalistsResponse {
  data: JournalistItem[];
  meta: {
    total: number;
    last_page: number;
    /** Lot 3 — compteurs sur TOUTE la sélection (plus « sur la page »). */
    stats?: { total: number; avec_email: number; opt_out: number; ecartees: number };
  };
}

/**
 * Lot 3 (2026-10-02) — la liste contenait des noms d'émissions et de chaînes
 * importés comme « présentateurs » ou « producteurs » (« Divers
 * (feuilleton) », « France 3 »). Par défaut : les personnes identifiées
 * seulement. Les lignes écartées restent en base, consultables ici.
 */
const PERSONNES_OPTIONS = [
  { value: "true", label: "Personnes identifiées" },
  { value: "false", label: "À vérifier (émissions, chaînes, noms mal découpés)" },
  { value: "tous", label: "Toutes les lignes" },
];

const ADRESSE_OPTIONS = [
  { value: "", label: "Avec ou sans adresse" },
  { value: "true", label: "Avec adresse e-mail" },
  { value: "false", label: "Sans adresse e-mail" },
];
const OPPOSITION_OPTIONS = [
  { value: "", label: "Opposés ou non" },
  { value: "true", label: "Opposés aux envois" },
  { value: "false", label: "Non opposés" },
];
const CLASSE_FILTRE = "h-9 max-w-full rounded-lg bg-white px-2 pr-7 text-base md:text-sm text-slate-900 ring-1 ring-slate-200 dark:bg-slate-900 dark:text-white dark:ring-slate-700";

/** Un numéro ne se montre jamais sans dire qu'il ne faut pas l'appeler. */
function telephoneAffiche(j: { phone: string | null; etat_telephone?: "ouvert" | "oppose" | "inconnu" }): string {
  if (j.phone === null || j.phone === "") return "—";
  return j.etat_telephone === "ouvert" ? j.phone : `${j.phone} · ne pas appeler`;
}

export function JournalistsListPage() {
  // Le nom cherché reste dans l'historique de l'onglet, jamais dans l'adresse.
  const { etat, page, filtrer, allerPage } = useEtatListe({ search: "", personnes: "true", adresse: "", opposition: "" }, { permis: { personnes: PERSONNES_OPTIONS.map((o) => o.value), adresse: ADRESSE_OPTIONS.map((o) => o.value), opposition: OPPOSITION_OPTIONS.map((o) => o.value) }, prives: ["search"], sous: "/journalists" });
  const { search, personnes, adresse, opposition } = etat;
  // Les mêmes filtres pour la liste et pour l'export.
  const filtres = {
    ...(adresse ? { "filter[has_email]": adresse } : {}),
    ...(opposition ? { "filter[opt_out]": opposition } : {}),
  };
  // G42-010 — anti-rebond de 300 ms AVANT la requete.
  //
  // Mesure du 2026-08-20 sur `/companies`, meme cablage (voir
  // `tests/perf/recherche-anti-rebond.test.tsx`) : taper « boulangerie »
  // (11 caracteres) lancait 11 requetes serveur. Apres : 1.
  //
  // ⚠️ Le champ garde `search` (valeur IMMEDIATE) pour son `value` : la
  // lettre s'affiche sans attendre. Seule la requete patiente.
  const rechercheDifferee = useAntiRebond(search);
  const [exporting, setExporting] = useState(false);

  async function exportCsv() {
    setExporting(true);
    try {
      const params = new URLSearchParams({
        "filter[personne_reelle]": personnes,
        ...(search ? { "filter[nom]": search } : {}),
        ...filtres,
      });
      const r = await api.get<Blob>(`/journalists/export?${params.toString()}`, { responseType: "blob" });
      const url = URL.createObjectURL(r.data);
      const a = document.createElement("a");
      a.href = url;
      a.download = `journalistes-${new Date().toISOString().slice(0, 10)}.csv`;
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

  const { data, isLoading, isPlaceholderData, error, refetch } = useQuery<JournalistsResponse>({
    queryKey: ["journalists", page, rechercheDifferee, personnes, adresse, opposition],
    queryFn: async () => {
      const params = new URLSearchParams({
        page: String(page),
        per_page: "100",
        include: "media",
        "filter[personne_reelle]": personnes,
        ...(rechercheDifferee ? { "filter[nom]": rechercheDifferee } : {}),
        ...filtres,
      });
      const r = await api.get<JournalistsResponse>(`/journalists?${params.toString()}`);
      return refuserDegrade(r.data);
    },
    placeholderData: (prev) => prev,
  });

  const rows = useMemo(() => data?.data ?? [], [data]);
  const total = data?.meta.total ?? null;
  const totalAttendu = data === undefined && error === null;
  const lastPage = data?.meta.last_page ?? 1;
  usePageBornee(page, isPlaceholderData ? undefined : data?.meta.last_page, allerPage);
  const stats = data?.meta.stats;
  const ecartees = stats?.ecartees ?? 0;
  // Ce compteur porte sur tout l'espace, pas sur la recherche : on ne le propose que sans recherche.
  const proposerEcartees = personnes === "true" && search === "" && ecartees > 0;

  return (
    <div>
      <PageHeader
        title="Journalistes"
        subtitle={
          <>
            Contacts rédaction ·{" "}
            <span className="font-semibold text-slate-700 tabular-nums dark:text-slate-200">
              <Chiffre valeur={total} enAttente={totalAttendu} />
            </span>{" "}
            {total !== null && total <= 1 ? "journaliste" : "journalistes"}
          </>
        }
        actions={
          <div className="flex flex-col items-end gap-1">
            <FormulaireContactPresse />
            <Button droit="exporter" variant="secondary" size="md" onClick={() => void exportCsv()} disabled={exporting}>
              {exporting ? "Export…" : "Exporter CSV"}
            </Button>
            {/* Relecture A09 : l'export suit la sélection affichée. */}
            <span className="text-sm text-slate-500 md:max-w-xs md:text-right" data-testid="export-journalistes-portee">
              {personnes === "true"
                ? "L’export contient les personnes identifiées, sans les lignes « à vérifier »."
                : personnes === "false"
                  ? "L’export contient uniquement les lignes « à vérifier »."
                  : "L’export contient toutes les lignes."}
            </span>
            {adresse || opposition ? <span className="text-sm text-slate-500 md:max-w-xs md:text-right">L’export suit aussi les filtres « adresse » et « opposition ».</span> : null}
            {opposition === "true" ? <span className="text-sm text-slate-500 md:max-w-xs md:text-right">Une personne opposée n’est jamais exportée : ce fichier serait vide.</span> : null}
          </div>
        }
      />

      <div className="mb-6 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
        <KpiCard tone="sky" label="Total" value={<Chiffre valeur={total} enAttente={totalAttendu} />} sublabel={`Page ${page}`} />
        <KpiCard
          tone="violet"
          label="Avec email"
          value={stats ? stats.avec_email.toLocaleString("fr-FR") : "—"}
          sublabel={stats ? `sur ${stats.total.toLocaleString("fr-FR")}` : "non disponible"}
        />
        <KpiCard
          tone="amber"
          label="Opposés"
          value={stats ? stats.opt_out.toLocaleString("fr-FR") : "—"}
          sublabel={
            stats && stats.ecartees > 0
              ? `${stats.ecartees.toLocaleString("fr-FR")} ligne(s) à vérifier, non comptées`
              : "personnes opposées"
          }
        />
      </div>

      <div className="mb-4 flex flex-wrap items-center gap-2">
        <SearchInput label="Rechercher un journaliste par nom" value={search} onChange={(v) => filtrer({ search: v })} placeholder="Prénom, nom…" className="w-72" />
        <select
          value={personnes}
          onChange={(e) => filtrer({ personnes: e.target.value })}
          aria-label="Type de lignes"
          className="h-9 max-w-full rounded-lg bg-white px-2 pr-7 text-base md:text-sm text-slate-900 ring-1 ring-slate-200 dark:bg-slate-900 dark:text-white dark:ring-slate-700"
        >
          {PERSONNES_OPTIONS.map((o) => (
            <option key={o.value} value={o.value}>{o.label}</option>
          ))}
        </select>
        <select value={adresse} onChange={(e) => filtrer({ adresse: e.target.value })} aria-label="Adresse e-mail connue" className={CLASSE_FILTRE}>
          {ADRESSE_OPTIONS.map((o) => <option key={o.value} value={o.value}>{o.label}</option>)}
        </select>
        <select value={opposition} onChange={(e) => filtrer({ opposition: e.target.value })} aria-label="Opposition" className={CLASSE_FILTRE}>
          {OPPOSITION_OPTIONS.map((o) => <option key={o.value} value={o.value}>{o.label}</option>)}
        </select>
      </div>

      {/* P0-3 — une panne n'est jamais une liste vide. */}
      {error !== null && data === undefined ? (
        <QueryErrorState error={error} contexte="la liste des journalistes" onRetry={() => void refetch()} />
      ) : isLoading || (isPlaceholderData && rows.length === 0) ? (
        <Card className="p-10 text-center text-sm text-slate-500">Chargement…</Card>
      ) : rows.length === 0 ? (
        <EmptyState
          icon={<Mic />}
          title="Aucun journaliste"
          description={
            search !== ""
              ? "Aucun journaliste ne porte ce nom."
              : proposerEcartees
                ? `${ecartees.toLocaleString("fr-FR")} ligne(s) à vérifier ne sont pas montrées : émissions, chaînes ou noms mal découpés.`
                : "Aucun journaliste dans cette liste."
          }
          action={
            proposerEcartees ? (
              <Button variant="secondary" onClick={() => filtrer({ personnes: "false" })}>Voir les lignes à vérifier</Button>
            ) : null
          }
        />
      ) : (
        <Card padding="none" className="overflow-hidden">
          <div role="group" aria-label="Tableau des journalistes" tabIndex={0} className="overflow-x-auto">
            <table className="w-full min-w-[760px] text-sm">
              <thead>
                <tr className="border-b border-slate-200 bg-slate-50/80 text-xs font-semibold tracking-wider text-slate-600 uppercase dark:border-slate-800 dark:bg-slate-900/80 dark:text-slate-400">
                  <th className="px-4 py-3 text-left">Nom</th>
                  <th className="px-4 py-3 text-left">Média</th>
                  <th className="px-4 py-3 text-left">Rôle</th>
                  <th className="px-4 py-3 text-left">Rubrique</th>
                  <th className="px-4 py-3 text-left">Adresse e-mail</th>
                  <th className="px-4 py-3 text-left">Téléphone</th>
                </tr>
              </thead>
              <tbody>
                {rows.map((j) => (
                  <tr key={j.id} className="border-b border-slate-100 last:border-0 hover:bg-slate-50/60 dark:border-slate-800 dark:hover:bg-slate-800/40">
                    <td className="px-4 py-2.5 font-medium text-slate-900 dark:text-white">
                      <Link
                        to="/journalists/$journalistId"
                        params={{ journalistId: String(j.id) }}
                        className="hover:text-brand-600 hover:underline"
                      >
                        {[j.first_name, j.last_name].filter(Boolean).join(" ") || "—"}
                      </Link>
                    </td>
                    <td className="px-4 py-2.5 text-slate-500 dark:text-slate-400">{j.media?.name ?? "—"}</td>
                    <td className="px-4 py-2.5 text-slate-500 dark:text-slate-400">{j.role ? libelleFonction(j.role) : "—"}</td>
                    <td className="px-4 py-2.5 text-slate-500 dark:text-slate-400">{j.beat ?? "—"}</td>
                    <td className="px-4 py-2.5 text-slate-500 dark:text-slate-400">{j.opt_out ? "opposé aux envois" : j.email ?? "—"}</td>
                    <td className="px-4 py-2.5 text-slate-500 dark:text-slate-400">{telephoneAffiche(j)}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </Card>
      )}

      <div className="mt-4 flex items-center justify-between">
        <span className="text-xs text-slate-500">Page {page} / {lastPage}</span>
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
