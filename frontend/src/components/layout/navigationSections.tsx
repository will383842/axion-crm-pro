/**
 * Le menu du registre rangé par sections, avec ses icônes. L’écran affiche désormais le menu à deux
 * niveaux (`MenuDeuxNiveaux.tsx`) ; ces fonctions portent les gardes du registre (libellés, droits, icônes).
 */
import type { ReactNode } from 'react';
import {
  LayoutDashboard, Building2, Users as UsersIcon, Map as MapIcon, Store, Activity, Bot, Network, RotateCw, ShieldCheck,
  FileText, ScrollText, UserCog, Settings as SettingsIcon, Megaphone, Hash, Users2, Newspaper, Podcast, Mic, Mail, Scale, Send,
  GraduationCap, CalendarDays, Landmark, Compass, CopyCheck, ListChecks, Inbox, Linkedin, Briefcase, Target, List, UserX,
  Handshake, UserSearch, History, Gauge, UserCheck, Factory, NotebookText, KeyRound,
} from 'lucide-react';
import { construireMenu, DRAPEAUX_FERMES, type DrapeauxMenu } from './navigationRegistre';
import type { CleCompteurEnvoi } from './navigationEnvoi';
import type { ConsoleFeatures } from '@/features/crm-console/useConsoleFeatures';
import type { CleCompteur } from '@/features/a-traiter/compteurs';

export interface NavItem {
  to: string;
  label: string;
  icon: ReactNode;
  dataTour?: string;
  locked?: boolean;
  /**
   * Pastille « À traiter » (audit UX lot 8) : le nombre d'éléments en attente
   * de la file, servi par `/crm/a-traiter/compteurs`. Rien n'est affiché tant
   * que le compteur est inconnu, en échec ou nul.
   */
  compteur?: CleCompteur;
  /** DM0-COQ — pastille de la barre d'Envoi, servie par `GET /envoi/compteurs`. */
  compteurEnvoi?: CleCompteurEnvoi;
  /** DM0-COQ — point de feu des envois (« Santé des envois »). */
  pointDeFeu?: boolean;
}

export interface NavSection {
  id: string;
  title: string;
  items: NavItem[];
  /** Section sans en-tête, toujours dépliée (le tableau de bord seul). */
  sansTitre?: boolean;
  /** Repliée à l'arrivée (lue du registre). */
  repliee?: boolean;
  /** Espace du produit, quand la section est celle d'Envoi. */
  produit?: 'envoi';
}

/**
 * Lot 2 UX (audit du 02/10/2026, P1-1 et P1-2) — la barre RÉORGANISÉE.
 *
 * Avant : 27 entrées, dont ONZE sous « Contacts » (contacts, entreprises,
 * presse, événements, fédérations, doublons…) et six outils de développeur
 * au premier niveau (« LLM Router », « Proxies », « Rotations »,
 * « Observabilité », « Registre AI Act », « Journaux d'audit »).
 *
 * Après : le tableau de bord seul en tête, des sections claires dans l'ordre
 * de la journée, puis une section « Technique » en dernier :
 *  - À traiter         : ce qui attend une décision (doublons, rattachements) ;
 *  - Ma base           : entreprises, contacts, newsletter et guide,
 *                        candidats (les entreprises étrangères passent par le filtre Pays ;
 *                        pas d’entrée par pays) ;
 *  - Presse            : médias, journalistes, communiqués ;
 *  - Réseaux           : fédérations et ordres, événements ;
 *  - Ciblage           : audiences, listes (CHOISIR à qui s'adresser) ;
 *  - Alimenter la base : collectes, carte de France (FAIRE ENTRER des
 *                        entreprises — un autre geste que cibler, revue A09) ;
 *  - Réglages          : paramètres, utilisateurs, étiquettes, demandes RGPD ;
 *  - Technique         : REPLIÉE par défaut (l'accordéon ne l'ouvre que si la
 *    page courante en fait partie, ou sur un clic). Tout y est renommé en
 *    français ; les routes, elles, ne changent pas.
 *
 * Un libellé = un mot partout : le menu, le titre de la page et le fil
 * d'Ariane (`AutoBreadcrumbs.tsx`) disent la même chose — garde
 * `tests/components/navigation-cible.test.tsx`.
 *
 * Les `data-tour` de la visite guidée sont préservés (nav-dashboard,
 * nav-companies, nav-settings, nav-campaigns).
 */
