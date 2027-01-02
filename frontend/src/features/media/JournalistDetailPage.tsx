import { useState } from 'react';
import { Mic } from 'lucide-react';
import { Link, useParams } from "@tanstack/react-router";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { toast } from "sonner";
import { Button, classesBouton, Card, EmptyState, LinkedinMasque, Modal, PageHeader, QueryErrorState, Spinner, StatusPill } from "@/components/ui";
import { api, messageApiLisible, qualifierErreur } from "@/lib/api";
import { rechercheDeLaListe } from "@/hooks/useEtatListe";
import { useMesPermissions } from "@/lib/permissions";
// Saisie et historique viennent du panneau partagé : cette page n'en détient
// plus de copie. Cf. l'en-tête de `JournalPresse.tsx`.
import { motSource } from "./libelles";
import { FormulaireContactPresse } from "./FormulaireContactPresse";
import { ConsignerEchange, HistoriqueEchanges, dateFr, type TimelineItem } from "./JournalPresse";

/**
 * Fiche d'un contact presse : qui il est, par quelle porte on l'atteint, et
 * TOUT ce qu'on lui a envoyé ou qu'on s'est dit.
 *
 * Deux partis pris d'affichage, qui ne sont pas cosmétiques :
 *
 *  1. **La porte d'accès est affichée en haut, en couleur, avec sa conséquence
 *     écrite.** Trois contacts sur quatre ne doivent PAS recevoir de mailing —
 *     un contact d'émission TV se joint par sa production, sinon il est brûlé.
 *     Ranger cette information dans un tableau de détails la rendrait
 *     consultable ; la mettre en tête la rend impossible à manquer.
 *
 *  2. **Un média non rattaché le DIT.** `media_raw` sans `media_id` s'affiche
 *     comme « à rattacher », pas comme un nom de média ordinaire. Sans ce
 *     signal, une chaîne brute (« Chroniqueur BFM Business, CEO Le Crayon
 *     Groupe ») passerait pour une rédaction identifiée, et personne ne
 *     saurait qu'il reste un arbitrage à rendre.
 */

interface JournalistDetail {
  id: number;
  first_name: string | null;
  last_name: string | null;
  role: string | null;
  beat: string | null;
  email: string | null;
  phone: string | null;
  /** Peut-on l'appeler ? Le numéro peut avoir été opposé par un confrère : sa fiche, elle, n'est alors pas opposée. */
  etat_telephone?: "ouvert" | "oppose" | "inconnu";
  opt_out: boolean;
  media_id: number | null;
  media_raw: string | null;
  media?: { id: number; name: string } | null;
  acces: string | null;
  linkedin_slug: string | null;
  /** Le profil existe, mais ce compte ne voit pas les coordonnées (le lien vaut alors `null`). */
  linkedin_masque?: boolean;
  lien_linkedin: string;
  lien_linkedin_le: string | null;
  priorite: number | null;
  score: number | null;
  abonnes: number | null;
  media_portee_raw: string | null;
  media_support_raw: string | null;
  collecte_le: string | null;
  source: string | null;
  source_url: string | null;
}

interface ShowResponse {
  data: JournalistDetail;
  timeline: TimelineItem[];
}

/** Ce que chaque porte d'accès AUTORISE — la conséquence, pas l'étiquette. */
const ACCES: Record<string, { label: string; consequence: string; diffusable: boolean }> = {
  email_redaction: {
    label: "Adresse e-mail de la rédaction",
    consequence: "Diffusable par mailing.",
    diffusable: true,
  },
  redaction_prod: {
    label: "Rédaction / production",
    consequence: "NE PAS envoyer en direct — passer par la production de l'émission.",
    diffusable: false,
  },
  linkedin_direct: {
    label: "LinkedIn direct",
    consequence: "Pas d'email. Message envoyé à la main, puis consigné ici.",
    diffusable: false,
  },
  a_qualifier: {
    label: "À qualifier",
    consequence: "Rédaction non identifiée — hors diffusion tant que ce n'est pas tranché.",
    diffusable: false,
  },
};

const LIENS: Record<string, string> = {
  inconnu: "Jamais vérifié",
  non_connecte: "Pas en relation",
  demande_envoyee: "Demande envoyée, sans réponse",
  connecte: "En relation (1er)",
  abonne: "Abonné seulement",
  refuse: "Demande déclinée",
};

