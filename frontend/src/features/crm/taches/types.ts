/**
 * Une tâche du CRM. Elle vit dans `activities` (type `task`) : il n'existe ni
 * table ni type « crm_tasks ». L'origine dit d'où elle vient : saisie à la
 * main, ou créée par une réponse reçue (Envoi).
 */
export type OrigineTache = 'manuelle' | 'reponse';
export type GenreTache = 'tache' | 'rendez_vous' | 'relance';

export interface Tache {
  id: string;
  titre: string;
  /** Le nom de l'entreprise ou de l'événement concerné. */
  contexte: string;
  origine: OrigineTache;
  genre: GenreTache;
  /** Échéance, AAAA-MM-JJ. */
  echeance: string;
  /** Heure « HH:MM » ; `null` : sans heure. */
  heure: string | null;
  faite: boolean;
  faite_le: string | null;
}

export interface CompteursTaches {
  a_faire: number;
  aujourdhui: number;
  en_retard: number;
}

export interface ReponseTaches {
  /** « Aujourd'hui » du serveur, AAAA-MM-JJ. */
  aujourdhui: string;
  data: Tache[];
  /**
   * LE compte des tâches, fait par le serveur : `a_faire` = en retard + aujourd'hui. L'accueil et « Mes tâches » le lisent, aucun
   * des deux ne recompte. Absent d'un serveur plus ancien : l'écran dit alors que le nombre manque.
   */
  compteurs?: CompteursTaches;
  /** Réglage « Recevoir mes tâches à 08:00 par e-mail ». */
  rappel_matin: boolean;
  /** `false` : le serveur refuserait le réglage, l'écran ne le propose pas. */
  rappel_disponible?: boolean;
}

export interface NouvelleTache {
  titre: string;
  contexte?: string;
  echeance?: string | undefined;
  heure?: string | null | undefined;
}
