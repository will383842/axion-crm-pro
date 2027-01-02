/** La description de l'écran Podcasts : ses cases, ses filtres, et ce qui part au serveur. */
import { Headphones, HelpCircle, Linkedin, List, Mail, Sparkles, Star, Video, Youtube } from 'lucide-react';
import type { AvecContact, Case, Filtre, Presence } from '@/components/contacts/types';
import { REGIONS } from '@/lib/referentiels.generated';
import {
  ACTIF_OPTIONS, ACTIVITES, NOTE_OPTIONS, OPTION_SANS_VIDEO, RADIO_OPTIONS, VIDEO_OPTIONS,
  type AudioOuVideo, type RelevePodcast,
} from '../Podcasts';

export interface LignePodcast extends Partial<AvecContact> {
  id: number;
  name: string;
  city: string | null;
  animateur?: string | null;
  podcast?: RelevePodcast | null;
}

export type Etat = {
  search: string; nouveau: string; video: string; activite: string; region_code: string; department_code: string;
  radio: string; theme: string; actif: string; note_min: string; coordonnee: string; has_email: string; has_website: string;
  youtube: string; linkedin: string; tri: string;
};

export const NEUTRE: Etat = {
  search: '', nouveau: '', video: '', activite: '', region_code: '', department_code: '',
  radio: '', theme: '', actif: '', note_min: '', coordonnee: '', has_email: '', has_website: '',
  youtube: '', linkedin: '', tri: '',
};
/** La case ouverte d'office. */
export const DEPART: Partial<Etat> = { nouveau: 'oui', video: 'true' };
export const CLES_CASE = ['nouveau', 'video'];

/** Sans tri choisi : les plus récents d'abord. */
const TRI_DEPART = '-anciennete';
const TRI = [
  { value: '', label: 'Les plus récents d’abord' },
  { value: 'name', label: 'Nom (de A à Z)' },
  { value: '-note', label: 'Meilleure note' },
  { value: 'anciennete', label: 'Les plus anciens d’abord' },
];
export const triServeur = (e: Etat): string => e.tri || TRI_DEPART;
export const OPTIONS_TRI = TRI;

const OUI_NON = [{ value: '', label: 'Peu importe' }, { value: 'oui', label: 'Oui' }, { value: 'non', label: 'Non' }];
const EN_VIDEO = [
  ...VIDEO_OPTIONS.map((o) => (o.value === '' ? { value: '', label: 'Peu importe' } : o)),
  OPTION_SANS_VIDEO,
];
const JOINDRE = [
  { value: '', label: 'Peu importe' },
  { value: 'true', label: 'Oui, par un moyen au moins' },
  { value: 'email', label: 'Oui, par e-mail' },
  { value: 'false', label: 'Non, aucun contact' },
];
const EMAIL_FICHE = [{ value: '', label: 'Peu importe' }, { value: 'true', label: 'Avec' }, { value: 'false', label: 'Sans' }];
const SITE = [{ value: '', label: 'Peu importe' }, { value: 'true', label: 'Oui' }, { value: 'false', label: 'Non, ou pas de site' }];
const REGION = [{ value: '', label: 'Région : toutes' }, ...REGIONS.map((r) => ({ value: r.code, label: r.libelle }))];
const SUJET = [{ value: '', label: 'Sujet : tous' }, ...ACTIVITES.map((a) => ({ value: a, label: a }))];

const choix = (cle: keyof Etat, libelle: string, options: { value: string; label: string }[]): Filtre => ({ cle, libelle, genre: 'choix', options });

