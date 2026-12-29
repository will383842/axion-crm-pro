/**
 * V4-15 — Réglages de la future file de contact (propriétaire seulement : sans le droit, la carte ne s'affiche pas).
 * Aucun appel, SMS ni envoi : ces réglages disent seulement qui POURRAIT être proposé, et quand.
 */
import { useState } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { toast } from "sonner";
import { api, messageApiLisible, qualifierErreur } from "@/lib/api";
import {
  Button,
  Card,
  CardEyebrow,
  CardHeader,
  CardTitle,
  Input, useAvantDePerdre } from "@/components/ui";

export interface ReglagesFile {
  actif: boolean;
  jours: number[];
  plages: Array<{ debut: string; fin: string }>;
  feries_supplementaires: string[];
  plafond_jour: number;
  plafond_personne_30j: number;
}

/**
 * Le jeton de l'état lu. Un serveur mandataire qui compresse réécrit l'en-tête (`W/"…"`, `"…-gzip"`) : on n'en garde
 * que l'empreinte, sinon chaque enregistrement serait refusé.
 */
function jetonLu(entetes: unknown): string | null {
  const etag = (entetes as Record<string, unknown> | undefined)?.["etag"];
  return typeof etag === "string"
    ? (/[0-9a-f]{32}/.exec(etag)?.[0] ?? null)
    : null;
}

const CLE = ["reglages", "file-contact"] as const;
const JOURS = ["Lundi", "Mardi", "Mercredi", "Jeudi", "Vendredi"];

export function FileContactReglages() {
  const [relecture, setRelecture] = useState(0);
  const lecture = useQuery({
    queryKey: CLE,
    retry: false,
    queryFn: async () => {
      const r = await api.get<ReglagesFile>("/reglages/file-contact");
      return { reglages: r.data, jeton: jetonLu(r.headers) };
    },
  });

  if (lecture.error !== null && lecture.data === undefined) {
    // 403 : pas le propriétaire. 404 : serveur sans cette route. Dans les deux cas, pas de carte.
    return [403, 404].includes(
      qualifierErreur(lecture.error).status ?? 0,
    ) ? null : (
      <p className="mt-4 text-sm text-slate-600">
        Les réglages de la file de contact n’ont pas pu être lus.
      </p>
    );
  }
  // Réponse vide ou d'une autre forme : rien à afficher, rien à écrire.
  if (!Array.isArray(lecture.data?.reglages?.plages)) return null;

  return (
    <Formulaire
      key={relecture}
      initial={lecture.data.reglages}
      jetonInitial={lecture.data.jeton}
      relire={async () => {
        await lecture.refetch();
        setRelecture((n) => n + 1);
      }}
    />
  );
}

