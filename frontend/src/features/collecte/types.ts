/** V1-32/33 — formes de l'API Collecte (`GET /collecte/systemes`, `/collecte/systemes/{cle}/passages`). */

export type EtatExecuteur = 'en_marche' | 'arrete';

export interface PassageResume {
  debut_le: string | null;
  fin_le: string | null;
  issue: string;
  mode: 'essai' | 'reel';
}

export interface SystemeCollecte {
  cle: string;
  libelle: string;
  executeur: 'laravel' | 'workers' | 'navigateur' | 'manuel' | 'retire';
  etat: EtatExecuteur;
  dernier_contact: string | null;
  version: string | null;
  ferme_par_drapeau: boolean;
  anomalie: boolean;
  dernier_passage: PassageResume | null;
  /** Fin du dernier import connu du journal des actions (avant l'existence du journal des passages) ; `null` : inconnu. */
  derniere_trace_le?: string | null;
  prochain_passage: string | null;
}

export interface SystemesReponse {
  data: SystemeCollecte[];
  menu: { systemes: number; en_marche: number; anomalies: number; fermes: number };
}

export interface PassageJournal {
  id: string;
  mode: 'essai' | 'reel';
  moteur: 'http' | 'navigateur' | null;
  declencheur: string;
  debut_le: string | null;
  fin_le: string | null;
  issue: string;
  compteurs: Record<string, number | boolean>;
  motif_arret: string | null;
}

/** V3-12 — une collecte de la liste blanche du serveur, lançable depuis l'écran. */
export interface Lancement {
  id: string;
  libelle: string;
  duree_max_s: number;
  refus: string | null;
}

export interface PassagesReponse {
  data: PassageJournal[];
  lancements?: Lancement[];
  en_cours?: boolean;
}

/** Les états d'une carte (V1-32). */
export type EtatCarte = 'charge' | 'pas_installe' | 'sans_passage' | 'deja_lance' | 'anomalie' | 'arrete' | 'ferme';

/**
 * « Arrêté » ne concerne que les exécuteurs permanents (workers, navigateur) qui ne tournent plus.
 * Une commande Laravel planifiée est au repos entre deux passages : ce n'est pas un arrêt.
 */
export function estArrete(s: SystemeCollecte): boolean {
  return (s.executeur === 'workers' || s.executeur === 'navigateur') && s.etat !== 'en_marche';
}

/** Un exécuteur de workers ou de navigateur qui n'a JAMAIS donné signe de vie n'est pas installé. */
export function etatDeCarte(s: SystemeCollecte): EtatCarte {
  if (s.anomalie) return 'anomalie';
  if (s.ferme_par_drapeau) return 'ferme';
  if (s.dernier_contact === null && (s.executeur === 'workers' || s.executeur === 'navigateur')) return 'pas_installe';
  if (estArrete(s)) return 'arrete';
  // Le journal des passages est récent : son silence ne prouve pas que le système n'a jamais tourné.
  if (s.dernier_passage === null) return typeof s.derniere_trace_le === 'string' ? 'deja_lance' : 'sans_passage';
  return 'charge';
}

export const LIBELLE_ETAT_CARTE: Record<EtatCarte, string> = {
  charge: 'Actif',
  pas_installe: 'Exécuteur pas installé',
  sans_passage: 'Aucun passage enregistré',
  deja_lance: 'Déjà lancé',
  anomalie: 'Anomalie au dernier passage',
  arrete: 'Arrêté',
  ferme: 'Fermé',
};

export const LIBELLE_ISSUE: Record<string, string> = {
  en_cours: 'En cours',
  reussi: 'Réussi',
  echec: 'Échec',
  arrete_plafond_jour: 'Arrêté : plafond du jour',
  arrete_plafond_passage: 'Arrêté : plafond du passage',
  arrete_refus_site: 'Arrêté : site refusé',
  arrete_recette_cassee: 'Arrêté : recette cassée',
  arrete_manuel: 'Arrêté à la main',
  pause: 'En pause',
};

/** Le dernier passage connu, avec sa provenance quand il ne vient pas du journal des passages. */
export function dernierPassageConnu(s: SystemeCollecte): string {
  if (s.dernier_passage !== null) return formaterDate(s.dernier_passage.debut_le);
  if (typeof s.derniere_trace_le === 'string') return `${formaterDate(s.derniere_trace_le)} (journal des actions)`;
  return 'Aucun enregistré';
}

export function formaterDate(iso: string | null): string {
  if (iso === null) return '—';
  const d = new Date(iso);
  return Number.isNaN(d.getTime()) ? '—' : d.toLocaleString('fr-FR', { dateStyle: 'short', timeStyle: 'short' });
}
