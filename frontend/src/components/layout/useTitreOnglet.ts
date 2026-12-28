/**
 * Le titre de l'onglet du navigateur : le NOM DE L'ÉCRAN, le même que dans le menu, le fil d'Ariane et le titre de la page.
 *
 *  - CRM : « Entreprises · Axion CRM Pro » ; fiche : « Fiche · Entreprises · Axion CRM Pro » ;
 *  - Envoi : « Envoi · Campagnes » (forme déjà en place).
 *
 * JAMAIS le nom de la fiche : ce peut être celui d'une personne, et un titre d'onglet part dans l'historique du navigateur
 * et sur un écran partagé.
 */
import { useEffect } from 'react';
import { useNomDuSysteme } from '@/features/collecte/useCollecte';
import { libelleDeChemin, listeDeLaFiche } from './AutoBreadcrumbs';

const APPLICATION = 'Axion CRM Pro';

/** Écrans hors coquille : ils n'ont ni menu ni fil d'Ariane. */
const HORS_COQUILLE: Readonly<Record<string, string>> = {
  '/login': 'Connexion',
  '/2fa': 'Double authentification',
  '/magic-link': 'Connexion par lien',
  '/magic-link/verify': 'Connexion par lien',
  '/password-reset': 'Mot de passe oublié',
};

export function titreOnglet(chemin: string): string {
  const net = chemin.length > 1 ? chemin.replace(/\/+$/, '') : chemin;
  const horsCoquille = HORS_COQUILLE[net];
  if (horsCoquille !== undefined) return `${horsCoquille} · ${APPLICATION}`;
  const liste = listeDeLaFiche(net);
  const ecran = liste === null ? libelleDeChemin(net) : `Fiche · ${liste}`;
  return net === '/envoi' || net.startsWith('/envoi/') ? `Envoi · ${ecran}` : `${ecran} · ${APPLICATION}`;
}

export function useTitreOnglet(chemin: string): void {
  const systeme = useNomDuSysteme(chemin);
  useEffect(() => {
    document.title = systeme === null ? titreOnglet(chemin) : `${systeme} · ${APPLICATION}`;
  }, [chemin, systeme]);
}
