/** La cloche « Opposition venue du site » mène à `/rgpd/requests?demande=N` : l'écran met la demande N en avant. Fixtures fictives. */
import { describe, expect, it } from 'vitest';
import { screen, within } from '@testing-library/react';

import { RgpdRequestsPage } from '@/features/rgpd/RgpdRequestsPage';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, http, HttpResponse } from '../msw/handlers';

const PATH = '/rgpd/requests';
const demande = (id: number) => ({ id, type: 'opposition', status: 'done', subject_email: `zz.demande${id}@example.invalid`, requested_at: '2026-12-20T08:00:00+01:00', processed_at: null, metadata: {} });
const serveur = http.get(apiUrl(PATH), ({ request }) => {
  const voulue = new URL(request.url).searchParams.get('demande');
  const data = voulue === null ? [demande(1)] : voulue === '40' ? [demande(40)] : [];
  return HttpResponse.json({ data, current_page: 1, last_page: 1, total: data.length });
});

describe('Demandes RGPD — la demande désignée par l’adresse', () => {
  it('elle est mise en avant, même hors de la page lue', async () => {
    await renderScreen(<RgpdRequestsPage />, { path: PATH, url: `${PATH}?demande=40`, handlers: [serveur] });
    const encadre = await screen.findByRole('region', { name: 'Demande signalée' });
    expect(within(encadre).getByText(/zz\.demande40@example\.invalid/)).toBeVisible();
    expect(await screen.findByText('zz.demande1@example.invalid')).toBeVisible();
  });

  it.each(['999', 'abc'])('demande introuvable ou illisible (%s) : la liste, sans erreur', async (voulue) => {
    await renderScreen(<RgpdRequestsPage />, { path: PATH, url: `${PATH}?demande=${voulue}`, handlers: [serveur] });
    expect(await screen.findByText('zz.demande1@example.invalid')).toBeVisible();
    expect(screen.queryByRole('region', { name: 'Demande signalée' })).toBeNull();
    expect(screen.queryByRole('alert')).toBeNull();
  });
});
