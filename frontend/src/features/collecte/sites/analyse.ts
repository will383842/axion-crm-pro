/** Ce que l'analyse d'un site a trouvé, en une phrase : jamais « terminée » quand rien n'a pu être lu. */
import { phraseMotif } from '../motifs';
import type { Analyse } from './types';

const pluriel = (n: number, mot: string, suite = '') => `${n} ${mot}${n > 1 ? 's' : ''}${suite}`;
const PLAFONDS: Record<string, string> = { plafond_jour: 'le plafond de lectures du jour est atteint', plafond_passage: 'le nombre de pages permis est atteint' };

export function bilanAnalyse(a: Analyse): string {
  if (a.robots?.interdit_racine) return 'Le fichier robots.txt de ce site interdit la lecture : aucune page n’a été lue.';
  if (typeof a.arret === 'string') return `Analyse arrêtée : ${PLAFONDS[a.arret] ?? phraseMotif(a.arret) ?? 'le site ne se laisse pas lire'}.`;
  const { pages = 0, tel = 0, mailto = 0 } = a.liens ?? {};
  if (pages === 0) return 'Le site n’a donné aucune page : il est peut-être en panne, ou son adresse est fausse.';
  return `Analyse terminée : ${pluriel(pages, 'page')} ${pages > 1 ? 'lues' : 'lue'}, ${pluriel(tel, 'lien', ' de téléphone')} et ${pluriel(mailto, 'lien', ' d’e-mail')} trouvés.`
    + ` ${a.brouillon ? 'Ses pages ont une forme connue : une recette est possible.' : 'Aucune forme connue : la recette est à écrire.'}`;
}
