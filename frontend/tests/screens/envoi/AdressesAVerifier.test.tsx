/** Audit jour J : les adresses jamais vérifiées, écartées à la préparation, sont comptées à l'écran avec ce qu'il faut faire. */
import { beforeEach, describe, expect, it } from 'vitest';
import { screen } from '@testing-library/react';
import { http, HttpResponse } from 'msw';
import { CampagneSuiviPage } from '@/features/envoi/campagnes/CampagneSuiviPage';
import { handlers, ficheDemo } from '@/demo/handlers/envoi/campagnes.handlers';
import { demoDb } from '@/demo/base';
import { renderScreen } from '../../helpers/renderScreen';

beforeEach(() => { demoDb.reinitialiser(); });

describe('écran de la campagne — adresses à vérifier', () => {
  it('dit le nombre et quoi faire', async () => {
    const id = demoDb.campagnes.tous()[0]!.id;
    const fiche = { ...ficheDemo(demoDb.campagnes.trouver(id)!), preparation: { etat: 'terminee', motif: null, inscrits: 9, membres: 12, adresse_a_verifier: 3 } };
    await renderScreen(<CampagneSuiviPage />, {
      path: '/envoi/campagnes/$campagneId',
      url: `/envoi/campagnes/${id}`,
      handlers: [http.get(`*/envoi/campagnes/${id}`, () => HttpResponse.json(fiche)), ...handlers],
      landingRoutes: ['/envoi/campagnes', '/envoi/campagnes/nouvelle'],
    });
    const bandeau = await screen.findByTestId('bandeau-a-verifier');
    expect(bandeau).toHaveTextContent('Adresses à vérifier : 3 personnes, écartées de la préparation.');
    expect(bandeau).not.toHaveTextContent(/crm:|commande/); // aucune commande technique à l'écran
    expect(bandeau).toHaveTextContent('dupliquez la campagne');
  });
});
