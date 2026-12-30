/** Lot E2b : l'écran dit combien de fiches attendent une information avant tout message. Faux serveur local. */
import { beforeEach, describe, expect, it } from 'vitest';
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse } from 'msw';
import { NouvelleCampagnePage } from '@/features/envoi/campagnes/NouvelleCampagnePage';
import { handlers } from '@/demo/handlers/envoi/creation.handlers';
import { demoDb } from '@/demo/base';
import { renderScreen } from '../../helpers/renderScreen';

const CHEMIN = '/envoi/campagnes/nouvelle';

beforeEach(() => { demoDb.reinitialiser(); });

describe('étape « Qui reçoit ? »', () => {
  it('dit le nombre de fiches qui attendent une information', async () => {
    const estimation = http.post('*/envoi/brouillons/:id/cible/estimation', () =>
      HttpResponse.json({ total: 10, exclus: 7, restant: 3, exclusions: { information_a_donner: 7 }, estimation: true }));
    await renderScreen(<NouvelleCampagnePage />, { path: CHEMIN, url: `${CHEMIN}?etiquette=salon-artisans-2026`, handlers: [estimation, ...handlers], landingRoutes: ['/envoi/campagnes'] });
    await userEvent.setup().type(await screen.findByLabelText('Nom de la campagne'), ' bis');

    await userEvent.setup().click(await screen.findByText(/^Cliente ou protégée/, {}, { timeout: 3000 }));
    expect(screen.getByText(/fiches qui attendent une information \(article 14\).*\(7\)/)).toBeVisible();
  });

  it('dit le nombre de personnes retenues par un doute d’identité, avec la raison', async () => {
    const estimation = http.post('*/envoi/brouillons/:id/cible/estimation', () =>
      HttpResponse.json({ total: 10, exclus: 2, restant: 8, exclusions: { ressemble_a_un_refus: 2 }, estimation: true }));
    await renderScreen(<NouvelleCampagnePage />, { path: CHEMIN, url: `${CHEMIN}?etiquette=salon-artisans-2026`, handlers: [estimation, ...handlers], landingRoutes: ['/envoi/campagnes'] });
    await userEvent.setup().type(await screen.findByLabelText('Nom de la campagne'), ' bis');

    await userEvent.setup().click(await screen.findByText(/^Opposition ou refus/, {}, { timeout: 3000 }));
    expect(screen.getByText(/ressemble à une personne qui a refusé, à vérifier.*\(2\)/)).toBeVisible();
  });

  it('dit le nombre d’adresses jamais vérifiées, écartées des joignables', async () => {
    const estimation = http.post('*/envoi/brouillons/:id/cible/estimation', () =>
      HttpResponse.json({ total: 10, exclus: 4, restant: 6, exclusions: { adresse_a_verifier: 4 }, estimation: true }));
    await renderScreen(<NouvelleCampagnePage />, { path: CHEMIN, url: `${CHEMIN}?etiquette=salon-artisans-2026`, handlers: [estimation, ...handlers], landingRoutes: ['/envoi/campagnes'] });
    await userEvent.setup().type(await screen.findByLabelText('Nom de la campagne'), ' bis');

    await userEvent.setup().click(await screen.findByText(/^Adresse non vérifiée/, {}, { timeout: 3000 }));
    expect(screen.getByText(/adresses jamais vérifiées.*\(4\)/)).toBeVisible();
  });
});
