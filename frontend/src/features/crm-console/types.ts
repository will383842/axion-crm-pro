/**
 * Contrats de la console CRM v2 — miroir des projections explicites des
 * contrôleurs `App\Http\Controllers\Api\Crm\*`.
 *
 * Les libellés FR vivent ici et NULLE PART ailleurs : le lexique de la
 * conception §4.3 (« Type », « Étape », jamais `relation_type` à l'écran) n'est
 * tenable que s'il a une seule source. Un slug technique qui atteint l'écran,
 * c'est toujours un endroit où on a re-mappé à la main.
 */

import { estDeCollecte, nomEtiquette } from '@/lib/etiquettes';
import type { DernierMessage } from '@/features/sollicitations/DernierMessage';

export type RelationType =
  | 'prospect'
  | 'client'
  | 'presse_media'
  | 'partenaire'
  | 'investisseur'
  | 'conference'
  | 'newsletter'
  | 'fournisseur';

export type LifecycleStage = 'nouveau' | 'qualifie' | 'opportunite' | 'client' | 'dormant' | 'perdu';

export type CandidateFamily = 'candidat_commercial' | 'candidat_video' | 'candidat_tech' | 'candidat_autre';

export type CandidateStage = 'nouveau' | 'preselection' | 'entretien' | 'retenu' | 'vivier' | 'refuse';

export const RELATION_TYPE_LABELS: Record<RelationType, string> = {
  prospect: 'Prospects',
  client: 'Clients',
  presse_media: 'Presse & médias',
  partenaire: 'Partenaires',
  investisseur: 'Investisseurs',
  conference: 'Conférences',
  // Le TYPE d'une entreprise ; les personnes inscrites sont les « Abonnés à la newsletter » (`STATUT_LETTRE_LABELS`).
  newsletter: 'Venus par la newsletter',
  fournisseur: 'Fournisseurs',
};

export const LIFECYCLE_LABELS: Record<LifecycleStage, string> = {
  nouveau: 'Nouveau',
  qualifie: 'Qualifié',
  opportunite: 'Opportunité',
  client: 'Client',
  dormant: 'Dormant',
  perdu: 'Perdu',
};

export const CANDIDATE_FAMILY_LABELS: Record<CandidateFamily, string> = {
  candidat_commercial: 'Commercial',
  candidat_video: 'Vidéo',
  candidat_tech: 'Tech',
  candidat_autre: 'Autres métiers',
};

export const CANDIDATE_STAGE_LABELS: Record<CandidateStage, string> = {
  nouveau: 'Nouveau',
  preselection: 'Présélection',
  entretien: 'Entretien',
  retenu: 'Retenu',
  vivier: 'Vivier',
  refuse: 'Refusé',
};

export const RELATION_TYPES = Object.keys(RELATION_TYPE_LABELS) as RelationType[];
export const CANDIDATE_FAMILIES = Object.keys(CANDIDATE_FAMILY_LABELS) as CandidateFamily[];

export interface HubContact {
  id: number;
  first_name: string | null;
  last_name: string;
  email: string | null;
  phone: string | null;
  person_key: string | null;
  /** Le verdict du serveur pour un appel. Absent : ancienne API. */
  etat_telephone?: 'ouvert' | 'oppose' | 'inconnu';
}

export interface HubCompany {
  id: number;
  siren: string | null;
  denomination: string | null;
  relation_type: RelationType;
  lifecycle_stage: LifecycleStage;
  legal_basis: string | null;
  city_name: string | null;
  department_code: string | null;
  size_category: string | null;
  email_generic: string | null;
  /** Reste-t-il une adresse qui n'a rien refusé ? `null` : aucune adresse. Absent : ancienne API. */
  etat_email?: 'ouvert' | 'oppose' | 'inconnu' | null;
  updated_at: string | null;
  tags: string[];
  /** Les mêmes étiquettes, avec leur nom. Absent : ancienne API. */
  etiquettes?: { slug: string; name: string }[];
  contacts: HubContact[];
  /** La dernière sollicitation de l'organisation. null : aucune (ou non lue, cf. `meta`). */
  dernier_message?: DernierMessage | null;
}

export interface CursorMeta {
  /** Hub, première page d'une recherche : fiches qui répondent HORS de la vue ; `nombre: null` = trop nombreuses pour être comptées. */
  hors_vue?: { nombre: number | null };
  sollicitations_illisibles?: boolean;
  per_page: number;
  next_cursor: string | null;
  prev_cursor: string | null;
  has_more: boolean;
}

export interface CursorResponse<T> {
  data: T[];
  /** Filtre refusé : `message` dit pourquoi rien n'est rendu. */
  indice?: 'filtre_refuse';
  message?: string;
  meta: CursorMeta;
}

