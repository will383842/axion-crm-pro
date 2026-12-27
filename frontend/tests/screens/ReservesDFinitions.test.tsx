/** Petites finitions d'écran : un seul message au double clic, journal en français, carte, `/login`, « Réessayer ». Données inventées. */
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { QueryClientProvider, useQuery } from '@tanstack/react-query';
import { RouterProvider, createMemoryHistory, createRouter, type AnyRoute, type AnyRouter } from '@tanstack/react-router';
import { Toaster } from 'sonner';

import { routeTree } from '@/app/routeTree';
import { ATraiterPage } from '@/features/a-traiter/ATraiterPage';
import { SegmentContactsCarte } from '@/features/audiences/SegmentContactsCarte';
import { FranceCoverageMap } from '@/features/coverage/FranceCoverageMap';
import { AuditLogsPage } from '@/features/rgpd/AuditLogsPage';
import { api } from '@/lib/api';
import { createTestQueryClient, renderScreen } from '../helpers/renderScreen';
import { apiUrl, getJson, getStatus, http, HttpResponse } from '../msw/handlers';
import { server } from '../msw/server';

const carte = vi.hoisted((): { ecouteurs: Record<string, (e: unknown) => void> } => ({ ecouteurs: {} }));
vi.mock('maplibre-gl', () => {
  function Faux(): unknown {
    return new Proxy(
      { on: (nom: string, f: (e: unknown) => void) => { if (typeof f === 'function') carte.ecouteurs[nom] = f; else carte.ecouteurs[nom] ??= () => undefined; } },
      { get: (cible, cle): unknown => (cle in cible ? (cible as Record<string | symbol, unknown>)[cle] : () => undefined) },
    );
  }
  return { default: { Map: Faux, NavigationControl: Faux, AttributionControl: Faux, setWorkerUrl: () => undefined }, Map: Faux, NavigationControl: Faux, AttributionControl: Faux, setWorkerUrl: () => undefined };
});

vi.mock('@/features/doublons/DoublonsPage', () => ({
  DoublonsPage: function Bloc() {
    const q = useQuery({ queryKey: ['bloc-temoin'], queryFn: async () => (await api.get<{ ok: string }>('/bloc-temoin')).data, retry: false });
    return <p>{q.data ? 'bloc relu' : 'bloc en panne'}</p>;
  },
}));

beforeEach(() => { carte.ecouteurs = {}; });

describe('segment de contacts : double clic', () => {
  it('« Segment créé. » ne s’affiche qu’une fois', async () => {
    await renderScreen(<><SegmentContactsCarte /><Toaster /></>, {
      path: '/audiences/nouvelle',
      handlers: [
        http.post(apiUrl('/prospects-segments/apercu'), () => HttpResponse.json({ data: { canal: 'email', compte: 3, exclus: 0, correspondants: 3, partiel: false, prepare: false, appels_plus_tard: false } })),
        http.post(apiUrl('/prospects-segments'), () => HttpResponse.json({ data: { id: 's1' } }, { status: 201 })),
      ],
    });
    await userEvent.type(screen.getByLabelText('Nom du segment'), 'Essai');
    await userEvent.click(screen.getByRole('button', { name: 'Aperçu' }));
    const creer = screen.getByRole('button', { name: 'Créer le segment de contacts' });
    await waitFor(() => expect(creer).toBeEnabled());
    act(() => { fireEvent.click(creer); fireEvent.click(creer); });
    await screen.findByText('Segment créé.');
    await act(() => new Promise((r) => setTimeout(r, 200)));
    expect(screen.getAllByText('Segment créé.')).toHaveLength(1);
  });
});

describe('journal des actions : en français', () => {
  it('la méthode et l’adresse technique sont traduites ; le détail garde l’adresse', async () => {
    await renderScreen(<AuditLogsPage />, {
      path: '/audit-logs',
      handlers: [getJson('/audit-logs', { data: [{ id: 1, event_type: 'PUT', path: 'api/v1/users/0000-abc', status_code: 200, created_at: '2026-12-20T10:00:00Z', current_hash: 'a'.repeat(64) }] })],
    });
    expect(await screen.findByText('Modification')).toBeInTheDocument();
    expect(screen.getByText('Utilisateurs')).toBeInTheDocument();
    expect(screen.queryByText(/api\/v1/)).toBeNull();
    await userEvent.click(screen.getByText('Utilisateurs'));
    expect(await screen.findByText('PUT api/v1/users/0000-abc')).toBeInTheDocument();
  });
});

describe('carte de France : fond absent', () => {
  it('un message en français, jamais l’erreur brute', async () => {
    render(<FranceCoverageMap cells={[]} />);
    await waitFor(() => expect(carte.ecouteurs['error']).toBeDefined());
    act(() => carte.ecouteurs['error']!({ error: { message: "Unexpected token '<', \"<!DOCTYPE \"... is not valid JSON" } }));
    expect(screen.getByRole('alert')).toHaveTextContent('Le fond de carte n’a pas pu être chargé.');
    expect(screen.queryByText(/Unexpected token/)).toBeNull();
  });
});

