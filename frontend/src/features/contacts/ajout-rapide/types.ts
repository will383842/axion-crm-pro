/**
 * Types communs aux contacts de la démo (DM1-CON) : fiche, doublon, import.
 *
 * Ils vivent ici et non dans `crm-console/types.ts` (fichier partagé, interdit
 * à ce lot). Les libellés français n'ont qu'une source : ce fichier.
 */
import type { LifecycleStage, RelationType } from '@/features/crm-console/types';

/** D'où vient la fiche : obligatoire, sans quoi on ne peut ni la justifier ni la rectifier. */
export const PROVENANCES = [
  { valeur: 'salon', libelle: 'Salon ou événement' },
  { valeur: 'rencontre', libelle: 'Rencontre en personne' },
  { valeur: 'site', libelle: 'Formulaire du site' },
  { valeur: 'recommandation', libelle: 'Recommandation' },
  { valeur: 'fichier-client', libelle: 'Fichier client' },
  { valeur: 'autre', libelle: 'Autre (à préciser en note)' },
] as const;

export type Provenance = (typeof PROVENANCES)[number]['valeur'];

/** Les provenances posées par le CRM lui-même : jamais proposées à la saisie. */
const PROVENANCES_AUTOMATIQUES: Readonly<Record<string, string>> = {
  console: 'Ajout à la main',
  website: 'Site web de l’entreprise',
  'mentions-legales': 'Mentions légales du site de l’entreprise',
  'annuaire-entreprises': 'Annuaire des entreprises',
  envoi_reponse: 'Réponse à un e-mail',
  insee: 'INSEE',
  google_maps: 'Google Maps',
  pages_jaunes: 'Pages Jaunes',
  france_travail: 'France Travail',
  apporteur: 'Apporteur d’affaires',
  finess: 'Répertoire FINESS',
  osm: 'OpenStreetMap',
};

export function libelleProvenance(valeur: string): string {
  return PROVENANCES.find((p) => p.valeur === valeur)?.libelle ?? PROVENANCES_AUTOMATIQUES[valeur] ?? valeur;
}

const FONCTIONS: Readonly<Record<string, string>> = { decision_maker: 'Décideur', influencer: 'Prescripteur', gerant: 'Gérant', dirigeant: 'Dirigeant' };

/** La fonction est un texte libre (« Directrice achats ») ; seuls quelques codes d'import sont traduits. */
export const libelleFonction = (valeur: string): string => FONCTIONS[valeur] ?? valeur;

/** Une fiche contact telle que la démo la garde. */
export interface FicheContact {
  id: number;
  company_id: number;
  first_name: string;
  last_name: string;
  email: string;
  fonction: string;
  organisation: string;
  relation_type: RelationType;
  lifecycle_stage: LifecycleStage;
  provenance: string;
  person_key: string;
  /** Non nul : la fiche est dans la corbeille (restaurable, jamais supprimée). */
  retire_le: string | null;
  ne_plus_ecrire: boolean;
  /** Pourquoi, quand le serveur le dit (clé de `RAISON_ECRIRE_LIBELLES`). */
  ne_plus_ecrire_raison?: 'adresse_fermee' | null;
  verifie_il_y_a_jours: number;
  rappel_le: string | null;
  rappel_note: string | null;
  created_at: string;
}

export interface DoublonPropose {
  id: number;
  person_key: string;
  nom_complet: string;
  email: string;
  organisation: string;
  raison: 'meme_email' | 'meme_nom';
}

export interface DoublonsReponse {
  data: DoublonPropose[];
  /** Absent pour qui ne peut pas modifier, ou d'un serveur plus ancien. */
  adresse?: 'opposee' | 'fermee' | null;
}

export const RAISONS_DOUBLON: Record<DoublonPropose['raison'], string> = {
  meme_email: 'même adresse e-mail',
  meme_nom: 'même nom',
};

export interface NouveauContact {
  first_name: string;
  last_name: string;
  email: string;
  organisation: string;
  fonction?: string;
  provenance: string;
}

export interface AjoutReponse {
  resultat: 'cree' | 'fusionne';
  fiche: FicheContact;
}

// ── Import ────────────────────────────────────────────────────────────────

export type ChampImport = 'prenom' | 'nom' | 'email' | 'organisation' | 'fonction' | 'provenance' | 'ignorer';

export const CHAMPS_IMPORT: ReadonlyArray<{ valeur: ChampImport; libelle: string }> = [
  { valeur: 'prenom', libelle: 'Prénom' },
  { valeur: 'nom', libelle: 'Nom' },
  { valeur: 'email', libelle: 'E-mail' },
  { valeur: 'organisation', libelle: 'Organisation' },
  { valeur: 'fonction', libelle: 'Fonction' },
  { valeur: 'provenance', libelle: 'Provenance' },
  { valeur: 'ignorer', libelle: 'Ne pas importer' },
];

export interface LigneImport {
  ligne: number;
  prenom: string;
  nom: string;
  email: string;
  organisation: string;
  fonction: string;
  provenance: string;
}

export interface LigneRefusee {
  ligne: number;
  raison: string;
}

export interface LigneDoublon {
  ligne: number;
  existant: string;
}

export interface BilanImport {
  total: number;
  a_creer: number;
  refusees: LigneRefusee[];
  doublons: LigneDoublon[];
  sans_provenance: number[];
}

export interface RapportImport extends BilanImport {
  crees: number;
}

