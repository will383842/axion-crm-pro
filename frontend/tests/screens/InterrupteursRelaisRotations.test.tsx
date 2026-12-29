/** Relais et rotations : un bouton « Arrêter » ou « Activer », pour qui en a le droit seulement. Données fictives. */
import { describe, expect, it, vi } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

import { ProxyProvidersPage } from '@/features/llm/ProxyProvidersPage';
import { RotationsPage } from '@/features/llm/RotationsPage';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, getJson, http, HttpResponse } from '../msw/handlers';

vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }));

const moi = (permissions: string[]) => getJson('/auth/me', { user: { id: 'u' }, roles: ['admin'], permissions });
const RELAIS = { id: 3, slug: 'zz-relais', type: 'datacenter', zone: 'fr', enabled: true, weight: 1, endpoints_count: 0 };
const ROTATION = { id: 4, dimension: 'proxy', slug: 'zz-rotation', weight: 1, cooldown_seconds: 0, enabled: false };

/** Arrêter un service en marche demande une confirmation ; l'activer, non. */
const presser = async (bouton: string) => {
  await userEvent.click(await screen.findByRole('button', { name: bouton }));
  if (bouton.startsWith('Arrêter')) await userEvent.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Arrêter' }));
};

const cas = [
  { nom: 'relais', ecran: <ProxyProvidersPage />, chemin: '/llm/proxy-providers', lecture: '/proxy-providers', ecriture: '/proxy-providers/3', ligne: RELAIS, droit: 'proxies.config', bouton: 'Arrêter zz-relais', envoye: { enabled: false } },
  { nom: 'rotations', ecran: <RotationsPage />, chemin: '/llm/rotations', lecture: '/rotations', ecriture: '/rotations/4', ligne: ROTATION, droit: 'llm.config', bouton: 'Activer zz-rotation', envoye: { enabled: true } },
];

describe.each(cas)('interrupteur : $nom', (c) => {
  const ouvrir = async (permissions: string[], reponse: () => Response) => {
    const corps: unknown[] = [];
    await renderScreen(c.ecran, { path: c.chemin, handlers: [moi(permissions), getJson(c.lecture, { data: [c.ligne] }),
      http.put(apiUrl(c.ecriture), async ({ request }) => { corps.push(await request.json()); return reponse(); })] });
    await screen.findByText(c.ligne.slug);
    return corps;
  };

  it('envoie le seul interrupteur', async () => {
    const corps = await ouvrir([c.droit], () => HttpResponse.json({ data: c.ligne }));
    await presser(c.bouton);
    await waitFor(() => expect(corps).toEqual([c.envoye]));
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
  });

  it('un refus du serveur est dit', async () => {
    await ouvrir([c.droit], () => new HttpResponse(null, { status: 500 }));
    await presser(c.bouton);
    expect(await screen.findByRole('alert')).toHaveTextContent('Le changement n’a pas été enregistré.');
  });

  it('renvoie la version lue, et dit qu’elle a changé (409)', async () => {
    const entetes: (string | null)[] = [];
    await renderScreen(c.ecran, { path: c.chemin, handlers: [moi([c.droit]), getJson(c.lecture, { data: [{ ...c.ligne, version: '"v1"' }] }),
      http.put(apiUrl(c.ecriture), ({ request }) => { entetes.push(request.headers.get('if-match')); return HttpResponse.json({ error: 'version_conflict' }, { status: 409 }); })] });
    await presser(c.bouton);
    expect(await screen.findByRole('alert')).toHaveTextContent('Cette ligne a changé depuis votre lecture.');
    expect(entetes).toEqual(['"v1"']);
  });

  it('sans le droit : aucun bouton', async () => {
    await ouvrir(['companies.view'], () => HttpResponse.json({ data: c.ligne }));
    expect(screen.queryByRole('button', { name: c.bouton })).toBeNull();
  });

  it('arrêter demande une confirmation, et « Annuler » n’envoie rien', async () => {
    const ligne = { ...c.ligne, enabled: true };
    const corps: unknown[] = [];
    await renderScreen(c.ecran, { path: c.chemin, handlers: [moi([c.droit]), getJson(c.lecture, { data: [ligne] }),
      http.put(apiUrl(c.ecriture), async ({ request }) => { corps.push(await request.json()); return HttpResponse.json({ data: ligne }); })] });
    await userEvent.click(await screen.findByRole('button', { name: `Arrêter ${ligne.slug}` }));
    const fenetre = within(await screen.findByRole('dialog', { name: `Arrêter ${ligne.slug} ?` }));
    expect(corps).toEqual([]);
    await userEvent.click(fenetre.getByRole('button', { name: 'Annuler' }));
    expect(screen.queryByRole('dialog')).toBeNull();
    expect(corps).toEqual([]);
  });
});
