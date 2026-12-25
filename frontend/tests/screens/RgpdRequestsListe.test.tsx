/**
 * RECETTE V1-V2 — `/rgpd/requests` : le serveur rend 25 demandes par page et sait filtrer par type.
 * L'écran n'en montrait qu'une page, filtrait lui-même ces 25 lignes, taisait une lecture ratée (« Aucune
 * demande ») et citait le type en anglais. Fixtures FICTIVES.
 */
import { describe, expect, it, vi } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

import { RgpdRequestsPage } from '@/features/rgpd/RgpdRequestsPage';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, getJson, http, HttpResponse, ME_FIXTURE } from '../msw/handlers';

const erreurs = vi.hoisted(() => vi.fn());
vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: erreurs } }));

const PATH = '/rgpd/requests';
const demande = (id: number, type: string) => ({
  id, type, status: 'pending', subject_email: `zz.demande${id}@example.invalid`, requested_at: '2026-12-20T08:00:00+01:00', processed_at: null, metadata: {},
});

/** 60 demandes, 25 par page ; une seule opposition, en page 3. Rend les adresses demandées. */
function serveur() {
  const vues: URLSearchParams[] = [];
  const toutes = Array.from({ length: 60 }, (_, i) => demande(i + 1, i === 59 ? 'opposition' : 'erasure'));
  const handler = http.get(apiUrl(PATH), ({ request }) => {
    const p = new URL(request.url).searchParams;
    vues.push(p);
    const type = p.get('type');
    const page = Number(p.get('page') ?? '1');
    const liste = type === null ? toutes : toutes.filter((d) => d.type === type);
    return HttpResponse.json({ data: liste.slice((page - 1) * 25, page * 25), current_page: page, last_page: Math.max(1, Math.ceil(liste.length / 25)), total: liste.length });
  });
  return { handler, vues };
}
const droits = getJson('/auth/me', { ...ME_FIXTURE, roles: [], permissions: ['rgpd.view', 'rgpd.handle'] });

describe('Demandes RGPD — toutes les demandes sont atteignables', () => {
  it('la 26e demande se lit en page 2', async () => {
    const user = userEvent.setup();
    const { handler } = serveur();
    await renderScreen(<RgpdRequestsPage />, { path: PATH, handlers: [handler] });

    expect(await screen.findByText('zz.demande1@example.invalid')).toBeVisible();
    await user.click(screen.getByRole('button', { name: 'Page suivante' }));
    expect(await screen.findByText('zz.demande26@example.invalid')).toBeVisible();
    expect(screen.queryByText('zz.demande1@example.invalid')).toBeNull();
  });

  it('le filtre par type est fait par le serveur, et repart de la page 1', async () => {
    const user = userEvent.setup();
    const { handler, vues } = serveur();
    await renderScreen(<RgpdRequestsPage />, { path: PATH, handlers: [handler] });

    await user.click(await screen.findByRole('button', { name: 'Page suivante' }));
    await screen.findByText('zz.demande26@example.invalid');
    await user.click(screen.getByRole('tab', { name: /Opposition/ }));

    // Cette demande est en page 3 de la liste entière : filtrée à l'écran, elle restait invisible.
    expect(await screen.findByText('zz.demande60@example.invalid')).toBeVisible();
    expect(vues.at(-1)?.get('type')).toBe('opposition');
    expect(vues.at(-1)?.get('page')).toBe('1');
  });

  it('un type sans demande le dit, sans prétendre que le registre est vide', async () => {
    const user = userEvent.setup();
    const { handler } = serveur();
    await renderScreen(<RgpdRequestsPage />, { path: PATH, handlers: [handler] });

    await screen.findByText('zz.demande1@example.invalid');
    await user.click(screen.getByRole('tab', { name: /Portabilité/ }));
    expect(await screen.findByText('Aucune demande de ce type')).toBeVisible();
  });
});

