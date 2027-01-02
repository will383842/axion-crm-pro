/** Les podcasts dans « Médias & Presse » : ce que la vue Podcasts et la fiche ajoutent aux médias. */
import { Link } from "@tanstack/react-router";
import { Headphones, HelpCircle, Video } from "lucide-react";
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
  format?: string | null;
  video?: string | null;
  nouveau?: string | null;
  nouveaute?: string | null;
  genre?: string | null;
  radio?: string | null;
  langue?: string | null;
  activite?: string | null;
  autres_activites?: string | null;
  rubrique?: string | null;
  presentation?: string | null;
  anciennete?: string | null;
  region?: string | null;
  region_certitude?: string | null;
  contact_publie?: ContactPublie | null;
  /** Une adresse publiée se lit sur la fiche ; la liste ne la montre pas. */
  adresse_sur_la_fiche?: boolean;
}

export interface ContactPublie {
  podcasteur?: string;
  societe_ou_proprietaire?: string;
  email?: string;
  email_source?: string;
  autres_emails?: string;
  linkedin?: string;
  linkedin_source?: string;
  linkedin_a_verifier?: string;
  autres_reseaux?: string;
  telephone_source?: string;
  chaine_youtube?: string;
  masque?: boolean;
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
  { value: "true", label: "Avec un contact" },
  { value: "false", label: "Sans contact" },
];
export const NOUVEAU_OPTIONS = [
  { value: "", label: "Tous" },
  { value: "oui", label: "Nouveaux" },
  { value: "non", label: "Pas nouveaux" },
];
const VALEUR_A_VERIFIER = "a_verifier";
export const VIDEO_OPTIONS = [
  { value: "", label: "Tous" },
  { value: "true", label: "Vidéo (sûre ou probable)" },
  { value: "audio", label: "Audio seulement" },
  { value: VALEUR_A_VERIFIER, label: "À vérifier" },
];
/** Ancien choix, encore lu dans une adresse enregistrée : proposé seulement quand il est actif. */
export const OPTION_SANS_VIDEO = { value: "false", label: "Sans vidéo connue" };
export const RADIO_OPTIONS = [
  { value: "", label: "Toutes" },
  { value: "oui", label: "Radio" },
  { value: "non", label: "Pas une radio" },
  { value: VALEUR_A_VERIFIER, label: "À vérifier" },
];
/** Les cinq domaines relevés ; la valeur est le libellé lui-même. */
export const ACTIVITES = [
  "Intelligence artificielle",
  "Dirigeants et entrepreneurs",
  "Entreprises, PME et management",
  "Technologie et numérique",
  "Marketing, vente et finance",
];
export const DOMAINE_OPTIONS = [{ value: "", label: "Tous les domaines" }, ...ACTIVITES.map((a) => ({ value: a, label: a }))];
export const TRI_OPTIONS = [
  { value: "", label: "Nom" },
  { value: "-note", label: "Meilleure note" },
  { value: "anciennete", label: "Les plus anciens" },
  { value: "-anciennete", label: "Premier épisode le plus récent" },
  { value: "name", label: "Nom (de A à Z)" },
];

/** Les listes prêtes : les filtres que chacune pose. « Nouveaux » trie par premier épisode le plus récent. */
export const LISTES_PRETES: Array<{ nom: string; filtres: { nouveau?: string; video?: string; activite?: string } }> = [
  { nom: "Nouveaux podcasteurs vidéo", filtres: { nouveau: "oui", video: "true" } },
  { nom: "Podcasteurs vidéo", filtres: { video: "true" } },
  { nom: "Podcasts audio", filtres: { video: "audio" } },
  { nom: "Nouveaux", filtres: { nouveau: "oui" } },
  ...ACTIVITES.map((activite) => ({ nom: activite, filtres: { activite } })),
];

const MOTS_FORMAT: Record<string, string> = { audio: "Audio", video: "Vidéo", les_deux: "Audio et vidéo" };
const MOTS_VIDEO: Record<string, string> = {
  oui: "Vidéo",
  probable: "Vidéo probable",
  [VALEUR_A_VERIFIER]: "Vidéo à vérifier",
  non_trouvee: "Pas de vidéo trouvée",
};

const mot = (mots: Record<string, string>, v: string | null | undefined): string => (v ? mots[v] ?? v : "—");

export type AudioOuVideo = "Vidéo" | "Audio et vidéo" | "Audio" | "Vidéo probable" | "À vérifier";

/**
 * La règle unique de la pastille « Audio ou vidéo ». Le filtre du serveur
 * (`MediaController`) dit la même chose : les deux suivent la table
 * `tests/fixtures/audio-ou-video.json`. Une vidéo « à vérifier » n'est jamais
 * annoncée comme sûre, et sans indication on ne dit pas « Audio ».
 */
