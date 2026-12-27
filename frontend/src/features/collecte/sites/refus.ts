/** Pourquoi un geste d'un site est refusé, et ce que dit un envoi raté : les mêmes mots dans la fenêtre d'ajout et sur la fiche. */
import { messageApiLisible } from '@/lib/api';
import { REFUS_INCONNU, type DroitsSites } from './api';
import { motifSimple } from './motsRecette';

export function messageErreur(e: unknown, defaut: string): string {
  const r = (e as { response?: { status?: number; data?: { motif?: string; erreurs?: Record<string, string> } } }).response;
  if (typeof r?.data?.motif === 'string') return `${messageApiLisible(e)?.replace(/\.$/, '') ?? 'Demande refusée'} : ${motifSimple(r.data.motif)}.`;
  if (r?.status === 409) return 'Ce site existe déjà dans votre espace.';
  if (r?.status === 403) return 'Vous n’avez pas le droit de faire cela.';
  const champ = r?.data?.erreurs ? Object.values(r.data.erreurs)[0] : undefined;
  return champ ?? messageApiLisible(e) ?? defaut;
}

/** Les droits d'abord, puis la raison du serveur ; une raison absente (serveur plus ancien) ferme le geste. */
export const raison = (droits: DroitsSites, permission: string, permis: boolean, refus: string | null | undefined, debut: string): string | null =>
  droits.motif(permission, permis) ?? (refus === undefined ? REFUS_INCONNU : refus === null ? null : `${debut} : ${motifSimple(refus)}.`);

export const raisonAnalyse = (droits: DroitsSites, refus: string | null | undefined): string | null =>
  raison(droits, 'scraping.run', droits.essayer, refus, 'Analyse impossible');