export interface TravailImport {
  id: string;
  statut: 'en_cours' | 'termine';
  total: number;
  traitees: number;
  rapport: RapportImport | null;
}

// ── Fiche d'une personne ──────────────────────────────────────────────────

export type VerdictEcrire = 'oui' | 'non' | 'prudence';

export interface DroitEcrire {
  verdict: VerdictEcrire;
  raison: string;
}

export type EtatEnvoi = 'en_file' | 'parti' | 'refuse' | 'repondu' | 'annule';

export const ETAT_ENVOI_LIBELLES: Record<EtatEnvoi, string> = {
  en_file: 'En file',
  parti: 'Parti',
  refuse: 'Refusé',
  repondu: 'Répondu',
  annule: 'Annulé',
};

/** Forme de la démo (phrase toute faite). */
interface EnvoiRedige {
  id: string;
  message: string;
  etat: EtatEnvoi;
  raison: string;
  le: string | null;
}

/** Forme du serveur (`App\Crm\Fiche\EnvoisContact`, lot 3 F7). */
interface EnvoiServeur {
  inscription_id: string;
  campagne: string | null;
  etape: number;
  etat: EtatEnvoi;
  date: string;
  dernier_recours: boolean;
}

export type EnvoiFiche = EnvoiRedige | EnvoiServeur;

export type EtatProspection = 'efface' | 'ecarte' | 'cliente' | 'demande' | 'repondu' | 'contacte' | 'en_file' | 'a_contacter';

export interface CanalFiche {
  canal: 'email' | 'appel' | 'sms' | 'lettre' | 'reseau';
  valeur: string | null;
  etat: 'ouvert' | 'oppose' | 'inconnu';
  motifs: string[];
  ecartable: 'email' | 'telephone' | null;
}

/** Les raisons de `droit_ecrire` que le serveur envoie en code ; une phrase passe telle quelle. */
export const RAISON_ECRIRE_LIBELLES: Record<string, string> = {
  opposition: 'Cette personne s’est opposée.',
  adresse_fermee: 'Son adresse e-mail ne fonctionne pas (message revenu en erreur, ou adresse invalide).',
  ecarte: 'Cette personne a été mise à l’écart.',
  efface: 'Cette personne a été effacée.',
  ne_pas_demarcher: 'Son entreprise est sur la liste « ne pas démarcher ».',
  verifier_avant_envoi: 'Aucune opposition connue par e-mail : à vérifier avant tout envoi.',
};

/** Ce que la fiche ajoute à la chronologie d'une personne (champ `fiche` de la réponse). */
export interface FicheDetail {
  contact_id: number;
  /** t3 — à renvoyer en `If-Match` ; absente d'une ancienne API et de la démo. */
  version?: string | null;
  first_name: string;
  last_name: string;
  email: string;
  /** `email` est masquée pour ce compte : elle ne repart pas telle quelle. */
  email_masque?: boolean;
  /** Absent d'une ancienne API : le champ n'est alors pas proposé. */
  telephone?: string;
  telephone_masque?: boolean;
  fonction: string;
  organisation: string;
  etape: LifecycleStage;
  provenance: string;
  retire_le: string | null;
  droit_ecrire: DroitEcrire;
  envois: EnvoiFiche[];
  rappel_le: string | null;
  rappel_note: string | null;
  /** Lot 3 F7 — absents d'une ancienne API (et de la démo) : les blocs et gestes correspondants ne s'affichent pas. */
  canaux?: CanalFiche[];
  /** V4-15 — le verdict du serveur pour un appel ou un rappel : seul « ouvert » est accepté. */
  etat_telephone?: 'ouvert' | 'oppose' | 'inconnu';
  /** V4-15 — pourquoi c'est opposé : elle refuse d'être appelée, seul ce numéro est opposé (standard partagé…), ou elle s'oppose à tout contact (STOP, demande, entreprise). */
  motif_telephone?: 'personne' | 'numero' | 'opposition' | null;
  ecart?: { le: string; motif: string } | null;
  efface?: boolean;
  etat_prospection?: EtatProspection;
}

export interface CorbeilleLigne {
  id: number;
  person_key: string;
  first_name: string;
  last_name: string;
  email: string;
  organisation: string;
  retire_le: string;
}

/** `2027-01-12T08:30:00Z` → `12/01/2027` (fuseau de Paris). */
export function dateFr(iso: string | null | undefined): string {
  if (iso === null || iso === undefined) return '—';
  const brut = iso.length === 10 ? `${iso}T12:00:00Z` : iso;
  const d = new Date(brut);
  if (Number.isNaN(d.getTime())) return iso;
  return new Intl.DateTimeFormat('fr-FR', { day: '2-digit', month: '2-digit', year: 'numeric', timeZone: 'Europe/Paris' }).format(d);
}

/** Le message en français qu'explique le serveur (422, 409), sinon `null`. */
export function messageServeur(err: unknown): string | null {
  if (typeof err === 'object' && err !== null) {
    const e = err as { response?: { data?: { message?: string } } };
    return e.response?.data?.message ?? null;
  }
  return null;
}

/** Les erreurs de champ renvoyées par le serveur (`errors`, réponse 422), à plat. */
export function erreursDeChamps(err: unknown): string[] {
  const erreurs = (err as { response?: { data?: { errors?: Record<string, string[]> } } }).response?.data?.errors;
  return erreurs === undefined ? [] : Object.values(erreurs).flat();
}
