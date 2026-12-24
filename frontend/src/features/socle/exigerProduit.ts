/**
 * DM0-COQ — GARDE DE ROUTE PAR PRODUIT (`beforeLoad`).
 *
 *     createRoute({ …, path: '/envoi/campagnes', beforeLoad: exigerProduit('envoi') })
 *
 * Produit absent pour l'espace, ou utilisateur sans accès : la route répond
 * « Page introuvable », sans indice (ADR-12). C'est le cas de TOUTES les routes
 * d'Envoi en production tant que la console n'a pas posé `produits.envoi`.
 *
 * FERMÉ PAR DÉFAUT : si le serveur refuse la lecture des droits, ou si le
 * routeur n'a pas de `queryClient` dans son contexte, la route est introuvable.
 * Une garde dont l'état inconnu vaut « ouvert » n'est pas une garde.
 *
 * UNE PANNE N'EST PAS UNE ABSENCE (recette V3-V4, R8) : serveur en échec ou muet,
 * la route reste fermée — `beforeLoad` lève, la page n'est jamais montée — mais
 * l'écran dit la panne et propose « Réessayer » (`PanneDesDroits`), sans nommer
 * de produit : on ne sait pas encore s'il existe pour cet espace.
 *
 * Les deux lectures passent par le cache React Query, sous les MÊMES clés que
 * la coquille (`['crm', 'features']`, `['auth', 'me']`) : aucune requête de
 * plus quand la coquille les a déjà faites.
 */
import { notFound } from '@tanstack/react-router';
import type { QueryClient } from '@tanstack/react-query';
import {
  CONSOLE_FEATURES_KEY,
  lireConsoleFeatures,
  produitsDe,
  type ConsoleFeatures,
} from '@/features/crm-console/useConsoleFeatures';
import { qualifierErreur } from '@/lib/api';
import { CLE_ME, lireMe, produitVisible, type MeAccesProduits } from './produits/useProduits';
import type { EspaceProduit } from './produit/dernierePage';

const CINQ_MINUTES = 5 * 60 * 1000;

/** Les droits n'ont pas pu être lus : on ne sait pas, donc rien ne s'ouvre, et on le dit. */
export class DroitsIllisibles extends Error {
  constructor(readonly origine: unknown) {
    super('Les droits de votre espace n’ont pas pu être lus.');
  }
}

/** Le serveur a échoué, tardé ou n'a pas répondu ; un refus (401, 403, 404…) est, lui, une réponse. */
function estUnePanne(e: unknown): boolean {
  return ['panne', 'trop_longue', 'reseau'].includes(qualifierErreur(e).nature);
}

/** Le produit est-il ouvert à cet utilisateur ? Un refus vaut « non » ; une panne lève `DroitsIllisibles`. */
export async function produitOuvert(queryClient: QueryClient | undefined, produit: EspaceProduit): Promise<boolean> {
  if (queryClient === undefined) return false;
  try {
    const features = await queryClient.fetchQuery<ConsoleFeatures>({
      queryKey: CONSOLE_FEATURES_KEY,
      queryFn: lireConsoleFeatures,
      staleTime: CINQ_MINUTES,
      retry: false,
    });
    const produits = produitsDe(features);
    if (produits[produit] === 'absent') return false;
    const me = await queryClient.fetchQuery<MeAccesProduits>({
      queryKey: CLE_ME,
      queryFn: lireMe,
      staleTime: CINQ_MINUTES,
      retry: false,
    });
    return produitVisible(produits, me, produit);
  } catch (e) {
    if (estUnePanne(e)) throw new DroitsIllisibles(e);
    return false;
  }
}

/** Fabrique le `beforeLoad` d'une route réservée à un produit. */
export function exigerProduit(produit: EspaceProduit) {
  return async ({ context }: { context: unknown }): Promise<void> => {
    const queryClient = (context as { queryClient?: QueryClient } | undefined)?.queryClient;
    if (!(await produitOuvert(queryClient, produit))) {
      // `notFound()` n'est pas une Error : c'est l'objet de contrôle que le
      // routeur intercepte, et `throw` est la forme prescrite par la librairie.
      // eslint-disable-next-line @typescript-eslint/only-throw-error
      throw notFound();
    }
  };
}
