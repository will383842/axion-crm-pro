/** Opposition d'un journaliste depuis sa fiche : jamais perdue, et l'écran dit si elle est enregistrée. Données inventées. */
import { describe, expect, it } from 'vitest';
import { onlineManager } from '@tanstack/react-query';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

import { JournalistDetailPage } from '@/features/media/JournalistDetailPage';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, getJson, http, HttpResponse } from '../msw/handlers';

const FICHE = {
  id: 7, first_name: 'Bob', last_name: 'Fictif', role: null, beat: null, email: 'bob@redaction.example.test', phone: null, opt_out: false,
  media_id: null, media_raw: null, media: null, acces: null, linkedin_slug: null, lien_linkedin: 'inconnu', lien_linkedin_le: null, priorite: null, score: null, abonnes: null,
  media_portee_raw: null, media_support_raw: null, collecte_le: null, source: 'test', source_url: null,
};

async function monter(reponses: Array<() => Response>, opts: { optOut?: boolean; droits?: string[] } = {}) {
  const appels: number[] = [];
  let opposee = opts.optOut ?? false;
  await renderScreen(<JournalistDetailPage />, {
    path: '/journalists/$journalistId',
    url: '/journalists/7',
    handlers: [
      getJson('/auth/me', { user: { id: 'u1' }, roles: ['owner'], permissions: opts.droits ?? ['rgpd.handle'] }),
      http.get(apiUrl('/journalists/:id'), () => HttpResponse.json({ data: { ...FICHE, opt_out: opposee }, timeline: [] })),
      http.post(apiUrl('/journalists/:id/opt-out'), () => {
        const r = (reponses[appels.length] ?? reponses[reponses.length - 1])!();
        appels.push(r.status);
        if (r.ok) opposee = true;
        return r;
      }),
    ],
  });
  await screen.findByRole('heading', { name: 'Bob Fictif' });
  return appels;
}

const enregistre = () => HttpResponse.json({ ...FICHE, opt_out: true });

async function enregistrer() {
  await userEvent.click(await screen.findByRole('button', { name: 'Enregistrer son opposition' }));
  await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Oui, enregistrer l’opposition' }));
}

describe('fiche journaliste : opposition', () => {
  it('rien ne part avant la confirmation ; après, l’écran dit « enregistrée » et le bouton disparaît', async () => {
    const appels = await monter([enregistre]);
    await userEvent.click(await screen.findByRole('button', { name: 'Enregistrer son opposition' }));
    expect(appels).toHaveLength(0);
    await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Oui, enregistrer l’opposition' }));
    expect(await screen.findByText('Opposition enregistrée.')).toBeInTheDocument();
    expect(screen.getByText(/ne doit plus être sollicité/)).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Enregistrer son opposition' })).toBeNull();
    expect(appels).toEqual([200]);
  });

  it('refus du serveur : « PAS enregistrée », et on peut réessayer sans tout refaire', async () => {
    const appels = await monter([() => HttpResponse.json({ message: 'Trop de demandes.' }, { status: 429 }), enregistre]);
    await enregistrer();
    const alerte = await screen.findByRole('alert');
    expect(alerte).toHaveTextContent('n’est PAS enregistrée');
    expect(screen.queryByText('Opposition enregistrée.')).toBeNull();
    await userEvent.click(within(alerte).getByRole('button', { name: 'Réessayer' }));
    expect(await screen.findByText('Opposition enregistrée.')).toBeInTheDocument();
    expect(screen.queryByRole('alert')).toBeNull();
    expect(appels).toEqual([429, 200]);
  });

  it('panne : on ne sait pas, l’écran le dit et garde « Réessayer »', async () => {
    await monter([() => new HttpResponse(null, { status: 500 })]);
    await enregistrer();
    const alerte = await screen.findByRole('alert');
    expect(alerte).toHaveTextContent('n’est pas confirmée');
    expect(within(alerte).getByRole('button', { name: 'Réessayer' })).toBeEnabled();
  });

  it('hors réseau : la demande part quand même, et l’écran le dit au lieu d’attendre sans un mot', async () => {
    await monter([() => HttpResponse.error()]);
    await userEvent.click(await screen.findByRole('button', { name: 'Enregistrer son opposition' }));
    onlineManager.setOnline(false);
    try {
      await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Oui, enregistrer l’opposition' }));
      const alerte = await screen.findByRole('alert');
      expect(alerte).toHaveTextContent('n’est pas confirmée');
      expect(within(alerte).getByRole('button', { name: 'Réessayer' })).toBeEnabled();
    } finally {
      onlineManager.setOnline(true);
    }
  });

  it.each([
    [401, { message: 'Unauthenticated.' }],
    [403, { error: 'two_factor_required' }],
  ])('session expirée (%s) : la fiche reste à l’écran et dit « PAS enregistrée »', async (status, corps) => {
    await monter([() => HttpResponse.json(corps, { status })]);
    await enregistrer();
    const alerte = await screen.findByRole('alert');
    expect(alerte).toHaveTextContent('n’est PAS enregistrée');
    expect(alerte).toHaveTextContent('reconnectez-vous dans un autre onglet');
  });

  it('compte sans le droit : pas de geste, mais la marche à suivre', async () => {
    await monter([enregistre], { droits: ['companies.view'] });
    expect(await screen.findByText(/transmettez-le tout de suite au propriétaire/)).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Enregistrer son opposition' })).toBeNull();
  });

  it('déjà opposée : aucun bouton', async () => {
    await monter([enregistre], { optOut: true });
    await waitFor(() => expect(screen.getByText(/ne doit plus être sollicité/)).toBeInTheDocument());
    expect(screen.queryByRole('button', { name: 'Enregistrer son opposition' })).toBeNull();
  });
});