const icone = (I: typeof LayoutDashboard) => <I className="h-4 w-4" />;

/** Icône de chaque clé du registre (`navigationRegistre.ts`) : UNE icône distincte par entrée (test navigation-registre). */
export const ICONES: Record<string, typeof LayoutDashboard> = {
  accueil: LayoutDashboard, taches: ListChecks, affaires: Briefcase, doublons: CopyCheck, arbitrage: Scale, 'a-valider': UserCheck,
  propositions: Inbox, effacements: UserX, entreprises: Building2, contacts: Users2, 'contacts-ancien': UsersIcon,
  lettre: Mail, origines: Compass, candidats: GraduationCap, apporteurs: Handshake, 'prospects-apporteurs': UserSearch, collectes: Megaphone,
  carte: MapIcon, 'vue-ensemble': Gauge, passages: History, sites: Store, segments: Target, listes: List, linkedin: Linkedin, medias: Newspaper, podcasts: Podcast,
  journalistes: Mic, envois: Send, federations: Landmark, evenements: CalendarDays, parametres: SettingsIcon,
  utilisateurs: UserCog, etiquettes: Hash, rgpd: ShieldCheck, sante: Activity, moteurs: Bot, relais: Network,
  rotation: RotateCw, 'registre-ia': FileText, journal: ScrollText,
  secteurs: Factory, 'journal-crm': NotebookText, droits: KeyRound,
};

/** Identifiant de la section repliée par défaut — lu par la garde. */
export const SECTION_TECHNIQUE = 'technique';

/**
 * L'arborescence complète du menu, pour l'écran et pour les gardes. Elle est LUE du registre
 * (`navigationRegistre.ts`) : ici on ne fait que poser les icônes.
 */
export function sectionsDeNavigation(
  features: ConsoleFeatures,
  owner = false,
  linkedin = false,
  autres: Partial<Pick<DrapeauxMenu, 'envoi' | 'apporteurs_reseau' | 'a_valider'>> = {},
  /** V1-29 — les droits du compte. Absent : pas de filtre (gardes) ; présent, même vide : seules les entrées permises. */
  permissions?: ReadonlySet<string>,
): NavSection[] {
  const drapeaux: DrapeauxMenu = {
    ...DRAPEAUX_FERMES,
    console_v2: features.console_v2,
    vivier: features.universes?.vivier === true,
    owner,
    linkedin,
    ...autres,
  };
  return construireMenu(drapeaux, undefined, undefined, permissions).map(({ items, ...section }) => ({
    ...section,
    items: items.map(({ icone: cle, section: _s, ordre: _o, drapeaux: _d, sauf: _x, permission: _p, ...item }) => ({
      ...item,
      icon: icone(ICONES[cle] ?? LayoutDashboard),
    })),
  }));
}

/**
 * Entrée active : '/' et '/collecte' en correspondance EXACTE (« Vue d'ensemble » ne doit pas rester allumée sur
 * `/collecte/passages`, qui a sa propre entrée ; en revanche elle reste allumée sur `/collecte/systemes/*`, qui n'a pas d'entrée) ; les autres : exacte ou sous-chemin.
 */
export function entreeActive(to: string, chemin: string): boolean {
  if (to === '/collecte') return chemin === to || chemin === '/collecte/systemes' || chemin.startsWith('/collecte/systemes/');
  if (to === '/') return chemin === to;
  return chemin === to || chemin.startsWith(`${to}/`);
}