export function audioOuVideo(format: string | null | undefined, video: string | null | undefined): AudioOuVideo {
  if (video === VALEUR_A_VERIFIER) return "À vérifier";
  if (format === "les_deux" || (format === "audio" && video === "oui")) return "Audio et vidéo";
  if (format === "video" || video === "oui") return "Vidéo";
  if (video === "probable") return "Vidéo probable";
  return format === "audio" ? "Audio" : "À vérifier";
}

const ICONES: Record<AudioOuVideo, typeof Video> = {
  "Vidéo": Video,
  "Audio et vidéo": Video,
  "Vidéo probable": Video,
  "Audio": Headphones,
  "À vérifier": HelpCircle,
};

function Pastille({ releve }: { releve: RelevePodcast | null | undefined }) {
  const valeur = audioOuVideo(releve?.format, releve?.video);
  const Icone = ICONES[valeur];
  return (
    <span className="inline-flex items-center gap-1.5 whitespace-nowrap rounded-full px-2 py-0.5 text-sm font-medium text-slate-800 ring-1 ring-slate-300 dark:text-slate-200 dark:ring-slate-600">
      <Icone aria-hidden="true" className="h-3.5 w-3.5 shrink-0" />
      {valeur}
    </span>
  );
}

/** La région relevée, avec sa certitude écrite en toutes lettres. */
export function region(p: RelevePodcast | null | undefined): string {
  if (!p?.region) return "—";
  if (p.region_certitude === "probable") return `${p.region} (région probable)`;
  if (p.region_certitude === "à vérifier") return `${p.region} (région à vérifier)`;
  return p.region;
}

/** « Nouveau » est un relevé : toujours avec sa date. */
export function nouveaute(p: RelevePodcast | null | undefined): string {
  if (p?.nouveau === "oui") return `Nouveau au ${jour(p.releve_le)}`;
  if (p?.nouveau === VALEUR_A_VERIFIER) return "À vérifier";
  return p?.nouveau === "non" ? "Non" : "—";
}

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
  liens_publies?: LiensPublies;
}

export interface LiensPublies {
  chaine_youtube: string | null;
  linkedin: string | null;
  linkedin_a_verifier: string | null;
}

const CLASSE_LIEN = "inline-block py-1 font-medium text-brand-600 underline underline-offset-2 dark:text-brand-400";

function Lien({ adresse, nom, children }: { adresse: string; nom: string; children: string }) {
  return (
    <a href={adresse} target="_blank" rel="noreferrer" aria-label={nom} className={CLASSE_LIEN}>
      {children}
    </a>
  );
}

function Liens({ ligne, masques }: { ligne: LignePodcast; masques: boolean }) {
  if (masques) return <span className="text-slate-500">Masqué pour votre compte</span>;
  const l = ligne.liens_publies;
  const youtube = l?.chaine_youtube && ADRESSE_WEB.test(l.chaine_youtube) ? l.chaine_youtube : null;
  const sur = l?.linkedin && ADRESSE_WEB.test(l.linkedin) ? l.linkedin : null;
  const possible = !sur && l?.linkedin_a_verifier && ADRESSE_WEB.test(l.linkedin_a_verifier) ? l.linkedin_a_verifier : null;
  if (!youtube && !sur && !possible) return <span className="text-slate-500">Aucun</span>;
  return (
    <span className="flex flex-wrap gap-x-3">
      {youtube ? <Lien adresse={youtube} nom={`Chaîne YouTube de ${ligne.name}`}>YouTube</Lien> : null}
      {sur ? <Lien adresse={sur} nom={`Profil LinkedIn de ${ligne.name}`}>LinkedIn</Lien> : null}
      {possible ? <Lien adresse={possible} nom={`LinkedIn à vérifier : profil possible de ${ligne.name}`}>LinkedIn à vérifier</Lien> : null}
    </span>
  );
}

