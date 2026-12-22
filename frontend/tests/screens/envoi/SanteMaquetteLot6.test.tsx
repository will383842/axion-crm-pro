import { describe, it, expect, beforeEach } from 'vitest';
import { screen, within } from '@testing-library/react';
import { SantePage } from '@/features/envoi/pilotage/SantePage';
import { ONGLETS } from '@/features/envoi/pilotage/OngletsSante';
import { handlers } from '@/demo/handlers/envoi/pilotage.handlers';
import { demoDb } from '@/demo/base';
import { renderScreen } from '../../helpers/renderScreen';

// CRM2 lot 6 : maquette « e-sante » (données fictives, aucun envoi réel).
describe('Santé des envois — maquette lot 6', () => {
  beforeEach(() => demoDb.reinitialiser());

  it('les onglets de la maquette, vers des routes existantes', () => {
    expect(ONGLETS.map((o) => [o.libelle, o.to])).toEqual([
      ['Vue d’ensemble', '/envoi/sante'],
      ['Rebonds et plaintes', '/envoi/sante/reputation'],
      ['Domaines et listes noires', '/envoi/domaines'],
      ['Chauffe', '/envoi/chauffe'],
      ['Arrêts', '/envoi/alertes'],
      ['Inscriptions', '/envoi/sante/inscriptions'],
    ]);
  });

  it('le tableau « Contrôle · État · Quoi faire » renvoie vers Feu vert, Inscriptions et Chauffe', async () => {
    await renderScreen(<SantePage />, { path: '/envoi/sante', handlers });
    const tableau = await screen.findByRole('table', { name: /Contrôles de santé/ });
    expect(within(tableau).getByRole('columnheader', { name: 'Quoi faire' })).toBeVisible();
    for (const [nom, href] of [['Feu vert d’envoi', '/envoi/sante/feu-vert'], ['Inscriptions aux outils', '/envoi/sante/inscriptions'], ['Chauffe', '/envoi/chauffe']] as const) {
      expect(within(tableau).getByRole('link', { name: nom })).toHaveAttribute('href', href);
    }
  });
});
