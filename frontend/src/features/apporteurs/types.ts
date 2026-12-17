/** V2-31 — un apporteur sous contrat, tel que le CRM le connaît (jamais d'IBAN, de pièce d'identité ni de commission). */
export type StatutApporteur = 'en_attente' | 'actif' | 'suspendu' | 'termine';

export interface Apporteur {
  id: string;
  reference_externe: string;
  type: 'particulier' | 'societe';
  statut: StatutApporteur;
  contrat_signe_le: string | null;
  contrat_fin_le: string | null;
  emis_le: string | null;
  derniere_synchro_le: string | null;
  cree_le: string;
}

export const LIBELLE_STATUT: Record<StatutApporteur, string> = {
  en_attente: 'En attente',
  actif: 'Actif',
  suspendu: 'Suspendu',
  termine: 'Terminé',
};

export const LIBELLE_TYPE: Record<Apporteur['type'], string> = { particulier: 'Particulier', societe: 'Société' };

export function formaterDate(valeur: string | null, avecHeure = false): string {
  if (valeur === null) return '—';
  const date = new Date(valeur);
  if (Number.isNaN(date.getTime())) return '—';
  return avecHeure ? date.toLocaleString('fr-FR') : date.toLocaleDateString('fr-FR', { timeZone: 'UTC' });
}

/**
 * Adresse de la fiche dans la console Partners (VITE_CONSOLE_URL). Vide si la variable n'est pas posée ou n'est
 * pas une adresse http(s) : le bouton « Resynchroniser » n'existe alors pas.
 */
export function lienConsole(base: string | undefined, reference: string): string | null {
  if (base === undefined || base === '') return null;
  try {
    const url = new URL(base);
    if (url.protocol !== 'https:' && url.protocol !== 'http:') return null;
    url.pathname = `${url.pathname.replace(/\/+$/, '')}/apporteurs/${encodeURIComponent(reference)}`;
    return url.toString();
  } catch {
    return null;
  }
}
