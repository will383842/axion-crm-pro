/**
 * DOUBLONS À VÉRIFIER (chantier 5, 2026-09-30).
 *
 * `GET /doublons` : les paires de fiches qui se ressemblent (même nom et même
 * code postal, même site…), la fiche qu'on GARDERAIT à gauche, celle qui
 * serait ABSORBÉE à droite. Deux gestes par paire :
 *  - « Fusionner » : la fiche absorbée part à la CORBEILLE (jamais supprimée),
 *    ses personnes, étiquettes, événements et démarches sont rattachés à la
 *    fiche gardée ; la fusion s'annule (voir plus bas) ;
 *  - « Ce ne sont pas des doublons » : la paire n'est plus jamais proposée.
 * Une adresse e-mail partagée ne fait JAMAIS une paire (cabinet comptable,
 * domiciliation) : l'en-tête ne fait que les compter.
 *
 * « Fusions récentes » (`meta.fusions_recentes`, D1) : envoyées au seul compte
 * qui peut supprimer. « Annuler la fusion » ouvre une confirmation qui dit ce
 * qui revient et ce qui ne revient pas. Les plus anciennes s'annulent par
 * `crm:doublons:fusionner --annuler`.
 * Démo (DM1-ATR) : le bilan vient du champ optionnel `meta.bilan`, que le
 * vrai serveur n'envoie pas.
 */
import { useUneFois } from "@/hooks/useUneFois";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { Link } from "@tanstack/react-router";
import { useRef, useState } from "react";
import { toast } from "sonner";

import { CheckCircle2, Copy, MailWarning, X } from "lucide-react";
import { Button } from "@/components/ui/Button";
import { Confirmation } from "@/components/ui/Confirmation";
import { EmptyState } from "@/components/ui/EmptyState";
import { KpiCard } from "@/components/ui/KpiCard";
import { PageHeader } from "@/components/ui/PageHeader";
import { QueryErrorState } from "@/components/ui/QueryErrorState";
import { Skeleton } from "@/components/ui/Skeleton";
import { api } from "@/lib/api";
import { COMPTEURS_A_TRAITER_KEY } from "@/features/a-traiter/compteurs";
import { useProduitsVisibles } from "@/features/socle/produits/useProduits";
import { DialogueAnnulerFusion, type FusionRecente } from "./DialogueAnnulerFusion";

export type FicheDoublon = {
  id: number;
  denomination: string | null;
  siren: string | null;
  identifiant: string | null;
  code_postal: string | null;
  ville: string | null;
  site: string | null;
  source: string | null;
  nb_contacts: number;
  protegee: boolean;
};

export type PaireDoublon = {
  id: number;
  motif: string;
  motif_libelle: string;
  score: number;
  fusion_auto: boolean;
  garde: FicheDoublon;
  absorbee: FicheDoublon;
};

type Liste = {
  data: PaireDoublon[];
  meta: {
    total: number;
    page: number;
    per_page: number;
    par_motif: Record<string, number>;
    adresses_partagees: Record<string, number>;
    motifs: Record<string, string>;
    /** Absent d'un serveur qui ne compte pas ces totaux : aucune carte de bilan. */
    bilan?: {
      a_verifier: number;
      certaines: number;
      fusionnees_ce_mois: number;
      ecartees: number;
      adresses_partagees: number;
    };
    /** Fusions encore annulables, la plus récente d'abord ; absent sans le droit de supprimer. */
    fusions_recentes?: FusionRecente[];
  };
};

const PAR_PAGE = 50;

const NATURES_ADRESSE: Record<string, string> = {
  cabinet_comptable: "cabinet comptable",
  domiciliation: "domiciliation",
  groupe: "groupe ou siège",
  inconnue: "nature inconnue",
};

/** De quoi distinguer deux fiches au même nom : numéro, ville, source. */
function reperes(f: FicheDoublon): string {
  return [
    f.siren ? `SIREN ${f.siren}` : f.identifiant ? `Identifiant ${f.identifiant}` : "Sans SIREN",
    [f.code_postal, f.ville].filter(Boolean).join(" "),
    f.source ? `source ${f.source}` : "",
    `${f.nb_contacts} personne${f.nb_contacts > 1 ? "s" : ""}`,
  ].filter((x) => x !== "").join(" · ");
}

