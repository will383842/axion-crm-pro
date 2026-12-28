/** MC-07 — « Contacts à valider » (E-34, E-34b) : la forme des réponses de `/crm/reseau/a-valider`, et leurs mots à l'écran. */
import type { StatusTone } from '@/components/ui/StatusPill';

export type Entite = 'entreprise' | 'personne';
export type TypeTransmission = 'entreprise' | 'entreprise_interlocuteur' | 'media';
export type StatutTransmission = 'a_valider' | 'a_arbitrer' | 'validee' | 'refusee' | 'opposee' | 'remplacee' | 'annulee' | 'effacee';
export type ActionProposee = 'creer' | 'mettre_a_jour' | 'a_arbitrer';
export type Coordonnee = 'email' | 'telephone';
/** Ce que ferait la validation, champ par champ (`SituationEnrichissement::effet()`). */
export type Effet = 'identique' | 'garde' | 'rempli' | 'conflit' | 'bloquant' | 'laisse';

export const EFFACEMENT_DANS_LE_CARNET = 'effacement_dans_le_carnet';

export interface LigneAValider {
  id: number;
  type: TypeTransmission;
  statut: StatutTransmission;
  action_proposee: ActionProposee;
  recu_le: string;
  entreprise: string | null;
  personne: string | null;
  candidats: number;
  alerte: string | null;
}

export interface ChampCompare {
  champ: string;
  avant: string | null;
  origine_avant: string | null;
  transmis: string | null;
  apres: string | null;
  effet: Effet;
}

export interface Candidate {
  id: number;
  entreprise_id: number;
  motif: string;
  a_la_corbeille: boolean;
  protegee: boolean;
  champs: ChampCompare[];
  /** Entreprise seulement : ce qui ne sera pas écrit d'une NOUVELLE personne dans cette fiche. `null` : on n'a pas pu le savoir. */
  coordonnees_fermees?: Coordonnee[] | null;
  /** La fiche proche a refusé d'être contactée. `null` : on n'a pas pu le savoir. Absent : serveur plus ancien. */
  a_refuse?: boolean | null;
}

export type Valeurs = Record<string, string | null>;

export interface TransmissionDetail {
  id: number;
  type: TypeTransmission;
  statut: StatutTransmission;
  action_proposee: ActionProposee;
  recu_le: string;
  decidee_le: string | null;
  lot_id: string | null;
  empreinte: string;
  alerte: string | null;
  /** Pour une fiche à créer : ce qui ne sera pas écrit. `null` : on n'a pas pu le savoir. */
  coordonnees_fermees: Coordonnee[] | null;
  /** `null` : opposée, effacée ou mise à l'écart ; plus rien ne se montre. */
  transmis: { entreprise: Valeurs; personne: Valeurs | null } | null;
  entreprises_candidates: Candidate[];
  personnes_candidates: Candidate[];
  transmis_par: string;
  /** L'état de l'apporteur au CRM ; `null` : inconnu du CRM. Absent : serveur plus ancien. */
  apporteur?: { id: string; statut: string; etape?: string | null } | null;
}

export interface GesteJournal {
  geste: string;
  entite: Entite;
  entite_id: number;
  /** Lu à l'affichage ; `null` : personne effacée. */
  nom: string | null;
  champ: string | null;
  valeur_avant: string | null;
  valeur_apres: string | null;
  origine_avant: string | null;
  le: string;
  par: string | null;
}

export interface DecisionJournal {
  id: number;
  type: TypeTransmission;
  statut: StatutTransmission;
  lot_id: string | null;
  decidee_le: string;
  decidee_par: string | null;
  intitule: string | null;
  entreprise_id: number | null;
  entreprise_nom: string | null;
  contact_id: number | null;
  contact_nom: string | null;
  annulable: boolean;
  gestes: GesteJournal[];
}

interface FicheCitee { entite: Entite; entite_id: number; nom: string | null }
export interface BilanAnnulation {
  lot: string;
  apercu: boolean;
  remises: Array<FicheCitee & { champ: string; valeur_actuelle: string | null; valeur_remise: string | null }>;
  laissees: Array<FicheCitee & { champ: string | null; raison: string; message: string }>;
  corbeille: FicheCitee[];
  propositions_refermees: number;
}

export interface PageDe<T> { data: T[]; meta: { total: number; per_page: number; page: number } }

// ── Les mots ────────────────────────────────────────────────────────────────

type Pastille = readonly [texte: string, ton: StatusTone];

