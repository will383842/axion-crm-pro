/**
 * FICHE D'UN ÉVÉNEMENT — ce qu'on sait de l'événement, ses organisateurs, et
 * la démarche de Will (participation, intervention, relance, note) avec son
 * historique daté.
 *
 * Les coordonnées des personnes ne s'affichent pas ici : elles vivent sur la
 * fiche de l'organisateur, qui applique déjà le masquage selon le rôle.
 */
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { Link, useParams } from "@tanstack/react-router";
import { useState, type ReactNode } from "react";
import { toast } from "sonner";

import { PageHeader } from "@/components/ui/PageHeader";
import { FicheModifieeAilleurs, QueryErrorState, useAvantDePerdre } from "@/components/ui";
import { api, qualifierErreur } from "@/lib/api";
import { enteteVersion, estConflitDeVersion } from "@/lib/version";
import { COMPTEURS_A_TRAITER_KEY } from "@/features/a-traiter/compteurs";
import { NoteMasquee, RelanceEnLecture } from "./RelanceEnLecture";
import { rechercheDeLaListe } from "@/hooks/useEtatListe";
import { useMesPermissions } from "@/lib/permissions";

import type { EvenementResume } from "./EvenementsPage";
import { Pastille } from "./Pastille";
import {
  APPELS,
  ETAPES,
  INTERVENTIONS,
  NATURES,
  PARTICIPATIONS,
  REGIONS,
  TYPES,
  libelle,
  quand,
  jour,
  lienSite,
  lienSur,
  tonIntervention,
} from "./libelles";
import { AvisCoordonnees } from '@/components/ui/AvisCoordonnees';

type Organisateur = {
  id: number;
  denomination: string | null;
  entity_nature: string | null;
  city: string | null;
  website: string | null;
  contact_form_url: string | null;
};

type Fiche = Omit<EvenementResume, "organisateurs"> & {
  lieu: string | null;
  public_vise: string | null;
  taille: string | null;
  prix: string | null;
  lien_evenement: string | null;
  lien_inscription: string | null;
  appel_intervenants_limite: string | null;
  source_url: string | null;
  notes: string | null;
  demarche_note: string | null;
  /** Ce compte ne voit pas la note : elle vaut alors `null`, qu'elle existe (`_presente`) ou non. */
  demarche_note_masquee?: boolean;
  demarche_note_presente?: boolean;
  organisateurs: Organisateur[];
    /** t3 — à renvoyer en `If-Match` avec une modification. */
  version?: string | null;
  historique: { id: number; kind: string; occurred_at: string }[];
};

type Demarche = {
  participation: string;
  intervention: string;
  prochaine_relance_at: string | null;
  demarche_note: string | null;
};

/** La saisie garde la version de la fiche au PREMIER changement (t3) : une relecture ne l’efface pas et ne la rajeunit pas. */
type Saisie = Demarche & { version?: string | null | undefined };

function Ligne({ label, children }: { label: string; children: ReactNode }) {
  return (
    <div className="grid grid-cols-3 gap-2 py-1.5 text-sm">
      <dt className="text-slate-500">{label}</dt>
      <dd className="col-span-2 text-slate-800">{children}</dd>
    </div>
  );
}

function Lien({ href, children }: { href: string | null; children: ReactNode }) {
  const sur = lienSur(href);
  if (!sur) return <>—</>;
  return (
    <a
      href={sur}
      target="_blank"
      rel="noreferrer noopener"
      className="text-sky-700 hover:underline"
    >
      {children}
    </a>
  );
}

/** « 2026-12-28 » : la forme d'un champ date. */
const JOUR_DE_PARIS = new Intl.DateTimeFormat("en-CA", { timeZone: "Europe/Paris", year: "numeric", month: "2-digit", day: "2-digit" });