function Fiche({ f, role }: { f: FicheDoublon; role: string }) {
  return (
    <div className="flex flex-col gap-0.5 text-sm">
      <span className="text-xs font-medium tracking-wide text-slate-500 uppercase">{role}</span>
      <Link
        to="/companies/$companyId"
        params={{ companyId: String(f.id) }}
        className="font-medium text-indigo-700 hover:underline"
      >
        {f.denomination ?? `Fiche ${f.id}`}
      </Link>
      <span className="text-slate-600">
        {f.siren
          ? `SIREN ${f.siren}`
          : f.identifiant
            ? `Identifiant ${f.identifiant}`
            : "Sans identifiant"}
      </span>
      <span className="text-slate-600">
        {[f.code_postal, f.ville].filter(Boolean).join(" ") || "Adresse inconnue"}
      </span>
      {f.site && <span className="truncate text-slate-500">{f.site}</span>}
      <span className="text-slate-500">
        {f.nb_contacts} personne{f.nb_contacts > 1 ? "s" : ""}
        {f.source ? ` · source ${f.source}` : ""}
        {f.protegee ? " · protégée" : ""}
      </span>
    </div>
  );
}

export function DoublonsPage() {
  const qc = useQueryClient();
  const [motif, setMotif] = useState("");
  const [page, setPage] = useState(1);

  const { data, isLoading, error, refetch } = useQuery({
    queryKey: ["doublons", motif, page],
    queryFn: async () => {
      const params = new URLSearchParams({ page: String(page), per_page: String(PAR_PAGE) });
      if (motif) params.set("motif", motif);
      return (await api.get<Liste>(`/doublons?${params.toString()}`)).data;
    },
  });

  const erreur = (err: unknown, defaut: string) => {
    const reponse = (err as { response?: { status?: number; data?: { message?: string } } })
      .response;
    if (reponse?.status === 403) return "Votre compte n'a pas le droit de faire ce geste.";
    return reponse?.data?.message ?? defaut;
  };

  const rafraichir = () => {
    void qc.invalidateQueries({ queryKey: COMPTEURS_A_TRAITER_KEY });
    return qc.invalidateQueries({ queryKey: ["doublons"] });
  };

  // D1 : le serveur n'annonce `fusions_recentes` qu'à un compte qui peut supprimer, et seulement les fusions qui s'annulent vraiment.
  const [aAnnuler, setAAnnuler] = useState<FusionRecente | null>(null);
  const refPage = useRef<HTMLDivElement>(null);
  const annulee = async () => {
    await rafraichir();
    setAAnnuler(null);
    toast.success("Fusion annulée : les deux fiches sont rétablies.");
    // Le bouton qui a ouvert la fenêtre a disparu avec sa ligne.
    requestAnimationFrame(() => refPage.current?.focus());
  };

  const annulationOfferte = data?.meta.fusions_recentes !== undefined;
  // Le sur-titre « CRM Pro » ne sert qu'à distinguer les deux produits : sans
  // Envoi (le CRM réel aujourd'hui), l'en-tête reste celui d'avant.
  const envoiVisible = useProduitsVisibles().envoi;

  // Un geste par paire : un double clic partait deux fois, et le second lisait « déjà à la corbeille » après une fusion réussie.
  const uneFois = useUneFois();
  const fusionner = useMutation({
    onSettled: (_r, _e, p) => uneFois.liberer(p.id),
    mutationFn: async (p: PaireDoublon) =>
      (await api.post<{ fusion_id: number }>(`/doublons/${p.id}/fusionner`)).data,
    onSuccess: (r, p) => {
      // Rendue à React Query : le bouton reste grisé jusqu'à ce que la paire fusionnée ait quitté la liste.
      const relue = rafraichir();
      toast.success(
        `Fiches fusionnées (fusion n° ${r.fusion_id}, annulable).`,
        annulationOfferte
          ? { action: { label: "Annuler", onClick: () => setAAnnuler({ id: r.fusion_id, garde: p.garde.denomination, absorbee: p.absorbee.denomination }) } }
          : undefined,
      );
      return relue;
    },
    onError: (err: unknown) => toast.error(erreur(err, "La fusion n'a pas été faite.")),
  });

  const [aFusionner, setAFusionner] = useState<PaireDoublon | null>(null);
  const ignorer = useMutation({
    mutationFn: async (p: PaireDoublon) =>
      (await api.post<{ ok: boolean }>(`/doublons/${p.id}/ignorer`)).data,
    onSuccess: () => {
      void rafraichir();
      toast.success("Paire écartée : elle ne sera plus proposée.");
    },
    onError: (err: unknown) => toast.error(erreur(err, "La paire n'a pas été écartée.")),
  });

  const rows = data?.data ?? [];
  const total = data?.meta.total ?? 0;
  const pages = Math.max(1, Math.ceil(total / PAR_PAGE));
  const motifs = data?.meta.motifs ?? {};
  const adresses = Object.entries(data?.meta.adresses_partagees ?? {});
  const bilan = data?.meta.bilan;
  const fusionsRecentes = data?.meta.fusions_recentes ?? [];
  const occupe = fusionner.isPending || ignorer.isPending;
  const echec = error !== null && data === undefined;

  return (
    <div ref={refPage} tabIndex={-1} role="group" aria-label="Doublons à vérifier et fusions récentes" className="focus:outline-none">
      <PageHeader
        title="Doublons à vérifier"
        surTitre={envoiVisible ? "CRM Pro" : undefined}
        subtitle="Des fiches qui se ressemblent. Fusionner met la fiche de droite à la corbeille (jamais supprimée) et rattache tout à celle de gauche ; une fusion peut s'annuler."
      />

      {bilan && (
        <div className="mb-4 grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
          <KpiCard
            label="Paires à vérifier"
            value={bilan.a_verifier}
            sublabel={`dont ${bilan.certaines} certaine${bilan.certaines > 1 ? "s" : ""}`}
            tone="amber"
            icon={<Copy />}
          />
          <KpiCard
            label="Fusionnées ce mois"
            value={bilan.fusionnees_ce_mois}
            sublabel="toutes annulables"
            tone="emerald"
            icon={<CheckCircle2 />}
          />
          <KpiCard label="Écartées" value={bilan.ecartees} sublabel="jamais reproposées" tone="slate" icon={<X />} />
          <KpiCard
            label="Adresses partagées"
            value={bilan.adresses_partagees}
            sublabel="jamais fusionnées"
            tone="sky"
            icon={<MailWarning />}
          />
        </div>
      )}

      {adresses.length > 0 && (
        <p className="mb-4 text-sm text-slate-600">
          Adresses e-mail partagées par plusieurs fiches (jamais fusionnées pour autant) :{" "}
          {adresses.map(([nature, n]) => `${n} ${NATURES_ADRESSE[nature] ?? nature}`).join(", ")}.
        </p>
      )}

      <label className="mb-4 flex max-w-md flex-col gap-1 text-xs font-medium text-slate-600">
        Motif
        <select
          value={motif}
          onChange={(e) => {
            setMotif(e.target.value);
            setPage(1);
          }}
          className="h-11 rounded-md border border-slate-300 bg-white px-2 text-sm text-slate-800 md:h-9"
        >
          <option value="">Tous</option>
          {Object.entries(motifs).map(([valeur, libelle]) => (
            <option key={valeur} value={valeur}>
              {libelle} ({data?.meta.par_motif[valeur] ?? 0})
            </option>
          ))}
        </select>
      </label>

      {isLoading && (
        <div className="flex flex-col gap-3" aria-hidden="true">
          {[0, 1, 2].map((i) => (
            <Skeleton key={i} className="h-40 w-full rounded-lg" />
          ))}
        </div>
      )}
      {echec && (
        <QueryErrorState
          error={error}
          contexte="la file des doublons"
          onRetry={() => void refetch()}
        />
      )}
      {!isLoading && !echec && rows.length === 0 && (
        <EmptyState
          icon={<CheckCircle2 className="text-emerald-600" />}
          title="Aucun doublon à vérifier"
          description="Tout est en ordre : aucune paire de fiches n’attend votre décision."
        />
      )}

      <ul className="flex flex-col gap-3">
        {rows.map((p) => (
          <li
            key={p.id}
            className="rounded-lg border border-slate-200 bg-white p-4"
            data-testid={`paire-${p.id}`}
          >
            <p className="mb-3 text-sm font-medium text-slate-800">
              {p.motif_libelle}
              {p.fusion_auto && (
                <span className="ml-2 rounded bg-emerald-50 px-1.5 py-0.5 text-xs text-emerald-700">
                  preuve certaine
                </span>
              )}
            </p>
            <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
              <Fiche f={p.garde} role="Fiche gardée" />
              <Fiche f={p.absorbee} role="Fiche absorbée (corbeille)" />
            </div>
            <div className="mt-3 flex flex-wrap gap-2">
              <Button
                droit="supprimer"
                variant="secondary"
                disabled={occupe}
                className="max-md:h-11"
                onClick={() => setAFusionner(p)}
              >
                Fusionner
              </Button>
              <Button
                droit="modifier"
                variant="secondary"
                disabled={occupe}
                className="max-md:h-11"
                onClick={() => ignorer.mutate(p)}
              >
                Ce ne sont pas des doublons
              </Button>
            </div>
          </li>
        ))}
      </ul>

      {fusionsRecentes.length > 0 && (
        <section className="mt-6" aria-label="Fusions récentes">
          <h2 className="text-lg font-bold text-slate-900">Fusions récentes</h2>
          <p className="mb-2 text-sm text-slate-600">Les plus récentes qui peuvent encore être annulées, 20 au plus.</p>
          <ul className="flex flex-col gap-2">
            {fusionsRecentes.map((f) => (
              <li
                key={f.id}
                className="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-slate-200 bg-white p-3 text-sm"
              >
                <span className="min-w-0 break-words">
                  Fusion n° {f.id}
                  {f.faite_le ? ` du ${new Date(f.faite_le).toLocaleDateString("fr-FR")}` : ""} : « {f.absorbee ?? "Fiche"} » est à la corbeille, tout est rattaché à «{" "}
                  {f.garde ?? "Fiche"} ».
                </span>
                <Button
                  droit="supprimer"
                  variant="secondary"
                  disabled={occupe}
                  className="max-md:h-11"
                  onClick={() => setAAnnuler(f)}
                  aria-label={`Annuler la fusion n° ${f.id}`}
                >
                  Annuler la fusion
                </Button>
              </li>
            ))}
          </ul>
        </section>
      )}

      {aFusionner && (
        <Confirmation
          titre="Fusionner ces deux fiches ?"
          libelle="Fusionner"
          enCours={fusionner.isPending}
          horsLigne={fusionner.isPaused}
          onFermer={() => setAFusionner(null)}
          onConfirmer={() => uneFois.lancer(() => fusionner.mutate(aFusionner, { onSettled: () => setAFusionner(null) }), aFusionner.id)}
        >
          {([["Fiche gardée", aFusionner.garde], ["Fiche mise à la corbeille", aFusionner.absorbee]] as const).map(([role, f]) => (
            <p key={role}>
              <span className="block text-xs font-medium text-slate-500">{role}</span>
              <strong>{f.denomination ?? `Fiche ${f.id}`}</strong>
              <span className="block text-slate-600">{reperes(f)}</span>
            </p>
          ))}
          <p>Tout sera rattaché à la fiche gardée. La fusion pourra s’annuler.</p>
        </Confirmation>
      )}

      {aAnnuler && (
        <DialogueAnnulerFusion fusion={aAnnuler} messageErreur={erreur} onFermer={() => setAAnnuler(null)} onAnnulee={annulee} />
      )}

      {pages > 1 && (
        <div className="mt-4 flex items-center gap-3 text-sm">
          <button
            type="button"
            disabled={page <= 1}
            onClick={() => setPage((n) => n - 1)}
            className="rounded border px-2 py-1 disabled:opacity-50"
          >
            Précédente
          </button>
          <span>
            Page {page} sur {pages} — {total} paire{total > 1 ? "s" : ""}
          </span>
          <button
            type="button"
            disabled={page >= pages}
            onClick={() => setPage((n) => n + 1)}
            className="rounded border px-2 py-1 disabled:opacity-50"
          >
            Suivante
          </button>
        </div>
      )}
    </div>
  );
}
