/** V2-31 — un apporteur, tel que le CRM le connaît (jamais d'adresse, de téléphone, d'IBAN, de pièce d'identité ni de commission). */
import type { StatusTone } from '@/components/ui';
import type { NomRecu } from './nomApporteur';

export type StatutApporteur = 'en_attente' | 'actif' | 'suspendu' | 'termine';

/** Dans l'ordre du parcours. L'écran montre l'étape, jamais le statut : « sans suite » n'est pas « terminé ». */
export const ETAPES = ['prospect', 'rendez_vous', 'contrat_envoye', 'contrat_signe', 'actif', 'suspendu', 'termine', 'sans_suite'] as const;
export type Etape = (typeof ETAPES)[number] | 'non_precisee';

export interface Apporteur extends NomRecu {
  id: string;
  type: 'particulier' | 'societe' | null;
  /** Absente : serveur pas encore à jour. */
  etape?: Etape;
  etape_le?: string | null;
  statut: StatutApporteur;
  contrat_signe_le: string | null;
  contrat_fin_le: string | null;
  emis_le: string | null;
  derniere_synchro_le: string | null;
  cree_le: string;
}

export const LIBELLE_ETAPE: Record<Etape, string> = {
  prospect: 'Prospect',
  rendez_vous: 'Rendez-vous pris',
  contrat_envoye: 'Contrat envoyé',
  contrat_signe: 'Signé, à contresigner',
  actif: 'Actif',
  suspendu: 'Suspendu',
  termine: 'Contrat terminé',
  sans_suite: 'Sans suite',
  non_precisee: 'Étape non précisée',
};

/** « Sans suite » est à part : la liste ne les demande que derrière leur filtre. */
export interface GroupeEtapes { id: string; titre: string; etapes: readonly Etape[]; /** Comptées et montrées à part, dans le même groupe. */ aPart?: { titre: string; etapes: readonly Etape[] } }
export const GROUPES: readonly GroupeEtapes[] = [
  { id: 'sous-contrat', titre: 'Sous contrat', etapes: ['actif', 'suspendu'], aPart: { titre: 'Contrats terminés', etapes: ['termine'] } },
  { id: 'pas-signe', titre: 'Pas encore signé', etapes: ['prospect', 'rendez_vous', 'contrat_envoye', 'contrat_signe', 'non_precisee'] },
  { id: 'sans-suite', titre: 'Sans suite', etapes: ['sans_suite'] },
];

export const TON_ETAPE: Record<Etape, StatusTone> = {
  prospect: 'neutral',
  rendez_vous: 'info',
  contrat_envoye: 'warning',
  contrat_signe: 'warning',
  actif: 'success',
  suspendu: 'danger',
  termine: 'neutral',
  sans_suite: 'neutral',
  non_precisee: 'neutral',
};

export const etapeDe = (a: Pick<Apporteur, 'etape' | 'statut'>): Etape => a.etape ?? (a.statut === 'en_attente' ? 'non_precisee' : a.statut);

/** Date de l'étape ; à défaut, celle du contrat quand elle dit la même chose. */
export function dateEtape(a: Apporteur): string | null {
  const etape = etapeDe(a);
  return a.etape_le ?? (etape === 'actif' ? a.contrat_signe_le : etape === 'termine' ? a.contrat_fin_le : null);
}

export const libelleType = (type: Apporteur['type']): string => (type === null ? 'Type inconnu' : { particulier: 'Particulier', societe: 'Société' }[type]);

export function formaterDate(valeur: string | null | undefined, avecHeure = false): string {
  if (valeur == null) return '—';
  const date = new Date(valeur);
  if (Number.isNaN(date.getTime())) return '—';
  return avecHeure ? date.toLocaleString('fr-FR') : date.toLocaleDateString('fr-FR', { timeZone: 'UTC' });
}

/**
 * Adresse de la fiche dans la console Partners (VITE_CONSOLE_URL). Vide si la variable n'est pas posée ou n'est
 * pas une adresse http(s) : le bouton « Resynchroniser » n'existe alors pas. Un candidat (`site:candidat:`) n'a pas de fiche d'apporteur à ouvrir.
 */
export function lienConsole(base: string | undefined, reference: string): string | null {
  if (base === undefined || base === '' || reference.startsWith('site:candidat:')) return null;
  try {
    const url = new URL(base);
    if (url.protocol !== 'https:' && url.protocol !== 'http:') return null;
    url.pathname = `${url.pathname.replace(/\/+$/, '')}/apporteurs/${encodeURIComponent(reference)}`;
    return url.toString();
  } catch {
    return null;
  }
}
