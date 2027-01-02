/**
 * V1-28 — LE REGISTRE DU MENU (maquette M-A, écran E-01).
 *
 * Le menu n'est pas écrit en dur dans un composant : il est LU ici. Une entrée = une ligne
 * (section, adresse, libellé, ordre, icône, drapeaux). Une nouvelle fonction s'ajoute dans une
 * section existante, sans refonte. Les sections sont stables ; leur contenu s'étend.
 *
 * Toute fonction neuve est FERMÉE par défaut : une entrée à drapeau n'apparaît que si le drapeau est
 * ouvert (`DRAPEAUX_FERMES` = tout fermé). La visibilité par rôle (owner/admin/operator/viewer)
 * se fait par PERMISSION (V1-29), jamais par rôle : `permission` est le droit lu dans `/auth/me`. Une entrée
 * sans `permission` est ouverte à tout compte connecté. Le serveur reste l'autorité (403).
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
  /** « Apporteurs (réseau) » : ouvert avec la console v2 (V2-31, lecture seule). */
  apporteurs_reseau: boolean;
  /** « Contacts à valider » (MC-07) : module allumé et droit présent, annoncés par le serveur. */
  a_valider: boolean;
}

export const DRAPEAUX_FERMES: DrapeauxMenu = {
  console_v2: false,
  vivier: false,
  owner: false,
  linkedin: false,
  envoi: false,
  apporteurs_reseau: false,
  a_valider: false,
};

export interface SectionRegistre {
  id: string;
  title: string;
  ordre: number;
  /** Section sans en-tête, toujours dépliée (l'accueil). */
  sansTitre?: boolean;
  /** Repliée à l'arrivée (Administration technique). */
  repliee?: boolean;
  /** Espace du produit, quand la section est celle d'Envoi. */
  produit?: 'envoi';
}

export interface EntreeRegistre {
  section: string;
  to: string;
  label: string;
  ordre: number;
  /** Clé d'icône, résolue par `navigationSections.tsx`. */
  icone: string;
  /** Tous ces drapeaux doivent être ouverts. */
  drapeaux?: Array<keyof DrapeauxMenu>;
  /** Cachée dès que ce drapeau est ouvert (ancien écran remplacé). */
  sauf?: keyof DrapeauxMenu;
  /**
   * Droit exigé (nom du semeur). Choisi pour que l'écran N'APPELLE PAS une route qui répondrait 403 :
   * un lecteur ou un opérateur ne voit jamais une entrée qui mène à un refus.
   */
  permission?: string;
  /** Autres mots qui doivent trouver la page dans Ctrl+K (« pays », « newsletter »…). */
  synonymes?: string[];
  /** Proposée quand la fenêtre de recherche est vide. */
  frequente?: boolean;
  /** Hors des sections du registre (six entrées par section au plus) : au menu à deux niveaux s'il la nomme, et toujours dans Ctrl+K. */
  rechercheSeule?: boolean;
  dataTour?: string;
  compteur?: CleCompteur;
  compteurEnvoi?: CleCompteurEnvoi;
  pointDeFeu?: boolean;
}

export const SECTIONS_REGISTRE: SectionRegistre[] = [
  { id: 'accueil', title: 'Accueil', ordre: 0, sansTitre: true },
  { id: 'a-traiter', title: 'À traiter', ordre: 10 },
  { id: 'ma-base', title: 'Ma base', ordre: 20 },
  { id: 'presse', title: 'Presse et réseaux', ordre: 30 },
  { id: 'collecte', title: 'Collecte', ordre: 40 },
  { id: 'ciblage', title: 'Ciblage', ordre: 50 },
  { id: 'reglages', title: 'Réglages et conformité', ordre: 80 },
  { id: 'technique', title: 'Administration technique', ordre: 90, repliee: true },
];

