/**
 * V1-28 — LE REGISTRE DU MENU (maquette M-A, écran E-01).
 *
 * Le menu n'est plus écrit en dur dans `Sidebar.tsx` : il est LU ici. Une entrée = une ligne
 * (section, adresse, libellé, ordre, icône, drapeaux). Une nouvelle fonction s'ajoute dans une
 * section existante, sans refonte. Les sections sont stables ; leur contenu s'étend.
 *
 * Toute fonction neuve est FERMÉE par défaut : une entrée à drapeau n'apparaît que si le drapeau est
 * ouvert (`DRAPEAUX_FERMES` = tout fermé). La visibilité par rôle (owner/admin/operator/viewer)
 * est le travail de V1-29 : le champ `role` est déjà là, il n'est pas encore lu.
 */
import type { CleCompteur } from '@/features/a-traiter/compteurs';
import type { CleCompteurEnvoi } from './navigationEnvoi';

export interface DrapeauxMenu {
  /** Console v2 ouverte (hub contacts, arbitrage, propositions). */
  console_v2: boolean;
  /** Univers « vivier » ouvert. */
  vivier: boolean;
  /** L'utilisateur est le propriétaire. */
  owner: boolean;
  /** La file LinkedIn est servie par le serveur. */
  linkedin: boolean;
  /** L'espace Envoi existe pour cet utilisateur. */
  envoi: boolean;
  /** « Apporteurs (réseau) » : reste fermé tant que V2-31 n'est pas en ligne. */
  apporteurs_reseau: boolean;
}

export const DRAPEAUX_FERMES: DrapeauxMenu = {
  console_v2: false,
  vivier: false,
  owner: false,
  linkedin: false,
  envoi: false,
  apporteurs_reseau: false,
};

export interface SectionRegistre {
  id: string;
  title: string;
  ordre: number;
  /** Section sans en-tête, toujours dépliée (l'accueil). */
  sansTitre?: boolean;
  /** Repliée à l'arrivée (Administration technique). */
  repliee?: boolean;
  /** Couleur de l'espace : Envoi garde son turquoise. */
  produit?: 'envoi';
}

export interface EntreeRegistre {
  section: string;
  to: string;
  label: string;
  ordre: number;
  /** Clé d'icône, résolue par `Sidebar.tsx`. */
  icone: string;
  /** Tous ces drapeaux doivent être ouverts. */
  drapeaux?: Array<keyof DrapeauxMenu>;
  /** Cachée dès que ce drapeau est ouvert (ancien écran remplacé). */
  sauf?: keyof DrapeauxMenu;
  /** Pour V1-29 : rôle minimal. Pas encore lu. */
  role?: 'owner' | 'admin' | 'operator' | 'viewer';
  dataTour?: string;
  compteur?: CleCompteur;
  compteurEnvoi?: CleCompteurEnvoi;
  pointDeFeu?: boolean;
}

export const SECTIONS_REGISTRE: SectionRegistre[] = [
  { id: 'accueil', title: 'Accueil', ordre: 0, sansTitre: true },
  { id: 'a-traiter', title: 'À traiter', ordre: 10 },
  { id: 'ma-base', title: 'Ma base', ordre: 20 },
  { id: 'collecte', title: 'Collecte', ordre: 30 },
  { id: 'ciblage', title: 'Ciblage', ordre: 40 },
  { id: 'presse', title: 'Presse', ordre: 50 },
  { id: 'reseaux', title: 'Réseaux', ordre: 60 },
  { id: 'envoi', title: 'Envoi', ordre: 70, produit: 'envoi' },
  { id: 'reglages', title: 'Réglages et conformité', ordre: 80 },
  { id: 'technique', title: 'Administration technique', ordre: 90, repliee: true },
];

