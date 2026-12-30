/**
 * L'état des puces du constructeur de segment, et ses deux traductions : vers les critères du serveur, et depuis eux (« Modifier »).
 *
 * Relire des critères ne perd RIEN : une condition que les puces ne savent pas montrer reste dans `reste`, telle quelle, et l'écran
 * la liste. Si les deux traductions ne se répondent pas exactement, tout part dans `reste`.
 */
import {
  JOIGNABILITES, METIERS, NATURES, REGIONS, TAILLES,
  PREFIXE_ETIQUETTE_FORMAT_MEDIA, PREFIXE_ETIQUETTE_METIER, PREFIXE_ETIQUETTE_PUBLIC_MEDIA, PREFIXE_ETIQUETTE_SECTEUR_MEDIA,
  PREFIXE_ETIQUETTE_THEME_MEDIA, PREFIXE_ETIQUETTE_TYPE_MEDIA, PREFIXE_ETIQUETTE_ZONE_MEDIA,
} from '@/lib/referentiels.generated';
import { LIFECYCLE_LABELS, RELATION_TYPE_LABELS } from '@/features/crm-console/types';
import { PROSPECTION_STATUS_OPTIONS } from '@/lib/prospection-referentiels';
import type { AudienceCondition, AudienceCriteria } from './AudiencesListPage';
import { RELATIONS_EXCLUES_PAR_DEFAUT, SANS_TAILLE, construireCriteres, type ChoixPays } from './criteres-relation';
import { critereMetiers } from './metiers';
import { TRANCHES_EFFECTIF } from './effectifs';
import {
  FORMAT_MEDIA_PRESETS, PUBLIC_MEDIA_PRESETS, SECTEUR_MEDIA_PRESETS, THEME_MEDIA_PRESETS, TYPE_MEDIA_PRESETS, ZONE_MEDIA_PRESETS,
  avecExclusions, criteresAudiencePresse, criteresMedias, exclusions,
} from './presse';

export interface Puces {
  departments: string[]; regions: string[]; sizes: string[]; sectors: string[]; natures: string[]; metiers: string[]; statuses: string[];
  qualityMin: number; hasEmail: boolean; tagsInput: string; listesIncluses: string[]; listesExclues: string[];
  relationsVisees: string[]; relationsExclues: string[]; etapesVisees: string[]; etapesExclues: string[]; pays: ChoixPays;
  joignabilitesVisees: string[]; joignabilitesExclues: string[];
  typesMedia: string[]; zonesMedia: string[]; themesMedia: string[]; publicsMedia: string[]; formatsMedia: string[]; secteursMedia: string[];
  exclNatures: string[]; exclTypesMedia: string[]; audiencePresse: boolean;
  /** Code de la commune choisie (« » : aucune) et rayon en km (0 : la ville seule). */
  commune: string; km: number;
  /** Codes d'activité et mots du nom, tels que saisis (séparés par des virgules). */
  naf: string; nomContient: string; nomExclu: string; effectifs: string[];
}

export const PUCES_VIDES: Puces = {
  departments: [], regions: [], sizes: [], sectors: [], natures: [], metiers: [], statuses: [],
  qualityMin: 0, hasEmail: false, tagsInput: '', listesIncluses: [], listesExclues: [],
  relationsVisees: [], relationsExclues: [], etapesVisees: [], etapesExclues: [], pays: 'tous',
  joignabilitesVisees: [], joignabilitesExclues: [],
  typesMedia: [], zonesMedia: [], themesMedia: [], publicsMedia: [], formatsMedia: [], secteursMedia: [],
  exclNatures: [], exclTypesMedia: [], audiencePresse: false,
  commune: '', km: 0, naf: '', nomContient: '', nomExclu: '', effectifs: [],
};

/** Un segment neuf : prêt à démarcher, relations établies exclues (visible, décochable). */
export const PUCES_DE_DEPART: Puces = { ...PUCES_VIDES, statuses: ['ready_for_outreach'], relationsExclues: [...RELATIONS_EXCLUES_PAR_DEFAUT] };

const separes = (texte: string, separateur: RegExp): string[] => texte.split(separateur).map((v) => v.trim()).filter((v) => v !== '');

function lieu(p: Puces): AudienceCondition[] {
  if (p.commune === '') return [];
  return [p.km > 0 ? { field: 'autour_de', op: 'eq', value: { commune: p.commune, km: p.km } } : { field: 'commune', op: 'in', value: [p.commune] }];
}