export const STATUTS: Record<StatutTransmission, Pastille> = {
  a_valider: ['À valider', 'info'], a_arbitrer: ['À vous de choisir', 'warning'], validee: ['Validée', 'success'], refusee: ['Refusée', 'neutral'],
  opposee: ['Écartée', 'danger'], remplacee: ['Remplacée', 'neutral'], annulee: ['Annulée', 'neutral'], effacee: ['Effacée', 'neutral'],
};
export const TYPES: Record<TypeTransmission, string> = { entreprise: 'Entreprise seule', entreprise_interlocuteur: 'Entreprise et personne', media: 'Média' };
export const ACTIONS: Record<ActionProposee, Pastille> = { creer: ['Nouvelle fiche', 'info'], mettre_a_jour: ['Fiche existante', 'success'], a_arbitrer: ['À vous de choisir', 'warning'] };
export const MOTIFS: Record<string, string> = {
  meme_siret: 'Même SIRET', meme_siren: 'Même SIREN', meme_domaine: 'Même site', meme_telephone: 'Même téléphone', nom_ville_fort: 'Même nom, même ville',
  nom_ville_proche: 'Nom proche, même ville', meme_email: 'Même e-mail', email_en_doublon: 'E-mail porté par plusieurs fiches', meme_nom_personne: 'Même nom', nom_personne_proche: 'Nom proche',
};
export const EFFETS: Record<Effet, Pastille> = {
  identique: ['Identique', 'neutral'], garde: ['Inchangé', 'neutral'], rempli: ['Sera rempli', 'success'], conflit: ['Différent', 'warning'], bloquant: ['Bloquant', 'danger'], laisse: ['Pas écrit', 'warning'],
};
export const GESTES: Record<string, string> = {
  fiche_creee: 'Fiche créée', champ_rempli: 'Champ rempli', champ_remplace: 'Champ remplacé', provenance_ajoutee: 'Provenance notée', rattachement: 'Proposition ouverte', annulation: 'Annulation',
};

/** Clé de la transmission, colonne de la fiche, libellé. L'ordre est celui de l'écran. */
export const CHAMPS: Record<Entite, ReadonlyArray<{ cle: string; colonne: string; libelle: string; max: number }>> = {
  entreprise: [
    { cle: 'denomination', colonne: 'denomination', libelle: 'Nom', max: 200 }, { cle: 'siren', colonne: 'siren', libelle: 'SIREN', max: 9 }, { cle: 'siret', colonne: 'siret', libelle: 'SIRET', max: 14 },
    { cle: 'code_postal', colonne: 'postcode', libelle: 'Code postal', max: 10 }, { cle: 'ville', colonne: 'city', libelle: 'Ville', max: 100 }, { cle: 'site_web', colonne: 'website', libelle: 'Site', max: 300 },
  ],
  personne: [
    { cle: 'prenom', colonne: 'first_name', libelle: 'Prénom', max: 100 }, { cle: 'nom', colonne: 'last_name', libelle: 'Nom', max: 100 }, { cle: 'fonction', colonne: 'title', libelle: 'Fonction', max: 100 },
    { cle: 'email', colonne: 'email', libelle: 'E-mail', max: 254 }, { cle: 'telephone', colonne: 'phone', libelle: 'Téléphone', max: 30 },
  ],
};
export const libelleColonne = (entite: Entite, colonne: string): string =>
  CHAMPS[entite].find((c) => c.colonne === colonne)?.libelle ?? (colonne === 'deleted_at' ? 'mise à la corbeille' : colonne === 'city_name' ? 'Commune affichée' : colonne);

export const quand = (iso: string): string => new Date(iso).toLocaleString('fr-FR', { timeZone: 'Europe/Paris', day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' });
export const pluriel = (n: number, un: string, des: string): string => `${n} ${n > 1 ? des : un}`;
export const enAttente = (s: StatutTransmission): boolean => s === 'a_valider' || s === 'a_arbitrer';

/** Une personne sans nom ici a été effacée : on garde le numéro de sa fiche, jamais plus. */
export const nomDeFiche = (entite: Entite, id: number, nom: string | null): string =>
  nom !== null && nom !== '' ? nom : entite === 'personne' ? `Personne n° ${id} (nom masqué)` : `Entreprise n° ${id}`;

/** Jamais la référence technique d'un apporteur, même rendue par un serveur plus ancien. */
export const nomApporteur = (recu: string | null | undefined): string => {
  const nom = (recu ?? '').trim();
  return nom === '' || /site:apporteur/i.test(nom) ? 'Apporteur inconnu' : nom;
};

/** « Transmis par » : de quoi vérifier avant de valider. Tout autre état qu'actif se voit. */
export const etatApporteur = (a: { statut: string; etape?: string | null } | null): Pastille => {
  if (a === null) return ['Inconnu du CRM', 'danger'];
  if (a.etape === 'sans_suite') return ['Sans suite', 'warning'];
  const etats: Record<string, Pastille> = { actif: ['Apporteur actif', 'success'], en_attente: ['Apporteur en attente', 'warning'], suspendu: ['Apporteur suspendu', 'warning'], termine: ['Apporteur terminé', 'warning'] };
  return etats[a.statut] ?? ['Apporteur connu, état à vérifier', 'warning'];
};

export const nomTransmis = (d: TransmissionDetail): string | null =>
  [d.transmis?.personne?.['prenom'], d.transmis?.personne?.['nom']].filter(Boolean).join(' ') || null;
export const intituleDe = (d: TransmissionDetail): string => nomTransmis(d) ?? d.transmis?.entreprise['denomination'] ?? 'Contenu retiré';

/** « L’adresse et le numéro ne seront pas écrits. » Ni qui, ni pourquoi. */
export function phraseFermees(fermees: Coordonnee[]): string {
  if (fermees.length > 1) return 'L’adresse et le numéro ne seront pas écrits.';
  return fermees[0] === 'email' ? 'L’adresse ne sera pas écrite.' : 'Le numéro ne sera pas écrit.';
}