/** Le serveur a répondu « non » (4xx) : rien n'est écrit. Panne ou silence : on ne sait pas, et on le dit. */
function echecLisible(erreur: unknown): string {
  const reponse = (erreur as { response?: { status?: number; data?: { error?: string } } }).response;
  const statut = reponse?.status;
  if (statut === undefined || statut >= 500) {
    return "L’opposition n’est pas confirmée : le serveur n’a pas répondu. Réessayez, l’enregistrer deux fois est sans risque.";
  }
  const code = reponse?.data?.error;
  let raison = messageApiLisible(erreur) ?? "Le serveur l’a refusée.";
  if (statut === 401 || statut === 419 || code === "two_factor_required") {
    raison = "Votre session a expiré : reconnectez-vous dans un autre onglet, puis réessayez.";
  } else if (statut === 403) {
    raison = "Votre compte n’a pas ce droit : transmettez-la tout de suite au propriétaire.";
  } else if (statut === 429) {
    raison = "Trop de demandes : patientez une minute, puis réessayez.";
  }
  return `L’opposition n’est PAS enregistrée. ${raison}`;
}

/**
 * Le journaliste dit non (au téléphone, en face à face) : on l'inscrit ici. Un échec reste à l'écran avec
 * « Réessayer », et s'affiche aussi si l'on a quitté la fiche entre-temps : une opposition ne se perd pas.
 */
function OppositionJournaliste({ id, nom, opposee }: { id: string; nom: string; opposee: boolean }) {
  const cache = useQueryClient();
  const permissions = useMesPermissions();
  const [ouverte, setOuverte] = useState(false);
  const geste = useMutation({
    // Hors réseau, la demande part et échoue à l'écran : mise en attente, elle se perdrait sans un mot.
    networkMode: "always",
    mutationFn: async () => {
      // Un 4xx revient ici sans passer par l'intercepteur : session expirée, il quitterait la fiche et l'opposition se perdrait.
      const r = await api.post(`/journalists/${id}/opt-out`, undefined, { validateStatus: (s) => s < 500 });
      if (r.status >= 300) throw Object.assign(new Error("opposition refusée"), { response: r });
    },
    onSuccess: () => {
      cache.setQueryData<ShowResponse>(["journalist", id], (v) => (v ? { ...v, data: { ...v.data, opt_out: true } } : v));
      void cache.invalidateQueries({ queryKey: ["journalist", id] });
      void cache.invalidateQueries({ queryKey: ["journalists"] });
    },
    onError: (erreur) => {
      if (!window.location.pathname.endsWith(`/journalists/${id}`)) {
        toast.error(`${nom} : ${echecLisible(erreur)}`, { duration: Infinity });
      }
    },
  });
  const enregistrer = () => {
    setOuverte(false);
    geste.mutate();
  };

  if (geste.isSuccess) {
    return <p role="status" className="mb-6 text-sm font-semibold text-emerald-700 dark:text-emerald-300">Opposition enregistrée.</p>;
  }
  if (opposee) return null;
  if (permissions.refuse("traiterRgpd")) {
    return (
      <p className="mb-6 text-sm text-slate-600 dark:text-slate-300">
        Votre compte ne peut pas enregistrer une opposition. Si cette personne vient de refuser d’être sollicitée, transmettez-le tout de suite au propriétaire.
      </p>
    );
  }

  return (
    <div className="mb-6 space-y-3">
      {geste.isError ? (
        <div role="alert" className="rounded-lg bg-rose-50 p-3 text-sm text-rose-800 ring-1 ring-rose-200 dark:bg-rose-950/40 dark:text-rose-300">
          <p className="mb-2 font-semibold">{echecLisible(geste.error)}</p>
          <Button size="sm" variant="destructive" loading={geste.isPending} onClick={() => geste.mutate()}>Réessayer</Button>
        </div>
      ) : (
        <Button size="sm" variant="secondary" loading={geste.isPending} onClick={() => setOuverte(true)}>Enregistrer son opposition</Button>
      )}
      <Modal
        open={ouverte}
        onClose={() => setOuverte(false)}
        title="Enregistrer l’opposition ?"
        description={`${nom} ne sera plus sollicité, quel que soit le canal. Ce geste ne se défait pas depuis cet écran.`}
        footer={
          <>
            <Button variant="secondary" onClick={() => setOuverte(false)}>Annuler</Button>
            <Button variant="destructive" onClick={enregistrer}>Oui, enregistrer l’opposition</Button>
          </>
        }
      >
        <p className="text-sm text-slate-600 dark:text-slate-300">À utiliser dès qu’une personne dit ne plus vouloir être contactée.</p>
      </Modal>
    </div>
  );
}

