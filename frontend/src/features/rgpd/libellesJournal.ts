/**
 * Les mots du « Journal des actions » : aucun code technique dans la liste, il reste dans le détail.
 * Ces tables servent aussi à la recherche : le mot tapé est traduit ici en codes, et c'est le serveur qui cherche dans tout le journal.
 */
import { EVENEMENTS } from '@/features/dashboard/activite';

/** Codes écrits par un geste, que « Activité récente » ne montre pas. */
const AUTRES_EVENEMENTS: Record<string, string> = {
  PROSPECT_APPORTEUR_CORRIGE: 'Prospect corrigé',
  PROSPECT_APPORTEUR_OPPOSE: 'Opposition posée sur un prospect',
  PROSPECT_APPORTEUR_RATTACHE: 'Prospect rattaché à une autre fiche',
  'fiche.texte_lu': 'Message d’une personne lu',
  'audit.repere': 'Repère de contrôle posé',
};
const METHODES: Record<string, string> = { GET: 'Consultation ou export', POST: 'Ajout ou action', PUT: 'Modification', PATCH: 'Modification', DELETE: 'Suppression' };
/** Une connexion n'est pas un « ajout ». */
const CHEMINS: Record<string, string> = {
  'api/v1/auth/login': 'Connexion',
  'api/v1/auth/logout': 'Déconnexion',
  'api/v1/auth/magic-link': 'Lien de connexion demandé',
  'api/v1/auth/magic-link/verify': 'Connexion par lien',
  'api/v1/auth/2fa/setup': 'Double authentification commencée',
  'api/v1/auth/2fa/confirm': 'Double authentification activée',
  'api/v1/auth/2fa/verify': 'Code de connexion saisi',
  'api/v1/auth/code-email/verifier': 'Code de connexion saisi',
  'api/v1/auth/code-email/renvoyer': 'Code de connexion redemandé',
  'api/v1/auth/password': 'Mot de passe changé',
  'api/v1/auth/password/forgot': 'Mot de passe oublié',
  'api/v1/auth/password/reset': 'Mot de passe choisi',
  'api/v1/auth/sessions/fermer-toutes': 'Appareils déconnectés',
  'api/v1/auth/onboarding/complete': 'Visite guidée terminée',
};
const RUBRIQUES: Record<string, string> = {
  auth: 'Connexion', compte: 'Mon compte', users: 'Utilisateurs', companies: 'Entreprises', entreprises: 'Entreprises', contacts: 'Contacts', persons: 'Contacts',
  personnes: 'Newsletter et guide', journalists: 'Journalistes', media: 'Médias', presse: 'Presse', 'rgpd-requests': 'Demandes RGPD', rgpd: 'Demandes RGPD', 'ai-act': 'Registre de l’IA',
  envoi: 'Envoi', email: 'Envoi', collecte: 'Collecte', collectes: 'Collecte', campaigns: 'Collecte', 'scraper-runs': 'Collecte', coverage: 'Carte de France',
  settings: 'Réglages', reglages: 'Réglages', workspace: 'Réglages', workspaces: 'Espaces', audiences: 'Segments', 'listes-manuelles': 'Listes',
  evenements: 'Événements', federations: 'Fédérations', tags: 'Étiquettes', 'prospects-segments': 'Segments', 'reseau-segments': 'Segments',
  'prospects-apporteurs': 'Prospects', doublons: 'Doublons', arbitrage: 'Personnes à rattacher', propositions: 'Propositions à valider', reseau: 'Contacts à valider',
  affaires: 'Affaires', taches: 'Tâches', bulk: 'Actions groupées', 'ne-pas-demarcher': 'Entreprises à ne pas démarcher', notifications: 'Notifications', 'saved-views': 'Vues enregistrées',
  llm: 'Moteurs d’IA', 'proxy-providers': 'Serveurs relais', rotations: 'Rotation des accès', partners: 'Échanges avec le site', 'site-sync': 'Échanges avec le site', 'reseau-apporteurs': 'Échanges avec le site', gdpr: 'Demandes RGPD', artisan: 'Traitement automatique', crm: 'CRM',
};

const AUTRE = 'Autre action';
const ETAPE = 'Traitement en cours (étape)';

const tenir = (table: Record<string, string>, cle: string): string | undefined => (Object.hasOwn(table, cle) ? table[cle] : undefined);
const EVENEMENTS_CONNUS: Record<string, string> = { ...EVENEMENTS, ...AUTRES_EVENEMENTS };
const propre = (chemin: string | null | undefined): string => (chemin ?? '').replace(/^\/+/, '');

export function libelleEvenement(evenement: string, chemin?: string | null): string {
  const connu = tenir(EVENEMENTS_CONNUS, evenement);
  if (connu !== undefined) return connu;
  if (Object.hasOwn(METHODES, evenement)) return tenir(CHEMINS, propre(chemin)) ?? METHODES[evenement] ?? evenement;
  if (/_LOT$|_PAQUET$/.test(evenement)) return ETAPE;
  // Déjà une phrase (démonstration) : telle quelle. Un code inconnu se dit, et reste cherchable.
  return /^[A-Z0-9]+(_[A-Z0-9]+)+$|^[a-z_]+(\.[a-z_]+)+$/.test(evenement) ? `${AUTRE} (${evenement})` : evenement;
}

export function libelleChemin(brut: string | null | undefined): string {
  const chemin = propre(brut);
  if (chemin === '') return '—';
  // Mêmes préfixes que le serveur (`AuditLogsController::sousRubrique`) ; une espace termine aussi le premier mot (« doublons — … »).
  const segments = chemin.replace(/^(api\/(v1\/|internal\/)?|internal\/)/, '').split(/[/ ]/);
  // `crm/personnes/4` : c'est la suite qui nomme l'écran.
  const suite = segments[0] === 'crm' ? tenir(RUBRIQUES, segments[1] ?? '') : undefined;
  return suite ?? tenir(RUBRIQUES, segments[0] ?? '') ?? AUTRE;
}

const simple = (s: string): string => s.normalize('NFD').replace(/\p{M}/gu, '').replaceAll('’', "'").toLowerCase();

export interface CodesDuMot { evenements: string[]; rubriques: string[]; chemins: string[]; hors_rubriques?: string[]; etapes?: 1 }

/** Les codes dont le libellé contient le mot tapé, accents et majuscules ignorés. */
export function codesDuMot(mot: string): CodesDuMot {
  const cherche = simple(mot.trim());
  if (cherche === '') return { evenements: [], rubriques: [], chemins: [] };
  const cles = (table: Record<string, string>) => Object.entries(table).filter(([, libelle]) => simple(libelle).includes(cherche)).map(([cle]) => cle);
  // « Autre action (CODE) », recopié de la liste : le code est entre parenthèses.
  const inconnu = /^autre action \((.+)\)$/i.exec(mot.trim())?.[1];
  return {
    evenements: [...cles(EVENEMENTS_CONNUS), ...cles(METHODES), ...(inconnu === undefined ? [] : [inconnu])], rubriques: cles(RUBRIQUES), chemins: cles(CHEMINS),
    // Ce que nos tables ne nomment pas : le serveur prend tout le reste.
    ...(simple(AUTRE).includes(cherche) ? { hors_rubriques: Object.keys(RUBRIQUES) } : {}),
    ...(simple(ETAPE).includes(cherche) ? { etapes: 1 as const } : {}),
  };
}
