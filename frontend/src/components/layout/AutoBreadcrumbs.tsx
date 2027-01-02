/**
 * AutoBreadcrumbs — dérive les breadcrumbs depuis la route courante (TanStack Router).
 *
 * Mapping path -> label humain pour les routes connues de routeTree.tsx.
 * Les segments inconnus (UUIDs, IDs) sont affichés tronqués.
 */
import { useRouterState } from '@tanstack/react-router';
import { Home } from 'lucide-react';
// Pas par l'index `@/components/ui` : il charge la recherche Ctrl+K, qui lit le menu, qui lit les libellés d'ici.
import { Breadcrumbs, type Crumb } from '@/components/ui/Breadcrumbs';
import { rechercheDeLaListe } from '@/hooks/useEtatListe';

/**
 * D23-006 — cette table ne couvrait que 18 chemins pour un routeur qui en
 * déclare bien plus. Tout ce qui n'y figure pas retombe sur `humanize()`, qui
 * rend le segment d'URL brut : mesure du 2026-08-22, DIX routes s'affichaient
 * « Media / Journalists / Tags / Audiences / Admin › Observability / Console ›
 * … » — de l'anglais et des mots d'URL, dans un produit français, sur des écrans
 * qui portent partout ailleurs des libellés français.
 *
 * Les libellés sont ceux de la barre latérale (`navigationRegistre.ts`), à dessein :
 * l'utilisateur doit relire dans le fil d'Ariane le mot qu'il a cliqué dans le
 * menu. La désynchronisation est le VRAI risque de cette table — c'est
 * exactement ce qui s'était produit — d'où la garde
 * `tests/components/fil-d-ariane.test.tsx`, qui énumère mécaniquement les
 * routes de `routeTree.tsx` et rougit dès qu'une nouvelle arrive sans libellé.
 *
 * ⚠️ `/cold-email` et `/linkedin` sont CONSERVÉS. Le constat proposait de les
 * retirer comme « morts » ; ils ne le sont pas : les deux routes existent
 * toujours dans `routeTree.tsx` et restent joignables par URL — elles ont
 * seulement quitté la barre (`navigationRegistre.ts`). Les retirer d'ici ferait
 * afficher « Cold email » et « Linkedin » à qui y arrive par un signet : on
 * remplacerait une entrée jugée inutile par le défaut même qu'on répare. Leur
 * sort se décide avec celui des routes (A-005), pas dans cette table.
 */