// Menu INTERMÉDIAIRE V1 (décision de l’équipe du 16/12, 13-DECISIONS-EQUIPE-OPUS.md § 3.2) : aucune adresse
// changée, aucune route inventée. La section Envoi n’est plus dans ce menu : on y entre par le sélecteur de
// produit, qui affiche la barre d’Envoi (`navigationEnvoi.tsx`).
export const ENTREES_REGISTRE: EntreeRegistre[] = [
  { section: 'accueil', to: '/', label: 'Accueil', ordre: 1, icone: 'accueil', dataTour: 'nav-dashboard', frequente: true },
  // /crm/taches et /crm/affaires vivent dans le groupe crm-console : sans console_v2 ces écrans sont en erreur.
  { section: 'accueil', to: '/taches', label: 'Mes tâches', ordre: 2, icone: 'taches', drapeaux: ['console_v2'], permission: 'companies.view' },
  { section: 'accueil', to: '/affaires', label: 'Affaires', ordre: 3, icone: 'affaires', drapeaux: ['console_v2'], permission: 'companies.view' },

  // V1-30 : un seul écran à onglets (Doublons, Personnes, Propositions, Effacements, Arbitrage) ; la pastille est la somme des files.
  { section: 'a-traiter', to: '/a-traiter', label: 'À traiter', ordre: 1, icone: 'doublons', compteur: 'a_traiter', permission: 'companies.view', frequente: true, synonymes: ['fusion', 'doublon', 'arbitrage', 'effacement'] },
  // MC-07 : contacts transmis par les apporteurs, décidés par le propriétaire.
  { section: 'a-traiter', to: '/contacts-a-valider', label: 'Contacts à valider', ordre: 2, icone: 'a-valider', drapeaux: ['console_v2', 'a_valider'], permission: 'companies.view', synonymes: ['apporteur', 'transmis', 'validation'] },

  { section: 'ma-base', to: '/companies', label: 'Entreprises', ordre: 1, icone: 'entreprises', dataTour: 'nav-companies', permission: 'companies.view', frequente: true, synonymes: ['pays', 'roumanie', 'société', 'siren'] },
  { section: 'ma-base', to: '/console/contacts', label: 'Contacts', ordre: 2, icone: 'contacts', drapeaux: ['console_v2'], permission: 'companies.view', frequente: true, synonymes: ['personnes', 'e-mail', 'corbeille'] },
  // Propriétaire seul. Hors des sections du registre (six entrées au plus) : au menu à deux niveaux et dans Ctrl+K.
  { section: 'ma-base', to: '/console/relations-linkedin', label: 'Mes relations LinkedIn', ordre: 2.5, icone: 'linkedin', rechercheSeule: true, drapeaux: ['console_v2'], permission: 'workspaces.manage', synonymes: ['réseau', 'connexions'] },
  { section: 'ma-base', to: '/contacts', label: 'Contacts', ordre: 2, icone: 'contacts-ancien', sauf: 'console_v2', permission: 'companies.view', frequente: true, synonymes: ['personnes', 'e-mail'] },
  { section: 'ma-base', to: '/console/lettre-et-guide', label: 'Newsletter et guide', ordre: 3, icone: 'lettre', drapeaux: ['console_v2'], permission: 'companies.view', synonymes: ['newsletter', 'lettre', 'guide', 'abonnés'] },
  { section: 'ma-base', to: '/origines', label: 'D’où viennent les contacts', ordre: 4, icone: 'origines', drapeaux: ['console_v2'], permission: 'companies.view' },
  { section: 'ma-base', to: '/console/vivier', label: 'Candidats', ordre: 5, icone: 'candidats', drapeaux: ['console_v2', 'vivier'], permission: 'companies.view' },
  // V2-31 : l’écran /apporteurs existe (lecture seule) ; le drapeau suit le droit annoncé par le serveur (`universes.apporteurs`, fermé par défaut).
  { section: 'ma-base', to: '/apporteurs', label: 'Apporteurs', ordre: 6, icone: 'apporteurs', drapeaux: ['apporteurs_reseau'], synonymes: ['contrat', 'rendez-vous', 'réseau'] },
  { section: 'ma-base', to: '/prospects-apporteurs', label: 'Prospects apporteurs d’affaires', ordre: 7, icone: 'prospects-apporteurs', permission: 'companies.view', synonymes: ['commerciaux', 'collecte'] },

  // Un seul écran Médias, à onglets ; l'ancienne adresse /media y redirige avec ses filtres.
  { section: 'presse', to: '/medias', label: 'Médias', ordre: 1, icone: 'medias', permission: 'companies.view', synonymes: ['journalistes à rattacher', 'rattachement', 'rédaction'] },
  { section: 'presse', to: '/podcasts', label: 'Podcasts', ordre: 1.5, icone: 'podcasts', permission: 'companies.view', synonymes: ['animateur', 'émission', 'podcasteur'] },
  { section: 'presse', to: '/journalists', label: 'Journalistes', ordre: 2, icone: 'journalistes', permission: 'companies.view' },
  { section: 'presse', to: '/presse/envois', label: 'Envois et retombées', ordre: 3, icone: 'envois', permission: 'companies.view' },
  { section: 'presse', to: '/federations', label: 'Fédérations et ordres', ordre: 4, icone: 'federations', permission: 'companies.view' },
  { section: 'presse', to: '/evenements', label: 'Événements', ordre: 5, icone: 'evenements', permission: 'companies.view' },

  { section: 'collecte', to: '/collectes', label: 'Collectes d’entreprises', ordre: 1, icone: 'collectes', dataTour: 'nav-campaigns', permission: 'companies.view', frequente: true, synonymes: ['import', 'scraping'] },
  // V1-32/34 : « Vue d’ensemble » lit /collecte/* (droit « scraping.run ») ; « Passages » (ex-/scraper-runs, qui redirige) garde « companies.view ».
  { section: 'collecte', to: '/collecte', label: 'Vue d’ensemble', ordre: 2, icone: 'vue-ensemble', permission: 'scraping.run' },
  { section: 'collecte', to: '/collecte/sites', label: 'Sites de commerciaux', ordre: 3, icone: 'sites', permission: 'companies.view' },
  { section: 'collecte', to: '/collecte/passages', label: 'Passages', ordre: 4, icone: 'passages', permission: 'companies.view' },
  { section: 'collecte', to: '/coverage', label: 'Carte de France', ordre: 5, icone: 'carte', permission: 'companies.view' },

  { section: 'ciblage', to: '/audiences', label: 'Segments', ordre: 1, icone: 'segments', permission: 'companies.view' },
  { section: 'ciblage', to: '/listes', label: 'Listes', ordre: 2, icone: 'listes', permission: 'companies.view' },
  { section: 'ciblage', to: '/prospection-linkedin', label: 'À contacter sur LinkedIn', ordre: 3, icone: 'linkedin', drapeaux: ['linkedin'], permission: 'workspaces.manage' },

  { section: 'reglages', to: '/settings', label: 'Paramètres', ordre: 1, icone: 'parametres', dataTour: 'nav-settings', frequente: true, synonymes: ['réglages', 'configuration'] },
  { section: 'reglages', to: '/reglages/secteurs', label: 'Secteurs', ordre: 1.5, icone: 'secteurs', rechercheSeule: true, permission: 'workspaces.manage', synonymes: ['activité', 'métier'] },
  { section: 'reglages', to: '/tags', label: 'Étiquettes', ordre: 2, icone: 'etiquettes' },
  { section: 'reglages', to: '/users', label: 'Utilisateurs', ordre: 3, icone: 'utilisateurs', permission: 'users.manage' },
  { section: 'reglages', to: '/rgpd/requests', label: 'Demandes RGPD', ordre: 4, icone: 'rgpd', permission: 'rgpd.view', synonymes: ['rgpd', 'effacement', 'données personnelles'] },
  { section: 'reglages', to: '/rgpd/ai-act', label: 'Registre de l’IA', ordre: 5, icone: 'registre-ia', permission: 'companies.view' },
  { section: 'reglages', to: '/audit-logs', label: 'Journal des actions', ordre: 6, icone: 'journal', permission: 'audit.view', synonymes: ['historique', 'audit'] },
  // Sans entrée de menu (un lien existe dans Journal des actions et dans Utilisateurs), mais trouvables par Ctrl+K.
  { section: 'reglages', to: '/console/journal', label: 'Journal du CRM', ordre: 7, icone: 'journal-crm', rechercheSeule: true, drapeaux: ['console_v2'], permission: 'audit.view', synonymes: ['historique'] },
  { section: 'reglages', to: '/console/droits', label: 'Droits par rôle', ordre: 8, icone: 'droits', rechercheSeule: true, drapeaux: ['console_v2'], permission: 'users.manage', synonymes: ['permissions', 'rôles', 'accès'] },

  { section: 'technique', to: '/admin/observability', label: 'État des serveurs du CRM', ordre: 1, icone: 'sante', permission: 'workspaces.manage' },
  { section: 'technique', to: '/llm/router', label: 'Moteurs d’IA', ordre: 2, icone: 'moteurs', permission: 'companies.view' },
  { section: 'technique', to: '/llm/proxy-providers', label: 'Serveurs relais', ordre: 3, icone: 'relais', permission: 'companies.view' },
  { section: 'technique', to: '/llm/rotations', label: 'Rotation des accès', ordre: 4, icone: 'rotation', permission: 'companies.view' },
];