function Formulaire({
  initial,
  jetonInitial,
  relire,
}: {
  initial: ReglagesFile;
  jetonInitial: string | null;
  relire: () => Promise<void>;
}) {
  const qc = useQueryClient();
  const [r, setR] = useState(initial);
  // L'état sur lequel ce formulaire travaille, pas le dernier lu en arrière-plan.
  const [jeton, setJeton] = useState(jetonInitial);
  const [feries, setFeries] = useState(
    initial.feries_supplementaires.join(", "),
  );

  const ecran = JSON.stringify([r, feries]);
  const [enregistre, setEnregistre] = useState(ecran);
  useAvantDePerdre(ecran !== enregistre);

  const ecrire = useMutation({
    onMutate: () => ecran,
    mutationFn: async () => {
      const reponse = await api.put<ReglagesFile>(
        "/reglages/file-contact",
        {
          ...r,
          feries_supplementaires: feries.split(/[\s,;]+/).filter(Boolean),
        },
        jeton === null ? {} : { headers: { "If-Match": `"${jeton}"` } },
      );
      return { reglages: reponse.data, jeton: jetonLu(reponse.headers) };
    },
    onSuccess: (data, _v, envoye) => {
      setEnregistre(envoye);
      qc.setQueryData(CLE, data);
      void qc.invalidateQueries({ queryKey: ["workspace"] });
      setJeton(data.jeton);
      toast.success("Réglages enregistrés");
    },
    onError: (e) => {
      if (qualifierErreur(e).status === 409) {
        toast.error(
          "Ces réglages ont été modifiés ailleurs. Rien n’a été enregistré : voici les valeurs actuelles, refaites votre changement.",
        );
        return relire();
      }
      toast.error(messageApiLisible(e) ?? "Enregistrement impossible.");
      return undefined;
    },
  });

  const plage = (i: number, champ: "debut" | "fin", valeur: string) =>
    setR({
      ...r,
      plages: r.plages.map((p, j) => (j === i ? { ...p, [champ]: valeur } : p)),
    });

  return (
    <Card className="mt-4">
      <CardHeader>
        <div>
          <CardEyebrow>File de contact (à venir)</CardEyebrow>
          <CardTitle className="mt-1 text-base">Quand et combien</CardTitle>
        </div>
      </CardHeader>
      <form
        className="space-y-4 text-sm"
        onSubmit={(e) => {
          e.preventDefault();
          ecrire.mutate();
        }}
      >
        <p className="text-slate-600">
          Aucun appel ni message n’est lancé. Les valeurs de départ, à confirmer
          par le responsable, sont aussi les limites : on peut les resserrer,
          pas les élargir. Heure de Paris.
        </p>
        <label className="flex items-center gap-2 font-medium">
          <input
            type="checkbox"
            checked={r.actif}
            onChange={(e) => setR({ ...r, actif: e.target.checked })}
          />
          Activer la file de contact
        </label>
        <fieldset className="flex flex-wrap gap-3">
          <legend className="mb-1 font-medium">
            Jours permis (jamais les jours fériés)
          </legend>
          {JOURS.map((nom, i) => (
            <label key={nom} className="flex items-center gap-1">
              <input
                type="checkbox"
                checked={r.jours.includes(i + 1)}
                onChange={(e) =>
                  setR({
                    ...r,
                    jours: e.target.checked
                      ? [...r.jours, i + 1].sort()
                      : r.jours.filter((j) => j !== i + 1),
                  })
                }
              />
              {nom}
            </label>
          ))}
        </fieldset>
        {r.plages.map((p, i) => (
          <div key={i} className="flex flex-wrap items-center gap-2">
            <span className="basis-full sm:basis-auto">Plage {i + 1} : de</span>
            <Input
              type="time"
              aria-label={`Début de la plage ${i + 1}`}
              className="min-w-0 flex-1 sm:flex-none"
              value={p.debut}
              onChange={(e) => plage(i, "debut", e.target.value)}
            />
            <span>à</span>
            <Input
              type="time"
              aria-label={`Fin de la plage ${i + 1}`}
              className="min-w-0 flex-1 sm:flex-none"
              value={p.fin}
              onChange={(e) => plage(i, "fin", e.target.value)}
            />
          </div>
        ))}
        <label className="block">
          <span className="mb-1 block font-medium">
            Jours fériés ajoutés (AAAA-MM-JJ, séparés par des virgules)
          </span>
          <Input value={feries} onChange={(e) => setFeries(e.target.value)} />
        </label>
        <div className="grid gap-4 sm:grid-cols-2">
          <label className="block">
            <span className="mb-1 block font-medium">Personnes par jour</span>
            <Input
              type="number"
              min={0}
              max={20}
              value={r.plafond_jour}
              onChange={(e) =>
                setR({ ...r, plafond_jour: Number(e.target.value) })
              }
            />
          </label>
          <label className="block">
            <span className="mb-1 block font-medium">
              Tentatives par personne sur 30 jours
            </span>
            <Input
              type="number"
              min={0}
              max={4}
              value={r.plafond_personne_30j}
              onChange={(e) =>
                setR({ ...r, plafond_personne_30j: Number(e.target.value) })
              }
            />
          </label>
        </div>
        <Button type="submit" variant="primary" loading={ecrire.isPending}>
          Enregistrer la file de contact
        </Button>
      </form>
    </Card>
  );
}