const LABELS: Record<string, string> = {
  // Lot 2 UX (02/10/2026) — mêmes mots que la barre latérale, partout.
  '/': 'Accueil',
  // À traiter (V1-30 : un écran à onglets ; les anciennes adresses redirigent mais gardent leur mot)
  '/a-traiter': 'À traiter',
  '/contacts-a-valider': 'Contacts à valider',
  '/contacts-a-valider/journal': 'Journal des contacts validés',
  '/doublons': 'Doublons à vérifier',
  '/console/arbitrage': 'Personnes à rattacher',
  '/console/propositions': 'Propositions à valider',
  // Ma base
  '/companies': 'Entreprises',
  '/contacts': 'Contacts',
  '/console/contacts': 'Contacts',
  '/console/relations-linkedin': 'Mes relations LinkedIn',
  '/console/lettre-et-guide': 'Newsletter et guide',
  '/console/vivier': 'Candidats',
  '/prospects-apporteurs': 'Prospects apporteurs d’affaires',
  '/prospects-apporteurs/a-verifier': 'Informations à vérifier',
  '/apporteurs': 'Apporteurs',
  // Presse
  '/media': 'Médias',
  '/medias': 'Médias',
  '/podcasts': 'Podcasts',
  '/journalists': 'Journalistes',
  '/presse/envois': 'Envois et retombées',
  // Réseaux
  '/federations': 'Fédérations et ordres',
  '/evenements': 'Événements',
  // Ciblage
  '/audiences': 'Segments',
  '/audiences/new': 'Nouveau segment',
  '/listes': 'Listes',
  // Alimenter la base
  '/collectes': 'Collectes d’entreprises',
  '/collecte/sites': 'Sites de commerciaux',
  '/collectes/new': 'Nouvelle collecte',
  // Anciennes adresses (redirigées vers /collectes, gardées jusqu'au 2027-05-01).
  '/campaigns': 'Collectes d’entreprises',
  '/campaigns/new': 'Nouvelle collecte',
  '/collecte': 'Vue d’ensemble',
  '/collecte/passages': 'Passages',
  '/coverage': 'Carte de France',
  // Réglages
  '/settings': 'Paramètres',
  '/reglages/secteurs': 'Secteurs',
  '/users': 'Utilisateurs',
  '/tags': 'Étiquettes',
  '/rgpd/requests': 'Demandes RGPD',
  '/rgpd/effacements': 'Demandes des personnes',
  '/rgpd/sans-contact': 'Sans contact depuis plus de 3 ans',
  '/origines': 'D’où viennent les contacts',
  '/prospection-linkedin': 'À contacter sur LinkedIn',
  // Technique
  '/scraper-runs': 'Passages',
  '/admin/observability': 'État des serveurs du CRM',
  '/llm/router': 'Moteurs d’IA',
  '/llm/proxy-providers': 'Serveurs relais',
  '/llm/rotations': 'Rotation des accès',
  '/rgpd/ai-act': 'Registre de l’IA',
  '/audit-logs': 'Journal des actions',
  '/console/journal': 'Journal du CRM',
  '/console/droits': 'Droits par rôle',
  // Ma base (rangée là après la revue A09)
  // 2026-08-23 — §8.2 de `10_NAVIGATION-CIBLE.md` : ces deux adresses ne
  // montent plus d'écran, elles redirigent vers `/pas-encore-livre?lot=L7`.
  // Leur libellé RESTE : le fil d'Ariane peut être rendu pendant le temps très
  // court où la route est résolue mais la redirection pas encore appliquée, et
  // un libellé absent y ferait apparaître « cold-email » en anglais brut.
  '/cold-email': 'E-mails à froid',
  '/linkedin': 'Prospection LinkedIn',
  '/pas-encore-livre': 'Pas encore livré',
  // Anciennes adresses (F7) : elles redirigent, mais restent des routes.
  '/crm': 'Contacts',
  '/analytics': 'Tableau de bord',
  // DM0-COQ — onglets du tableau de bord et écran commun « Mon compte ».
  '/taches': 'Mes tâches',
  '/affaires': 'Affaires',
  '/compte': 'Mon compte et sécurité',
  // DM0-COQ — l'espace Envoi : mêmes mots que sa barre (`navigationEnvoi.tsx`)
  // et que le titre de ses pages. `/envoi` (redirigé vers les campagnes) est
  // la racine du fil dans Envoi : il n'y apparaît qu'une fois, en tête.
  '/envoi': 'Envoi',
  '/envoi/campagnes': 'Campagnes',
  '/envoi/campagnes/calendrier': 'Calendrier',
  '/envoi/campagnes/nouvelle': 'Nouvelle campagne',
  '/envoi/campagnes/messages': 'Messages types',
  '/envoi/campagnes/resultats': 'Résultats',
  '/envoi/campagnes/destinataires': 'Destinataires',
  '/envoi/sequences': 'Séquences',
  '/envoi/reponses': 'Réponses',
  '/envoi/reponses/a-rattacher': 'Réponses à rattacher',
  '/envoi/reponses/a-valider': 'À valider à la main',
  '/envoi/reponses/traitees': 'Réponses traitées',
  '/envoi/boites': 'Boîtes d’envoi',
  '/envoi/boites/adresses': 'Adresses d’envoi',
  '/envoi/domaines': 'Domaines',
  '/envoi/serveurs': 'Serveurs et adresses IP',
  '/envoi/serveurs/configuration': 'Configuration',
  '/envoi/chauffe': 'Chauffe',
  '/envoi/sante': 'Santé des envois',
  '/envoi/sante/chercher': 'Chercher un envoi',
  '/envoi/sante/feu-vert': 'Feu vert',
  '/envoi/sante/mise-en-route': 'Mise en route',
  '/envoi/sante/reputation': 'Réputation',
  '/envoi/sante/reputation/lot': 'Saisie groupée',
  '/envoi/desinscriptions/ecartees': 'Adresses écartées',
  '/envoi/sante/inscriptions': 'Inscriptions',
  '/envoi/desinscriptions': 'Désinscriptions',
  '/envoi/alertes': 'Alertes d’envoi',
  '/envoi/reglages': 'Réglages d’envoi',
  '/envoi/reglages/identite': 'Identité de l’expéditeur',
  '/envoi/reglages/alertes': 'Alertes et avis',
  '/envoi/reglages/regles': 'Règles et horaires',
  '/envoi/reglages/connexion-crm': 'Connexion au CRM',
};