export const ENTREES_REGISTRE: EntreeRegistre[] = [
  { section: 'accueil', to: '/', label: 'Tableau de bord', ordre: 1, icone: 'accueil', dataTour: 'nav-dashboard' },
  { section: 'accueil', to: '/taches', label: 'Mes tâches', ordre: 2, icone: 'taches' },

  { section: 'a-traiter', to: '/doublons', label: 'Doublons à vérifier', ordre: 1, icone: 'doublons', compteur: 'doublons' },
  { section: 'a-traiter', to: '/console/arbitrage', label: 'Personnes à rattacher', ordre: 2, icone: 'arbitrage', drapeaux: ['console_v2'], compteur: 'a_rattacher' },
  { section: 'a-traiter', to: '/console/propositions', label: 'Propositions à valider', ordre: 3, icone: 'propositions', drapeaux: ['console_v2', 'owner'], compteur: 'propositions' },
  { section: 'a-traiter', to: '/rgpd/effacements', label: 'Effacements demandés', ordre: 4, icone: 'rgpd', compteur: 'demandes_rgpd' },

  { section: 'ma-base', to: '/companies', label: 'Entreprises', ordre: 1, icone: 'entreprises', dataTour: 'nav-companies' },
  { section: 'ma-base', to: '/console/contacts', label: 'Contacts', ordre: 2, icone: 'contacts', drapeaux: ['console_v2'] },
  { section: 'ma-base', to: '/contacts', label: 'Contacts', ordre: 2, icone: 'contacts-ancien', sauf: 'console_v2' },
  { section: 'ma-base', to: '/console/lettre-et-guide', label: 'Newsletter et guide', ordre: 3, icone: 'lettre', drapeaux: ['console_v2'] },
  { section: 'ma-base', to: '/origines', label: 'Origines des contacts', ordre: 4, icone: 'origines', drapeaux: ['console_v2'] },
  { section: 'ma-base', to: '/console/vivier', label: 'Candidats', ordre: 5, icone: 'candidats', drapeaux: ['console_v2', 'vivier'] },
  // V2-31 livrera l'écran ; d'ici là le drapeau reste fermé (aucun lien vers une page absente).
  { section: 'ma-base', to: '/apporteurs', label: 'Apporteurs (réseau)', ordre: 6, icone: 'apporteurs', drapeaux: ['apporteurs_reseau'] },

  { section: 'collecte', to: '/collectes', label: 'Collectes', ordre: 1, icone: 'collectes', dataTour: 'nav-campaigns' },
  { section: 'collecte', to: '/coverage', label: 'Carte de France', ordre: 2, icone: 'carte' },
  { section: 'collecte', to: '/scraper-runs', label: 'Historique des collectes', ordre: 3, icone: 'passages' },

  { section: 'ciblage', to: '/audiences', label: 'Audiences', ordre: 1, icone: 'audiences' },
  { section: 'ciblage', to: '/listes', label: 'Listes', ordre: 2, icone: 'listes' },
  { section: 'ciblage', to: '/prospection-linkedin', label: 'File LinkedIn', ordre: 3, icone: 'linkedin', drapeaux: ['linkedin'] },

  { section: 'presse', to: '/media', label: 'Médias', ordre: 1, icone: 'medias' },
  { section: 'presse', to: '/journalists', label: 'Journalistes', ordre: 2, icone: 'journalistes' },
  { section: 'presse', to: '/presse/envois', label: 'Communiqués envoyés', ordre: 3, icone: 'envois' },

  { section: 'reseaux', to: '/federations', label: 'Fédérations et ordres', ordre: 1, icone: 'federations' },
  { section: 'reseaux', to: '/evenements', label: 'Événements', ordre: 2, icone: 'evenements' },

  { section: 'envoi', to: '/envoi/campagnes', label: 'Campagnes', ordre: 1, icone: 'campagnes', drapeaux: ['envoi'] },
  { section: 'envoi', to: '/envoi/reponses', label: 'Réponses', ordre: 2, icone: 'reponses', drapeaux: ['envoi'], compteurEnvoi: 'reponses_a_traiter' },
  { section: 'envoi', to: '/envoi/domaines', label: 'Domaines', ordre: 3, icone: 'domaines', drapeaux: ['envoi'] },

  { section: 'reglages', to: '/settings', label: 'Paramètres', ordre: 1, icone: 'parametres', dataTour: 'nav-settings' },
  { section: 'reglages', to: '/users', label: 'Utilisateurs', ordre: 2, icone: 'utilisateurs' },
  { section: 'reglages', to: '/tags', label: 'Étiquettes', ordre: 3, icone: 'etiquettes' },
  { section: 'reglages', to: '/rgpd/requests', label: 'Demandes RGPD', ordre: 4, icone: 'rgpd' },

  { section: 'technique', to: '/admin/observability', label: 'Santé du système', ordre: 1, icone: 'sante' },
  { section: 'technique', to: '/llm/router', label: 'Moteurs d’IA', ordre: 2, icone: 'moteurs' },
  { section: 'technique', to: '/llm/proxy-providers', label: 'Serveurs relais', ordre: 3, icone: 'relais' },
  { section: 'technique', to: '/llm/rotations', label: 'Rotation des accès', ordre: 4, icone: 'rotation' },
  { section: 'technique', to: '/rgpd/ai-act', label: 'Registre de l’IA', ordre: 5, icone: 'registre-ia' },
  { section: 'technique', to: '/audit-logs', label: 'Journal des actions', ordre: 6, icone: 'journal' },
];

export interface SectionMenu extends SectionRegistre {
  items: EntreeRegistre[];
}

const visible = (e: EntreeRegistre, d: DrapeauxMenu): boolean =>
  (e.drapeaux ?? []).every((k) => d[k]) && (e.sauf === undefined || !d[e.sauf]);

/** Le menu à afficher : sections triées, entrées triées, sections vides retirées. */
export function construireMenu(
  drapeaux: DrapeauxMenu,
  sections: SectionRegistre[] = SECTIONS_REGISTRE,
  entrees: EntreeRegistre[] = ENTREES_REGISTRE,
): SectionMenu[] {
  return [...sections]
    .sort((a, b) => a.ordre - b.ordre)
    .map((s) => ({
      ...s,
      items: entrees.filter((e) => e.section === s.id && visible(e, drapeaux)).sort((a, b) => a.ordre - b.ordre),
    }))
    .filter((s) => s.items.length > 0);
}