export function criteresDesPuces(p: Puces): AudienceCriteria {
  const all: AudienceCondition[] = [];
  if (p.departments.length > 0) all.push({ field: 'department_code', op: 'in', value: p.departments });
  if (p.regions.length > 0) all.push({ field: 'region_code', op: 'in', value: p.regions });
  all.push(...lieu(p));
  const naf = separes(p.naf, /[,\s]+/);
  if (naf.length > 0) all.push({ field: 'naf_rev2', op: 'in', value: naf });
  const contient = separes(p.nomContient, /,/);
  if (contient.length > 0) all.push({ field: 'nom_contient', op: 'contains_any', value: contient });
  if (p.effectifs.length > 0) all.push({ field: 'effectif_range', op: 'in', value: p.effectifs });
  if (p.sectors.length > 0) all.push({ field: 'sector_main', op: 'in', value: p.sectors });
  if (p.natures.length > 0) all.push({ field: 'entity_nature', op: 'in', value: p.natures });
  // Métier : l'étiquette `metier-<code>` (chantier 2), en `contains_any`.
  const metier = critereMetiers(p.metiers);
  if (metier !== null) all.push(metier);
  if (p.statuses.length > 0) all.push({ field: 'prospection_status', op: 'in', value: p.statuses });
  if (p.qualityMin > 0) all.push({ field: 'quality_score', op: 'gte', value: p.qualityMin });
  if (p.hasEmail) all.push({ field: 'has_email', op: 'eq', value: true });

  const etiquettes = p.tagsInput.split(/[,\s]+/).filter((t) => t !== '');
  const medias = criteresMedias(p.typesMedia, p.zonesMedia, { themes: p.themesMedia, publics: p.publicsMedia, formats: p.formatsMedia, secteurs: p.secteursMedia });
  if (p.audiencePresse) {
    // La presse garde le lieu : l'oublier élargirait le segment sans le dire.
    return reunir(criteresAudiencePresse({ departements: p.departments, regions: p.regions, etiquettes }, medias, p.exclTypesMedia), { all: lieu(p) });
  }
  if (etiquettes.length > 0) all.push({ field: 'tags', op: 'contains_any', value: etiquettes });
  if (p.listesIncluses.length > 0) all.push({ field: 'liste_manuelle', op: 'in', value: p.listesIncluses.map(Number) });
  if (p.listesExclues.length > 0) all.push({ field: 'liste_manuelle', op: 'not_in', value: p.listesExclues.map(Number) });
  all.push(...medias);

  const criteres = construireCriteres(all, {
    relationsVisees: p.relationsVisees, relationsExclues: p.relationsExclues, etapesVisees: p.etapesVisees, etapesExclues: p.etapesExclues,
    pays: p.pays, tailles: p.sizes, joignabilitesVisees: p.joignabilitesVisees, joignabilitesExclues: p.joignabilitesExclues,
  });
  const exclu = separes(p.nomExclu, /,/);
  const avec = avecExclusions(criteres, exclusions({ natures: p.exclNatures, typesMedia: p.exclTypesMedia }));
  return exclu.length > 0 ? reunir(avec, { not: [{ field: 'nom_contient', op: 'contains_any', value: exclu }] }) : avec;
}

const BLOCS = ['all', 'any', 'not'] as const;

/** Les blocs mis bout à bout ; un bloc vide n'est jamais envoyé. */
export function reunir(...parties: AudienceCriteria[]): AudienceCriteria {
  const reunis: AudienceCriteria = {};
  for (const b of BLOCS) {
    const conditions = parties.flatMap((p) => p[b] ?? []);
    if (conditions.length > 0) reunis[b] = conditions;
  }
  return reunis;
}

const ARTICLES = /(^|\s)(?:(?:de|du|la|le|les|d|l)\s+)+/gi;

/**
 * Une saisie que le serveur refuserait, dite simplement pendant la frappe ; `null` si tout est lisible.
 * La condition n'est jamais retirée en silence : le segment en serait élargi sans le dire.
 */