/**
 * Lot 2 UX (audit du 02/10/2026, P1-3) — les segments INTERMÉDIAIRES qui n'ont
 * AUCUN écran : `/llm`, `/rgpd`, `/admin`, `/international`, `/console`,
 * `/presse`, `/console/personnes`.
 *
 * Ils avaient un libellé (« LLM », « Console CRM », « Relations presse »…),
 * et c'est ce libellé qui les rendait CLIQUABLES (`hasRoute = Boolean(LABELS[acc])`)
 * — vers des routes qui n'existent pas : un clic sur « Console CRM » menait à
 * la page introuvable. Ils sont désormais OMIS du fil : « Accueil › Contacts »
 * plutôt que « Accueil › Console CRM › Contacts ». Un mot qui ne mène nulle
 * part et ne nomme aucun écran n'apprend rien à qui lit le fil.
 *
 * Garde : `tests/components/fil-d-ariane.test.tsx` exige que chaque segment
 * intermédiaire soit soit une route réelle (libellé), soit déclaré ici.
 */
const SEGMENTS_SANS_ECRAN: ReadonlySet<string> = new Set([
  '/llm',
  '/rgpd',
  '/admin',
  '/international',
  '/console',
  '/console/personnes',
  '/presse',
  '/reglages',
  '/collecte/systemes',
  // V2-31b : `/reseau/lien/$uuid` ne fait que mener à la fiche de l'apporteur.
  '/reseau',
  '/reseau/lien',
]);

/** Le nom d'une fiche, sous son écran de liste ; ailleurs « Fiche ». */
const NOMS_DE_FICHE: Readonly<Record<string, string>> = { '/prospects-apporteurs': 'Prospect', '/reseau/lien': 'Apporteur' };
const nomDeFiche = (parent: string): string => NOMS_DE_FICHE[parent] ?? 'Fiche';

/** Exposé pour la garde : segments omis du fil. */
export const SEGMENTS_OMIS: ReadonlySet<string> = SEGMENTS_SANS_ECRAN;

/** Table exposée pour la garde D23-006. Lecture seule : jamais mutée. */
export const LIBELLES_DE_CHEMIN: Readonly<Record<string, string>> = LABELS;

/**
 * Libellé humain d'un chemin complet, pour qui doit NOMMER l'écran courant
 * ailleurs que dans le fil d'Ariane — la région d'annonce de `RootLayout`
 * (D28-014) en particulier. Retombe sur le dernier segment humanisé, comme le
 * fil lui-même : deux façons de nommer le même écran finiraient par diverger.
 */
/** DM0-COQ — la racine du fil dans l'espace Envoi (et non l'accueil du CRM). */
const RACINE_ENVOI: Crumb = { label: 'Envoi', to: '/envoi/campagnes' };

