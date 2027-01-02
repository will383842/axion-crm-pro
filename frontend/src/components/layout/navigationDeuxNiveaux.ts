/**
 * CRM2-01 — LE MENU À DEUX NIVEAUX (structure validée, faisant foi).
 *
 * Niveau 1 : barre étroite (Accueil, À faire, Ma base, Affaires, E-mails, Presse, Collecte, Rapports, Réglages).
 * Niveau 2 : le panneau de la rubrique choisie. Accueil et Affaires n'en ont pas.
 *
 * Règles : chaque entrée pointe vers une route DÉJÀ déclarée dans `routeTree.tsx` ; sans route, l'entrée n'est
 * pas affichée et figure dans `ENTREES_SANS_ROUTE` (reprise dans la PR). Les droits et drapeaux sont ceux du
 * registre (`navigationRegistre.ts`), relus ici par adresse. Une adresse n'apparaît qu'une fois.
 */
import { gestesContactsOuverts } from '@/features/contacts/gestesOuverts';
import { libelleDeChemin } from './AutoBreadcrumbs';
import { ENTREES_REGISTRE, type DrapeauxMenu } from './navigationRegistre';
import type { CleCompteur } from '@/features/a-traiter/compteurs';
import type { CleCompteurEnvoi } from './navigationEnvoi';

export interface EntreeNiveau2 {
  to: string;
  label: string;
  compteur?: CleCompteur;
  compteurEnvoi?: CleCompteurEnvoi;
}

export interface Rubrique {
  id: string;
  label: string;
  /** Pages de la rubrique sans entrée de menu (ex. `/collecte` et ses sous-pages) : la rubrique reste ouverte dessus. */
  aussi?: string[];
  /** Rubrique sans niveau 2 : lien direct. */
  to?: string;
  entrees: EntreeNiveau2[];
}

interface Source extends EntreeNiveau2 {
  drapeaux?: Array<keyof DrapeauxMenu>;
  sauf?: keyof DrapeauxMenu;
  permission?: string;
}
interface RubriqueSource {
  id: string;
  label: string;
  to?: string;
  aussi?: string[];
  /** Le lien direct suit le droit et les drapeaux de la source. */
  source?: Source;
  entrees: Source[];
}

/**
 * Droit et drapeaux d'une adresse, lus dans le registre (une seule vérité). Le LIBELLÉ aussi : le menu dit le nom de
 * l'écran, le même que son titre, son fil d'Ariane et l'onglet du navigateur (24/12/2026).
 */
const duRegistre = (to: string, extra: Partial<Source> = {}): Source => {
  const r = ENTREES_REGISTRE.find((e) => e.to === to);
  return {
    to,
    label: libelleDeChemin(to),
    ...(r?.drapeaux ? { drapeaux: r.drapeaux } : {}),
    ...(r?.sauf ? { sauf: r.sauf } : {}),
    ...(r?.permission ? { permission: r.permission } : {}),
    ...extra,
  };
};
const envoi = (to: string, extra: Partial<Source> = {}): Source => ({ to, label: libelleDeChemin(to), drapeaux: ['envoi'], ...extra });

export const NIVEAU_1: RubriqueSource[] = [
  { id: 'accueil', label: 'Accueil', to: '/', source: duRegistre('/'), entrees: [] },
  {
    id: 'a-faire',
    label: 'À faire',
    entrees: [duRegistre('/taches'), duRegistre('/a-traiter', { compteur: 'a_traiter' }), duRegistre('/contacts-a-valider', { compteur: 'contacts_a_valider' })],
  },
  {
    id: 'ma-base',
    label: 'Ma base',
    entrees: [
      duRegistre('/companies'),
      duRegistre('/console/contacts'),
      duRegistre('/console/relations-linkedin'),
      duRegistre('/contacts'),
      duRegistre('/console/lettre-et-guide'),
      duRegistre('/console/vivier'),
      duRegistre('/apporteurs'),
      duRegistre('/prospects-apporteurs'),
      duRegistre('/audiences'),
      duRegistre('/listes'),
    ],
  },
  { id: 'affaires', label: 'Affaires', to: '/affaires', source: duRegistre('/affaires'), entrees: [] },
  {
    id: 'emails',
    label: 'E-mails',
    // Reliés depuis « Santé des envois » et les réglages : pas d'entrée, mais la rubrique reste ouverte et surlignée.
    aussi: ['/envoi/boites', '/envoi/domaines', '/envoi/serveurs', '/envoi/chauffe', '/envoi/alertes'],
    entrees: [
      envoi('/envoi/campagnes'),
      envoi('/envoi/sequences'),
      envoi('/envoi/campagnes/messages'),
      envoi('/envoi/reponses', { compteurEnvoi: 'reponses_a_traiter' }),
      envoi('/envoi/campagnes/resultats'),
      envoi('/envoi/sante', { compteurEnvoi: 'alertes_ouvertes' }),
      envoi('/envoi/desinscriptions'),
    ],
  },
  {
    id: 'presse',
    label: 'Presse',
    entrees: [
      duRegistre('/medias'),
      duRegistre('/podcasts'),
      duRegistre('/journalists'),
      duRegistre('/presse/envois'),
      duRegistre('/federations'),
      duRegistre('/evenements'),
    ],
  },
  {
    id: 'collecte',
    label: 'Collecte',
    // Sans le droit de lancer une collecte, `/collecte` n'est pas au menu : la rubrique reste ouverte sur ses pages.
    aussi: ['/collecte'],
    entrees: [duRegistre('/collecte'), duRegistre('/collectes'), duRegistre('/collecte/passages'), duRegistre('/collecte/sites'), duRegistre('/prospection-linkedin')],
  },
  { id: 'rapports', label: 'Rapports', entrees: [duRegistre('/coverage'), duRegistre('/origines')] },
  {
    id: 'reglages',
    label: 'Réglages',
    // Reliés depuis « État des serveurs du CRM », « Journal des actions » et « Utilisateurs ».
    aussi: ['/llm', '/console/journal', '/console/droits'],
    entrees: [
      duRegistre('/settings'),
      duRegistre('/reglages/secteurs'),
      duRegistre('/users'),
      duRegistre('/tags'),
      envoi('/envoi/reglages'),
      duRegistre('/rgpd/requests'),
      duRegistre('/rgpd/ai-act'),
      duRegistre('/audit-logs'),
      duRegistre('/admin/observability'),
    ],
  },
];

