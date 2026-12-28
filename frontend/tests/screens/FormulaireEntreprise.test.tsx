/** A3 — créer et corriger une entreprise à la main. Aucun bouton d'effacement. */
import { describe, expect, it } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

import { CompanyDetailPage } from '@/features/companies/CompanyDetailPage';
import { CompaniesListPage } from '@/features/companies/CompaniesListPage';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, getJson, http, HttpResponse, recordPost } from '../msw/handlers';

const FICHE = { id: 42, version: 'v1', siren: '812345678', denomination: 'ACME', website: null, phone: '04 76 00 00 00', linkedin_url: null, priority: 'haute', contacts: [] };
const liste = getJson('/companies', { data: [], meta: { total: 0, last_page: 1 } });
const fiche = { path: '/companies/$companyId', url: '/companies/42', landingRoutes: ['/companies'] };

describe('A3 — entreprise à la main', () => {
  it('création : SIREN et nom envoyés, puis la fiche s’ouvre', async () => {
    const post = recordPost('/companies', { id: 7 }, 201);
    const vue = await renderScreen(<CompaniesListPage />, { path: '/companies', handlers: [liste, post.handler], landingRoutes: ['/companies/$companyId'] });
    await userEvent.click(await screen.findByRole('button', { name: 'Nouvelle entreprise' }));
    const boite = screen.getByRole('dialog');
    const creer = within(boite).getByRole('button', { name: 'Créer' });
    expect(creer).toBeDisabled();
    await userEvent.type(within(boite).getByLabelText('SIREN'), '812 345 678');
    await userEvent.type(within(boite).getByLabelText('Nom'), 'ACME');
    await userEvent.click(creer);
    await waitFor(() => expect(vue.router.state.location.pathname).toBe('/companies/7'));
    expect(post.bodies).toEqual([{ siren: '812345678', denomination: 'ACME' }]);
  });

  it('création refusée : la raison du serveur est montrée', async () => {
    const refus = http.post(apiUrl('/companies'), () => HttpResponse.json({ message: 'Une entreprise avec ce SIREN existe déjà.' }, { status: 422 }));
    await renderScreen(<CompaniesListPage />, { path: '/companies', handlers: [liste, refus] });
    await userEvent.click(await screen.findByRole('button', { name: 'Nouvelle entreprise' }));
    await userEvent.type(screen.getByLabelText('SIREN'), '812345678');
    await userEvent.click(screen.getByRole('button', { name: 'Créer' }));
    expect(await within(screen.getByRole('dialog')).findByRole('alert')).toHaveTextContent('existe déjà');
  });

  it('modification : seuls les champs changés partent, avec la version lue ; aucun effacement', async () => {
    const envois: Array<{ version: string | null; corps: unknown }> = [];
    const put = http.put(apiUrl('/companies/42'), async ({ request }) => {
      envois.push({ version: request.headers.get('If-Match'), corps: await request.json() });
      return HttpResponse.json(FICHE);
    });
    await renderScreen(<CompanyDetailPage />, { ...fiche, handlers: [getJson('/companies/42', FICHE), put] });
    await userEvent.click(await screen.findByRole('button', { name: 'Modifier' }));
    expect(screen.queryByRole('button', { name: /supprimer|effacer/i })).toBeNull();
    const boite = screen.getByRole('dialog');
    await userEvent.type(within(boite).getByLabelText('Site web'), 'https://acme.example.test');
    await userEvent.click(within(boite).getByRole('button', { name: 'Enregistrer' }));
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    expect(envois).toEqual([{ version: 'v1', corps: { website: 'https://acme.example.test' } }]);
  });

  it('modification : fiche changée ailleurs, rien n’est écrasé et la saisie reste', async () => {
    const put = http.put(apiUrl('/companies/42'), () => HttpResponse.json({ message: 'x' }, { status: 409 }));
    await renderScreen(<CompanyDetailPage />, { ...fiche, handlers: [getJson('/companies/42', FICHE), put] });
    await userEvent.click(await screen.findByRole('button', { name: 'Modifier' }));
    const boite = screen.getByRole('dialog');
    await userEvent.type(within(boite).getByLabelText('Nom'), ' SAS');
    await userEvent.click(within(boite).getByRole('button', { name: 'Enregistrer' }));
    expect(await screen.findByRole('button', { name: 'Recharger la fiche' })).toBeVisible();
    expect(within(boite).getByLabelText('Nom')).toHaveValue('ACME SAS');
  });
});
