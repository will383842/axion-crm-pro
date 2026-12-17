/** ENV-ECRAN-BOITES — onglets de l'écran des boîtes : la liste d'origine, et « Adresses d'envoi » (une ligne par boîte). */
import { OngletsDeNavigation, type OngletDeNavigation } from '@/features/socle/OngletsDeNavigation';

export const ONGLETS_BOITES: readonly OngletDeNavigation[] = [
  { to: '/envoi/boites', libelle: 'Boîtes' },
  { to: '/envoi/boites/adresses', libelle: 'Adresses d’envoi' },
];

export function OngletsBoites() {
  return <OngletsDeNavigation libelle="Boîtes d’envoi" onglets={ONGLETS_BOITES} />;
}