export interface CountsResponse {
  /** Hub : tout vaut `null` tant que le serveur compte encore (`calcul_en_cours`). */
  total: number | null;
  by_relation_type: Record<string, number> | null;
  by_lifecycle_stage: Record<string, number> | null;
  calcul_en_cours?: boolean;
  /** Hub : anciens (recalcul en cours) ou inconnus, à redemander. */
  a_relire?: boolean;
  /**
   * Compteurs du hub uniquement (pas ceux du vivier) : ils sont servis depuis un
   * cache court côté serveur — le calcul balayait `companies` en entier, mesuré
   * à ~3 s sur les 4,29 M de fiches de la production. `computed_at` est en temps
   * universel (§29 n°16) et `fresh_for_seconds` dit la largeur de la fenêtre de
   * fraîcheur, pour qu'un écran puisse afficher « chiffres arrêtés à … » plutôt
   * que de laisser croire à un total à la seconde près.
   */
  computed_at?: string;
  fresh_for_seconds?: number;
}

export interface CandidateRow {
  id: number;
  first_name: string | null;
  last_name: string;
  email: string | null;
  phone: string | null;
  relation_type: CandidateFamily;
  lifecycle_stage: CandidateStage;
  offer_slug: string | null;
  source: string | null;
  consent_version: string | null;
  consent_vivier_at: string | null;
  derniere_interaction_at: string | null;
  purge_prevue_le: string | null;
  cv_ref: string | null;
  opt_out: boolean;
  person_key: string | null;
  tags: string[];
}

export interface PendingMatch {
  denomination?: string;
  postcode?: string;
  city?: string;
  website?: string;
  email?: string;
  first_name?: string;
  last_name?: string;
  phone?: string;
}

export interface ArbitrageRow {
  activity_id: number;
  kind: string | null;
  title: string | null;
  occurred_at: string | null;
  external_ref: string | null;
  person_key: string | null;
  pending_match: PendingMatch;
}

export interface ArbitrageResponse {
  data: ArbitrageRow[];
  meta: { total: number; per_page: number };
}

export interface TimelineEntry {
  id: number;
  universe: 'business' | 'vivier';
  kind: string | null;
  title: string | null;
  occurred_at: string | null;
  external_ref: string | null;
  subject_type: string | null;
  subject_id: number | null;
  annule_le?: string | null;
}

export interface TimelineSubject {
  universe: 'business' | 'vivier';
  /** `personne` : lot L4-C — la personne de la lettre et du guide, sans entreprise. */
  type: 'contact' | 'candidate' | 'personne';
  id: number;
  first_name: string | null;
  last_name: string | null;
  email: string | null;
  company?: { id: number; denomination: string | null; siren: string | null } | null;
}

export interface TimelineResponse {
  person_key: string;
  universes: {
    business: { accessible: boolean; exists: boolean };
    vivier: { accessible: boolean; exists: boolean };
  };
  subjects: TimelineSubject[];
  data: TimelineEntry[];
}

// ── Lot L4-C — « Personnes (lettre et guide) » ──────────────────────────────

export type StatutLettre = 'abonne' | 'desabonne';
export type NatureEmail = 'pro' | 'perso' | 'inconnue';

export const STATUT_LETTRE_LABELS: Record<StatutLettre | 'aucun', string> = {
  abonne: 'Abonné à la newsletter',
  desabonne: 'Désabonné',
  aucun: 'Sans abonnement',
};

export const NATURE_EMAIL_LABELS: Record<NatureEmail, string> = {
  pro: 'Adresse professionnelle',
  perso: 'Adresse personnelle',
  inconnue: 'Nature inconnue',
};

/** Libellé humain d'une base légale (`Taxonomy::LEGAL_BASES`). */
export const BASE_LEGALE_LABELS: Record<string, string> = {
  consent: 'Consentement',
  legitimate_interest_b2b: 'Intérêt légitime B2B',
  precontractual: 'Mesures précontractuelles',
  contract: 'Contrat',
  legal_obligation: 'Obligation légale',
};

export const SOURCE_PERSONNE_LABELS: Record<string, string> = {
  newsletter: 'Newsletter',
  'guide-ia': 'Guide IA entreprise',
  'guide-reseau': 'Guide reçu via les réseaux sociaux',
};

/** D14 : statut d'opposition lu par le serveur (sans date ni contenu). Absent d'une ancienne API. */
export interface OppositionStatut {
  opposee: boolean;
  motifs: string[];
}

