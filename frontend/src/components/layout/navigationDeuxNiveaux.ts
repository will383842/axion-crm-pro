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

/** Droit et drapeaux d'une adresse, lus dans le registre (une seule vérité). */
const duRegistre = (to: string, label: string, extra: Partial<Source> = {}): Source => {
  const r = ENTREES_REGISTRE.find((e) => e.to === to);
  return {
    to,
    label,
    ...(r?.drapeaux ? { drapeaux: r.drapeaux } : {}),
    ...(r?.sauf ? { sauf: r.sauf } : {}),
    ...(r?.permission ? { permission: r.permission } : {}),
    ...extra,
  };
};
const envoi = (to: string, label: string, extra: Partial<Source> = {}): Source => ({ to, label, drapeaux: ['envoi'], ...extra });

export const NIVEAU_1: RubriqueSource[] = [
  { id: 'accueil', label: 'Accueil', to: '/', source: duRegistre('/', 'Accueil'), entrees: [] },
  {
    id: 'a-faire',
    label: 'À faire',
    entrees: [duRegistre('/taches', 'Tâches'), duRegistre('/a-traiter', 'À traiter', { compteur: 'a_traiter' })],
  },
  {
    id: 'ma-base',
    label: 'Ma base',
    entrees: [
      duRegistre('/companies', 'Entreprises'),
      duRegistre('/console/contacts', 'Contacts'),
      duRegistre('/contacts', 'Contacts'),
      duRegistre('/apporteurs', 'Apporteurs'),
      duRegistre('/listes', 'Listes'),
    ],
  },
  { id: 'affaires', label: 'Affaires', to: '/affaires', source: duRegistre('/affaires', 'Affaires'), entrees: [] },
  {
    id: 'emails',
    label: 'E-mails',
    entrees: [
      envoi('/envoi/campagnes', 'Campagnes'),
      envoi('/envoi/sequences', 'Relances auto'),
      envoi('/envoi/campagnes/messages', 'Messages types'),
      envoi('/envoi/reponses', 'Réponses', { compteurEnvoi: 'reponses_a_traiter' }),
      envoi('/envoi/campagnes/resultats', 'Résultats'),
      envoi('/envoi/sante', 'Santé des envois', { compteurEnvoi: 'alertes_ouvertes' }),
      envoi('/envoi/desinscriptions', 'Désinscriptions'),
    ],
  },
  {
    id: 'presse',
    label: 'Presse',
    aussi: ['/federations'],
    entrees: [
      duRegistre('/media', 'Médias'),
      duRegistre('/medias', 'Médias'),
      duRegistre('/journalists', 'Journalistes'),
      duRegistre('/presse/envois', 'Envois presse'),
      duRegistre('/evenements', 'Événements'),
    ],
  },
  {
    id: 'collecte',
    label: 'Collecte',
    aussi: ['/collecte'],
    entrees: [duRegistre('/collectes', 'Recherches'), duRegistre('/collecte/sites', 'Sites'), duRegistre('/prospection-linkedin', 'LinkedIn')],
  },
  { id: 'rapports', label: 'Rapports', entrees: [duRegistre('/coverage', 'Carte de France'), duRegistre('/origines', 'Origines')] },
  {
    id: 'reglages',
    label: 'Réglages',
    entrees: [
      duRegistre('/settings', 'Général'),
      duRegistre('/users', 'Utilisateurs'),
      duRegistre('/tags', 'Étiquettes'),
      envoi('/envoi/reglages', 'Envoi'),
      duRegistre('/rgpd/requests', 'Données personnelles'),
      duRegistre('/audit-logs', 'Journal des actions'),
      duRegistre('/admin/observability', 'Technique'),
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

const correspond = (to: string, chemin: string): boolean => (to === '/' ? chemin === '/' : chemin === to || chemin.startsWith(`${to}/`));

/** L'entrée (ou le lien direct) la plus précise pour ce chemin : `/envoi/campagnes/messages` bat `/envoi/campagnes`. */
export function adresseActive(rubriques: Rubrique[], chemin: string): string | null {
  const toutes = rubriques.flatMap((r) => (r.to ? [r.to] : r.entrees.map((e) => e.to)));
  return toutes.filter((to) => correspond(to, chemin)).sort((a, b) => b.length - a.length)[0] ?? null;
}

/** La rubrique qui s'ouvre seule selon l'URL. */
export function rubriqueActive(rubriques: Rubrique[], chemin: string): string | null {
  const to = adresseActive(rubriques, chemin);
  if (to === null) return rubriques.find((r) => r.aussi?.some((a) => correspond(a, chemin)))?.id ?? null;
  return rubriques.find((r) => r.to === to || r.entrees.some((e) => e.to === to))?.id ?? null;
}
