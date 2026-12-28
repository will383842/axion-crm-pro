/** DM2-INF — mises en forme françaises partagées par les pages d'infrastructure. */
import { isAxiosError } from 'axios';
import { GESTE_PERDU, reponsePerdue } from '@/lib/api';
import type { EtatFeu, PolitiqueDmarc, Boite } from './api';

const FUSEAU = 'Europe/Paris';

/** « 26 janv. » */
export function dateCourte(iso: string): string {
  const d = /^\d{4}-\d{2}-\d{2}$/.test(iso) ? new Date(`${iso}T12:00:00Z`) : new Date(iso);
  return new Intl.DateTimeFormat('fr-FR', { day: 'numeric', month: 'short', timeZone: FUSEAU }).format(d);
}

/** « 12 janv. 09:30 » */
export function dateHeure(iso: string): string {
  const d = new Date(iso);
  const jour = new Intl.DateTimeFormat('fr-FR', { day: 'numeric', month: 'short', timeZone: FUSEAU }).format(d);
  const heure = new Intl.DateTimeFormat('fr-FR', { hour: '2-digit', minute: '2-digit', timeZone: FUSEAU }).format(d);
  return `${jour} ${heure}`;
}

export function nombre(n: number): string {
  return new Intl.NumberFormat('fr-FR').format(n);
}

export function pourcent(n: number): string {
  return `${new Intl.NumberFormat('fr-FR', { maximumFractionDigits: 1 }).format(n)} %`;
}

export const LIBELLE_FEU: Record<EtatFeu, { mot: string; ton: 'success' | 'warning' | 'danger' | 'info' | 'neutral' }> = {
  vert: { mot: 'Bon', ton: 'success' },
  ambre: { mot: 'Attention', ton: 'warning' },
  rouge: { mot: 'Arrêté', ton: 'danger' },
  bleu: { mot: 'En montée', ton: 'info' },
  gris: { mot: 'Inconnu', ton: 'neutral' },
};

export const LIBELLE_STATUT: Record<Boite['statut'], string> = {
  prete: 'Prête',
  ralentie: 'Ralentie',
  en_chauffe: 'En chauffe',
  suspendue: 'Suspendue',
  inconnu: 'État inconnu',
};

export const LIBELLE_DMARC: Record<PolitiqueDmarc, string> = {
  none: 'aucune',
  quarantine: 'quarantaine',
  reject: 'rejet',
};

/** « DMARC à durcir : aucune → quarantaine » ; sans étape, ce qui est publié, ou « inconnu » s'il n'a pas été lu. */
export function phraseDmarc(prochaine: { politique: PolitiqueDmarc; le: string | null } | null, actuelle: PolitiqueDmarc | null): string {
  if (!prochaine) return actuelle === null ? 'DMARC inconnu' : actuelle === 'reject' ? 'DMARC au plus strict' : `DMARC : ${LIBELLE_DMARC[actuelle]}`;
  return `DMARC à durcir : ${actuelle === null ? 'inconnue' : LIBELLE_DMARC[actuelle]} → ${LIBELLE_DMARC[prochaine.politique]}${prochaine.le === null ? '' : ` (rappel le ${dateCourte(prochaine.le)})`}`;
}

/** Messages techniques connus, remplacés à l'affichage par une phrase simple. */
const PHRASES_SIMPLES: ReadonlyArray<readonly [RegExp, string]> = [
  [/If-Match/i, 'Cette campagne a été modifiée ailleurs. Rechargez la page.'],
  [/Clé d.idempotence/i, 'Cette action a déjà été envoyée. Rechargez la page.'],
  [/Transition de campagne interdite/i, 'Ce geste n’est pas possible dans l’état actuel de la campagne.'],
];

export const MESSAGE_SERVEUR_GENERIQUE = 'Le serveur a rencontré un problème. Réessayez dans un instant.';

/**
 * Le message français d'une erreur de l'API (corps `Erreur`), sinon un texte de repli.
 * Le message du serveur n'est montré que pour une erreur 4xx ; en 5xx, un texte
 * générique. Réponse perdue : le repli par défaut n'affirme pas que rien n'a changé. Les messages techniques connus deviennent une phrase simple.
 */
export function messageErreur(erreur: unknown, repliChoisi?: string): string {
  if (repliChoisi === undefined && reponsePerdue(erreur)) return `${GESTE_PERDU} Rechargez la page et regardez avant de recommencer.`;
  const repli = repliChoisi ?? 'Le geste n’a pas pu être fait. Rien n’a été modifié. Réessayez dans un instant.';
  if (!isAxiosError(erreur)) return repli;
  const statut = erreur.response?.status;
  if (statut !== undefined && statut >= 500) return MESSAGE_SERVEUR_GENERIQUE;
  const message = (erreur.response?.data as { message?: unknown } | undefined)?.message;
  if (statut === undefined || statut < 400 || typeof message !== 'string' || message === '') return repli;
  const simple = PHRASES_SIMPLES.find(([technique]) => technique.test(message));
  return simple ? simple[1] : message;
}
