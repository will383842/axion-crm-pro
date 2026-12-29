/** Réglages d'un site : le plafond du jour et les lectures en même temps se règlent par le propriétaire. Données fictives. */
import { describe, expect, it, vi } from 'vitest';
import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

import { SiteDetailPage } from '@/features/collecte/sites/SiteDetailPage';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, getJson, http, HttpResponse } from '../msw/handlers';

vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }));

const ID = '22222222-2222-4222-8222-222222222222';
const SITE = {
  id: ID, domaine: 'exemple.test', nom: 'ZZ', reseau: null, statut: 'brouillon', cree_le: '2027-01-10T10:00:00Z', modifie_le: '2027-01-10T10:00:00Z',
  clic_autorise: false, respect_robots: true, plafond_jour: null, plafond_passage: 2000, delai_ms: 3000, concurrence: 1, plage_horaire: '09:00-19:00', version: '"v1"',
};
const moi = (role: string) => getJson('/auth/me', { user: { id: 'u' }, roles: [role], permissions: ['companies.view', 'scraping.config'] });

async function ouvrir(role: string) {
  const corps: unknown[] = [];
  await renderScreen(<SiteDetailPage />, {
    path: '/collecte/sites/$siteId', url: `/collecte/sites/${ID}`,
    handlers: [
      moi(role),
      getJson(`/collecte/sites/${ID}`, { data: SITE }),
      http.put(apiUrl(`/collecte/sites/${ID}/reglages`), async ({ request }) => { corps.push(await request.json()); return HttpResponse.json({ data: SITE }); }),
    ],
  });
  await userEvent.click(await screen.findByRole('tab', { name: 'Réglages' }));
  return corps;
}

describe('réglages d’un site : rythme', () => {
  it('le propriétaire change le plafond du jour et le nombre de lectures en même temps', async () => {
    const corps = await ouvrir('owner');
    const plafond = await screen.findByLabelText(/^Pages au plus par jour/);
    await waitFor(() => expect(plafond).toBeEnabled());
    expect(plafond).toHaveValue(null);
    await userEvent.type(plafond, '300');
    await userEvent.selectOptions(screen.getByLabelText('Pages lues en même temps'), '2');
    await userEvent.click(screen.getByRole('button', { name: 'Enregistrer' }));
    await waitFor(() => expect(corps).toHaveLength(1));
    expect(corps[0]).toMatchObject({ plafond_jour: 300, concurrence: 2 });
  });

  it('un administrateur voit les deux réglages grisés et ne les envoie pas', async () => {
    const corps = await ouvrir('admin');
    expect(await screen.findByLabelText(/^Pages au plus par jour/)).toBeDisabled();
    expect(screen.getByLabelText('Pages lues en même temps')).toBeDisabled();
    const nom = screen.getByLabelText('Nom affiché');
    await waitFor(() => expect(nom).toBeEnabled());
    await userEvent.type(nom, ' bis');
    await userEvent.click(screen.getByRole('button', { name: 'Enregistrer' }));
    await waitFor(() => expect(corps).toHaveLength(1));
    expect(corps[0]).not.toHaveProperty('plafond_jour');
    expect(corps[0]).not.toHaveProperty('concurrence');
  });
});
