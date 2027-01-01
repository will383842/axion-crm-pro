/** « Médias & Presse », vue Podcasts : filtres et tris envoyés au serveur, dates et note affichées. Données inventées. */
import { describe, expect, it } from 'vitest';
import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse } from 'msw';
import { server } from '../msw/server';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl } from '../msw/handlers';
import { MediaListPage } from '@/features/media/MediaListPage';
import { FichePodcast } from '@/features/media/Podcasts';

const releve = {
  premier_episode: '2021-03-01', dernier_episode: '2026-11-15', nombre_episodes: 42, note: 71,
  note_detail: { anciennete: 80, regularite: 60 }, flux_rss: 'https://zz.example.invalid/flux.xml',
  source_url: 'https://zz.example.invalid/contact', releve_le: '2026-12-01',
};
const ligne = { id: 7, name: 'ZZ Ondes', media_type: 'podcast', email: null, phone: null, website: null, podcast: releve };

function serveur(listes: URLSearchParams[], autres: URLSearchParams[]) {
  server.use(
    http.get(apiUrl('/media'), ({ request }) => {
      listes.push(new URL(request.url).searchParams);
      return HttpResponse.json({ data: [ligne], meta: { total: 1, last_page: 1 } });
    }),
    http.get(apiUrl('/media/stats'), ({ request }) => {
      autres.push(new URL(request.url).searchParams);
      return HttpResponse.json({ total: 1, avec_site_fiable: 0, avec_email: 0, top_type: null });
    }),
  );
}

describe('Vue Podcasts', () => {
  it('le bouton ouvre la vue : type demandé, note, dates et nombre à l’écran', async () => {
    const listes: URLSearchParams[] = [];
    serveur(listes, []);
    await renderScreen(<MediaListPage />);
    await userEvent.click(await screen.findByRole('button', { name: 'Vue Podcasts' }));

    await waitFor(() => expect(listes.at(-1)?.get('filter[media_type]')).toBe('podcast'));
    expect(await screen.findByText('71 / 100')).toBeTruthy();
    expect(screen.getByText('01/03/2021')).toBeTruthy();
    expect(screen.getByText('15/11/2026')).toBeTruthy();
    expect(screen.getByText('42')).toBeTruthy();
  });

  it('les filtres et le tri partent au serveur ; le tri ne part pas aux indicateurs ; quitter la vue les oublie', async () => {
    const listes: URLSearchParams[] = [];
    const autres: URLSearchParams[] = [];
    serveur(listes, autres);
    await renderScreen(<MediaListPage />);
    await userEvent.click(await screen.findByRole('button', { name: 'Vue Podcasts' }));

    await userEvent.type(await screen.findByLabelText('Thème'), 'éco');
    await userEvent.selectOptions(screen.getByLabelText('Note minimale'), '50');
    await userEvent.selectOptions(screen.getByLabelText('Activité'), 'true');
    await userEvent.selectOptions(screen.getByLabelText('Coordonnée'), 'true');
    await userEvent.selectOptions(screen.getByLabelText('Trier par'), '-note');

    await waitFor(() => {
      const p = listes.at(-1);
      expect([p?.get('filter[theme]'), p?.get('filter[note_min]'), p?.get('filter[actif]'), p?.get('filter[coordonnee]'), p?.get('sort')])
        .toEqual(['éco', '50', 'true', 'true', '-note']);
    });
    await waitFor(() => expect(autres.at(-1)?.get('filter[note_min]')).toBe('50'));
    expect(autres.at(-1)?.get('sort')).toBeNull();

    await userEvent.click(screen.getByRole('button', { name: 'Tous les médias' }));
    await waitFor(() => expect(listes.at(-1)?.get('filter[media_type]')).toBeNull());
    expect([listes.at(-1)?.get('filter[note_min]'), listes.at(-1)?.get('sort')]).toEqual([null, null]);
    expect(screen.queryByLabelText('Note minimale')).toBeNull();
  });

  it('la fiche dit les dates, la note, son détail et la provenance', async () => {
    await renderScreen(<FichePodcast releve={releve} />);
    expect(screen.getByText('71 / 100')).toBeTruthy();
    expect(screen.getByText('Ancienneté : 80')).toBeTruthy();
    expect(screen.getByText('01/12/2026')).toBeTruthy();
    expect(screen.getByRole('link', { name: 'zz.example.invalid/contact' })).toBeTruthy();
  });
});
