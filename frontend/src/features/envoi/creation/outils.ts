/**
 * Calculs de l'assistant : dates à l'heure de Paris, jours ouvrés, rythme d'envoi.
 * Fonctions pures, sans horloge cachée : l'instant « maintenant » vient du serveur.
 */

export const FUSEAU = 'Europe/Paris';
const JOURS_COURTS = ['dim', 'lun', 'mar', 'mer', 'jeu', 'ven', 'sam'] as const;
export type JourCourt = (typeof JOURS_COURTS)[number];

/** `AAAA-MM-JJ` d'un instant, à l'heure de Paris. */
export function jourDeParis(instant: Date): string {
  const p = new Intl.DateTimeFormat('fr-CA', { timeZone: FUSEAU, year: 'numeric', month: '2-digit', day: '2-digit' }).format(instant);
  return p;
}

/** Ajoute des jours calendaires à un `AAAA-MM-JJ`. */
export function ajouterJours(jour: string, n: number): string {
  const [a, m, j] = jour.split('-').map(Number) as [number, number, number];
  const d = new Date(Date.UTC(a, m - 1, j + n));
  return d.toISOString().slice(0, 10);
}

const FERIES_FIXES = new Set(['01-01', '05-01', '05-08', '07-14', '08-15', '11-01', '11-11', '12-25']);

/** Dimanche de Pâques (`AAAA-MM-JJ`), même calcul que le serveur. */
function paques(a: number): string {
  const [b, c] = [Math.floor(a / 100), a % 100];
  const g = Math.floor((b - Math.floor((b + 8) / 25) + 1) / 3);
  const h = (19 * (a % 19) + b - Math.floor(b / 4) - g + 15) % 30;
  const l = (32 + 2 * (b % 4) + 2 * Math.floor(c / 4) - h - (c % 4)) % 7;
  const m = Math.floor(((a % 19) + 11 * h + 22 * l) / 451);
  return ajouterJours(`${a}-03-01`, h + l - 7 * m + 21);
}

/** Du lundi au vendredi, hors jours fériés français : les jours où le serveur envoie. */
export function estOuvre(jour: string): boolean {
  const [a, m, j] = jour.split('-').map(Number) as [number, number, number];
  const n = new Date(Date.UTC(a, m - 1, j)).getUTCDay();
  if (n === 0 || n === 6 || FERIES_FIXES.has(jour.slice(5))) return false;
  const dimanche = paques(a);
  return ![1, 39, 50].some((k) => ajouterJours(dimanche, k) === jour); // lundi de Pâques, Ascension, lundi de Pentecôte
}

export function nomDuJour(jour: string): JourCourt {
  const [a, m, j] = jour.split('-').map(Number) as [number, number, number];
  return JOURS_COURTS[new Date(Date.UTC(a, m - 1, j)).getUTCDay()]!;
}

/** Date et heure de Paris (`AAAA-MM-JJ`, `HH:MM`) vers un instant ISO (UTC). */
export function parisVersIso(jour: string, heure: string): string {
  const [a, m, j] = jour.split('-').map(Number) as [number, number, number];
  const [h, mi] = heure.split(':').map(Number) as [number, number];
  const devine = Date.UTC(a, m - 1, j, h, mi);
  const decalage = (instantMs: number): number => {
    const p = new Intl.DateTimeFormat('en-GB', { timeZone: FUSEAU, hourCycle: 'h23', year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit' }).formatToParts(new Date(instantMs));
    const v = (t: string) => Number(p.find((x) => x.type === t)?.value ?? 0);
    return Date.UTC(v('year'), v('month') - 1, v('day'), v('hour'), v('minute')) - instantMs;
  };
  return new Date(devine - decalage(devine - decalage(devine))).toISOString();
}

export interface PlanPrevu {
  /** Messages possibles le premier jour. */
  parJour: number;
  /** Jours ouvrés du premier au dernier message, relances comprises. */
  jours: number;
  /** Jour du dernier message (AAAA-MM-JJ). */
  fin: string;
}

/**
 * La seule durée annoncée, calculée comme la préparation : jour ouvré après jour ouvré, une personne n'est ajoutée que si le jour de son
 * premier message ET ceux de ses relances ont encore de la place (`capacites[k]` = k-ième jour d'envoi ; la dernière valeur vaut ensuite).
 * Estimation haute : une réponse arrête des relances.
 */
export function planPrevu(restant: number, delais: readonly number[], capacites: readonly number[], depart: string): PlanPrevu | null {
  if (restant <= 0 || depart === '' || !capacites.some((c) => c > 0)) return null;
  const ecarts = [0]; // jours ouvrés entre le premier message et chacun des messages
  for (const delai of delais.slice(1)) ecarts.push(ecarts[ecarts.length - 1]! + Math.max(1, delai));
  const pris: number[] = [];
  const libre = (d: number) => capacites[Math.min(d, capacites.length - 1)]! - (pris[d] ?? 0);
  let nouveaux = restant;
  let dernier = 0;
  for (let d = 0; nouveaux > 0; d += 1) {
    if (d >= 2000) return null;
    const n = Math.min(nouveaux, ...ecarts.map((e) => libre(d + e)));
    if (n <= 0) continue;
    for (const e of ecarts) pris[d + e] = (pris[d + e] ?? 0) + n;
    nouveaux -= n;
    dernier = d + ecarts[ecarts.length - 1]!;
  }
  let fin = depart;
  while (!estOuvre(fin)) fin = ajouterJours(fin, 1);
  for (let d = 0; d < dernier; d += 1) {
    do fin = ajouterJours(fin, 1);
    while (!estOuvre(fin));
  }
  return { parJour: capacites[0]!, jours: dernier + 1, fin };
}

export function dateCourte(jour: string): string {
  const [a, m, j] = jour.split('-').map(Number) as [number, number, number];
  return new Intl.DateTimeFormat('fr-FR', { timeZone: 'UTC', day: 'numeric', month: 'short' }).format(new Date(Date.UTC(a, m - 1, j)));
}

export function dateLongue(jour: string): string {
  const [a, m, j] = jour.split('-').map(Number) as [number, number, number];
  return new Intl.DateTimeFormat('fr-FR', { timeZone: 'UTC', weekday: 'short', day: 'numeric', month: 'short' }).format(new Date(Date.UTC(a, m - 1, j)));
}

export function heureDeParis(iso: string): string {
  return new Intl.DateTimeFormat('fr-FR', { timeZone: FUSEAU, hour: '2-digit', minute: '2-digit' }).format(new Date(iso));
}

/** « 1 personne », « 388 personnes ». */
export function pluriel(n: number, un: string, plusieurs: string): string {
  return `${n.toLocaleString('fr-FR')} ${n > 1 ? plusieurs : un}`;
}

export const FENETRES = [
  { id: '09-17', libelle: '09:00 – 17:00, jours ouvrés', de: '09:00', a: '17:00' },
  { id: '10-16', libelle: '10:00 – 16:00, jours ouvrés', de: '10:00', a: '16:00' },
] as const;
