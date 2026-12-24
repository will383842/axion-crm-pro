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
import { getJson } from '../../msw/handlers';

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
  it('vide : une seule phrase, qui renvoie à « Nouvelle campagne » de l’en-tête', async () => {
    definirEtatForce('vide');
    await ouvrir();
    expect(await screen.findByText('Aucune campagne pour l’instant')).toBeInTheDocument();
    expect(screen.getByText(/Créez la première avec « Nouvelle campagne »/)).toBeInTheDocument();
    expect(screen.queryByText('Aucune campagne. Créez la première.')).toBeNull();
  });

  it('chargement : « Chargement des campagnes… » lisible', async () => {
    await ouvrir();
    expect(screen.getByRole('status', { name: 'Chargement des campagnes…' })).toHaveTextContent('Chargement des campagnes…');
  });

  it('erreur : une seule alerte, un seul message, et Réessayer', async () => {
    definirEtatForce('erreur');
    await ouvrir();
    expect(await screen.findByRole('alert')).toHaveTextContent(/la liste des campagnes/);
    expect(screen.getAllByRole('alert')).toHaveLength(1);
    expect(screen.queryByText(/Erreur : les campagnes n’ont pas pu être chargées/)).toBeNull();
    expect(screen.getByRole('button', { name: /Réessayer/ })).toBeInTheDocument();
  });
});

describe('Campagnes (lot 5) — tuiles', () => {
  it('« en cours » : personnes touchées / inscrites ; « réponses » : intéressés', async () => {
    await ouvrir();
    await screen.findByRole('row', { name: /Organisateurs Rhône-Alpes/ });
    const tuiles = within(screen.getByTestId('tuiles-campagnes'));
    expect(tuiles.getByText(/^[\d\s\u202f\u00a0]+ \/ [\d\s\u202f\u00a0]+ personnes$/)).toBeInTheDocument();
    expect(tuiles.getByText(/^\d+ intéressés? · campagnes des 30 derniers jours$/)).toBeInTheDocument();
  });

  it('« réponses » : singulier à 1 intéressé, et la précision « 30 derniers jours » est conservée', async () => {
    const campagne = {
      id: 'c1', nom: 'Une seule', statut: 'en_cours', envoyes: 5, touches: 5, total: 10, reponses: 2, reponses_interessees: 1, etapes: 1, boites: [], version: 1,
      envoi_ferme: true, prochain_envoi_le: null, cree_le: '2027-01-10T00:00:00Z', cible: { libelle: 'L', reference: 'r', total: 10, type: 'liste' },
    };
    await renderScreen(<CampagnesPage />, {
      path: '/envoi/campagnes',
      url: '/envoi/campagnes',
      handlers: [getJson('/envoi/campagnes', { data: [campagne], par_statut: { en_cours: 1 }, maintenant: '2027-01-12T00:00:00Z', meta: { total: 1, page: 1, par_page: 200, pages: 1 } })],
      landingRoutes: ['/envoi/campagnes/nouvelle', '/envoi/campagnes/$campagneId'],
    });
    await screen.findByTestId('tuiles-campagnes');
    expect(within(screen.getByTestId('tuiles-campagnes')).getByText('1 intéressé · campagnes des 30 derniers jours')).toBeInTheDocument();
  });

});