export function EvenementDetailPage() {
  const { eventId } = useParams({ strict: false });
  const qc = useQueryClient();
  const lectureSeule = useMesPermissions().refuse("modifier");

  const {
    data: e,
    isLoading,
    error,
    refetch,
  } = useQuery({
    queryKey: ["evenement", eventId],
    enabled: Boolean(eventId),
    queryFn: async () => (await api.get<Fiche>(`/evenements/${eventId}`)).data,
  });

  const [saisie, setForm] = useState<Saisie | null>(null);
  const lue: Saisie | null = e
    ? {
        participation: e.participation,
        intervention: e.intervention,
        prochaine_relance_at: e.prochaine_relance_at ? e.prochaine_relance_at.slice(0, 10) : null,
        demarche_note: e.demarche_note,
        version: e.version,
      }
    : null;
  const form = saisie ?? lue;
  // Avertir sans bloquer : une date passée peut être voulue. Le jour est celui de Paris, comme au serveur.
  const relancePassee = Boolean(saisie?.prochaine_relance_at && saisie.prochaine_relance_at !== lue?.prochaine_relance_at && saisie.prochaine_relance_at < JOUR_DE_PARIS.format(new Date()));

  useAvantDePerdre(!lectureSeule && saisie !== null && lue !== null && (saisie.participation !== lue.participation || saisie.intervention !== lue.intervention
    || saisie.prochaine_relance_at !== lue.prochaine_relance_at || (saisie.demarche_note ?? '') !== (lue.demarche_note ?? '')));

  const enregistrer = useMutation({
    mutationFn: async ({ version, demarche_note, ...d }: Saisie) => {
      // Une note masquée n'est pas une note vide : elle ne repart pas.
      const corps = e?.demarche_note_masquee ? d : { ...d, demarche_note };
      return (await api.patch<Fiche>(`/evenements/${eventId}/demarche`, corps, enteteVersion(version))).data;
    },
    onSuccess: (fiche, envoye) => {
      qc.setQueryData(["evenement", eventId], fiche);
      // Ce qui a été tapé pendant l’envoi reste, sur la version qui vient d’être écrite.
      setForm((s) => (s === null || s === envoye ? null : { ...s, version: fiche.version }));
      void qc.invalidateQueries({ queryKey: ["evenements"] });
      void qc.invalidateQueries({ queryKey: ["evenements-entreprise"] });
      // La date de relance fait entrer ou sortir l'événement de « Événements à
      // relancer » (accueil) : le compteur suit, comme après un geste sur les
      // doublons ou l'arbitrage. Le serveur a déjà oublié son cache.
      void qc.invalidateQueries({ queryKey: COMPTEURS_A_TRAITER_KEY });
      toast.success("Démarche enregistrée");
    },
    onError: (err: unknown) => {
      if (estConflitDeVersion(err)) return;
      const statut = (err as { response?: { status?: number } }).response?.status;
      toast.error(
        statut === 403
          ? "Votre compte n'a pas le droit de modifier la démarche."
          : "La démarche n'a pas été enregistrée.",
      );
    },
  });

  const recharger = useMutation({
    mutationFn: () => refetch({ throwOnError: true }),
    onSuccess: () => {
      setForm(null);
      enregistrer.reset();
    },
  });

  if (isLoading) return <p className="text-sm text-slate-500">Chargement…</p>;
  // Une panne ou un refus ne prouve pas que la fiche n'existe pas : « introuvable » est réservé au vrai 404.
  if (!e && error !== null && qualifierErreur(error).nature !== "introuvable")
    return <QueryErrorState error={error} contexte="la fiche de cet événement" onRetry={() => void refetch()} />;
  if (!e)
    return <p className="text-sm text-red-600">Événement introuvable.</p>;

  return (
    <div>
      <p className="mb-2 text-sm">
        <Link to="/evenements" search={rechercheDeLaListe("/evenements")} className="text-sky-700 hover:underline">
          ← Tous les événements
        </Link>
      </p>
      <PageHeader
        title={e.nom}
        subtitle={`${libelle(TYPES, e.type)} · ${quand(e)}${e.ville ? ` · ${e.ville}` : ""}`}
      />

      <div className="grid gap-6 lg:grid-cols-3">
        <div className="space-y-6 lg:col-span-2">
          <section className="rounded-lg border border-slate-200 p-4">
            <h2 className="mb-2 text-sm font-semibold text-slate-500 uppercase">L'événement</h2>
            <dl>
              <Ligne label="Quand">
                {quand(e)}
                {e.heure ? ` · ${e.heure}` : ""}
              </Ligne>
              <Ligne label="Où">
                {[e.lieu, e.ville, e.departement_code, e.region ? libelle(REGIONS, e.region) : null]
                  .filter(Boolean)
                  .join(" · ") || "—"}
              </Ligne>
              <Ligne label="Public">{e.public_vise ?? "—"}</Ligne>
              <Ligne label="Taille">{e.taille ?? "—"}</Ligne>
              <Ligne label="Prix">{e.prix ?? "—"}</Ligne>
              <Ligne label="Appel à intervenants">
                {libelle(APPELS, e.appel_intervenants)}
                {e.appel_intervenants_limite
                  ? ` · limite ${new Date(`${e.appel_intervenants_limite}T12:00:00`).toLocaleDateString("fr-FR")}`
                  : ""}
              </Ligne>
              <Ligne label="Page de l'événement">
                <Lien href={e.lien_evenement}>Ouvrir</Lien>
              </Ligne>
              <Ligne label="Inscription">
                <Lien href={e.lien_inscription}>S'inscrire</Lien>
              </Ligne>
              <Ligne label="Vérifié">
                {e.verifie ? "Oui" : "Non — à vérifier avant tout contact"}
              </Ligne>
              {e.notes ? <Ligne label="Notes du sourcing">{e.notes}</Ligne> : null}
            </dl>
          </section>

          <section className="rounded-lg border border-slate-200 p-4">
            <h2 className="mb-2 text-sm font-semibold text-slate-500 uppercase">Organisateurs</h2>
            {e.organisateurs.length === 0 ? (
              <p className="text-sm text-slate-500">Aucun organisateur relié.</p>
            ) : (
              <ul className="divide-y divide-slate-100">
                {e.organisateurs.map((o) => (
                  <li key={o.id} className="py-2 text-sm">
                    <Link
                      to="/companies/$companyId"
                      params={{ companyId: String(o.id) }}
                      className="font-medium text-sky-700 hover:underline"
                    >
                      {o.denomination ?? `Organisateur #${o.id}`}
                    </Link>
                    <span className="ml-2 text-slate-500">
                      {libelle(NATURES, o.entity_nature)}
                      {o.city ? ` · ${o.city}` : ""}
                    </span>
                    <div className="mt-1 flex gap-4 text-xs">
                      {o.website ? <Lien href={lienSite(o.website)}>Site</Lien> : null}
                      {o.contact_form_url ? (
                        <Lien href={o.contact_form_url}>Formulaire de contact</Lien>
                      ) : null}
                      <span className="text-slate-500">
                        Contacts : sur la fiche de l'organisateur
                      </span>
                    </div>
                  </li>
                ))}
              </ul>
            )}
          </section>
        </div>

        <aside className="space-y-6">
          <section className="rounded-lg border border-slate-200 p-4">
            <h2 className="mb-3 text-sm font-semibold text-slate-500 uppercase">Ma démarche</h2>
            <div className="mb-3 flex gap-2">
              <Pastille ton="gris">{libelle(PARTICIPATIONS, e.participation)}</Pastille>
              <Pastille ton={tonIntervention(e.intervention)}>
                {libelle(INTERVENTIONS, e.intervention)}
              </Pastille>
            </div>
            {lectureSeule && <RelanceEnLecture relance={e.prochaine_relance_at} note={e.demarche_note} notePresente={e.demarche_note_presente} />}
            {estConflitDeVersion(enregistrer.error) && (
              <div className="mb-3">
                <FicheModifieeAilleurs enCours={recharger.isPending} onRecharger={() => recharger.mutate()} />
              </div>
            )}
            {form && !lectureSeule && (
              <form
                className="space-y-3"
                onSubmit={(ev) => {
                  ev.preventDefault();
                  enregistrer.mutate(form);
                }}
              >
                <label className="flex flex-col gap-1 text-xs font-medium text-slate-600">
                  Ma participation
                  <select
                    value={form.participation}
                    onChange={(ev) => setForm({ ...form, participation: ev.target.value })}
                    className="rounded-md border border-slate-300 bg-white px-2 py-1.5 text-base md:text-sm"
                  >
                    {PARTICIPATIONS.map((o) => (
                      <option key={o.value} value={o.value}>
                        {o.label}
                      </option>
                    ))}
                  </select>
                </label>
                <label className="flex flex-col gap-1 text-xs font-medium text-slate-600">
                  Intervention
                  <select
                    value={form.intervention}
                    onChange={(ev) => setForm({ ...form, intervention: ev.target.value })}
                    className="rounded-md border border-slate-300 bg-white px-2 py-1.5 text-base md:text-sm"
                  >
                    {INTERVENTIONS.map((o) => (
                      <option key={o.value} value={o.value}>
                        {o.label}
                      </option>
                    ))}
                  </select>
                </label>
                <label className="flex flex-col gap-1 text-xs font-medium text-slate-600">
                  Prochaine relance
                  <input
                    type="date"
                    value={form.prochaine_relance_at ?? ""}
                    onChange={(ev) =>
                      setForm({ ...form, prochaine_relance_at: ev.target.value || null })
                    }
                    aria-describedby={relancePassee ? "relance-passee" : undefined}
                    className="rounded-md border border-slate-300 px-2 py-1.5 text-base md:text-sm"
                  />
                </label>
                {relancePassee ? (
                  <p id="relance-passee" role="status" className="text-sm md:text-xs text-amber-800">Cette date est déjà passée : l’événement sera tout de suite « à relancer ».</p>
                ) : null}
                {e?.demarche_note_masquee ? (
                  <NoteMasquee presente={e.demarche_note_presente} />
                ) : (
                  <label className="flex flex-col gap-1 text-xs font-medium text-slate-600">
                    Note (jamais de coordonnées : elles vont sur la fiche contact)
                    <textarea
                      value={form.demarche_note ?? ""}
                      onChange={(ev) => setForm({ ...form, demarche_note: ev.target.value || null })}
                      rows={4}
                      maxLength={5000}
                      className="rounded-md border border-slate-300 px-2 py-1.5 text-base md:text-sm"
                    />
                    <AvisCoordonnees texte={form.demarche_note} />
                  </label>
                )}
                <button
                  type="submit"
                  disabled={enregistrer.isPending}
                  className="w-full rounded-md bg-slate-900 px-3 py-2 text-sm font-medium text-white disabled:opacity-50"
                >
                  {enregistrer.isPending ? "Enregistrement…" : "Enregistrer"}
                </button>
              </form>
            )}
          </section>

          <section className="rounded-lg border border-slate-200 p-4">
            <h2 className="mb-2 text-sm font-semibold text-slate-500 uppercase">Historique</h2>
            {e.historique.length === 0 ? (
              <p className="text-sm text-slate-500">Aucune étape franchie pour l'instant.</p>
            ) : (
              <ol className="space-y-1.5 text-sm">
                {e.historique.map((h) => (
                  <li key={h.id} className="flex justify-between gap-2">
                    <span className="text-slate-800">{ETAPES[h.kind] ?? h.kind}</span>
                    <span className="text-slate-500">{jour(h.occurred_at)}</span>
                  </li>
                ))}
              </ol>
            )}
          </section>
        </aside>
      </div>
    </div>
  );
}
