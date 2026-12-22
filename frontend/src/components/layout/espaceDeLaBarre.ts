import type { Produit } from '@/features/socle/produit/useProduitCourant';
import type { EspaceProduit } from '@/features/socle/produit/dernierePage';

/**
 * DM0-COQ — l'espace dont la barre montre le menu (ADR-14 : un produit à la
 * fois). Un écran COMMUN (utilisateurs, journal, RGPD, compte) garde la barre
 * du dernier produit parcouru.
 */
export function espaceDeLaBarre(produit: Produit, visibles: Record<EspaceProduit, boolean>, dernier: EspaceProduit | null): EspaceProduit {
  if (produit === 'envoi' && visibles.envoi) return 'envoi';
  if (produit === 'commun' && dernier !== null && visibles[dernier]) return dernier;
  if (visibles.crm) return 'crm';
  return visibles.envoi ? 'envoi' : 'crm';
}