export const EN_LIGNE: Filtre[] = [choix('activite', 'Sujet', SUJET), choix('region_code', 'Région', REGION)];
export const GROUPES: { titre: string; filtres: Filtre[] }[] = [
  {
    titre: 'Le podcast',
    filtres: [
      choix('nouveau', 'Nouveau (moins d’un an)', OUI_NON),
      choix('video', 'En vidéo', EN_VIDEO),
      { cle: 'theme', libelle: 'Mot dans la description', genre: 'texte' },
      choix('radio', 'Émissions de radio', RADIO_OPTIONS),
    ],
  },
  { titre: 'Son activité', filtres: [choix('actif', 'Publie encore ?', ACTIF_OPTIONS), choix('note_min', 'Note du podcast, sur 100', NOTE_OPTIONS)] },
  {
    titre: 'Ses contacts',
    filtres: [
      { ...choix('coordonnee', 'On peut le joindre ?', JOINDRE), coordonnee: true },
      choix('has_email', 'E-mail noté sur la fiche', EMAIL_FICHE),
      choix('has_website', 'Site contrôlé par le CRM', SITE),
    ],
  },
  { titre: 'Où', filtres: [{ cle: 'department_code', libelle: 'Département', genre: 'texte' }] },
];
export const PRESENCES: Presence[] = [
  { cle: 'youtube', valeur: 'true', libelle: 'YouTube', icone: Youtube, coordonnee: true },
  { cle: 'linkedin', valeur: 'true', libelle: 'LinkedIn', icone: Linkedin, coordonnee: true },
  { cle: 'coordonnee', valeur: 'email', libelle: 'E-mail', icone: Mail, coordonnee: true },
];
/** Les valeurs acceptées dans l'adresse : celles des listes de choix. Le reste est un texte court. */
export const PERMIS: Partial<Record<keyof Etat, string[]>> = Object.fromEntries(
  [...EN_LIGNE, ...GROUPES.flatMap((g) => g.filtres)].filter((f) => f.options).map((f) => [f.cle, f.options?.map((o) => o.value) ?? []]),
);
PERMIS.youtube = ['', 'true'];
PERMIS.linkedin = ['', 'true'];
PERMIS.tri = TRI.map((o) => o.value);

/** Le nom de chaque filtre chez le serveur, quand il diffère. */
const CHEZ_LE_SERVEUR: Partial<Record<keyof Etat, string>> = {
  search: 'nom', region_code: 'region', has_website: 'site_fiable',
};
export function filtresServeur(e: Etat): Record<string, string> {
  const envoyes: Record<string, string> = { 'filter[media_type]': 'podcast' };
  for (const cle of Object.keys(NEUTRE) as (keyof Etat)[]) {
    if (cle !== 'tri' && e[cle] !== '') envoyes[`filter[${CHEZ_LE_SERVEUR[cle] ?? cle}]`] = e[cle];
  }
  return envoyes;
}

export interface Nombres { nouveaux_video: number; video: number; sans_video: number; nouveaux: number; tous: number }
export function casesPodcasts(n: Nombres | undefined, calculeLe?: string | null): Case[] {
  const c = (id: keyof Nombres, libelle: string, icone: Case['icone'], pose: Record<string, string>): Case =>
    ({ id, libelle, icone, pose, nombre: n?.[id] ?? null, calculeLe: calculeLe ?? null });
  return [
    c('nouveaux_video', 'Nouveaux en vidéo', Sparkles, { nouveau: 'oui', video: 'true' }),
    c('video', 'Tous en vidéo', Video, { video: 'true' }),
    c('sans_video', 'Sans vidéo connue', Headphones, { video: 'false' }),
    c('nouveaux', 'Tous les nouveaux', Star, { nouveau: 'oui' }),
    c('tous', 'Tous', List, {}),
  ];
}

export const CARRES: Record<AudioOuVideo, { icone: Case['icone']; mot: string }> = {
  'Vidéo': { icone: Video, mot: 'Vidéo' },
  'Audio et vidéo': { icone: Video, mot: 'Vidéo' },
  'Vidéo probable': { icone: Video, mot: 'Vidéo ?' },
  'Audio': { icone: Headphones, mot: 'Audio' },
  'À vérifier': { icone: HelpCircle, mot: 'À vérifier' },
};
