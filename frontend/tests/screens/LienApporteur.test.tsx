/**
 * V2-31b — `/reseau/lien/$uuid` : du bouton « Voir dans le CRM Pro » de la console du site à la fiche de l'apporteur.
 * Arbre de routes RÉEL. Données fictives.
 */
import { beforeAll, beforeEach, describe, expect, it } from 'vitest';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { QueryClientProvider } from '@tanstack/react-query';
import { RouterProvider, createMemoryHistory, createRouter, type AnyRoute, type AnyRouter } from '@tanstack/react-router';
import { http, HttpResponse, type HttpHandler } from 'msw';
import { CodeEmailPage } from '@/features/auth/CodeEmailPage';
import { LoginPage } from '@/features/auth/LoginPage';
import { api } from '@/lib/api';
import { navigations, setLocation } from '../helpers/location';
import { createTestQueryClient, renderScreen } from '../helpers/renderScreen';
import { CONSOLE_FEATURES_OPEN, apiUrl, getJson, getStatus, postJson } from '../msw/handlers';
import { server } from '../msw/server';

const UUID = '00000000-0000-4000-8000-000000000001';
const LIEN = `/reseau/lien/${UUID}`;
const ID = '11111111-1111-1111-1111-111111111111';
const FICHE = {
  id: ID, reference_externe: `site:apporteur:${UUID}`, type: 'societe', statut: 'actif', contrat_signe_le: '2026-01-10',
  contrat_fin_le: null, emis_le: null, derniere_synchro_le: null, cree_le: '2026-12-01T10:00:05Z',
};
const TROUVE = getJson(`/crm/reseau/lien/${UUID}`, { data: { id: ID } });
const TITRE_ABSENT = 'Cet apporteur n’est pas encore dans le CRM';

let arbre: AnyRoute;
beforeAll(async () => {
  // `maplibre-gl` appelle `URL.createObjectURL` au chargement : lacune de jsdom.
  Object.defineProperty(window.URL, 'createObjectURL', { writable: true, configurable: true, value: () => 'blob:bouchon-jsdom' });
  arbre = (await import('@/app/routeTree')).routeTree as AnyRoute;
}, 30_000);

beforeEach(() => { window.sessionStorage.clear(); });

async function ouvrir(...plus: HttpHandler[]): Promise<AnyRouter> {
  server.use(...plus, getJson('/config/features', CONSOLE_FEATURES_OPEN), getJson(`/crm/reseau-apporteurs/${ID}`, { data: FICHE }));
  const queryClient = createTestQueryClient();
  const router: AnyRouter = createRouter({ routeTree: arbre, history: createMemoryHistory({ initialEntries: ['/compte', LIEN], initialIndex: 1 }), context: { queryClient } });
  await router.load();
  render(<QueryClientProvider client={queryClient}><RouterProvider router={router} /></QueryClientProvider>);
  return router;
}

describe('lien vers un apporteur', () => {
  it('ouvre la fiche, et « Précédent » ne revient pas sur le lien', async () => {
    const router = await ouvrir(TROUVE);
    expect(await screen.findByRole('heading', { level: 1, name: /^Apporteur site:apporteur:/ })).toBeVisible();
    expect(router.state.location.pathname).toBe(`/apporteurs/${ID}`);
    expect((router.history as { length: number }).length).toBe(2);
    (router.history as { back: () => void }).back();
    await waitFor(() => { expect(router.state.location.pathname).toBe('/compte'); });
  });

  it('404 : le dit simplement, sans alarme, avec un lien vers la liste', async () => {
    const router = await ouvrir(http.get(apiUrl(`/crm/reseau/lien/${UUID}`), () => HttpResponse.json({ erreur: 'introuvable' }, { status: 404 })));
    expect(await screen.findByRole('heading', { level: 1, name: TITRE_ABSENT })).toBeVisible();
    expect(screen.queryByRole('alert')).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Réessayer' })).not.toBeInTheDocument();
    expect(screen.getByText(/prochain échange avec le site/).closest('[role="status"]')).not.toBeNull();
    expect(document.querySelector('main')?.textContent).not.toContain(UUID);
    const lien = screen.getByRole('link', { name: 'Voir la liste des apporteurs' });
    lien.focus();
    await userEvent.keyboard('{Enter}');
    await waitFor(() => { expect(router.state.location.pathname).toBe('/apporteurs'); });
  });

  it.each([500, 503, 429])('panne (%i) : le dit, puis « Réessayer » au clavier ouvre la fiche', async (statut) => {
    const router = await ouvrir(getStatus(`/crm/reseau/lien/${UUID}`, statut));
    expect(await screen.findByRole('alert')).toBeVisible();
    expect(screen.queryByText(TITRE_ABSENT)).not.toBeInTheDocument();
    expect(router.state.location.pathname).toBe(LIEN);
    server.use(TROUVE);
    screen.getByRole('button', { name: 'Réessayer' }).focus();
    await userEvent.keyboard('{Enter}');
    await waitFor(() => { expect(router.state.location.pathname).toBe(`/apporteurs/${ID}`); });
  });

  it('serveur injoignable : une panne, jamais « pas encore dans le CRM »', async () => {
    await ouvrir(http.get(apiUrl(`/crm/reseau/lien/${UUID}`), () => HttpResponse.error()));
    expect(await screen.findByRole('alert')).toHaveTextContent('Serveur injoignable');
    expect(screen.queryByText(TITRE_ABSENT)).not.toBeInTheDocument();
  });
});

describe('non connecté : connexion, second facteur, puis retour au lien', () => {
  it('le lien est retenu, attend le code, puis ramène au lien', async () => {
    setLocation(`http://localhost:3000${LIEN}`);
    server.use(getStatus(`/crm/reseau/lien/${UUID}`, 401));
    await expect(api.get(`/crm/reseau/lien/${UUID}`)).rejects.toBeTruthy();
    expect(navigations()).toEqual(['/login']);

    const user = userEvent.setup();
    const vue = await renderScreen(<LoginPage />, { path: '/login', outsideLayout: true, landingRoutes: ['/', '/2fa', '/reseau/lien/$uuid'], handlers: [postJson('/auth/login', { requires_2fa: true })] });
    await user.type(screen.getByLabelText('Adresse e-mail'), 'demo@example.test');
    await user.type(screen.getByLabelText('Mot de passe'), 'demo');
    await user.click(screen.getByRole('button', { name: 'Se connecter' }));
    await waitFor(() => { expect(vue.router.state.location.pathname).toBe('/2fa'); });
    vue.unmount();

    const code = await renderScreen(<CodeEmailPage />, { path: '/2fa', outsideLayout: true, landingRoutes: ['/', '/reseau/lien/$uuid'], handlers: [postJson('/auth/code-email/verifier', { ok: true })] });
    await user.type(screen.getByLabelText('Code à 6 chiffres'), '120127');
    await user.click(screen.getByRole('button', { name: 'Vérifier le code' }));
    await waitFor(() => { expect(code.router.state.location.pathname).toBe(LIEN); });
  });
});
