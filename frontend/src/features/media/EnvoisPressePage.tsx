import { Send } from 'lucide-react';
import { useState } from "react";
import { Link } from "@tanstack/react-router";
import { useQuery } from "@tanstack/react-query";
import { classesBouton, Card, EmptyState, Input, KpiCard, PageHeader, QueryErrorState, Spinner } from "@/components/ui";
import { useProduits } from "@/features/socle/produits/useProduits";
import { useMesPermissions } from "@/lib/permissions";
import { useAntiRebond } from "@/hooks/useAntiRebond";
import { usePageBornee } from "@/hooks/useEtatListe";
import { Pagination } from "@/features/companies/components/Pagination";
import { api } from "@/lib/api";
import { dateFr, libelleKind } from "./JournalPresse";

/**
 * REGISTRE DES ENVOIS PRESSE — « à qui a-t-on envoyé quoi, et quand ».
 *
 * ── Ce que cet écran n'est PAS ─────────────────────────────────────────────
 * Ce n'est pas la liste d'une table `communiques_envoyes` : cette table
 * n'existe pas, et c'est délibéré. L'écran LIT la timeline unifiée
 * (`activities`), filtrée sur les natures presse. Conséquence directe et
 * voulue : le suivi demandé pour la presse vaut du même coup pour tous les
 * contacts du CRM, puisque c'est le même registre.
 *
 * ── Deux colonnes plutôt qu'une ────────────────────────────────────────────
 * « Cible » dit à QUI c'est parti (une rédaction, ou une personne). « Rédaction »
 * dit à quel TITRE. Les fondre ferait disparaître l'information la plus utile
 * pour décider d'une relance : savoir qu'on a déjà écrit trois fois au même
 * journal, par trois personnes différentes.
 */
interface EnvoiItem {
  id: number;
  kind: string | null;
  title: string | null;
  content: string | null;
  occurred_at: string | null;
  created_at: string | null;
  subject_type: string;
  subject_id: number;
  cible: string;
  cible_type: "redaction" | "journaliste";
  /** `null` = rattachement de la personne à sa rédaction encore à faire. */
  redaction: string | null;
}

interface EnvoisResponse {
  data: EnvoiItem[];
  meta: {
    total: number;
    per_page: number;
    current_page: number;
    last_page: number;
    /**
     * Compteurs du trimestre. Annoncés par le serveur de démonstration ; le
     * vrai serveur ne les envoie pas encore : tant qu'ils manquent, la bande
     * n'est pas affichée (jamais de zéros inventés).
     */
    communiques?: number;
    relances?: number;
    reponses?: number;
    retombees?: number;
    retombees_semaine?: number;
  };
}

/**
 * Pastilles de la maquette. « Appel » reste absent : le serveur ne le range pas dans le registre presse
 * (registre vide sans explication) — ESCALADE dans la PR.
 */
const PASTILLES: Array<{ value: string; libelle: string }> = [
  { value: "", libelle: "Tout" },
  { value: "press_release_sent", libelle: "Communiqué" },
  { value: "press_followup", libelle: "Relance" },
  { value: "press_reply", libelle: "Réponse" },
  { value: "press_coverage", libelle: "Retombée" },
  { value: "linkedin_message", libelle: "LinkedIn" },
];

