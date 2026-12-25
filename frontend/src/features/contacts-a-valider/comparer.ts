/**
 * Avant, transmis, après. Le serveur dit l'effet de chaque valeur REÇUE. Quand l'humain corrige une valeur, l'écran recalcule la ligne avec les mêmes
 * règles (`SituationEnrichissement::effet()`), pour montrer ce qui sera écrit ; la validation, elle, relit tout et tranche.
 */
import { CHAMPS, type Candidate, type ChampCompare, type Coordonnee, type Effet, type Entite, type Valeurs } from './types';

const ACCEPTABLES = new Set(['entreprise.denomination', 'entreprise.code_postal', 'entreprise.ville', 'personne.fonction', 'personne.telephone']);
const vide = (v: string | null | undefined): string | null => (v === undefined || v === null || v.trim() === '' ? null : v.trim());

function effetCorrige(champ: string, avant: string | null, nouvelle: string | null, protege: boolean): Effet {
  if (nouvelle === null) return 'garde';
  if (avant !== null && (champ === 'personne.email' ? avant.toLowerCase() === nouvelle.toLowerCase() : avant === nouvelle)) return 'identique';
  if (ACCEPTABLES.has(champ)) return avant === null && !protege ? 'rempli' : 'conflit';
  if (champ === 'personne.prenom' || champ === 'personne.nom') return 'laisse';
  if (champ === 'entreprise.site_web') return avant === null && !protege ? 'rempli' : 'laisse';
  if (avant !== null) return 'bloquant';
  return protege ? 'laisse' : 'rempli';
}

export function comparer(entite: Entite, fiche: Candidate, corrections: Valeurs, fermees: Coordonnee[]): ChampCompare[] {
  return CHAMPS[entite].flatMap(({ cle }): ChampCompare[] => {
    const champ = `${entite}.${cle}`;
    const recu = fiche.champs.find((c) => c.champ === champ);
    if (!(cle in corrections)) return recu === undefined ? [] : [recu];
    const avant = recu?.avant ?? null;
    const transmis = vide(corrections[cle]);
    if (avant === null && transmis === null) return [];
    const origine = recu?.origine_avant ?? null;
    const calcule = effetCorrige(champ, avant, transmis, fiche.protegee || origine === 'declared' || origine === 'manual');
    const effet: Effet = fermees.some((f) => champ === `personne.${f}`) && (calcule === 'rempli' || calcule === 'conflit') ? 'laisse' : calcule;
    return [{ champ, avant, origine_avant: origine, transmis, apres: effet === 'rempli' ? transmis : avant, effet }];
  });
}
