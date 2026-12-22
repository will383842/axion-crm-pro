/** CRM2 lot 7 : maquette « e-envois-presse » — filtres de gestes en pastilles (données fictives, aucun envoi réel). */
import { describe, expect, it } from 'vitest';
import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse } from 'msw';
import { EnvoisPressePage } from '@/features/media/EnvoisPressePage';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl } from '../msw/handlers';

const CORPS = { data: [], meta: { total: 0, per_page: 50, current_page: 1, last_page: 1 } };

describe('Envois et retombées — filtres de la maquette', () => {
  it('pastilles Tout / Communiqué / Relance / Réponse / Retombée / LinkedIn, « Tout » actif, et le filtre part au serveur', async () => {
    const vus: string[] = [];
    const h = http.get(apiUrl('/presse/envois'), ({ request }) => {
      vus.push(new URL(request.url).searchParams.get('kind') ?? '');
      return HttpResponse.json(CORPS);
    });
    await renderScreen(<EnvoisPressePage />, { path: '/presse/envois', handlers: [h] });
    const groupe = await screen.findByRole('radiogroup', { name: 'Geste' });
    const noms = Array.from(groupe.querySelectorAll('[role="radio"]')).map((r) => r.textContent);
    expect(noms).toEqual(['Tout', 'Communiqué', 'Relance', 'Réponse', 'Retombée', 'LinkedIn']);
    expect(screen.getByRole('radio', { name: 'Tout' })).toBeChecked();
    await userEvent.setup().click(screen.getByRole('radio', { name: 'Retombée' }));
    await waitFor(() => expect(vus).toContain('press_coverage'));
    expect(screen.getByRole('radio', { name: 'Retombée' })).toBeChecked();
  });
});
