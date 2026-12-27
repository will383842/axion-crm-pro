/** Réserves R4 et n11 (campagne, « Non classée ») et n7 bis (absence prévue) à l'écran. Données fictives. */
import { beforeEach, describe, expect, it } from 'vitest';
import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse } from 'msw';

import { ReponsesPage } from '@/features/envoi/reponses/ReponsesPage';
import { FiltreClasses } from '@/features/envoi/reponses/composants/FiltreClasses';
import { ReglagesEnvoiPage } from '@/features/envoi/reglages/ReglagesEnvoiPage';
import { demoDb } from '@/demo/base';
import { handlers as reponses } from '@/demo/handlers/envoi/reponses.handlers';
import { handlers as conformite } from '@/demo/handlers/envoi/conformite.handlers';
import { api } from '@/demo/outils';
import { renderScreen } from '../../helpers/renderScreen';

describe('Réponses : qui a répondu, et à quoi', () => {
  beforeEach(() => {
    demoDb.reinitialiser();
  });

  it('la fiche dit le nom, l’organisation et la campagne', async () => {
    const user = userEvent.setup();
    await renderScreen(<ReponsesPage />, { path: '/envoi/reponses', url: '/envoi/reponses', handlers: reponses });
    const liste = await screen.findByRole('list', { name: 'Réponses à traiter' });
    await user.click(await within(liste).findByRole('button', { name: /Paul Morin/ }));
    const fiche = await screen.findByRole('article', { name: /Réponse de Paul Morin/ });
    expect(within(fiche).getAllByText(/Boulangerie des Tilleuls/)[0]).toBeInTheDocument();
    expect(await within(fiche).findByText(/^Campagne : /)).toBeInTheDocument();
  });

  it('le filtre des réponses non reconnues ne porte plus le nom de la tuile « À rattacher »', () => {
    render(<FiltreClasses parClassement={{ a_rattacher: 1 }} choisie="" onChoisir={() => undefined} />);
    expect(screen.getByRole('button', { name: 'Non classée (1)' })).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /À rattacher/ })).toBeNull();
  });
});

describe('Mode absence prévu plus tard', () => {
  const apercu = (du: string) => http.get(api('/envoi/reglages/apercu'), () => HttpResponse.json({
    regles_actives: 0, canaux: ['console'], oppositions: 0, absence: { actif: true, du, au: '2999-12-31', retient: du < '2999' }, boucles_de_retour: [],
  }));

  it.each([
    ['2999-01-04', 'Prévu', /se mettront en pause le 04\/01\/2999/],
    ['2000-01-04', 'Actif', /Mode absence activé/],
  ])('début %s : « %s », et le message le dit', async (du, pastille, phrase) => {
    const user = userEvent.setup();
    await renderScreen(<ReglagesEnvoiPage />, { path: '/envoi/reglages', url: '/envoi/reglages', handlers: [apercu(du), ...conformite] });
    expect(await screen.findByText(pastille)).toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: 'Activer le mode absence' }));
    expect(await screen.findByText(phrase)).toBeInTheDocument();
  });
});

describe('Mode absence en cours dont le début est repoussé', () => {
  it('« Actif » et « Mode absence activé », au deuxième clic aussi', async () => {
    const user = userEvent.setup();
    const absence = { actif: true, du: '2999-01-04', au: '2999-12-31', retient: true };
    await renderScreen(<ReglagesEnvoiPage />, {
      path: '/envoi/reglages', url: '/envoi/reglages',
      handlers: [
        http.get(api('/envoi/reglages/apercu'), () => HttpResponse.json({ regles_actives: 0, canaux: ['console'], oppositions: 0, absence, boucles_de_retour: [] })),
        http.put(api('/envoi/reglages/absence'), () => HttpResponse.json(absence)),
        ...conformite,
      ],
    });
    expect(await screen.findByText('Actif')).toBeInTheDocument();
    for (let clic = 0; clic < 2; clic += 1) {
      await user.click(screen.getByRole('button', { name: 'Activer le mode absence' }));
      expect(await screen.findByText(/Mode absence activé/)).toBeInTheDocument();
    }
    expect(screen.queryByText(/se mettront en pause le/)).toBeNull();
    expect(screen.queryByText('Prévu')).toBeNull();
  });
});