export function libelleDeChemin(pathname: string): string {
  if (pathname === '/' || pathname === '') return LABELS['/'] as string;
  const direct = LABELS[pathname];
  if (direct !== undefined) return direct;
  const segments = pathname.split('/').filter(Boolean);
  const parent = `/${segments.slice(0, -1).join('/')}`;
  if (segments.length > 1 && (LABELS[parent] !== undefined || SEGMENTS_SANS_ECRAN.has(parent))) return nomDeFiche(parent);
  return humanize(segments[segments.length - 1] ?? '');
}

/** Pour une fiche : le nom de sa liste (« Entreprises » pour `/companies/42`), sinon `null`. */
export function listeDeLaFiche(pathname: string): string | null {
  if (LABELS[pathname] !== undefined || !['Fiche', ...Object.values(NOMS_DE_FICHE)].includes(libelleDeChemin(pathname))) return null;
  for (let parent = pathname; (parent = parent.slice(0, parent.lastIndexOf('/'))) !== ''; ) {
    const libelle = LABELS[parent];
    if (libelle !== undefined) return libelle;
  }
  return null;
}

function humanize(segment: string): string {
  // Un identifiant (UUID ou nombre) ne nomme rien pour qui lit le fil :
  // « #a1b2c3d4 » était affiché tel quel. On dit ce que c'est — une fiche.
  if (/^[0-9a-f]{8}-[0-9a-f]{4}/i.test(segment)) return 'Fiche';
  if (/^\d+$/.test(segment)) return 'Fiche';
  // Clé de personne (empreinte hexadécimale de l'adresse) : même chose.
  if (/^[0-9a-f]{16,}$/i.test(segment)) return 'Fiche';
  return segment.charAt(0).toUpperCase() + segment.slice(1).replace(/-/g, ' ');
}

export function AutoBreadcrumbs() {
  const pathname = useRouterState({ select: (s) => s.location.pathname });

  const dansEnvoi = pathname === '/envoi' || pathname.startsWith('/envoi/');
  const crumbs: Crumb[] = dansEnvoi
    ? [RACINE_ENVOI]
    : [{ label: 'Accueil', to: '/', icon: <Home className="h-3 w-3" /> }];

  if (pathname === '/' || pathname === '') {
    return <Breadcrumbs items={crumbs} tone="inverse" />;
  }

  // La page Podcasts est rangée sous Médias, sans que son adresse le dise.
  if (pathname === '/podcasts') crumbs.push({ label: 'Médias', to: '/medias', search: rechercheDeLaListe('/medias') });

  const segments = pathname.split('/').filter(Boolean);
  let acc = '';
  segments.forEach((seg, idx) => {
    acc += `/${seg}`;
    const isLast = idx === segments.length - 1;
    // Dans Envoi, la racine du fil EST déjà « Envoi » : on ne la répète pas.
    if (dansEnvoi && acc === '/envoi') return;
    // Segment sans écran : omis (voir `SEGMENTS_SANS_ECRAN`).
    if (!isLast && SEGMENTS_SANS_ECRAN.has(acc)) return;
    // Sous un écran de liste, un segment sans libellé est l'identifiant d'une
    // fiche (`/media/$mediaId`, `/console/personnes/$personKey`…) : « Fiche ».
    const parent = acc.slice(0, acc.length - seg.length - 1);
    const sousUneListe = LABELS[parent] !== undefined || SEGMENTS_SANS_ECRAN.has(parent);
    const label = LABELS[acc] ?? (sousUneListe ? nomDeFiche(parent) : humanize(seg));
    // Seul un chemin de la table est une route réelle : lui seul devient un lien.
    const hasRoute = Boolean(LABELS[acc]);
    crumbs.push({
      label,
      // Revenir à la liste par le fil retrouve ses filtres et sa page, comme « Précédent ».
      ...(hasRoute && !isLast ? { to: acc, search: rechercheDeLaListe(acc) } : {}),
    });
  });

  return <Breadcrumbs items={crumbs} tone="inverse" />;
}
