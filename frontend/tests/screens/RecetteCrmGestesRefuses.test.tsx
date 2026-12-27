/**
 * Recette CRM : un geste refusé par le serveur doit se dire. La carte d'une affaire ou la case d'une tâche
 * revenait à sa place sans un mot.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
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
    await userEvent.click(screen.getByRole('button', { name: 'Déplacer Boulangerie des Tilleuls' }));
    await waitFor(() => expect(erreur).toHaveBeenCalledWith('L’affaire n’a pas été déplacée.'));
  });

  it('deux déplacements rapprochés : le refus du premier est annoncé même si le second passe', async () => {
    let refuser: () => void = () => {};
    const attente = new Promise<void>((r) => { refuser = r; });
    const recus: string[] = [];
    const patch = http.patch(apiUrl('/crm/affaires/:id'), async ({ params }) => {
      recus.push(String(params['id']));
      if (recus.length > 1) return undefined; // Le second geste suit le serveur normal.
      await attente;
      return refus();
    });
    await renderScreen(<AffairesPage />, { path: '/affaires', handlers: [patch, ...affaires] });
    const listes = await screen.findAllByRole('combobox', { name: /^Déplacer / });
    const cible = (i: number) => within(listes[i]!).getAllByRole('option').at(1)!;
    await userEvent.selectOptions(listes[0]!, cible(0));
    await userEvent.click(screen.getAllByRole('button', { name: /^Déplacer / })[0]!);
    await waitFor(() => expect(recus).toHaveLength(1));
    await userEvent.selectOptions(listes[1]!, cible(1));
    await userEvent.click(screen.getAllByRole('button', { name: /^Déplacer / })[1]!);
    await waitFor(() => expect(recus).toHaveLength(2));
    expect(recus[1]).not.toBe(recus[0]);
    refuser();
    await waitFor(() => expect(erreur).toHaveBeenCalledTimes(1));
    expect(erreur).toHaveBeenCalledWith('L’affaire n’a pas été déplacée.');
  });

  it('perdre une affaire : le refus est dit dans la fenêtre, une seule fois', async () => {
    await renderScreen(<AffairesPage />, { path: '/affaires', handlers: [http.patch(apiUrl('/crm/affaires/:id'), refus), ...affaires] });
    await userEvent.selectOptions(await screen.findByRole('combobox', { name: /Déplacer Boulangerie des Tilleuls/ }), 'Perdu');
    await userEvent.click(screen.getByRole('button', { name: 'Déplacer Boulangerie des Tilleuls' }));
    const raison = await screen.findByRole('combobox', { name: 'Raison de la perte' });
    await userEvent.selectOptions(raison, within(raison).getAllByRole('option').at(1)!);
    await userEvent.click(screen.getByRole('button', { name: 'Confirmer la perte' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('Le déplacement n’a pas pu être enregistré.');
    expect(erreur).not.toHaveBeenCalled();
  });

  it('cocher une tâche : le refus est annoncé', async () => {
    await renderScreen(<MesTachesPage />, { path: '/taches', handlers: [http.patch(apiUrl('/crm/taches/:id'), refus), ...taches] });
    await userEvent.click(await screen.findByRole('checkbox', { name: /Rappeler Paul Morin/ }));
    await waitFor(() => expect(erreur).toHaveBeenCalledWith('La tâche n’a pas été modifiée.'));
  });
});
