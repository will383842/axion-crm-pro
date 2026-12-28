/**
 * Sprint 19.7 — Campaigns frontend types.
 * Alignés sur ScrapingCampaignResource + ScrapingCampaignsController.
 */

import { nomDeSource } from './sources';

export type CampaignStatus =
  | 'draft'
  | 'scheduled'
  | 'running'
  | 'paused'
  | 'completed'
  | 'failed'
  | 'cancelled';

/**
 * Les etats dont le SERVEUR ne peut plus faire sortir une campagne.
 *
 * G42-007 — cette liste existait DEJA, recopiee a la main dans
 * `CampaignDetailPage.tsx:104` (`isCompleted`). Elle sert desormais aussi a
 * COUPER la scrutation : une campagne terminee ne bouge plus, la scruter
 * toutes les 5 secondes est du bruit pur. Deux listes jumelles finissant
 * toujours par diverger, il n'y en a plus qu'une.
 *
 * ⚠️ `paused` n'en fait PAS partie : une campagne en pause peut etre reprise,
 * et l'ecran doit voir la reprise meme si elle vient d'ailleurs.
 */
export const ETATS_TERMINAUX: ReadonlySet<CampaignStatus> = new Set<CampaignStatus>([
  'completed',
  'failed',
  'cancelled',
]);

/** Vrai si la campagne ne peut plus changer d'etat cote serveur. */
export function estTerminee(statut: CampaignStatus | undefined): boolean {
  return statut !== undefined && ETATS_TERMINAUX.has(statut);
}

/**
 * Les etats qui peuvent changer SANS geste dans cet onglet — G41-012.
 *
 * `draft` n'en fait PAS partie : un brouillon ne bouge que si quelqu'un le
 * lance, et le lancement se fait depuis la fiche, d'ou l'on revient a la liste
 * (qui se recharge alors au montage). Un brouillon oublie dans un espace de
 * travail ne doit pas condamner l'ecran a interroger le serveur toutes les dix
 * secondes jusqu'a la fin des temps.
 *
 * `paused` EN FAIT partie, comme dans la fiche (`CampaignDetailPage`) : la
 * reprise peut venir d'un autre onglet ou d'un collegue, et l'ecran doit la
 * voir.
 */
export const ETATS_EN_MOUVEMENT: ReadonlySet<CampaignStatus> = new Set<CampaignStatus>([
  'scheduled',
  'running',
  'paused',
]);

/** Vrai si AU MOINS une campagne de la liste peut encore bouger toute seule. */
export function uneCampagneEnMouvement(campagnes: ReadonlyArray<{ status: CampaignStatus }>): boolean {
  return campagnes.some((c) => ETATS_EN_MOUVEMENT.has(c.status));
}

export type CampaignSource =
  | 'insee'
  | 'google_maps'
  | 'pages_jaunes'
  | 'france_travail'
  | 'annuaire'
  | 'bodacc'
  | 'ban';

export type ZoneType = 'department' | 'region' | 'city';

export interface CampaignZone {
  type: ZoneType;
  code: string;
  label?: string;
  /** Une région est collectée par ses départements : leurs codes (fiche seulement). */
  departements?: string[];
}

export interface PerSourceLimit {
  rpm?: number;
  daily?: number;
}

export interface Campaign {
  /** Lot 3 : collecte masquée de la vue par défaut (rien n'est supprimé). */
  archived_at?: string | null;
  id: number;
  workspace_id: string;
  created_by: string;
  name: string;
  description: string | null;
  status: CampaignStatus;
  /** Pourquoi elle ne peut pas partir (aucune étape à collecter) ; `null` si elle le peut, ou si la question ne se pose plus. */
  sans_etape?: string | null;
  sources: CampaignSource[];
  zones: CampaignZone[];

  max_companies: number;
  max_duration_minutes: number;
  max_requests_per_minute: number;
  per_source_limits: Record<string, PerSourceLimit> | null;

  scheduled_at: string | null;
  expires_at: string | null;

  companies_created: number;
  requests_made: number;
  runs_completed: number;
  runs_total: number;
  duration_seconds_used: number;

  progress_percent: number;
  elapsed_minutes: number;
  remaining_minutes: number;
  companies_remaining: number;

