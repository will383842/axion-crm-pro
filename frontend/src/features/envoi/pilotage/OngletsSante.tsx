/**
 * DM0-COQ — barre d'onglets PARTAGÉE « Santé des envois », créée complète ici pour
 * qu'aucun lot d'écran n'ait à la toucher (plan 30 § 4.1).
 */
import { OngletsDeNavigation, type OngletDeNavigation } from '@/features/socle/OngletsDeNavigation';

export const ONGLETS: readonly OngletDeNavigation[] = [
  { to: '/envoi/sante', libelle: 'Vue d’ensemble' },
  { to: '/envoi/sante/reputation', libelle: 'Rebonds et plaintes' },
  { to: '/envoi/domaines', libelle: 'Domaines et listes noires' },
  { to: '/envoi/chauffe', libelle: 'Chauffe' },
  { to: '/envoi/alertes', libelle: 'Arrêts' },
  // Gardés (ajoutés sur main, hors maquette) : écrans toujours routés.
  { to: '/envoi/sante/chercher', libelle: 'Chercher un envoi' },
  { to: '/envoi/sante/feu-vert', libelle: 'Feu vert' },
  { to: '/envoi/sante/mise-en-route', libelle: 'Mise en route' },
  { to: '/envoi/sante/reputation/lot', libelle: 'Saisie groupée' },
  { to: '/envoi/sante/inscriptions', libelle: 'Inscriptions' },
];

export function OngletsSante() {
  return <OngletsDeNavigation libelle="Santé des envois" onglets={ONGLETS} />;
}
