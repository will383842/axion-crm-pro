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
import { TagsManagerPage } from '@/features/tags/TagsManagerPage';
import { CompaniesListPage } from '@/features/companies/CompaniesListPage';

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

const FICHES = { data: [1, 2].map((id) => ({ id, siren: '900000400', denomination: `ZZ ${id}` })), meta: { total: 2, last_page: 1 } };

async function monterListe(droits: HttpHandler = TOUS, extra: HttpHandler[] = [], consoleFeatures: 'open' | 'closed' = 'open') {
  await renderScreen(<CompaniesListPage />, {
    path: '/companies',
    landingRoutes: ['/companies/$companyId', '/coverage'],
    consoleFeatures,
    handlers: [
      ...extra, droits, getJson('/companies', FICHES), getJson('/companies/stats', {}), getJson('/companies/pays', { data: [] }),
      getJson('/referentiels/geo', { regions: [], departments: [] }), getJson('/saved-views', { data: [] }),
    ],
  });
}

describe('liste des entreprises', () => {
  it('le bouton qui ouvre la carte le dit', async () => {
    await monterListe();
    expect(await screen.findByRole('link', { name: 'Choisir sur la carte' })).toHaveAttribute('href', '/coverage');
    expect(screen.queryByRole('link', { name: 'Récupérer des entreprises' })).toBeNull();
  });
});

describe('étiquettes : boutons Renommer et Supprimer', () => {
  const tag = { id: 3, slug: 'vip', name: 'ZZ VIP', color: 'slate', category: 'custom', kind: 'manual', description: null, companies_count: 2 };

  it.each(['Renommer', 'Supprimer'])('« %s » : 24 px au moins, 44 au téléphone', async (geste) => {
    await renderScreen(<TagsManagerPage />, { path: '/tags', handlers: [TOUS, getJson('/tags', { data: [tag], meta: {} })] });
    const bouton = await screen.findByRole('button', { name: `${geste} l’étiquette ZZ VIP` });
    for (const classe of ['min-h-6', 'min-w-6', 'max-sm:min-h-11', 'max-sm:min-w-11']) expect(bouton.className.split(' ')).toContain(classe);
  });
});
