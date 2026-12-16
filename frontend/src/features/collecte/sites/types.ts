/**
 * V1-43/44 — écrans « Sites de commerciaux » : types et mots français.
 * Routes RÉELLES (PR #870, V1-42) : voir `api.ts`. Routes encore à écrire : marquées « À ÉCRIRE ».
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

export const LIBELLE_ISSUE: Record<string, string> = {
  en_cours: 'En cours',
  reussi: 'Réussi',
  partiel: 'Partiel',
  echec: 'Échec',
  arrete: 'Arrêté',
};

/** À ÉCRIRE : recette courante (`data: null` si le site n’en a pas encore). */
export interface Recette {
  version: number;
  etat: string;
  moteur: 'http' | 'navigateur';
  origine: 'auto' | 'claude' | 'developpeur' | 'ecran';
  definition: Record<string, unknown>;
  cree_le: string;
}

/** À ÉCRIRE : une ligne de l’historique des versions. */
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

/** À ÉCRIRE : résultat de l’analyse d’un domaine, avant tout ajout. */
export interface Analyse {
  accessible: boolean;
  motif?: string;
  resume?: string;
}

export interface DepenseClaude {
  mois: string;
  unite: 'micro';
  total_micro: number;
}

export function formaterMicro(n: number): string {
  return `${new Intl.NumberFormat('fr-FR').format(n)} micro-unités`;
}

export function formaterDate(iso: string | null): string {
  if (!iso) return '—';
  const d = new Date(iso);
  return Number.isNaN(d.getTime()) ? '—' : d.toLocaleString('fr-FR', { dateStyle: 'short', timeStyle: 'short' });
}