export function EnvoisPressePage() {
  // « Envoyer un communiqué » ouvre une campagne d'Envoi : seulement si le
  // produit Envoi est actif pour cet espace (absent en production).
  const produits = useProduits();
  // Créer une campagne est réservé par le serveur (`workspaces.manage`) : pas de bouton qui mènerait à un refus.
  const { refuse } = useMesPermissions();
  const [kind, setKind] = useState<string>("");
  const [q, setQ] = useState("");
  const [page, setPage] = useState(1);
  const recherche = useAntiRebond(q.trim());

  const { data, error, refetch, isLoading, isPlaceholderData } = useQuery<EnvoisResponse>({
    queryKey: ["presse-envois", kind, recherche, page],
    placeholderData: (avant) => avant,
    queryFn: async () => {
      const params = new URLSearchParams({ page: String(page) });
      if (kind) params.set("kind", kind);
      if (recherche) params.set("q", recherche);
      const r = await api.get<EnvoisResponse>(`/presse/envois?${params.toString()}`);
      return r.data;
    },
  });
  const isError = error !== null && data === undefined;
  usePageBornee(page, isPlaceholderData ? undefined : data?.meta.last_page, setPage);

  return (
    <div>
      <PageHeader
        title="Envois et retombées"
        subtitle="Ce qui est parti à la presse, à qui, et quand — envois, relances, réponses et retombées."
        actions={
          produits.envoi === "actif" && !refuse("gererEspace") ? (
            <Link to="/envoi/campagnes/nouvelle" className={classesBouton()}>Envoyer un communiqué</Link>
          ) : undefined
        }
      />

      {data?.meta.communiques !== undefined ? (
        <div className="mb-4 grid grid-cols-2 gap-3 lg:grid-cols-4" data-testid="compteurs-communiques">
          <KpiCard tone="sky" label="Communiqués envoyés" value={data.meta.communiques} sublabel="ce trimestre" />
          <KpiCard tone="amber" label="Relances" value={data.meta.relances ?? 0} />
          <KpiCard tone="violet" label="Réponses reçues" value={data.meta.reponses ?? 0} />
          <KpiCard
            tone="emerald"
            label="Retombées publiées"
            value={data.meta.retombees ?? 0}
            sublabel={data.meta.retombees_semaine ? `+${data.meta.retombees_semaine} cette semaine` : "publiées"}
          />
        </div>
      ) : null}

      <div className="mb-4 flex flex-wrap items-center gap-3">
        <div role="radiogroup" aria-label="Geste" className="flex flex-wrap gap-2">
          {PASTILLES.map((p) => (
            <button
              key={p.value}
              type="button"
              role="radio"
              aria-checked={kind === p.value}
              onClick={() => { setKind(p.value); setPage(1); }}
              className={`min-h-9 rounded-full border px-3 text-sm font-medium ${kind === p.value ? "border-brand-600 bg-brand-600 text-white" : "border-slate-300 bg-white text-slate-700 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-200"}`}
            >
              {p.libelle}
            </button>
          ))}
        </div>
        <Input
          aria-label="Recherche"
          value={q}
          onChange={(e) => { setQ(e.target.value); setPage(1); }}
          placeholder="Rechercher dans l'objet de l'envoi…"
          className="max-w-xs"
        />
        {data ? <span className="text-sm text-slate-500">{data.meta.total.toLocaleString("fr-FR")} {data.meta.total > 1 ? "envois" : "envoi"} au total</span> : null}
      </div>

      {isLoading ? (
        <div className="flex h-64 items-center justify-center">
          <Spinner />
        </div>
      ) : isError ? (
        <QueryErrorState error={error} contexte="les envois consignés" onRetry={() => void refetch()} />
      ) : !data || data.data.length === 0 ? (
        <EmptyState
          icon={<Send />}
          title={kind !== "" || recherche !== "" ? "Aucun envoi ne correspond" : "Aucun envoi consigné"}
          description="Les envois se consignent depuis la fiche d'une rédaction ou d'un journaliste. Ils apparaîtront ici."
        />
      ) : (
        <Card padding="none" className="overflow-hidden">
          <div role="group" aria-label="Tableau des envois" tabIndex={0} className="overflow-x-auto">
          <table className="w-full min-w-[720px] text-sm">
            <thead>
              <tr className="border-b border-slate-200 text-xs uppercase text-slate-500 dark:border-slate-800">
                <th className="px-4 py-2 text-left">Date</th>
                <th className="px-4 py-2 text-left">Geste</th>
                <th className="px-4 py-2 text-left">Cible</th>
                <th className="px-4 py-2 text-left">Rédaction</th>
                <th className="px-4 py-2 text-left">Objet</th>
              </tr>
            </thead>
            <tbody>
              {data.data.map((e) => (
                <tr key={e.id} className="border-b border-slate-100 dark:border-slate-800">
                  <td className="px-4 py-2 whitespace-nowrap text-slate-500 tabular-nums">
                    {dateFr(e.occurred_at ?? e.created_at)}
                  </td>
                  <td className="px-4 py-2 whitespace-nowrap">{libelleKind(e.kind)}</td>
                  <td className="px-4 py-2">
                    {e.cible_type === "redaction" ? (
                      <Link
                        to="/media/$mediaId"
                        params={{ mediaId: String(e.subject_id) }}
                        className="font-medium text-brand-600 hover:underline dark:text-brand-400"
                      >
                        {e.cible}
                      </Link>
                    ) : (
                      <Link
                        to="/journalists/$journalistId"
                        params={{ journalistId: String(e.subject_id) }}
                        className="font-medium text-brand-600 hover:underline dark:text-brand-400"
                      >
                        {e.cible}
                      </Link>
                    )}
                  </td>
                  <td className="px-4 py-2 text-slate-500">
                    {e.redaction ?? (
                      // Ambre, comme sur la fiche journaliste : un rattachement
                      // en attente est un arbitrage à rendre, pas une absence.
                      <span className="rounded bg-amber-100 px-1.5 py-0.5 text-xs font-semibold text-amber-700 dark:bg-amber-900/40 dark:text-amber-300">
                        à rattacher
                      </span>
                    )}
                  </td>
                  <td className="px-4 py-2 text-slate-700 dark:text-slate-200">{e.title ?? "—"}</td>
                </tr>
              ))}
            </tbody>
          </table>
          </div>
        </Card>
      )}
      <Pagination page={page} lastPage={data?.meta.last_page ?? 1} total={data?.meta.total} onChange={setPage} />
    </div>
  );
}
