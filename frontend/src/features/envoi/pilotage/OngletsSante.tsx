/**
 * DM0-COQ — barre d'onglets PARTAGÉE « Santé des envois », créée complète ici pour
 * qu'aucun lot d'écran n'ait à la toucher (plan 30 § 4.1).
 */
import { OngletsDeNavigation, type OngletDeNavigation } from '@/features/socle/OngletsDeNavigation';

// La barre ne liste que des pages qui l'affichent (aucune page orpheline, onglet actif partout).
// Domaines, Chauffe et Arrêts ont leurs propres écrans : liens « Voir aussi » sur la vue d'ensemble.
export const ONGLETS: readonly OngletDeNavigation[] = [
  { to: '/envoi/sante', libelle: 'Vue d’ensemble' },
  { to: '/envoi/sante/reputation', libelle: 'Rebonds et plaintes' },
  { to: '/envoi/sante/reputation/lot', libelle: 'Saisie groupée' },
  { to: '/envoi/sante/chercher', libelle: 'Chercher un envoi' },
  { to: '/envoi/sante/feu-vert', libelle: 'Feu vert' },
  { to: '/envoi/sante/mise-en-route', libelle: 'Mise en route' },
  { to: '/envoi/sante/inscriptions', libelle: 'Inscriptions' },
];

export function OngletsSante() {
  return <OngletsDeNavigation libelle="Santé des envois" onglets={ONGLETS} />;
}