export interface SectionMenu extends SectionRegistre {
  items: EntreeRegistre[];
}

/** `permissions` absent = pas de filtre par droit (gardes et outils) ; présent (même vide) = filtre, échec fermé. */
const visible = (e: EntreeRegistre, d: DrapeauxMenu, permissions?: ReadonlySet<string>): boolean =>
  (e.drapeaux ?? []).every((k) => d[k]) &&
  (e.sauf === undefined || !d[e.sauf]) &&
  (permissions === undefined || e.permission === undefined || permissions.has(e.permission));

/** Le menu à afficher : sections triées, entrées triées, sections vides retirées. */
export function construireMenu(
  drapeaux: DrapeauxMenu,
  sections: SectionRegistre[] = SECTIONS_REGISTRE,
  entrees: EntreeRegistre[] = ENTREES_REGISTRE,
  permissions?: ReadonlySet<string>,
  avecRechercheSeule = false,
): SectionMenu[] {
  return [...sections]
    .sort((a, b) => a.ordre - b.ordre)
    .map((s) => ({
      ...s,
      items: entrees.filter((e) => e.section === s.id && (avecRechercheSeule || e.rechercheSeule !== true) && visible(e, drapeaux, permissions)).sort((a, b) => a.ordre - b.ordre),
    }))
    .filter((s) => s.items.length > 0);
}
