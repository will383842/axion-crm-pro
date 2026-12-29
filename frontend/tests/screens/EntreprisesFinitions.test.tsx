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
import { apiUrl, getJson, http, HttpResponse, recordPost, type HttpHandler } from '../msw/handlers';
import { ListeManuelleDetailPage } from '@/features/listes/ListeManuelleDetailPage';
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

describe('liste manuelle : corbeille refusée', () => {
  const liste = { id: 7, nom: 'ZZ salon', description: null, organisations: 0, personnes: 0, contient: false, deleted_at: null };

  async function tenter(reponse: object, status: number) {
    await renderScreen(<ListeManuelleDetailPage />, {
      path: '/listes/$listeId', url: '/listes/7', landingRoutes: ['/listes', '/audiences/$audienceId'],
      handlers: [
        TOUS, getJson('/listes-manuelles/7', { data: liste }), getJson('/listes-manuelles/7/membres', { data: [], meta: { total: 0 } }),
        http.delete(apiUrl('/listes-manuelles/7'), () => HttpResponse.json(reponse, { status })),
      ],
    });
    await userEvent.click(await screen.findByRole('button', { name: 'Corbeille' }));
    await userEvent.click(screen.getByRole('button', { name: 'Mettre à la corbeille' }));
  }

  it('nomme les segments en cause, avec un lien vers chacun', async () => {
    await tenter({ message: 'Cette liste sert au ciblage de 2 segment(s) : la retirer de leurs critères d’abord.', audiences: [{ id: 4, nom: 'ZZ hôtels' }, { id: 9, nom: 'ZZ salons' }] }, 409);
    const alerte = await screen.findByRole('alert');
    expect(within(alerte).getByRole('link', { name: 'ZZ hôtels' })).toHaveAttribute('href', '/audiences/4');
    expect(within(alerte).getByRole('link', { name: 'ZZ salons' })).toHaveAttribute('href', '/audiences/9');
    expect(notes.success).not.toHaveBeenCalled();
  });

  it('autre refus : le motif du serveur, sans liste de segments', async () => {
    await tenter({ message: 'Refus ZZ.' }, 403);
    await waitFor(() => expect(notes.error).toHaveBeenCalledWith('Refus ZZ.'));
    expect(screen.queryByRole('alert')).toBeNull();
  });

  it('réussite : le dit', async () => {
    await tenter({ ok: true }, 200);
    await waitFor(() => expect(notes.success).toHaveBeenCalledWith('Liste mise à la corbeille (elle peut en sortir).'));
  });
});
