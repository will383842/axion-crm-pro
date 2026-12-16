/**
 * V1-31 — (1) le filtre Pays est alimenté par `GET /companies/pays` (plus de liste
 * codée : un pays de plus en base = une option de plus, sans toucher au code) ;
 * (2) les vues enregistrées par l'utilisateur : renommer, mettre par défaut, supprimer.
 */
import { describe, it, expect, vi } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse, type HttpHandler } from 'msw';

import { CompaniesListPage } from '@/features/companies/CompaniesListPage';
import { optionsPays } from '@/features/companies/pays';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, getJson, recordGet } from '../msw/handlers';

const notes = vi.hoisted(() => ({ erreur: vi.fn(), succes: vi.fn() }));
vi.mock('sonner', () => ({ toast: { success: notes.succes, error: notes.erreur } }));

const PAGE_VIDE = { data: [], meta: { current_page: 1, last_page: 1, per_page: 100, total: 0 } };
const GEO = { regions: [], departments: [] };
// Base fictive : FR, RO et BE. Rien dans le code ne connaît « BE ».
const PAYS = { data: [{ code: 'FR', count: 3 }, { code: 'RO', count: 2 }, { code: 'BE', count: 1 }] };

describe('optionsPays', () => {
  it('« Tous pays » d’abord, puis les pays présents avec leur nombre, noms par Intl.DisplayNames', () => {
    const options = optionsPays(PAYS.data);
    expect(options[0]).toEqual({ value: '', label: 'Tous pays' });
    expect(options.map((o) => o.value)).toEqual(['', 'FR', 'RO', 'BE']);
    expect(options[3]?.label).toMatch(/^Belgique \(1\)$/);
  });

  it('le pays déjà choisi reste proposé même s’il n’est plus présent', () => {
    expect(optionsPays([], 'BE').map((o) => o.value)).toEqual(['', 'BE']);
  });
});

describe('écran Entreprises — filtre Pays', () => {
  it('propose BE (présent en base) et filtre sur le code choisi', async () => {
    const compagnies = recordGet('/companies', PAGE_VIDE);
    await renderScreen(<CompaniesListPage />, {
      path: '/companies',
      url: '/companies',
      handlers: [compagnies.handler, getJson('/referentiels/geo', GEO), getJson('/companies/pays', PAYS)],
    });

    await userEvent.click(await screen.findByRole('button', { name: /Plus de filtres/ }));
    const menu = await screen.findByLabelText('Pays d’immatriculation');
    await waitFor(() => expect(within(menu).getAllByRole('option')).toHaveLength(4));
    expect(within(menu).getByRole('option', { name: /Belgique/ })).toBeInTheDocument();

    await userEvent.selectOptions(menu, 'BE');
    await waitFor(() => {
      expect(decodeURIComponent(compagnies.urls.at(-1) ?? '')).toContain('filter[country_code]=BE');
    });
  });

  it('?pays=RO (cible de l’ancienne adresse Roumanie) filtre dès l’arrivée', async () => {
    const compagnies = recordGet('/companies', PAGE_VIDE);
    await renderScreen(<CompaniesListPage />, {
      path: '/companies',
      url: '/companies?pays=RO',
      handlers: [compagnies.handler, getJson('/referentiels/geo', GEO), getJson('/companies/pays', PAYS)],
    });
    await waitFor(() => expect(compagnies.urls.length).toBeGreaterThanOrEqual(1));
    expect(decodeURIComponent(compagnies.urls[0] ?? '')).toContain('filter[country_code]=RO');
  });
});