describe('/login quand on est déjà connecté', () => {
  const moi = getJson('/auth/me', { user: { id: 'u1' }, roles: ['owner'] });
  const complete = getJson('/config/features', { console_v2: true });
  const dormir = () => act(() => new Promise<void>((r) => { setTimeout(r, 200); }));

  /** Le vrai arbre de routes, ouvert sur `/login`. */
  const ouvrir = () => {
    const queryClient = createTestQueryClient();
    const router: AnyRouter = createRouter({ routeTree: routeTree as AnyRoute, history: createMemoryHistory({ initialEntries: ['/login'] }), context: { queryClient } });
    void router.load();
    render(<QueryClientProvider client={queryClient}><RouterProvider router={router} /></QueryClientProvider>);
    return router;
  };

  /** « /auth/me » ne répond qu'à l'appel de `repondre` : serveur lent. `relu` dit que la vérification est allée au bout. */
  const lent = () => {
    let repondre = () => {};
    const attente = new Promise<void>((ok) => { repondre = ok; });
    let relu = false;
    server.use(
      http.get(apiUrl('/auth/me'), async () => { await attente; return HttpResponse.json({ user: { id: 'u1' }, roles: ['owner'] }); }),
      http.get(apiUrl('/config/features'), () => { relu = true; return HttpResponse.json({ console_v2: true }); }),
    );
    return {
      repondre: async () => { act(() => { repondre(); }); await waitFor(() => { expect(relu).toBe(true); }); await dormir(); },
      /** Après un envoi, la vérification est annulée : la réponse tardive ne fait plus rien lire. */
      repondreApresEnvoi: async () => { act(() => { repondre(); }); await dormir(); expect(relu).toBe(false); },
    };
  };

  const adresse = () => screen.findByLabelText('Adresse e-mail');

  it('serveur lent : le formulaire est là tout de suite, puis l’accueil si la session est complète', async () => {
    const serveur = lent();
    const router = ouvrir();
    expect(await adresse()).toBeEnabled();
    await serveur.repondre();
    await waitFor(() => { expect(router.state.location.pathname).toBe('/'); });
  });

  it.each([
    ['une adresse tapée', async () => { await userEvent.type(await adresse(), 'zz@example.test'); }],
    ['un mot de passe tapé', async () => { await userEvent.type(await screen.findByLabelText('Mot de passe'), 'zz'); }],
    ['une case décochée', async () => { await userEvent.click(await screen.findByRole('checkbox', { name: /Se souvenir de moi/ })); }],
  ])('saisie commencée (%s) : la session reconnue ensuite ne l’efface pas', async (_cas, saisir) => {
    const serveur = lent();
    const router = ouvrir();
    await saisir();
    const avant = [...document.querySelectorAll('input')].map((i) => [i.value, i.checked]);
    await serveur.repondre();
    expect(router.state.location.pathname).toBe('/login');
    expect([...document.querySelectorAll('input')].map((i) => [i.value, i.checked])).toEqual(avant);
  });

  it('envoi en cours, sans frappe (rempli par le navigateur) : il n’est pas interrompu', async () => {
    const serveur = lent();
    let repondre = () => {};
    let envois = 0;
    server.use(http.post(apiUrl('/auth/login'), async () => { envois += 1; await new Promise<void>((ok) => { repondre = ok; }); return HttpResponse.json({ message: 'auth.failed' }, { status: 422 }); }));
    const router = ouvrir();
    fireEvent.submit((await adresse()).closest('form')!);
    await waitFor(() => { expect(envois).toBe(1); });
    await serveur.repondreApresEnvoi();
    expect(router.state.location.pathname).toBe('/login');
    act(() => { repondre(); });
    expect(await screen.findByRole('alert')).toHaveTextContent('mot de passe incorrect');
  });

  it.each([
    ['pas de session', [getStatus('/auth/me', 401), complete]],
    ['double authentification en attente (« Retour à la connexion »)', [moi, getStatus('/config/features', 403)]],
    ['serveur en panne', [getStatus('/auth/me', 500), complete]],
    ['serveur injoignable', [http.get(apiUrl('/auth/me'), () => HttpResponse.error()), complete]],
    ['droits en panne', [moi, getStatus('/config/features', 500)]],
  ])('%s : le formulaire reste et se remplit', async (_cas, handlers) => {
    server.use(...handlers);
    const router = ouvrir();
    await adresse();
    await dormir();
    expect(router.state.location.pathname).toBe('/login');
    await userEvent.type(screen.getByLabelText('Adresse e-mail'), 'zz@example.test');
    expect(screen.getByLabelText('Adresse e-mail')).toHaveValue('zz@example.test');
  });
});

describe('« À traiter » : Réessayer', () => {
  it('relit les compteurs ET le bloc de l’onglet', async () => {
    let panne = true;
    await renderScreen(<ATraiterPage />, {
      path: '/a-traiter',
      consoleFeatures: 'open',
      handlers: [
        http.get(apiUrl('/crm/a-traiter/compteurs'), () => (panne ? new HttpResponse(null, { status: 500 }) : HttpResponse.json({ doublons: 0, a_rattacher: 0 }))),
        http.get(apiUrl('/bloc-temoin'), () => (panne ? new HttpResponse(null, { status: 500 }) : HttpResponse.json({ ok: 'oui' }))),
        getJson('/auth/me', { user: { id: 'u1' }, roles: ['owner'] }),
      ],
    });
    await screen.findByRole('button', { name: 'Réessayer' });
    await waitFor(() => expect(screen.getByText('bloc en panne')).toBeInTheDocument());
    panne = false;
    await userEvent.click(screen.getByRole('button', { name: 'Réessayer' }));
    expect(await screen.findByText('bloc relu')).toBeInTheDocument();
  });
});