/** Entrées demandées mais sans route dans `routeTree.tsx` : non affichées, listées dans la PR. */
export const ENTREES_SANS_ROUTE = ['Collecte › Importer', 'Presse › Retombées', 'Rapports › Tableau de bord'];

const visible = (s: Source, d: DrapeauxMenu, p: ReadonlySet<string> | undefined): boolean =>
  (s.drapeaux ?? []).every((k) => d[k]) &&
  (s.sauf === undefined || !d[s.sauf]) &&
  (p === undefined || s.permission === undefined || p.has(s.permission));

const nu = ({ drapeaux: _d, sauf: _s, permission: _p, ...e }: Source): EntreeNiveau2 => e;

/** Les rubriques visibles. Une rubrique à niveau 2 dont plus aucune entrée ne reste disparaît. */
export function construireRubriques(drapeaux: DrapeauxMenu, permissions?: ReadonlySet<string>): Rubrique[] {
  return NIVEAU_1.flatMap((r): Rubrique[] => {
    if (r.source) return visible(r.source, drapeaux, permissions) ? [{ id: r.id, label: r.label, ...(r.to ? { to: r.to } : {}), entrees: [] }] : [];
    const entrees = r.entrees.filter((e) => visible(e, drapeaux, permissions)).map(nu);
    return entrees.length > 0 ? [{ id: r.id, label: r.label, ...(r.aussi ? { aussi: r.aussi } : {}), entrees }] : [];
  });
}

export interface Creation {
  to: string;
  label: string;
  /** Ce que l'écran lit à son ouverture pour montrer directement le formulaire de création. */
  recherche?: Record<string, number>;
}

/** Les deux créations de toujours. */
export const CREATIONS_DE_BASE: Creation[] = [
  { to: '/collectes/new', label: 'Nouvelle collecte' },
  { to: '/audiences/new', label: 'Nouveau segment' },
];

/** Ce que « Créer » propose en plus : on ouvre l'écran sur son formulaire, seulement s'il est au menu et si le compte peut y écrire. */
const CREATIONS_SUR_ECRAN = [
  { to: '/console/contacts', label: 'Nouveau contact', recherche: { ajouter: 1 }, permission: 'companies.create' },
  { to: '/taches', label: 'Nouvelle tâche', recherche: { creer: 1 }, permission: 'companies.update' },
  { to: '/affaires', label: 'Nouvelle affaire', recherche: { creer: 1 }, permission: 'companies.update' },
];

/** `gestesContacts` : l'ajout de contact existe ici. Sinon « Nouveau contact » mènerait à une page sans formulaire. */
export function creationsVisibles(rubriques: Rubrique[], permissions: ReadonlySet<string>, gestesContacts = gestesContactsOuverts()): Creation[] {
  const ecrans = new Set(rubriques.flatMap((r) => (r.to ? [r.to] : r.entrees.map((e) => e.to))));
  const enPlus = CREATIONS_SUR_ECRAN.filter((c) => ecrans.has(c.to) && permissions.has(c.permission) && (gestesContacts || c.to !== '/console/contacts'));
  return [...enPlus.map(({ to, label, recherche }) => ({ to, label, recherche })), ...CREATIONS_DE_BASE];
}

const correspond = (to: string, chemin: string): boolean => (to === '/' ? chemin === '/' : chemin === to || chemin.startsWith(`${to}/`));

/** Les fiches `/media/{id}` appartiennent à l'écran `/medias`. */
const adresseDeMenu = (chemin: string): string => chemin.replace(/^\/media(?=\/|$)/, '/medias');

/** L'entrée (ou le lien direct) la plus précise pour ce chemin : `/envoi/campagnes/messages` bat `/envoi/campagnes`. */
export function adresseActive(rubriques: Rubrique[], chemin: string): string | null {
  const toutes = rubriques.flatMap((r) => (r.to ? [r.to] : r.entrees.map((e) => e.to)));
  return toutes.filter((to) => correspond(to, adresseDeMenu(chemin))).sort((a, b) => b.length - a.length)[0] ?? null;
}

/** La rubrique qui s'ouvre seule selon l'URL. */
export function rubriqueActive(rubriques: Rubrique[], chemin: string): string | null {
  const to = adresseActive(rubriques, chemin);
  if (to === null) return rubriques.find((r) => r.aussi?.some((a) => correspond(a, chemin)))?.id ?? null;
  return rubriques.find((r) => r.to === to || r.entrees.some((e) => e.to === to))?.id ?? null;
}

/** Le nom de la rubrique du menu où se range cette page (entrée, lien direct ou page rattachée), sinon `null`. */
export function rubriqueDeLaPage(to: string): string | null {
  const r = NIVEAU_1.find((n) => n.to === to || n.entrees.some((e) => e.to === to)) ?? NIVEAU_1.find((n) => n.aussi?.some((a) => correspond(a, to)));
  return r?.label ?? null;
}
