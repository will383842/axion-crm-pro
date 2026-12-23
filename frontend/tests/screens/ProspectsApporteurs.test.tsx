/** V2-08 — écran « Prospects apporteurs d'affaires ». Fixtures FICTIVES (dépôt public). */
import { describe, it, expect } from 'vitest';
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

import { ProspectsApporteursPage } from '@/features/prospects-apporteurs/ProspectsApporteursPage';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, getJson, http, HttpResponse } from '../msw/handlers';

const SITE = '11111111-1111-4111-8111-111111111111';
const REPONSE = {
  data: [{ id: '22222222-2222-4222-8222-222222222222', site_id: SITE, url: 'https://exemple.test/agent/a', nom: 'Agent Test', telephone: '+33102030405', code_postal: '38000', departement: '38', region: null }],
  sites: [{ id: SITE, domaine: 'site.exemple.test', total: 1 }],
  page: 1, limite: 50, total: 1,
};

describe('prospects apporteurs d’affaires', () => {
  it('liste les prospects avec leur site, et propose le filtre par site', async () => {
    await renderScreen(<ProspectsApporteursPage />, { path: '/prospects-apporteurs', handlers: [getJson('/prospects-apporteurs', REPONSE)] });
    expect(await screen.findByText('Agent Test')).toBeInTheDocument();
    expect(screen.getByText('38000 · 38')).toBeInTheDocument();
    expect(screen.getByRole('option', { name: 'site.exemple.test (1)' })).toBeInTheDocument();
    await userEvent.selectOptions(screen.getByLabelText('Site de collecte'), SITE);
  });

  it('une panne n’est pas présentée comme une liste vide', async () => {
    await renderScreen(<ProspectsApporteursPage />, {
      path: '/prospects-apporteurs',
      handlers: [http.get(apiUrl('/prospects-apporteurs'), () => HttpResponse.json({ message: 'panne' }, { status: 500 }))],
    });
    expect(await screen.findByText(/les prospects apporteurs d’affaires/)).toBeInTheDocument();
    expect(screen.queryByText('Aucun prospect pour l’instant')).not.toBeInTheDocument();
  });
});