describe('écran Entreprises — mes vues enregistrées', () => {
  const VUES = {
    data: [
      { id: 1, entity: 'companies', name: 'Belges', filters: { country_code: 'BE' }, is_default: false },
      { id: 2, entity: 'companies', name: 'Roumains', filters: { country_code: 'RO' }, is_default: false },
    ],
  };

  async function monter(extra: HttpHandler[] = []) {
    const compagnies = recordGet('/companies', PAGE_VIDE);
    await renderScreen(<CompaniesListPage />, {
      path: '/companies',
      url: '/companies',
      handlers: [
        compagnies.handler,
        getJson('/referentiels/geo', GEO),
        getJson('/companies/pays', PAYS),
        getJson('/auth/me', { roles: ['owner'] }),
        getJson('/saved-views', VUES),
        ...extra,
      ],
    });
    await userEvent.click(await screen.findByRole('button', { name: 'Gérer mes vues' }));
  }

  it('base vide : aucune vue, aucun bouton de gestion', async () => {
    const compagnies = recordGet('/companies', PAGE_VIDE);
    await renderScreen(<CompaniesListPage />, {
      path: '/companies',
      url: '/companies',
      handlers: [compagnies.handler, getJson('/referentiels/geo', GEO), getJson('/auth/me', { roles: ['owner'] }), getJson('/saved-views', { data: [] })],
    });
    await screen.findByRole('button', { name: 'Enregistrer cette vue' });
    expect(screen.queryByRole('button', { name: 'Gérer mes vues' })).toBeNull();
    expect(screen.queryByLabelText('Vues enregistrées')).toBeNull();
  });

  it('renommer envoie le nouveau nom', async () => {
    const corps: unknown[] = [];
    await monter([
      http.put(apiUrl('/saved-views/1'), async ({ request }) => {
        corps.push(await request.json());
        return HttpResponse.json({ data: { ...VUES.data[0], name: 'Belgique' } });
      }),
    ]);
    await userEvent.click(screen.getByRole('button', { name: 'Renommer la vue Belges' }));
    const champ = screen.getByLabelText('Nouveau nom de la vue Belges');
    await userEvent.clear(champ);
    await userEvent.type(champ, 'Belgique{Enter}');
    await waitFor(() => expect(corps).toEqual([{ name: 'Belgique' }]));
  });

  it('un nom déjà pris (409) est dit à l’utilisateur, sans casser l’écran', async () => {
    await monter([
      http.put(apiUrl('/saved-views/1'), () =>
        HttpResponse.json({ message: 'Une vue « Roumains » existe déjà pour « companies ».' }, { status: 409 }),
      ),
    ]);
    await userEvent.click(screen.getByRole('button', { name: 'Renommer la vue Belges' }));
    const champ = screen.getByLabelText('Nouveau nom de la vue Belges');
    await userEvent.clear(champ);
    await userEvent.type(champ, 'Roumains{Enter}');
    await waitFor(() => expect(notes.erreur).toHaveBeenCalledWith(expect.stringMatching(/existe déjà/)));
    expect(screen.getByRole('list', { name: 'Mes vues' })).toBeInTheDocument();
  });

  it('mettre par défaut envoie is_default', async () => {
    const corps: unknown[] = [];
    await monter([
      http.put(apiUrl('/saved-views/2'), async ({ request }) => {
        corps.push(await request.json());
        return HttpResponse.json({ data: { ...VUES.data[1], is_default: true } });
      }),
    ]);
    await userEvent.click(screen.getByRole('button', { name: 'Mettre la vue Roumains par défaut' }));
    await waitFor(() => expect(corps).toEqual([{ is_default: true }]));
  });

  it('supprimer appelle DELETE sur la vue, et seulement elle', async () => {
    const appels: string[] = [];
    await monter([
      http.delete(apiUrl('/saved-views/1'), ({ request }) => {
        appels.push(new URL(request.url).pathname);
        return HttpResponse.json({ deleted: 1 });
      }),
    ]);
    await userEvent.click(screen.getByRole('button', { name: 'Supprimer la vue Belges' }));
    await waitFor(() => expect(appels).toEqual(['/api/v1/saved-views/1']));
  });

  it.each([
    ['viewer', { enregistrer: false, renommer: false, supprimer: false }],
    ['operator', { enregistrer: true, renommer: true, supprimer: false }],
    ['admin', { enregistrer: true, renommer: true, supprimer: true }],
  ])('rôle %s : chaque bouton n’apparaît que pour qui a le droit', async (role, attendu) => {
    const compagnies = recordGet('/companies', PAGE_VIDE);
    await renderScreen(<CompaniesListPage />, {
      path: '/companies',
      url: '/companies',
      handlers: [compagnies.handler, getJson('/referentiels/geo', GEO), getJson('/companies/pays', PAYS), getJson('/auth/me', { roles: [role] }), getJson('/saved-views', VUES)],
    });
    await userEvent.click(await screen.findByRole('button', { name: 'Gérer mes vues' }));
    const present = (nom: string) => screen.queryByRole('button', { name: nom }) !== null;
    await waitFor(() => expect(present('Enregistrer cette vue')).toBe(attendu.enregistrer));
    expect(present('Renommer la vue Belges')).toBe(attendu.renommer);
    expect(present('Supprimer la vue Belges')).toBe(attendu.supprimer);
  });
});
