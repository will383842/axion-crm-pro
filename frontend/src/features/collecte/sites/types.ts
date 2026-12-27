/**
 * V1-43/44 — écrans « Sites de commerciaux » : types et mots français.
 * Routes : voir `api.ts`.
 */
export type StatutSite = 'brouillon' | 'essai' | 'actif' | 'en_pause' | 'archive';

export const LIBELLE_STATUT: Record<StatutSite, string> = {
  brouillon: 'Brouillon',
  essai: 'À l’essai',
  actif: 'Actif',
  en_pause: 'En pause',
  archive: 'Archivé',
};

export interface SiteResume {
  id: string;
  domaine: string;
  nom: string | null;
  reseau: string | null;
  statut: StatutSite;
  cree_le: string;
  modifie_le: string;
}

export interface SiteReglages {
  id: string;
  domaine: string;
  nom: string | null;
  reseau: string | null;
  statut: StatutSite;
  clic_autorise: boolean;
  respect_robots: boolean;
  plafond_jour: number | null;
  plafond_passage: number;
  delai_ms: number;
  concurrence: number;
  plage_horaire: string;
  /** t3 — à renvoyer en `If-Match` avec une modification des réglages. */
  version?: string;
  /** Jours de lecture : 1 = lundi … 7 = dimanche. */
  jours?: number[];
  /** L'interrupteur de la collecte réelle, tel que le serveur le voit. */
  reel_ouvert?: boolean;
  /** Pourquoi un essai est impossible maintenant (`null` : possible), dit par le serveur. */
  essai_refus?: string | null;
  /** Pourquoi l'analyse, ou « Créer avec Claude », est impossible maintenant (`null` : possible), dit par le serveur. */
  analyse_refus?: string | null;
  claude_refus?: string | null;
  /** Pourquoi le site ne peut pas devenir actif (`null` : il le peut), dit par le serveur. */
  activation_refus?: string | null;
}

/**
 * Motif de refus d'une plage « HH:MM-HH:MM », ou null (mêmes règles que `ReglagesSite::valider` côté serveur).
 * Les passages partent à l'heure pile et la fin de la plage est exclue : 09:15-10:00 n'est jamais servie.
 */
export function motifPlage(plage: string): string | null {
  const m = /^([01]\d|2[0-3]):([0-5]\d)-([01]\d|2[0-3]):([0-5]\d)$/.exec(plage);
  const debut = m ? Number(m[1]) * 60 + Number(m[2]) : 0;
  const fin = m ? Number(m[3]) * 60 + Number(m[4]) : 0;
  if (!m || debut >= fin) return 'Plage attendue sous la forme 09:00-19:00, le début avant la fin.';
  if (Math.ceil(debut / 60) * 60 >= fin) {
    return 'Cette plage ne contient aucune heure pile : les passages partent à l’heure pile (09:00, 10:00…), ce site ne serait jamais lu. Exemple accepté : 09:00-10:00.';
  }
  return null;
}

export interface Passage {
  id: string;
  systeme: string;
  recette_version: number | null;
  mode: 'essai' | 'reel';
  moteur: string | null;
  declencheur: string | null;
  debut_le: string | null;
  fin_le: string | null;
  issue: string | null;
  compteurs: Record<string, number> | null;
  motif_arret: string | null;
}

/**
 * Issues réelles d'un passage : la table `collecte_passages` est PARTAGÉE avec les autres systèmes de collecte
 * (CHECK `issue` de la migration V1-20). Toute issue inconnue s'affiche en clair via `libelleIssue`, jamais vide.
 */
export const LIBELLE_ISSUE: Record<string, string> = {
  en_cours: 'En cours',
  reussi: 'Réussi',
  echec: 'Échec',
  arrete_plafond_jour: 'Arrêté : plafond du jour atteint',
  arrete_plafond_passage: 'Arrêté : plafond du passage atteint',
  arrete_refus_site: 'Arrêté : le site refuse la lecture',
  arrete_recette_cassee: 'Arrêté : la recette ne fonctionne plus',
  arrete_manuel: 'Arrêté à la main',
  pause: 'En pause',
};

export function libelleIssue(issue: string | null): string {
  if (issue === null || issue === '') return '—';
  return LIBELLE_ISSUE[issue] ?? `Issue inconnue (${issue})`;
}

/** Page de la liste des sites, avec le total côté serveur (recherche et pages se font sur le serveur). */
export interface PageSites {
  data: SiteResume[];
  page: number;
  limite: number;
  total: number;
}

/** Recette courante (`data: null` si le site n’en a pas encore). */
export interface Recette {
  id?: string;
  version: number;
  etat: string;
  moteur: 'http' | 'navigateur';
  origine: 'auto' | 'claude' | 'developpeur' | 'ecran';
  definition: Record<string, unknown>;
  cree_le: string;
}

/** V2-16b — `GET /collecte/recettes/{id}/reparation`. */
export interface EtatReparation {
  disponible: boolean;
  motif: string | null;
  a_reparer: boolean;
  depense_micro: number;
  plafond_micro: number;
  proposition: { version: number; definition: Record<string, unknown>; essai: string | null; champs: ChampMesure[] } | null;
}

/** Taux d’un champ à l’essai (0 à 1), et sa référence actuelle. `vide` : 0 % ; `baisse` : sous la référence. */
export interface ChampMesure {
  champ: string;
  taux: number;
  reference: number | null;
  alerte: 'vide' | 'baisse' | null;
}

/** Une ligne de l’historique des versions. */
export interface VersionRecette {
  version: number;
  etat: string;
  moteur: string;
  origine: string;
  auteur: string;
  cree_le: string;
  cout_claude_micro: number | null;
}

export const LIBELLE_ORIGINE: Record<string, string> = {
  auto: 'Automatique',
  claude: 'Claude',
  developpeur: 'Développeur',
  ecran: 'Import depuis l’écran',
};

/** Rapport d'analyse d'un site (`POST /collecte/sites/{site}/analyse`) ; seuls les champs lus ici sont typés. */
export interface Analyse {
  robots?: { statut: string; interdit_racine?: boolean };
  arret?: string | null;
  liens?: { tel: number; mailto: number; pages: number };
  brouillon?: unknown;
  [champ: string]: unknown;
}

export interface DepenseClaude {
  mois: string;
  unite: 'micro';
  total_micro: number;
}

/** Le serveur compte en millionièmes de dollar ; une petite dépense ne s'affiche jamais « 0,00 $ ». */
export function formaterMicro(n: number): string {
  const dollars = (v: number) => new Intl.NumberFormat('fr-FR', { style: 'currency', currency: 'USD', currencyDisplay: 'narrowSymbol' }).format(v);
  return n > 0 && n < 10_000 ? `moins de ${dollars(0.01)}` : dollars(n / 1_000_000);
}

export function formaterDate(iso: string | null): string {
  if (!iso) return '—';
  const d = new Date(iso);
  return Number.isNaN(d.getTime()) ? '—' : d.toLocaleString('fr-FR', { dateStyle: 'short', timeStyle: 'short' });
}