export function JournalistDetailPage() {
  const { journalistId } = useParams({ strict: false });

  const { data, isLoading, error, refetch } = useQuery<ShowResponse>({
    queryKey: ["journalist", journalistId],
    queryFn: async () => {
      const r = await api.get<ShowResponse>(`/journalists/${journalistId}`);
      return r.data;
    },
    enabled: !!journalistId,
  });

  if (isLoading) {
    return (
      <div className="flex h-64 items-center justify-center">
        <Spinner />
      </div>
    );
  }
  // Une panne ou un refus ne prouve pas que la fiche n'existe pas : « introuvable » est réservé au vrai 404.
  if (!data && error !== null && qualifierErreur(error).nature !== "introuvable") {
    return <QueryErrorState error={error} contexte="la fiche de ce journaliste" onRetry={() => void refetch()} />;
  }
  if (!data) {
    return (
      <div>
        <EmptyState icon={<Mic />} title="Contact introuvable" description="Cette fiche n'existe pas ou a été supprimée." />
      </div>
    );
  }

  const j = data.data;
  const nom = [j.first_name, j.last_name].filter(Boolean).join(" ") || "Sans nom";
  const acces = j.acces ? ACCES[j.acces] : null;
  const rattache = j.media_id !== null && j.media != null;

  const telephone = j.phone === null || j.etat_telephone === "ouvert"
    ? j.phone
    : `${j.phone} · ${j.etat_telephone === "oppose" ? "Ne pas appeler : numéro opposé" : "Ne pas appeler : oppositions illisibles"}`;

  const faits: Array<[string, string | null]> = [
    ["Rôle", j.role],
    ["Rubrique", j.beat],
    ["Portée du média", j.media_portee_raw],
    ["Support", j.media_support_raw],
    ["Priorité", j.priorite ? `P${j.priorite}` : null],
    ["Score de ciblage", j.score ? `${j.score} / 110` : null],
    ["Abonnés LinkedIn", j.abonnes ? j.abonnes.toLocaleString("fr-FR") : null],
    ["Téléphone", telephone],
    ["Provenance", motSource(j.source)],
    ["Collecté le", j.collecte_le ? dateFr(j.collecte_le) : null],
  ];

  return (
    <div>
      <PageHeader
        title={nom}
        subtitle={
          rattache ? (
            <Link to="/media/$mediaId" params={{ mediaId: String(j.media_id) }} className="hover:underline">
              {j.media!.name}
            </Link>
          ) : (
            <span className="text-amber-700 dark:text-amber-400">
              {j.media_raw ?? "Aucun média"} · <strong>à rattacher</strong>
            </span>
          )
        }
        actions={
          <div className="flex flex-wrap items-center gap-2">
            <FormulaireContactPresse contact={j} />
            <Link
              to="/medias"
              search={{ ...(rechercheDeLaListe("/journalists") as object), onglet: "journalistes" } as never}
              className={classesBouton("secondary")}
            >
              ← Tous les journalistes
            </Link>
          </div>
        }
      />

      {/* ── La porte d'accès, et ce qu'elle interdit ─────────────────────── */}
      {acces && (
        <Card
          className={
            acces.diffusable
              ? "mb-6 border-emerald-300 bg-emerald-50/60 dark:border-emerald-800 dark:bg-emerald-950/30"
              : "mb-6 border-amber-300 bg-amber-50/60 dark:border-amber-800 dark:bg-amber-950/30"
          }
        >
          <div className="flex flex-wrap items-center gap-3">
            <StatusPill tone={acces.diffusable ? "success" : "warning"}>{acces.label}</StatusPill>
            <span className="text-sm text-slate-700 dark:text-slate-200">{acces.consequence}</span>
          </div>
        </Card>
      )}

      {j.opt_out && (
        <Card className="mb-6 border-rose-300 bg-rose-50/60 dark:border-rose-800 dark:bg-rose-950/30">
          <span className="text-sm font-semibold text-rose-800 dark:text-rose-300">
            Opposition RGPD — ce contact ne doit plus être sollicité, quel que soit le canal.
          </span>
        </Card>
      )}

      <OppositionJournaliste id={String(journalistId)} nom={nom} opposee={j.opt_out} />

      <div className="grid gap-6 lg:grid-cols-[minmax(0,1fr)_minmax(0,1.4fr)]">
        {/* ── Identité ──────────────────────────────────────────────────── */}
        <div className="space-y-6">
          <Card>
            <h2 className="titre-section mb-4 text-slate-900 dark:text-white">Coordonnées</h2>
            <dl className="space-y-2 text-sm">
              <div className="flex justify-between gap-4">
                <dt className="text-slate-500 dark:text-slate-400">Adresse e-mail</dt>
                <dd className="text-right text-slate-900 dark:text-white">
                  {j.email ?? <span className="text-amber-700 dark:text-amber-400">à trouver</span>}
                </dd>
              </div>
              <div className="flex justify-between gap-4">
                <dt className="text-slate-500 dark:text-slate-400">LinkedIn</dt>
                <dd className="text-right">
                  {j.linkedin_slug ? (j.opt_out ? (
                    <span className="text-slate-900 dark:text-white">/in/{j.linkedin_slug}</span>
                  ) : (
                    <a
                      href={`https://www.linkedin.com/in/${j.linkedin_slug}`}
                      target="_blank"
                      rel="noreferrer noopener"
                      className="text-brand-600 hover:underline"
                    >
                      /in/{j.linkedin_slug}
                    </a>
                  )) : j.linkedin_masque === true ? <LinkedinMasque /> : (
                    <span className="text-slate-500">—</span>
                  )}
                </dd>
              </div>
              <div className="flex justify-between gap-4">
                <dt className="text-slate-500 dark:text-slate-400">Relation</dt>
                <dd className="text-right text-slate-900 dark:text-white">
                  {LIENS[j.lien_linkedin] ?? j.lien_linkedin}
                  {j.lien_linkedin_le && (
                    <span className="ml-1 text-xs text-slate-500">· {dateFr(j.lien_linkedin_le)}</span>
                  )}
                </dd>
              </div>
            </dl>
            {j.opt_out && (
              <p className="mt-4 text-sm text-slate-600 dark:text-slate-300">
                Cette personne a refusé d’être contactée : ses coordonnées ne sont plus cliquables.
              </p>
            )}
          </Card>

          <Card>
            <h2 className="titre-section mb-4 text-slate-900 dark:text-white">Ciblage</h2>
            <dl className="space-y-2 text-sm">
              {faits
                .filter(([, v]) => v)
                .map(([k, v]) => (
                  <div key={k} className="flex justify-between gap-4">
                    <dt className="text-slate-500 dark:text-slate-400">{k}</dt>
                    <dd className="text-right text-slate-900 dark:text-white">{v}</dd>
                  </div>
                ))}
            </dl>
            {j.source_url && (
              <p className="mt-4 text-sm text-slate-500">
                Provenance :{" "}
                {/* La page d'origine peut être le profil de la personne : après un refus, elle se lit sans s'ouvrir. */}
                {j.opt_out ? (
                  <span>{j.source_url}</span>
                ) : (
                  <a href={j.source_url} target="_blank" rel="noreferrer noopener" className="hover:underline">
                    {j.source_url}
                  </a>
                )}
              </p>
            )}
          </Card>
        </div>

        {/* ── Échanges ─────────────────────────────────────────────────
            Panneau PARTAGÉ avec la fiche rédaction (JournalPresse.tsx) :
            une seconde copie aurait divergé au premier motif ajouté. */}
        <div className="space-y-6">
          <ConsignerEchange
            endpoint={`/journalists/${journalistId}/activities`}
            queryKey={["journalist", journalistId]}
          />
          <HistoriqueEchanges timeline={data.timeline} />
        </div>
      </div>
    </div>
  );
}