export interface PersonneRow {
  id: number;
  person_key: string;
  email: string | null;
  first_name: string | null;
  last_name: string | null;
  email_nature: NatureEmail;
  locale: string | null;
  premiere_source: string;
  premiere_source_at: string | null;
  derniere_interaction_at: string | null;
  legal_basis: string;
  statut_lettre: StatutLettre | null;
  /** Base légale de l'abonnement à la lettre (consentement ou intérêt légitime B2B). */
  base_lettre: string | null;
  /** LA règle du CRM (`Abonnements::prospectionAutorisee`) : jamais recalculée ici. */
  prospection_autorisee: boolean;
  placement: string | null;
  rattachee: boolean;
  contact_id: number | null;
  company_id: number | null;
  entreprise: string | null;
  purge_prevue_le: string | null;
  opposition?: OppositionStatut;
}

export interface PersonnesCounts {
  total: number;
  by_statut_lettre: Record<StatutLettre | 'aucun', number>;
  by_nature: Record<NatureEmail, number>;
  by_source: Record<string, number>;
  rattachees: number;
  non_rattachees: number;
}

export interface PersonneTimelineEntry {
  id: number;
  kind: string | null;
  title: string | null;
  content: string | null;
  occurred_at: string | null;
  due_at: string | null;
  done_at: string | null;
  external_ref: string | null;
  annule_le?: string | null;
}

export interface PersonneFiche {
  personne: PersonneRow;
  abonnement: {
    canal: string;
    statut: StatutLettre;
    legal_basis: string | null;
    consent_version: string | null;
    consent_at: string | null;
    consent_text_ref: string | null;
    source_slug: string | null;
    abonne_at: string | null;
    desabonne_at: string | null;
    motif_desabonnement: string | null;
  } | null;
  entreprise: { id: number; denomination: string | null; siren: string | null } | null;
  taches: PersonneTimelineEntry[];
  timeline: PersonneTimelineEntry[];
  /** PV-6 : absent d'une ancienne API, d'où le facultatif. */
  contenus_accords?: ContenusAccords;
}

/** Lien public d'un guide, calculé par le CRM depuis sa table fermée (jamais une URL venue des données). */
export interface LienGuide {
  url: string;
  libelle: string;
}

/**
 * Bloc « Contenus et accords » (lecture seule). Jamais de pseudo ni de texte de message.
 * `lien_statut` : `disponible`, `eteint` (interrupteur) ou `refuse` (profil lecture seule) ;
 * absent d'une ancienne API. `nom` : nom du guide connu de la table (sans adresse).
 */
export interface ContenusAccords {
  origine: { mot: string | null; reseau: string | null; guide: string | null; date: string | null; nom?: string | null; lien?: LienGuide | null } | null;
  guides: { guide: string | null; date: string | null; nom?: string | null; lien?: LienGuide | null }[];
  consentements: { nature: string | null; date: string | null; source: string | null; version: string | null }[];
  opposition: { actif: boolean; date: string | null };
  lien_statut?: 'disponible' | 'eteint' | 'refuse';
}

/**
 * Types de rendez-vous client (2026-10-04) — miroir de
 * `Taxonomy::RENDEZ_VOUS_TYPES` côté API : étiquette `rdv:<valeur>` → libellé.
 */
export const RENDEZ_VOUS_LABELS: Record<string, string> = {
  diagnostic: 'Premier échange',
  'echange-projet': 'Échange projet',
  salon: 'Salon',
};

/** Libellé humain d'un tag gouverné : `sect:btp` → « Secteur · btp » ; pour les autres, leur nom s'il est connu. */
export function tagLabel(slug: string, nom?: string): string {
  if (estDeCollecte(slug)) {
    const connu = nomEtiquette(slug, '');
    if (connu !== '') return connu;
  }
  const [namespace, value] = slug.split(':');
  if (value === undefined) return nom ?? slug;
  if (namespace === 'rdv') return `Rendez-vous · ${RENDEZ_VOUS_LABELS[value] ?? value}`;

  const namespaces: Record<string, string> = {
    sect: 'Secteur',
    taille: 'Taille',
    geo: 'Zone',
    svc: 'Intérêt',
    src: 'Source',
    'cand-offre': 'Offre',
    'cand-b2b': 'B2B',
    'cand-ia': 'IA',
    'cand-zone': 'Zone',
    'cand-dispo': 'Dispo',
    'cand-mobilite': 'Mobilité',
  };

  return `${namespaces[namespace ?? ''] ?? namespace ?? ''} · ${value}`;
}

// ── Lot 3 F8 — chronologie de la fiche (contrat : backend/openapi/crm/fiche-contact.yaml) ──

export type GenreTexte = 'appel' | 'note' | 'reponse';

export interface EntreeChronologie {
  id: string;
  genre: 'envoi' | 'reponse' | 'rebond' | 'opposition' | 'appel' | 'note' | 'tache' | 'etat';
  univers: 'business' | 'vivier';
  le: string;
  titre?: string;
  etat?: string;
  campagne?: string;
  reponse_id?: number;
  texte_disponible: boolean;
}

export interface ReponseChronologie {
  data: EntreeChronologie[];
  suivant: string | null;
}