  started_at: string | null;
  paused_at: string | null;
  finished_at: string | null;
  paused_reason: string | null;

  can_start: boolean;
  can_pause: boolean;
  can_resume: boolean;
  can_cancel: boolean;

  created_at: string;
  updated_at: string;

  runs_preview?: Array<{
    id: number;
    source: string;
    status: string;
    started_at: string | null;
    finished_at: string | null;
    error: string | null;
  }>;
}

export interface CampaignsListResponse {
  data: Campaign[];
  meta: {
    total: number;
    per_page: number;
    current_page: number;
    last_page: number;
    /** Par état, sur toute la sélection : avec la recherche (onglets), puis sans elle (cartouches). */
    par_statut?: Partial<Record<CampaignStatus, number>>;
    totaux?: Partial<Record<CampaignStatus, number>>;
    /** Toutes les collectes de l'espace, archivées comprises. */
    entreprises_creees?: number;
  };
}

export interface CampaignStatsResponse {
  campaign: Campaign;
  per_source: Array<{
    source: string;
    total: number;
    running: number;
    success: number;
    /** Arrêtés avant la fin (plafond atteint). Absent : serveur plus ancien. */
    partial?: number;
    failed: number;
    companies: number;
  }>;
  last_events: Array<{
    id: number;
    source: string;
    status: string;
    started_at: string | null;
    finished_at: string | null;
    error: string | null;
    request_payload: unknown;
  }>;
  /** Entreprises traitées par minute, en moyenne sur les dix dernières minutes. */
  companies_per_minute: number;
}

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

export const ALL_SOURCES: Array<{
  id: CampaignSource;
  label: string;
  description: string;
  status: 'free' | 'proxies' | 'api_key';
}> = [
  { id: 'insee', label: nomDeSource('insee'), description: 'Base officielle des entreprises françaises (gratuite, avec clé d’accès)', status: 'api_key' },
  { id: 'google_maps', label: nomDeSource('google_maps'), description: 'Fiches d’établissement localisées (serveurs relais requis)',     status: 'proxies' },
  { id: 'pages_jaunes', label: nomDeSource('pages_jaunes'), description: 'Annuaire professionnel français (serveurs relais conseillés)',                status: 'proxies' },
  { id: 'france_travail', label: nomDeSource('france_travail'), description: 'Offres d’emploi (clé d’accès gratuite)',              status: 'api_key' },
  { id: 'annuaire', label: nomDeSource('annuaire'), description: 'annuaire-entreprises.data.gouv.fr (gratuit)',     status: 'free' },
  { id: 'bodacc', label: nomDeSource('bodacc'), description: 'Annonces légales (gratuit)',                       status: 'free' },
  { id: 'ban', label: nomDeSource('ban'), description: 'Base Adresse Nationale (gratuit)',                     status: 'free' },
];

export const STATUS_LABEL: Record<CampaignStatus, string> = {
  draft: 'Brouillon',
  scheduled: 'Planifiée',
  running: 'En cours',
  paused: 'En pause',
  completed: 'Terminée',
  failed: 'Échec',
  cancelled: 'Annulée',
};

export const PAUSED_REASON_LABEL: Record<string, string> = {
  quota_companies: 'Quota entreprises atteint',
  quota_duration: 'Quota durée atteint',
  manual: 'Pause manuelle',
  rate_limit: 'Limite de taux dépassée',
  depart_depasse: 'Date de départ dépassée de plus de 24 h : collecte non démarrée. « Reprendre » la lance, « Annuler » la clôt.',
  lancement_interrompu: 'Lancement interrompu par une erreur technique : toutes les zones ne sont pas parties. « Reprendre » fait partir la suite.',
};

export function statusToTone(s: CampaignStatus): 'success' | 'warning' | 'danger' | 'info' | 'pending' | 'running' | 'neutral' {
  switch (s) {
    case 'running':   return 'running';
    case 'paused':    return 'warning';
    case 'completed': return 'success';
    case 'failed':    return 'danger';
    case 'cancelled': return 'danger';
    case 'scheduled': return 'info';
    case 'draft':     return 'pending';
    default:          return 'neutral';
  }
}
