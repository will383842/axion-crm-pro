/** Contrats du gabarit commun des listes de contacts : un écran décrit ses cases, ses filtres et ses lignes. */
import type { ReactNode } from 'react';
import type { LucideIcon } from 'lucide-react';
import type { StatusTone } from '@/components/ui';

export type Ton = 'ocre' | 'vert' | 'prune' | 'framboise' | 'or' | 'mocha';
export type Filtres = Record<string, string>;

export type Canal = 'site' | 'telephone' | 'email' | 'linkedin' | 'youtube' | 'page' | 'inscription';
/** a_demander : la liste ne rend pas la valeur, la fiche la donne au clic. */
export type EtatCanal = 'ouvert' | 'absent' | 'oppose' | 'inconnu' | 'masque' | 'a_demander';
export interface Coordonnee { etat: EtatCanal; valeur?: string; a_verifier?: boolean }
export type Canaux = Partial<Record<Canal, Coordonnee>>;

export interface ContactPris { id: number; le: string; par: string | null; par_moi: boolean }
export interface Principal { nom: string; fonction: string | null; canal: 'email' | 'telephone' }
/** Ajouté à chaque ligne par `vue=fiches`. */
export interface AvecContact { canaux: Canaux; principal: Principal | null; contact_pris: ContactPris | null }

export interface Case {
  id: string; libelle: string; icone: LucideIcon;
  pose: Filtres;                 // ce que la case pose ; les autres clés de `clesCase` sont vidées
  nombre: number | null;         // null = inconnu, affiché « … »
  calculeLe?: string | null;
  lien?: string;                 // une case qui mène à un autre écran
}
export interface Filtre {
  cle: string; libelle: string; genre: 'choix' | 'texte' | 'date';
  options?: { value: string; label: string; nombre?: number }[];
  aide?: string; neutre?: string;          // valeur sans effet, '' par défaut
  coordonnee?: true;                       // retiré sans le droit voirCoordonnees
  visible?: boolean;
}
export interface Presence { cle: string; valeur: string; libelle: string; icone: LucideIcon; coordonnee?: true }
export interface Colonne<T> { titre: string; rendre: (l: T) => ReactNode }
export interface Ligne {
  cle: string; nom: string; carre: { icone: LucideIcon | null; mot: string; grand?: string };
  ligne2: ReactNode; ligne3?: ReactNode;
  pastille?: { ton: StatusTone; mot: string }; fiche: { to: string; params: Record<string, string> };
}
export interface Lecture<T> {
  lignes: T[]; total: number | null; calculeLe?: string | null; aRelire?: boolean;
  avis?: { ton: 'info' | 'attention'; message: string };   // trop_court, filtre_refuse, degraded
  chargement: boolean; precedent: boolean; erreur: unknown; recharger: () => void;
  pagination: { genre: 'pages'; page: number; derniere: number | null; suite: boolean; aller: (p: number) => void }
            | { genre: 'curseur'; rendre: ReactNode };      // <AfficherLaSuite/>
}