export function erreurDeSaisie(criteres: AudienceCriteria): string | null {
  for (const c of BLOCS.flatMap((bloc) => criteres[bloc] ?? [])) {
    const valeurs = Array.isArray(c.value) ? c.value.map(String) : [];
    if (c.field === 'nom_contient' && valeurs.some((v) => v.replace(ARTICLES, '$1').trim().length < 3)) {
      return 'Nom de l’entreprise : écrivez au moins 3 lettres par mot.';
    }
    if (c.field === 'naf_rev2' && valeurs.some((v) => !/^\d{2}(\d{1,2}|\d{2}[A-Z])?$/.test(v.replaceAll('.', '').toUpperCase()))) {
      return 'Code d’activité : écrivez au moins 2 chiffres, par exemple 43 ou 10.71C.';
    }
  }
  return null;
}

/** Mêmes conditions dans chaque bloc, quel que soit leur ordre. */
export function memesCriteres(a: AudienceCriteria, b: AudienceCriteria): boolean {
  // La base rend les objets (`autour_de`) avec leurs clés dans un autre ordre : on les range avant de comparer.
  const rangees = (_cle: string, v: unknown): unknown =>
    v !== null && typeof v === 'object' && !Array.isArray(v) ? Object.fromEntries(Object.entries(v).sort(([x], [y]) => x.localeCompare(y))) : v;
  const cle = (c: AudienceCriteria) => JSON.stringify(BLOCS.map((bloc) => (c[bloc] ?? []).map((x) => JSON.stringify([x.field, x.op, x.value ?? null], rangees)).sort()));
  return cle(a) === cle(b);
}

type CleListe = { [K in keyof Puces]: Puces[K] extends string[] ? K : never }[keyof Puces];
const codes = (liste: ReadonlyArray<{ code: string }>): ReadonlySet<string> => new Set(liste.map((e) => e.code));

/** Colonne visée par `in` : la puce, et ses codes connus (`null` : la liste vient du serveur, tout code s'affiche). */
const COLONNES: Record<'all' | 'not', Partial<Record<string, [CleListe, ReadonlySet<string> | null]>>> = {
  all: {
    department_code: ['departments', null], region_code: ['regions', codes(REGIONS)], sector_main: ['sectors', null], entity_nature: ['natures', codes(NATURES)],
    prospection_status: ['statuses', new Set(PROSPECTION_STATUS_OPTIONS.map((o) => o.value).filter((v) => v !== ''))], size_category: ['sizes', codes(TAILLES)],
    relation_type: ['relationsVisees', new Set(Object.keys(RELATION_TYPE_LABELS))], lifecycle_stage: ['etapesVisees', new Set(Object.keys(LIFECYCLE_LABELS))],
    joignabilite: ['joignabilitesVisees', codes(JOIGNABILITES)], effectif_range: ['effectifs', codes(TRANCHES_EFFECTIF)],
  },
  not: {
    relation_type: ['relationsExclues', new Set(Object.keys(RELATION_TYPE_LABELS))], lifecycle_stage: ['etapesExclues', new Set(Object.keys(LIFECYCLE_LABELS))],
    joignabilite: ['joignabilitesExclues', codes(JOIGNABILITES)], entity_nature: ['exclNatures', codes(NATURES)],
  },
};

/** Le secteur couvert (`media-sujet:secteur-…`) avant le thème (`media-sujet:…`) : son préfixe est plus long. */
const ETIQUETTES: ReadonlyArray<[string, CleListe, ReadonlySet<string>]> = [
  [PREFIXE_ETIQUETTE_METIER, 'metiers', codes(METIERS)], [PREFIXE_ETIQUETTE_TYPE_MEDIA, 'typesMedia', codes(TYPE_MEDIA_PRESETS)],
  [PREFIXE_ETIQUETTE_ZONE_MEDIA, 'zonesMedia', codes(ZONE_MEDIA_PRESETS)], [PREFIXE_ETIQUETTE_SECTEUR_MEDIA, 'secteursMedia', codes(SECTEUR_MEDIA_PRESETS)],
  [PREFIXE_ETIQUETTE_THEME_MEDIA, 'themesMedia', codes(THEME_MEDIA_PRESETS)], [PREFIXE_ETIQUETTE_PUBLIC_MEDIA, 'publicsMedia', codes(PUBLIC_MEDIA_PRESETS)],
  [PREFIXE_ETIQUETTE_FORMAT_MEDIA, 'formatsMedia', codes(FORMAT_MEDIA_PRESETS)],
];

