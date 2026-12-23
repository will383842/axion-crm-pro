/**
 * Recette CRM : un geste refusé par le serveur doit se dire. La carte d'une affaire ou la case d'une tâche
 * revenait à sa place sans un mot.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

const erreur = vi.fn<(m: string) => void>();
vi.mock('sonner', () => ({ toast: { error: (m: string) => erreur(m), success: vi.fn() } }));

import { AffairesPage } from '@/features/crm/affaires/AffairesPage';
import { MesTachesPage } from '@/features/crm/taches/MesTachesPage';
import { demoDb } from '@/demo/base';
import { handlers as affaires } from '@/demo/handlers/crm/affaires.handlers';
import { handlers as taches } from '@/demo/handlers/crm/taches.handlers';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, http, HttpResponse } from '../msw/handlers';

const refus = () => HttpResponse.json({ error: 'forbidden' }, { status: 403 });

describe('Recette CRM — gestes refusés', () => {
  beforeEach(() => {
    erreur.mockClear();
    demoDb.reinitialiser();
    vi.stubEnv('VITE_DEMO', '1');
  });
  afterEach(() => {
    vi.unstubAllEnvs();
  });

  it('déplacer une affaire : le refus est annoncé', async () => {
    await renderScreen(<AffairesPage />, { path: '/affaires', handlers: [http.patch(apiUrl('/crm/affaires/:id'), refus), ...affaires] });
    await userEvent.selectOptions(await screen.findByRole('combobox', { name: /Déplacer Boulangerie des Tilleuls/ }), 'Rendez-vous');
    await waitFor(() => expect(erreur).toHaveBeenCalledWith('L’affaire n’a pas été déplacée.'));
  });

  it('cocher une tâche : le refus est annoncé', async () => {
    await renderScreen(<MesTachesPage />, { path: '/taches', handlers: [http.patch(apiUrl('/crm/taches/:id'), refus), ...taches] });
    await userEvent.click(await screen.findByRole('checkbox', { name: /Rappeler Paul Morin/ }));
    await waitFor(() => expect(erreur).toHaveBeenCalledWith('La tâche n’a pas été modifiée.'));
  });
});
