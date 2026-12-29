/**
 * Finitions entreprises, étiquettes et listes : chaque geste dit ce qu'il a fait, ou pourquoi il est refusé.
 * Fixtures FICTIVES (dépôt public).
 */
import { afterEach, describe, expect, it, vi } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

const notes = vi.hoisted(() => ({ success: vi.fn(), error: vi.fn() }));
vi.mock('sonner', () => ({ toast: notes, Toaster: () => null }));

import { EtiquettesCard } from '@/features/companies/components/EtiquettesCard';
import { renderScreen } from '../helpers/renderScreen';
import { getJson, recordPost, type HttpHandler } from '../msw/handlers';

const moi = (permissions: string[]) => getJson('/auth/me', { user: { id: 'u-1', name: 'Test', email: 'u@example.invalid', current_workspace_id: 'ws-1' }, roles: [], permissions });
const TOUS = moi(['companies.view', 'companies.update', 'companies.delete', 'data.export']);

afterEach(() => {
  notes.success.mockReset();
  notes.error.mockReset();
});

describe('étiquettes de la fiche entreprise', () => {
  async function monter(extra: HttpHandler[]) {
    await renderScreen(<EtiquettesCard companyId={11} etiquettes={[{ id: 1, slug: 'zz-salon', name: 'ZZ salon' }]} />, { handlers: [TOUS, ...extra] });
  }

  it('retrait : le dit', async () => {
    const envoi = recordPost('/companies/tags/bulk', { modifiees: 1, ignorees: 0 });
    await monter([envoi.handler]);
    await userEvent.click(await screen.findByRole('button', { name: 'Retirer l\'étiquette ZZ salon' }));
    await waitFor(() => expect(notes.success).toHaveBeenCalledWith('Étiquette retirée.'));
  });

  it('rien changé : ne dit pas « retirée »', async () => {
    await monter([recordPost('/companies/tags/bulk', { modifiees: 0, ignorees: 1 }).handler]);
    await userEvent.click(await screen.findByRole('button', { name: 'Retirer l\'étiquette ZZ salon' }));
    await waitFor(() => expect(notes.error).toHaveBeenCalledWith('Rien n’a changé. Rechargez la fiche.'));
    expect(notes.success).not.toHaveBeenCalled();
  });

  it('ajout : le dit', async () => {
    const envoi = recordPost('/companies/tags/bulk', { modifiees: 1, ignorees: 0 });
    await monter([envoi.handler, getJson('/tags', { data: [{ id: 2, slug: 'zz-foire', name: 'ZZ foire', kind: 'manual', is_locked: false }] })]);
    await userEvent.type(await screen.findByRole('combobox'), 'ZZ');
    await userEvent.click(await screen.findByRole('option', { name: /ZZ foire/ }));
    await userEvent.click(screen.getByRole('button', { name: 'Ajouter' }));
    await waitFor(() => expect(notes.success).toHaveBeenCalledWith('Étiquette ajoutée.'));
  });

  it('refus : le motif du serveur', async () => {
    await monter([recordPost('/companies/tags/bulk', { message: 'Cette étiquette est verrouillée.' }, 422).handler]);
    await userEvent.click(await screen.findByRole('button', { name: 'Retirer l\'étiquette ZZ salon' }));
    await waitFor(() => expect(notes.error).toHaveBeenCalledWith('Cette étiquette est verrouillée.'));
    expect(notes.success).not.toHaveBeenCalled();
  });
});