/** Range une condition dans sa puce. Faux : aucune puce ne sait la montrer, ou elle est déjà prise. */
function ranger(p: Puces, bloc: 'all' | 'not', c: AudienceCondition): boolean {
  const poser = (cle: CleListe, valeurs: string[]): boolean => {
    if (p[cle].length > 0) return false;
    p[cle] = valeurs;
    return true;
  };
  if (bloc === 'all') {
    if (c.field === 'segment' && c.op === 'eq' && c.value === 'presse') { p.audiencePresse = true; return true; }
    if (c.field === 'has_email' && c.op === 'eq' && c.value === true) { p.hasEmail = true; return true; }
    if (c.field === 'quality_score' && c.op === 'gte' && typeof c.value === 'number' && c.value > 0 && c.value <= 100 && c.value % 5 === 0 && p.qualityMin === 0) { p.qualityMin = c.value; return true; }
    if (c.field === 'country_code' && c.value === 'FR' && p.pays === 'tous' && (c.op === 'eq' || c.op === 'neq')) { p.pays = c.op === 'eq' ? 'france' : 'etranger'; return true; }
    if (c.field === 'size_category' && c.op === 'is_null') return poser('sizes', [SANS_TAILLE]);
  }
  if (bloc === 'all' && c.field === 'autour_de' && c.op === 'eq') {
    const v = c.value as { commune?: unknown; km?: unknown } | null;
    if (p.commune !== '' || typeof v?.commune !== 'string' || typeof v.km !== 'number' || v.km < 1) return false;
    p.commune = v.commune;
    p.km = v.km;
    return true;
  }
  if (!Array.isArray(c.value) || c.value.length === 0) return false;
  if (c.field === 'liste_manuelle' && bloc === 'all' && c.value.every((v) => typeof v === 'number')) {
    if (c.op === 'in') return poser('listesIncluses', c.value.map(String));
    return c.op === 'not_in' && poser('listesExclues', c.value.map(String));
  }
  if (!c.value.every((v): v is string => typeof v === 'string')) return false;
  const valeurs = [...c.value];
  if (bloc === 'all' && c.field === 'commune' && c.op === 'in') {
    if (p.commune !== '' || valeurs.length !== 1) return false;
    p.commune = valeurs[0] ?? '';
    return true;
  }
  if (bloc === 'all' && c.field === 'naf_rev2' && c.op === 'in') {
    if (p.naf !== '' || valeurs.some((v) => /[,\s]/.test(v))) return false;
    p.naf = valeurs.join(', ');
    return true;
  }
  if (c.field === 'nom_contient' && c.op === 'contains_any') {
    const cible = bloc === 'all' ? 'nomContient' : 'nomExclu';
    if (p[cible] !== '' || valeurs.some((v) => v.includes(','))) return false;
    p[cible] = valeurs.join(', ');
    return true;
  }
  if (c.field === 'tags' && c.op === 'contains_any') {
    const famille = ETIQUETTES.find(([prefixe, , connus]) => valeurs.every((v) => v.startsWith(prefixe) && connus.has(v.slice(prefixe.length))));
    if (famille !== undefined) {
      const sansPrefixe = valeurs.map((v) => v.slice(famille[0].length));
      if (bloc === 'not') return famille[1] === 'typesMedia' && poser('exclTypesMedia', sansPrefixe);
      return poser(famille[1], sansPrefixe);
    }
    if (bloc === 'not' || p.tagsInput !== '' || valeurs.some((v) => v === '' || /[,\s]/.test(v))) return false;
    p.tagsInput = valeurs.join(', ');
    return true;
  }
  const colonne = COLONNES[bloc][c.field];
  if (colonne === undefined || c.op !== 'in' || valeurs.some((v) => colonne[1]?.has(v) === false)) return false;
  return poser(colonne[0], valeurs);
}

export function pucesDepuis(criteres: AudienceCriteria): { puces: Puces; reste: AudienceCriteria } {
  const puces: Puces = { ...PUCES_VIDES };
  const reste: AudienceCriteria = {
    all: (criteres.all ?? []).filter((c) => !ranger(puces, 'all', c)),
    any: criteres.any ?? [],
    not: (criteres.not ?? []).filter((c) => !ranger(puces, 'not', c)),
  };
  const complet = reunir(reste);
  return memesCriteres(reunir(criteresDesPuces(puces), complet), criteres) ? { puces, reste: complet } : { puces: PUCES_VIDES, reste: reunir(criteres) };
}
