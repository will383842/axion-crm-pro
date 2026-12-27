/** V2-55 (suites) — compteurs, pagination, recherche à la main, droit companies.update. Données inventées. */
import { describe, expect, it } from 'vitest';
import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse } from 'msw';
import { server } from '../../../tests/msw/server';
import { renderScreen } from '../../../tests/helpers/renderScreen';
import { apiUrl } from '../../../tests/msw/handlers';
import { JournalistesARattacherPage } from './JournalistesARattacherPage';

const moi = (permissions: string[]) => http.get(apiUrl('/auth/me'), () => HttpResponse.json({ permissions }));
const groupe = (raw: string, pile: 'a' | 'b' | 'c', candidats: unknown[] = []) => ({
  media_raw: raw, nb_contacts: 1, pile, contacts: [], candidats,
});

describe('JournalistesARattacherPage — suites', () => {
  it('affiche les compteurs des trois piles et pagine', async () => {
    const pages: string[] = [];
    server.use(
      moi(['companies.update']),
      http.get(apiUrl('/journalists/rattachement'), ({ request }) => {
        pages.push(new URL(request.url).searchParams.get('page') ?? '');
        return HttpResponse.json({
          data: [groupe('Média Fictif', 'b', [{ id: 1, name: 'Média Fictif', city: null, similarite: 0.9 }])],
          meta: { total: 30, last_page: 2, current_page: 1, piles: { a: 4, b: 30, c: 7 } },
        });
      }),
    );
    await renderScreen(<JournalistesARattacherPage />);
    expect(await screen.findByText('Média Fictif', { selector: 'div' })).toBeTruthy();
    expect(screen.getByText('4')).toBeTruthy();
    expect(screen.getByText('7')).toBeTruthy();
    await userEvent.click(screen.getByRole('button', { name: /Suivant/ }));
    await waitFor(() => expect(pages).toContain('2'));
  });

  it('pile sans candidat : recherche à la main puis Rattacher', async () => {
    const envois: unknown[] = [];
    server.use(
      moi(['companies.update']),
      http.get(apiUrl('/journalists/rattachement'), () => HttpResponse.json({
        data: [groupe('Rédacteur en chef', 'a')], meta: { total: 1, piles: { a: 1, b: 0, c: 0 } },
      })),
      http.get(apiUrl('/media'), () => HttpResponse.json({ data: [{ id: 42, name: 'Gazette Inventée', city: null }] })),
      http.post(apiUrl('/journalists/rattachement'), async ({ request }) => {
        envois.push(await request.json());
        return HttpResponse.json({ fiches_rattachees: 1, restant: 0 });
      }),
    );
    await renderScreen(<JournalistesARattacherPage />);
    await userEvent.click(await screen.findByRole('tab', { name: /Aucun média nommé/ }));
    await userEvent.type(await screen.findByLabelText('Chercher un média'), 'Gazette');
    await userEvent.click(screen.getByRole('button', { name: 'Chercher' }));
    await userEvent.click(await screen.findByRole('button', { name: 'Rattacher' }));
    await waitFor(() => expect(envois).toEqual([{ media_raw: 'Rédacteur en chef', media_id: 42 }]));
  });

  it('sans companies.update, aucun bouton Rattacher', async () => {
    server.use(
      moi(['companies.view']),
      http.get(apiUrl('/journalists/rattachement'), () => HttpResponse.json({
        data: [groupe('Média Fictif', 'b', [{ id: 1, name: 'Média Fictif', city: null, similarite: 0.9 }])],
        meta: { total: 1, piles: { a: 0, b: 1, c: 0 } },
      })),
    );
    await renderScreen(<JournalistesARattacherPage />);
    await screen.findByText('Média Fictif', { selector: 'span' });
    await waitFor(() => expect(screen.queryByRole('button', { name: /Rattacher/ })).toBeNull());
  });

  const reponse = (classement: object, data: unknown[] = []) => http.get(apiUrl('/journalists/rattachement'), () => HttpResponse.json({
    data, meta: { total: data.length, piles: { a: 0, b: 0, c: 0 }, classement },
  }));

  it('classement en cours : dit ce qui reste à classer, jamais « rien à rattacher »', async () => {
    server.use(moi(['companies.view']), reponse({ date: null, a_jour: false, en_cours: true, a_classer: 12 }));
    await renderScreen(<JournalistesARattacherPage />);
    expect(await screen.findByText(/Classement en cours de calcul/)).toBeTruthy();
    expect(screen.getByText(/12 groupes pas encore classés/)).toBeTruthy();
    expect(screen.queryByText('Rien à rattacher dans cette pile')).toBeNull();
  });

  it('classement ancien : sa date est montrée, et il n’est pas dit à jour', async () => {
    server.use(moi(['companies.view']), reponse({ date: '2026-12-27T08:00:00Z', a_jour: false, en_cours: true, a_classer: 0 }));
    await renderScreen(<JournalistesARattacherPage />);
    expect(await screen.findByText(/Classement calculé le 27\/12\/2026 à 09:00, plus à jour : un nouveau calcul est demandé/)).toBeTruthy();
  });

  it('classement à jour : sa date seule', async () => {
    server.use(moi(['companies.view']), reponse({ date: '2026-12-27T08:00:00Z', a_jour: true, en_cours: false, a_classer: 0 }));
    await renderScreen(<JournalistesARattacherPage />);
    expect(await screen.findByText('Classement calculé le 27/12/2026 à 09:00.')).toBeTruthy();
    expect(screen.getByText('Rien à rattacher dans cette pile')).toBeTruthy();
  });
});
