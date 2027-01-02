/** « Médias & Presse », vue Podcasts : filtres et tris envoyés au serveur, dates et note affichées. Données inventées. */
import { describe, expect, it } from 'vitest';
import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse } from 'msw';
import { server } from '../msw/server';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl } from '../msw/handlers';
import { MediaListPage } from '@/features/media/MediaListPage';
import { audioOuVideo, FichePodcast, VIDEO_OPTIONS } from '@/features/media/Podcasts';
import table from '../fixtures/audio-ou-video.json';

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
    expect(screen.queryByText('Sur la fiche')).toBeNull();
  });

  it('une adresse publiée est signalée dans la liste, sans y être écrite', async () => {
    serveur([], []);
    server.use(http.get(apiUrl('/media'), () => HttpResponse.json({ data: [{ ...ligne, podcast: { ...releve, adresse_sur_la_fiche: true } }], meta: { total: 1, last_page: 1 } })));
    await renderScreen(<MediaListPage />);
    await userEvent.click(await screen.findByRole('button', { name: 'Vue Podcasts' }));

    expect(await screen.findByText('Sur la fiche')).toBeTruthy();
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

const complet = {
  ...releve,
  format: 'les_deux', video: 'probable', nouveau: 'oui', activite: 'Intelligence artificielle',
  region: 'Bretagne', region_certitude: 'probable',
  contact_publie: {
    podcasteur: 'Zelie ZZPUBLIE', email: 'zz.publie.fictif@gmail.com', linkedin_a_verifier: 'https://www.linkedin.com/in/zz-peut-etre',
  },
};

describe('Vue Podcasts, format final', () => {
  it('les listes prêtes posent leurs filtres ; « Nouveaux » trie par premier épisode le plus récent', async () => {
    const listes: URLSearchParams[] = [];
    serveur(listes, []);
    await renderScreen(<MediaListPage />);
    await userEvent.click(await screen.findByRole('button', { name: 'Vue Podcasts' }));
    const lus = () => {
      const p = listes.at(-1);
      return [p?.get('filter[nouveau]'), p?.get('filter[video]'), p?.get('filter[activite]'), p?.get('sort')];
    };

    await userEvent.click(await screen.findByRole('button', { name: 'Nouveaux podcasteurs vidéo' }));
    await waitFor(() => expect(lus()).toEqual(['oui', 'true', null, '-anciennete']));
    await userEvent.click(screen.getByRole('button', { name: 'Podcasteurs vidéo' }));
    await waitFor(() => expect(lus()).toEqual([null, 'true', null, null]));
    await userEvent.click(screen.getByRole('button', { name: 'Nouveaux' }));
    await waitFor(() => expect(lus()).toEqual(['oui', null, null, '-anciennete']));
    await userEvent.click(screen.getByRole('button', { name: 'Technologie et numérique' }));
    await waitFor(() => expect(lus()).toEqual([null, null, 'Technologie et numérique', null]));
  });

  it('les filtres radio, région et domaine partent au serveur', async () => {
    const listes: URLSearchParams[] = [];
    serveur(listes, []);
    await renderScreen(<MediaListPage />);
    await userEvent.click(await screen.findByRole('button', { name: 'Vue Podcasts' }));

    await userEvent.selectOptions(await screen.findByLabelText('Radio'), 'non');
    await userEvent.selectOptions(screen.getByLabelText('Région'), '53');
    await userEvent.selectOptions(screen.getByLabelText('Domaine d’activité'), 'Marketing, vente et finance');

    await waitFor(() => {
      const p = listes.at(-1);
      expect([p?.get('filter[radio]'), p?.get('filter[region]'), p?.get('filter[region_code]'), p?.get('filter[activite]')])
        .toEqual(['non', '53', null, 'Marketing, vente et finance']);
    });
  });

  it('le tableau écrit en toutes lettres « vidéo probable », « région probable » et la date du relevé', async () => {
    server.use(
      http.get(apiUrl('/media'), () => HttpResponse.json({ data: [{ ...ligne, podcast: complet }], meta: { total: 1, last_page: 1 } })),
      http.get(apiUrl('/media/stats'), () => HttpResponse.json({ total: 1, avec_site_fiable: 0, avec_email: 0, top_type: null })),
    );
    await renderScreen(<MediaListPage />);
    await userEvent.click(await screen.findByRole('button', { name: 'Vue Podcasts' }));

    await screen.findByRole('link', { name: 'ZZ Ondes' });
    expect(document.querySelector('[data-label="Audio ou vidéo"]')?.textContent).toBe('Audio et vidéo');
    expect(screen.getByText('Bretagne (région probable)')).toBeTruthy();
    expect(screen.getByText('Nouveau au 01/12/2026')).toBeTruthy();
  });

  it('la fiche montre le contact publié, son profil « à vérifier » et la date', async () => {
    await renderScreen(<FichePodcast releve={complet} />);
    expect(screen.getByRole('heading', { name: 'Contact publié du podcast' })).toBeTruthy();
    expect(screen.getByText('zz.publie.fictif@gmail.com')).toBeTruthy();
    expect(screen.getByText('Profil possible, à vérifier')).toBeTruthy();
    expect(screen.getByRole('link', { name: 'www.linkedin.com/in/zz-peut-etre' })).toBeTruthy();
  });
});

const liens = (l: Partial<Record<'chaine_youtube' | 'linkedin' | 'linkedin_a_verifier', string>>) => ({ chaine_youtube: null, linkedin: null, linkedin_a_verifier: null, ...l });

async function vue(lignes: object[], listes: URLSearchParams[] = [], meta: object = {}) {
  serveur(listes, []);
  server.use(http.get(apiUrl('/media'), ({ request }) => {
    listes.push(new URL(request.url).searchParams);
    return HttpResponse.json({ data: lignes, meta: { total: lignes.length, last_page: 1, ...meta } });
  }));
  await renderScreen(<MediaListPage />);
  await userEvent.click(await screen.findByRole('button', { name: 'Vue Podcasts' }));
}

describe('Vue Podcasts, « Audio ou vidéo » et liens', () => {
  it('la pastille suit la table que le serveur suit aussi, pour toutes les combinaisons', () => {
    expect(table).toHaveLength(20);
    for (const cas of table) {
      expect([cas.format, cas.video, audioOuVideo(cas.format, cas.video)]).toEqual([cas.format, cas.video, cas.pastille]);
      expect(VIDEO_OPTIONS.map((o) => o.value)).toContain(cas.filtre);
    }
    expect(audioOuVideo(undefined, undefined)).toBe('À vérifier');
  });

  it('la pastille porte une icône et un mot, juste après le nom ; plus de colonnes « Format » ni « Vidéo »', async () => {
    await vue([{ ...ligne, podcast: { ...releve, format: 'audio', video: 'non_trouvee' } }]);
    await screen.findByRole('link', { name: 'ZZ Ondes' });

    const titres = screen.getAllByRole('columnheader').map((th) => th.textContent);
    expect(titres.slice(0, 3)).toEqual(['Podcast', 'Audio ou vidéo', 'Liens']);
    expect(titres).not.toContain('Format');
    expect(titres).not.toContain('Vidéo');
    const pastille = document.querySelector('[data-label="Audio ou vidéo"]');
    expect(pastille?.textContent).toBe('Audio');
    expect(pastille?.querySelector('svg')?.getAttribute('aria-hidden')).toBe('true');
  });

  it('les liens s’ouvrent dans un nouvel onglet, avec un nom complet ; « à vérifier » est écrit', async () => {
    await vue([
      { ...ligne, liens_publies: liens({ chaine_youtube: 'https://www.youtube.com/@zz', linkedin: 'https://www.linkedin.com/in/zz' }) },
      { ...ligne, id: 8, name: 'ZZ Doute', liens_publies: liens({ linkedin_a_verifier: 'https://www.linkedin.com/in/zz-doute' }) },
      { ...ligne, id: 9, name: 'ZZ Vide', liens_publies: liens({}) },
    ]);

    const youtube = await screen.findByRole('link', { name: 'Chaîne YouTube de ZZ Ondes' });
    const linkedin = screen.getByRole('link', { name: 'Profil LinkedIn de ZZ Ondes' });
    expect([youtube.textContent, linkedin.textContent]).toEqual(['YouTube', 'LinkedIn']);
    for (const lien of [youtube, linkedin]) expect([lien.getAttribute('target'), lien.getAttribute('rel')]).toEqual(['_blank', 'noreferrer']);
    const doute = screen.getByRole('link', { name: 'LinkedIn à vérifier : profil possible de ZZ Doute' });
    expect(doute.textContent).toBe('LinkedIn à vérifier');
    expect(screen.getByText('Aucun')).toBeTruthy();
  });

  it('les filtres « Audio ou vidéo », chaîne YouTube et LinkedIn partent au serveur, et la liste prête « Podcasts audio »', async () => {
    const listes: URLSearchParams[] = [];
    await vue([ligne], listes);
    const lus = () => ['video', 'youtube', 'linkedin'].map((c) => listes.at(-1)?.get(`filter[${c}]`));

    await userEvent.selectOptions(await screen.findByLabelText('Audio ou vidéo'), 'a_verifier');
    await userEvent.click(screen.getByRole('checkbox', { name: 'Avec une chaîne YouTube' }));
    await userEvent.click(screen.getByRole('checkbox', { name: 'Avec un LinkedIn' }));
    await waitFor(() => expect(lus()).toEqual(['a_verifier', 'true', 'true']));

    await userEvent.click(screen.getByRole('button', { name: 'Podcasts audio' }));
    await waitFor(() => expect(lus()).toEqual(['audio', null, null]));
    expect(screen.queryByRole('option', { name: 'Sans vidéo connue' })).toBeNull();
  });

  it('compte sans droit : « Masqué pour votre compte », et pas de case de liens', async () => {
    await vue([{ ...ligne, liens_publies: liens({}) }], [], { liens_masques: true });

    expect(await screen.findByText('Masqué pour votre compte')).toBeTruthy();
    expect(screen.queryByText('Aucun')).toBeNull();
    expect(screen.queryByRole('checkbox', { name: 'Avec une chaîne YouTube' })).toBeNull();
    expect(screen.queryByRole('checkbox', { name: 'Avec un LinkedIn' })).toBeNull();
  });
});