describe('Demandes RGPD — la pagination reste', () => {
  const page1 = { data: [demande(1, 'erasure')], current_page: 1, last_page: 3, total: 60 };

  it('page 2 en panne : on peut revenir à la page 1', async () => {
    const user = userEvent.setup();
    await renderScreen(<RgpdRequestsPage />, {
      path: PATH,
      handlers: [http.get(apiUrl(PATH), ({ request }) => (new URL(request.url).searchParams.get('page') === '2' ? HttpResponse.json({ data: [], meta: { total: 0 }, degraded: true }) : HttpResponse.json(page1)))],
    });
    await user.click(await screen.findByRole('button', { name: 'Page suivante' }));
    expect(await screen.findByRole('alert')).toHaveTextContent(/n’a pas pu lire/);
    await user.click(screen.getByRole('button', { name: 'Page précédente' }));
    expect(await screen.findByText('zz.demande1@example.invalid')).toBeVisible();
  });

  it('pendant le chargement de la page 2 : le bouton garde sa place au clavier', async () => {
    const user = userEvent.setup();
    let repondre = () => {};
    const attente = new Promise<void>((r) => { repondre = r; });
    await renderScreen(<RgpdRequestsPage />, {
      path: PATH,
      handlers: [http.get(apiUrl(PATH), async ({ request }) => {
        if (new URL(request.url).searchParams.get('page') !== '2') return HttpResponse.json(page1);
        await attente;
        return HttpResponse.json({ ...page1, data: [demande(26, 'erasure')], current_page: 2 });
      })],
    });
    const suivant = await screen.findByRole('button', { name: 'Page suivante' });
    await user.click(suivant);
    await waitFor(() => expect(screen.queryByText('zz.demande1@example.invalid')).toBeNull());
    expect(suivant).toHaveFocus();
    repondre();
    expect(await screen.findByText('zz.demande26@example.invalid')).toBeVisible();
    expect(suivant).toHaveFocus();
  });
});

describe('Demandes RGPD — une lecture ratée se dit', () => {
  it('réponse « dégradée » : une alerte et « Réessayer », jamais « Aucune demande »', async () => {
    const user = userEvent.setup();
    let panne = true;
    await renderScreen(<RgpdRequestsPage />, {
      path: PATH,
      handlers: [http.get(apiUrl(PATH), () => HttpResponse.json(panne ? { data: [], meta: { total: 0 }, degraded: true } : { data: [demande(7, 'access')], current_page: 1, last_page: 1, total: 1 }))],
    });

    const alerte = await screen.findByRole('alert');
    expect(alerte).toHaveTextContent(/n’a pas pu lire les demandes/);
    expect(screen.queryByText(/Aucune demande/)).toBeNull();
    panne = false;
    await user.click(within(alerte).getByRole('button', { name: 'Réessayer' }));
    expect(await screen.findByText('zz.demande7@example.invalid')).toBeVisible();
  });
});

describe('Demandes RGPD — traiter', () => {
  it('la fenêtre dit le type en français', async () => {
    const user = userEvent.setup();
    await renderScreen(<RgpdRequestsPage />, { path: PATH, handlers: [droits, getJson(PATH, { data: [demande(5, 'erasure')] })] });

    const bouton = await screen.findByRole('button', { name: 'Traiter' });
    await waitFor(() => expect(bouton).toBeEnabled());
    await user.click(bouton);
    const fenetre = await screen.findByRole('dialog');
    expect(fenetre).toHaveTextContent('Suppression · zz.demande5@example.invalid');
    expect(fenetre).not.toHaveTextContent(/erasure/i);
  });

  it('un refus expliqué par le serveur (dernier propriétaire) est dit tel quel, la demande reste ouverte', async () => {
    const user = userEvent.setup();
    const PHRASE = 'Cet espace n’aurait plus aucun propriétaire. Nommez d’abord un autre propriétaire.';
    await renderScreen(<RgpdRequestsPage />, {
      path: PATH,
      handlers: [droits, getJson(PATH, { data: [demande(5, 'erasure')] }), http.post(apiUrl(`${PATH}/5/process`), () => HttpResponse.json({ message: PHRASE }, { status: 422 }))],
    });
    const bouton = await screen.findByRole('button', { name: 'Traiter' });
    await waitFor(() => expect(bouton).toBeEnabled());
    await user.click(bouton);
    const fenetre = await screen.findByRole('dialog');
    await user.click(within(fenetre).getByRole('button', { name: /traitée|Traiter/ }));
    await waitFor(() => expect(erreurs).toHaveBeenCalledWith(PHRASE));
    expect(screen.getByRole('dialog')).toBeVisible();
  });
});
