/** Les podcasts dans « Médias & Presse » : ce que la vue Podcasts et la fiche ajoutent aux médias. */
import { Link } from "@tanstack/react-router";
import { Card } from "@/components/ui";

export interface RelevePodcast {
  premier_episode: string | null;
  dernier_episode: string | null;
  nombre_episodes: number | null;
  note: number | null;
  note_detail: Record<string, number> | null;
  flux_rss: string | null;
  source_url: string | null;
  releve_le: string | null;
}

export const NOTE_OPTIONS = [
  { value: "", label: "Toutes les notes" },
  { value: "25", label: "25 ou plus" },
  { value: "50", label: "50 ou plus" },
  { value: "75", label: "75 ou plus" },
];
export const ACTIF_OPTIONS = [
  { value: "", label: "Tous" },
  { value: "true", label: "Encore actif (épisode de moins de 6 mois)" },
  { value: "false", label: "Sans épisode récent" },
];
export const COORDONNEE_OPTIONS = [
  { value: "", label: "Toutes" },
  { value: "true", label: "Avec une coordonnée" },
  { value: "false", label: "Sans coordonnée" },
];
export const TRI_OPTIONS = [
  { value: "", label: "Nom" },
  { value: "-note", label: "Meilleure note" },
  { value: "anciennete", label: "Les plus anciens" },
];

const CRITERES: Record<string, string> = {
  anciennete: "Ancienneté",
  regularite: "Régularité",
  activite: "Activité récente",
  volume: "Nombre d’épisodes",
  contact: "Coordonnées",
  audience: "Audience",
};

/** « 2021-03-01 » se lit « 01/03/2021 », sans passage par un fuseau. */
export const jour = (v: string | null | undefined): string => (v ? v.slice(0, 10).split("-").reverse().join("/") : "—");
const surCent = (v: number | null | undefined): string => (v === null || v === undefined ? "—" : `${v} / 100`);

interface LignePodcast {
  id: number;
  name: string;
  city: string | null;
  email: string | null;
  phone: string | null;
  podcast?: RelevePodcast | null;
}

export function TableauPodcasts({ lignes }: { lignes: LignePodcast[] }) {
  return (
    <Card padding="none" className="overflow-hidden">
      <div role="group" aria-label="Tableau des podcasts" tabIndex={0} className="overflow-x-auto">
        <table className="tableau-en-fiches w-full min-w-[860px] text-sm">
          <thead>
            <tr className="border-b border-slate-200 bg-slate-50/80 text-sm font-semibold text-slate-600 dark:border-slate-800 dark:bg-slate-900/80 dark:text-slate-400">
              {["Podcast", "Note", "Premier épisode", "Dernier épisode", "Épisodes", "Ville", "Adresse e-mail", "Téléphone"].map((titre) => (
                <th key={titre} className="px-4 py-3 text-left">{titre}</th>
              ))}
            </tr>
          </thead>
          <tbody>
            {lignes.map((m) => (
              <tr key={m.id} className="border-b border-slate-100 last:border-0 hover:bg-slate-50/60 dark:border-slate-800 dark:hover:bg-slate-800/40">
                <td data-label="Podcast" className="px-4 py-2.5">
                  <Link to="/media/$mediaId" params={{ mediaId: String(m.id) }} className="font-medium text-slate-900 hover:text-brand-600 dark:text-white">
                    {m.name}
                  </Link>
                </td>
                <td data-label="Note" className="px-4 py-2.5 tabular-nums">{surCent(m.podcast?.note)}</td>
                <td data-label="Premier épisode" className="px-4 py-2.5 tabular-nums">{jour(m.podcast?.premier_episode)}</td>
                <td data-label="Dernier épisode" className="px-4 py-2.5 tabular-nums">{jour(m.podcast?.dernier_episode)}</td>
                <td data-label="Épisodes" className="px-4 py-2.5 tabular-nums">{m.podcast?.nombre_episodes ?? "—"}</td>
                <td data-label="Ville" className="px-4 py-2.5">{m.city ?? "—"}</td>
                <td data-label="Adresse e-mail" className="px-4 py-2.5 break-words">{m.email ?? "—"}</td>
                <td data-label="Téléphone" className="px-4 py-2.5">{m.phone ?? "—"}</td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
    </Card>
  );
}

function Adresse({ valeur }: { valeur: string | null }) {
  if (!valeur || !/^https?:\/\//.test(valeur)) return <>—</>;
  return (
    <a href={valeur} target="_blank" rel="noreferrer" className="[overflow-wrap:anywhere] text-brand-600 hover:underline dark:text-brand-400">
      {valeur.replace(/^https?:\/\//, "")}
    </a>
  );
}

export function FichePodcast({ releve }: { releve: RelevePodcast }) {
  const detail = Object.entries(releve.note_detail ?? {});
  const lignes: Array<[string, React.ReactNode]> = [
    ["Note", surCent(releve.note)],
    ["Premier épisode", jour(releve.premier_episode)],
    ["Dernier épisode", jour(releve.dernier_episode)],
    ["Nombre d’épisodes", releve.nombre_episodes ?? "—"],
    ["Flux des épisodes", <Adresse key="flux" valeur={releve.flux_rss} />],
    ["Page des coordonnées", <Adresse key="source" valeur={releve.source_url} />],
    ["Relevé le", jour(releve.releve_le)],
  ];
  return (
    <Card className="mt-6">
      <h2 className="titre-section mb-3 text-slate-900 dark:text-white">Podcast</h2>
      <dl className="grid grid-cols-1 gap-x-6 gap-y-2 sm:grid-cols-2">
        {lignes.map(([nom, valeur]) => (
          <div key={nom} className="flex justify-between gap-3 border-b border-slate-100 py-1.5 dark:border-slate-800">
            <dt className="text-sm text-slate-500">{nom}</dt>
            <dd className="min-w-0 text-sm font-medium text-slate-800 dark:text-slate-200">{valeur}</dd>
          </div>
        ))}
      </dl>
      {detail.length > 0 ? (
        <ul aria-label="Détail de la note" className="mt-3 flex flex-wrap gap-x-4 gap-y-1 text-sm text-slate-600 dark:text-slate-300">
          {detail.map(([critere, valeur]) => (
            <li key={critere}>{`${CRITERES[critere] ?? critere} : ${valeur}`}</li>
          ))}
        </ul>
      ) : null}
    </Card>
  );
}
