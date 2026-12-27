/** Petites finitions d'écran : un seul message au double clic, journal en français, carte, `/login`, « Réessayer ». Données inventées. */
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useQuery } from '@tanstack/react-query';
import { isRedirect } from '@tanstack/react-router';
import { Toaster } from 'sonner';

import { routeTree } from '@/app/routeTree';
import { ATraiterPage } from '@/features/a-traiter/ATraiterPage';
import { SegmentContactsCarte } from '@/features/audiences/SegmentContactsCarte';
import { FranceCoverageMap } from '@/features/coverage/FranceCoverageMap';
import { AuditLogsPage } from '@/features/rgpd/AuditLogsPage';
import { api } from '@/lib/api';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, getJson, getStatus, http, HttpResponse } from '../msw/handlers';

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
  type Route = { options?: { path?: string; beforeLoad?: () => unknown }; children?: unknown };
  const toutes = (n: unknown): Route[] => {
    const r = n as Route;
    const e = r?.children;
    const sous = Array.isArray(e) ? e : e && typeof e === 'object' ? Object.values(e) : [];
    return [...(r?.options ? [r] : []), ...sous.flatMap(toutes)];
  };
  const ouvrir = async (): Promise<string | null> => {
    try {
      await toutes(routeTree).find((r) => r.options?.path === '/login')?.options?.beforeLoad?.();
      return null;
    } catch (e) {
      if (isRedirect(e)) return (e as unknown as { options: { to: string } }).options.to;
      throw e;
    }
  };
  const moi = getJson('/auth/me', { user: { id: 'u1' }, roles: ['owner'] });

  it('session complète : renvoi à l’accueil', async () => {
    const { server } = await import('../msw/server');
    server.use(moi, getJson('/config/features', { console_v2: true }));
    expect(await ouvrir()).toBe('/');
  });

  it.each([
    ['pas de session', [getStatus('/auth/me', 401)]],
    ['double authentification en attente', [moi, getStatus('/config/features', 403)]],
    ['serveur en panne', [getStatus('/auth/me', 500)]],
  ])('%s : le formulaire reste', async (_cas, handlers) => {
    const { server } = await import('../msw/server');
    server.use(...handlers);
    expect(await ouvrir()).toBeNull();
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
