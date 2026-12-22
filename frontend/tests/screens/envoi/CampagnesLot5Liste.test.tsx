/**
 * CRM2 lot 5 — liste des campagnes, selon la maquette validée e-campagnes :
 * trois états (vide, chargement, erreur) dans les mots de la maquette, tuiles
 * « 630 / 1 120 » et « N intéressés ». Front seulement, aucun envoi réel.
 */
import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import { screen, within } from '@testing-library/react';
import { CampagnesPage } from '@/features/envoi/campagnes/CampagnesPage';
import { handlers } from '@/demo/handlers/envoi/campagnes.handlers';
import { demoDb } from '@/demo/base';
import { definirEtatForce } from '@/demo/outils';
import { renderScreen } from '../../helpers/renderScreen';

const ouvrir = () =>
  renderScreen(<CampagnesPage />, {
    path: '/envoi/campagnes',
    url: '/envoi/campagnes',
    handlers,
    landingRoutes: ['/envoi/campagnes/nouvelle', '/envoi/campagnes/$campagneId'],
  });

beforeEach(() => {
  demoDb.reinitialiser();
  definirEtatForce(null);
});
afterEach(() => definirEtatForce(null));

describe('Campagnes (lot 5) — états', () => {
  it('vide : « Aucune campagne. Créez la première. »', async () => {
    definirEtatForce('vide');
    await ouvrir();
    expect(await screen.findByText('Aucune campagne. Créez la première.')).toBeInTheDocument();
  });

  it('chargement : « Chargement des campagnes… » lisible', async () => {
    await ouvrir();
    expect(screen.getByRole('status', { name: 'Chargement des campagnes…' })).toHaveTextContent('Chargement des campagnes…');
  });

  it('erreur : « les campagnes n’ont pas pu être chargées » et Réessayer', async () => {
    definirEtatForce('erreur');
    await ouvrir();
    expect(await screen.findByText(/Erreur : les campagnes n’ont pas pu être chargées\./)).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /Réessayer/ })).toBeInTheDocument();
  });
});

describe('Campagnes (lot 5) — tuiles', () => {
  it('« en cours » : envoyés / total ; « réponses » : intéressés', async () => {
    await ouvrir();
    await screen.findByRole('row', { name: /Organisateurs Rhône-Alpes/ });
    const tuiles = within(screen.getByTestId('tuiles-campagnes'));
    expect(tuiles.getByText(/^[\d\s\u202f\u00a0]+ \/ [\d\s\u202f\u00a0]+$/)).toBeInTheDocument();
    expect(tuiles.getByText(/^\d+ intéressés?$/)).toBeInTheDocument();
  });
});