export function TableauPodcasts({ lignes, liensMasques = false }: { lignes: LignePodcast[]; liensMasques?: boolean }) {
  return (
    <Card padding="none" className="overflow-hidden">
      <div role="group" aria-label="Tableau des podcasts" tabIndex={0} className="overflow-x-auto">
        <table className="tableau-en-fiches w-full min-w-[1100px] text-sm">
          <thead>
            <tr className="border-b border-slate-200 bg-slate-50/80 text-sm font-semibold text-slate-600 dark:border-slate-800 dark:bg-slate-900/80 dark:text-slate-400">
              {["Podcast", "Audio ou vidéo", "Liens", "Note", "Nouveau", "Dernier épisode", "Premier épisode", "Épisodes", "Région", "Ville", "Adresse e-mail", "Téléphone"].map((titre) => (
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
                <td data-label="Audio ou vidéo" className="px-4 py-2.5"><Pastille releve={m.podcast} /></td>
                <td data-label="Liens" className="px-4 py-2.5"><Liens ligne={m} masques={liensMasques} /></td>
                <td data-label="Note" className="px-4 py-2.5 tabular-nums">{surCent(m.podcast?.note)}</td>
                <td data-label="Nouveau" className="px-4 py-2.5">{nouveaute(m.podcast)}</td>
                <td data-label="Dernier épisode" className="px-4 py-2.5 tabular-nums">{jour(m.podcast?.dernier_episode)}</td>
                <td data-label="Premier épisode" className="px-4 py-2.5 tabular-nums">{jour(m.podcast?.premier_episode)}</td>
                <td data-label="Épisodes" className="px-4 py-2.5 tabular-nums">{m.podcast?.nombre_episodes ?? "—"}</td>
                <td data-label="Région" className="px-4 py-2.5">{region(m.podcast)}</td>
                <td data-label="Ville" className="px-4 py-2.5">{m.city ?? "—"}</td>
                <td data-label="Adresse e-mail" className="px-4 py-2.5 break-words">{m.email ?? (m.podcast?.adresse_sur_la_fiche ? "Sur la fiche" : "—")}</td>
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
    ["Nouveau", nouveaute(releve)],
    ["Format", mot(MOTS_FORMAT, releve.format)],
    ["Vidéo", mot(MOTS_VIDEO, releve.video)],
    ["Domaine d’activité", releve.activite ?? "—"],
    ["Autres domaines", releve.autres_activites ?? "—"],
    ["Région", region(releve)],
    ["Genre", releve.genre ?? "—"],
    ["Rubrique", releve.rubrique ?? "—"],
    ["Langue", releve.langue ?? "—"],
    ["Ancienneté", releve.anciennete ?? "—"],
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
      {releve.presentation ? <p className="mt-3 text-sm text-slate-600 [overflow-wrap:anywhere] dark:text-slate-300">{releve.presentation}</p> : null}
      {releve.contact_publie ? <ContactDuPodcast contact={releve.contact_publie} releveLe={releve.releve_le} /> : null}
    </Card>
  );
}

const ADRESSE_WEB = /^https?:\/\//;

/** Les contacts publiés : à la main seulement, avec leur source et leur date. */
function ContactDuPodcast({ contact, releveLe }: { contact: ContactPublie; releveLe: string | null }) {
  const texte = (v: string | undefined): React.ReactNode => (v ? <span className="[overflow-wrap:anywhere]">{v}</span> : null);
  const lien = (v: string | undefined): React.ReactNode => (v ? (ADRESSE_WEB.test(v) ? <Adresse valeur={v} /> : texte(v)) : null);
  const lignes: Array<[string, React.ReactNode]> = [
    ["Personne", texte(contact.podcasteur)],
    ["Société ou propriétaire", texte(contact.societe_ou_proprietaire)],
    ["Adresse e-mail", texte(contact.email)],
    ["Source de l’adresse", lien(contact.email_source)],
    ["Autres adresses", texte(contact.autres_emails)],
    ["Profil LinkedIn", lien(contact.linkedin)],
    ["Source du profil", lien(contact.linkedin_source)],
    ["Profil possible, à vérifier", lien(contact.linkedin_a_verifier)],
    ["Chaîne YouTube", lien(contact.chaine_youtube)],
    ["Autres réseaux", texte(contact.autres_reseaux)],
    ["Page du téléphone", lien(contact.telephone_source)],
  ];
  return (
    <section className="mt-4">
      <h3 className="mb-1 text-sm font-semibold text-slate-900 dark:text-white">Contact publié du podcast</h3>
      <p className="mb-2 text-sm text-slate-600 dark:text-slate-300">
        {`Relevé le ${jour(releveLe)}. À contacter à la main seulement : jamais ajouté à une campagne.`}
      </p>
      {contact.masque ? <p className="mb-2 text-sm text-slate-600 dark:text-slate-300">Coordonnées masquées pour votre compte.</p> : null}
      <dl className="grid grid-cols-1 gap-y-1">
        {lignes
          .filter(([, valeur]) => valeur !== null)
          .map(([nom, valeur]) => (
            <div key={nom} className="flex flex-wrap justify-between gap-x-3 border-b border-slate-100 py-1.5 dark:border-slate-800">
              <dt className="text-sm text-slate-500">{nom}</dt>
              <dd className="min-w-0 text-sm font-medium text-slate-800 dark:text-slate-200">{valeur}</dd>
            </div>
          ))}
      </dl>
    </section>
  );
}
