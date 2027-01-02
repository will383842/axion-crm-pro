/** La page Podcasts : cases, filtres, liens sans ouvrir la fiche, aperçu et « J'ai pris contact ». Données inventées. */
import { describe, expect, it, vi } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse } from 'msw';
import { server } from '../msw/server';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, getJson } from '../msw/handlers';
import { PodcastsPage } from '@/features/media/podcasts/PodcastsPage';
import { MediaDetailPage } from '@/features/media/MediaDetailPage';
import { AutoBreadcrumbs } from '@/components/layout/AutoBreadcrumbs';
import { retenirListe } from '@/hooks/useEtatListe';

const ligne = {
  id: 7, name: 'ZZ Ondes', media_type: 'podcast', city: 'Ville Témoin', animateur: 'Camille Exemple', contact_pris: null, principal: null,
  canaux: {
    youtube: { etat: 'ouvert', valeur: 'https://www.youtube.com/@zz' },
    linkedin: { etat: 'ouvert', valeur: 'https://www.linkedin.com/in/zz', a_verifier: true },
    email: { etat: 'a_demander' },
    telephone: { etat: 'ouvert', valeur: '0100000000' },
  },
  podcast: {
    premier_episode: '2026-03-01', dernier_episode: '2026-11-15', nombre_episodes: 42, note: 71, releve_le: '2026-12-01',
    format: 'video', video: 'oui', nouveau: 'oui', activite: 'Intelligence artificielle', region: 'Bretagne', region_certitude: 'probable',
  },
};
const muette = {
  ...ligne, id: 8, name: 'ZZ Refus', animateur: null,
  canaux: { youtube: { etat: 'oppose' }, linkedin: { etat: 'oppose' }, email: { etat: 'oppose' } },
};
const NOMBRES = { nouveaux_video: 5, video: 7, sans_video: 5, nouveaux: 7, tous: 12 };

interface Lues { listes: URLSearchParams[]; stats: URLSearchParams[]; exports: URLSearchParams[] }
function serveur(lignes: object[] = [ligne], meta: object = {}, droits?: string[]): Lues {
  const lues: Lues = { listes: [], stats: [], exports: [] };
  server.use(
    http.get(apiUrl('/media'), ({ request }) => {
      lues.listes.push(new URL(request.url).searchParams);
      return HttpResponse.json({ data: lignes, meta: { total: lignes.length, last_page: 1, ...meta } });
    }),
    http.get(apiUrl('/media/stats'), ({ request }) => {
      const p = new URL(request.url).searchParams;
      lues.stats.push(p);
      return HttpResponse.json({ total: 12, avec_site_fiable: 3, avec_email: 2, computed_at: '2027-01-02T08:00:00Z', ...(p.get('vue') === 'fiches' ? { podcasts: NOMBRES } : {}) });
    }),
    http.get(apiUrl('/media/export'), ({ request }) => {
      lues.exports.push(new URL(request.url).searchParams);
      return new HttpResponse('Nom', { headers: { 'content-type': 'text/csv' } });
    }),
    http.get(apiUrl('/media/7'), () => HttpResponse.json({
      data: { id: 7, name: 'ZZ Ondes', phone: '0100000000', email: null, podcast: { ...ligne.podcast, contact_publie: { podcasteur: 'Camille Exemple', email: 'camille@zz.example.test' } } },
      timeline: [],
    })),
    ...(droits ? [getJson('/auth/me', { permissions: droits })] : []),
  );
  return lues;
}
const monter = (url = '/podcasts') => renderScreen(<PodcastsPage />, { path: '/podcasts', url, landingRoutes: ['/medias', '/media/$mediaId'] });
const dernier = (l: URLSearchParams[]) => l.at(-1);
const lus = (l: URLSearchParams[], ...cles: string[]) => cles.map((c) => dernier(l)?.get(`filter[${c}]`) ?? null);

describe('Page Podcasts', () => {
  it('adresse nue : nouveaux en vidéo, plus récents d’abord, et chaque case a son nombre', async () => {
    const s = serveur();
    await monter();
    await screen.findByRole('button', { name: 'ZZ Ondes' });

    expect(lus(s.listes, 'media_type', 'nouveau', 'video')).toEqual(['podcast', 'oui', 'true']);
    expect([dernier(s.listes)?.get('vue'), dernier(s.listes)?.get('sort')]).toEqual(['fiches', '-anciennete']);
    const cases = within(screen.getByRole('group', { name: 'Choisir un ensemble' })).getAllByRole('button');
    await waitFor(() => { expect(cases.map((c) => c.getAttribute('aria-pressed'))).toEqual(['true', 'false', 'false', 'false', 'false']); });
    // La case choisie dit le total de la liste ; les autres, les nombres de toute la base.
    await waitFor(() => { expect(cases[4]?.textContent).toContain('12'); });
    expect(cases[0]?.textContent).toContain('1');
    expect(cases[1]?.textContent).toContain('7');
    expect(screen.getByRole('heading', { level: 1 }).textContent).toContain('Podcasts');
    expect(screen.getByText('À contacter à la main seulement : jamais ajouté à une campagne.')).toBeTruthy();
  });

  it('les cases posent leurs filtres ; « Tous » n’en garde aucun', async () => {
    const s = serveur();
    await monter();
    await screen.findByRole('button', { name: 'ZZ Ondes' });
    const groupe = screen.getByRole('group', { name: 'Choisir un ensemble' });

    await userEvent.click(within(groupe).getByRole('button', { name: /Sans vidéo connue/ }));
    await waitFor(() => { expect(lus(s.listes, 'nouveau', 'video')).toEqual([null, 'false']); });
    await userEvent.click(within(groupe).getAllByRole('button')[4] as HTMLElement);
    await waitFor(() => { expect(lus(s.listes, 'nouveau', 'video')).toEqual([null, null]); });
  });

  it('audio ou vidéo, chaîne et LinkedIn se voient sans ouvrir la fiche ; un refus se voit aussi', async () => {
    serveur([ligne, muette]);
    await monter();

    const youtube = await screen.findByRole('link', { name: 'YouTube de ZZ Ondes' });
    expect(youtube.getAttribute('href')).toBe('https://www.youtube.com/@zz');
    expect(screen.getByRole('link', { name: 'LinkedIn de ZZ Ondes' }).textContent).toContain('à vérifier');
    expect(screen.getByRole('button', { name: 'E-mail de ZZ Ondes' })).toBeTruthy();
    expect(screen.getAllByText('Vidéo').length).toBeGreaterThan(0);
    expect(screen.getByText('Par Camille Exemple')).toBeTruthy();
    expect(screen.getByText('ne pas écrire')).toBeTruthy();
    expect(screen.queryByRole('link', { name: 'YouTube de ZZ Refus' })).toBeNull();
  });

  it('l’aperçu donne l’adresse publiée, « Écrire » sans rien envoyer, et note le contact', async () => {
    serveur();
    let note: unknown;
    server.use(http.post(apiUrl('/crm/contacts-pris'), async ({ request }) => {
      note = await request.json();
      return HttpResponse.json({ data: { id: 3, le: new Date().toISOString(), par: null, par_moi: true }, deja_note: false }, { status: 201 });
    }));
    await monter();
    await userEvent.click(await screen.findByRole('button', { name: 'ZZ Ondes' }));

    const ecrire = await screen.findByRole('link', { name: /Écrire/ });
    expect(ecrire.getAttribute('href')).toBe('mailto:camille@zz.example.test');
    expect(ecrire.textContent).toContain('rien n’est envoyé');
    expect(screen.getByText('camille@zz.example.test')).toBeTruthy();
    expect(screen.getByRole('link', { name: 'Appeler ZZ Ondes' }).getAttribute('href')).toBe('tel:0100000000');
    await userEvent.click(screen.getByRole('button', { name: 'J’ai pris contact aujourd’hui' }));
    await waitFor(() => { expect(note).toEqual({ sujet: 'media', id: 7 }); });
    expect(await screen.findByRole('button', { name: 'Annuler' })).toBeTruthy();
    expect(screen.getByRole('link', { name: 'Voir la fiche complète' }).getAttribute('href')).toBe('/media/7');
  });

  it('un podcast qui a refusé : ni « Écrire » ni « J’ai pris contact »', async () => {
    serveur([muette]);
    server.use(http.get(apiUrl('/media/8'), () => HttpResponse.json({ data: { id: 8, name: 'ZZ Refus', phone: null, email: null, podcast: ligne.podcast }, timeline: [] })));
    await monter();
    await userEvent.click(await screen.findByRole('button', { name: 'ZZ Refus' }));

    expect(await screen.findByText(/a demandé à ne pas être contacté/)).toBeTruthy();
    expect(screen.queryByRole('link', { name: /Écrire/ })).toBeNull();
    expect(screen.queryByRole('button', { name: 'J’ai pris contact aujourd’hui' })).toBeNull();
  });

  it('tous les filtres partent au serveur ; ni « Paraît tous les… » ni « E-mail sûr »', async () => {
    const s = serveur();
    await monter('/podcasts?tout=1');
    await screen.findByRole('button', { name: 'ZZ Ondes' });
    await userEvent.click(screen.getByRole('button', { name: /Plus de filtres/ }));
    await userEvent.click(screen.getByRole('button', { name: 'Montrer les autres filtres' }));

    const choisir = (nom: string, valeur: string) => userEvent.selectOptions(screen.getByLabelText(nom), valeur);
    await choisir('Sujet', 'Technologie et numérique');
    await choisir('Région', '53');
    await choisir('Nouveau (moins d’un an)', 'non');
    await choisir('En vidéo', 'audio');
    await choisir('Émissions de radio', 'non');
    await userEvent.type(screen.getByLabelText('Mot dans la description'), 'forge');
    await choisir('Publie encore ?', 'true');
    await choisir('Note du podcast, sur 100', '50');
    await choisir('On peut le joindre ?', 'false');
    await choisir('E-mail noté sur la fiche', 'false');
    await choisir('Site contrôlé par le CRM', 'true');
    await userEvent.type(screen.getByLabelText('Département'), '2a');
    await userEvent.click(screen.getByRole('button', { name: 'YouTube' }));
    await userEvent.click(screen.getByRole('button', { name: 'LinkedIn' }));

    await waitFor(() => {
      expect(lus(s.listes, 'activite', 'region', 'nouveau', 'video', 'radio', 'theme', 'actif', 'note_min', 'coordonnee', 'has_email', 'site_fiable', 'department_code', 'youtube', 'linkedin'))
        .toEqual(['Technologie et numérique', '53', 'non', 'audio', 'non', 'forge', 'true', '50', 'false', 'false', 'true', '2A', 'true', 'true']);
    });
    expect(screen.queryByLabelText(/Paraît tous les|Périodicité/)).toBeNull();
    expect(screen.queryByLabelText(/E-mail sûr|Fiabilité/)).toBeNull();
  });

  it('« E-mail » lit l’adresse publiée ; le tri ; le nom cherché n’est jamais dans l’adresse', async () => {
    const s = serveur();
    const { router } = await monter('/podcasts?tout=1');
    await screen.findByRole('button', { name: 'ZZ Ondes' });

    await userEvent.click(screen.getByRole('button', { name: 'E-mail' }));
    await userEvent.selectOptions(screen.getByLabelText('Trier par'), '-note');
    await userEvent.type(screen.getByLabelText('Recherche'), 'camille');
    await waitFor(() => { expect(lus(s.listes, 'coordonnee', 'nom')).toEqual(['email', 'camille']); });
    expect(dernier(s.listes)?.get('sort')).toBe('-note');
    await new Promise((r) => { setTimeout(r, 400); });
    expect(JSON.stringify(router.state.location.search)).not.toContain('camille');
  });

  it('un ancien lien garde ses filtres et son nom cherché', async () => {
    const s = serveur();
    await monter('/podcasts?video=a_verifier&actif=%22false%22&region_code=%2253%22&search=atelier');
    await screen.findByRole('button', { name: 'ZZ Ondes' });

    expect(lus(s.listes, 'nouveau', 'video', 'actif', 'region', 'nom')).toEqual([null, 'a_verifier', 'false', '53', 'atelier']);
  });

  it('le tableau garde chaque colonne de l’ancien, plus l’animateur et le sujet', async () => {
    serveur();
    await monter();
    await screen.findByRole('button', { name: 'ZZ Ondes' });
    await userEvent.click(screen.getByRole('tab', { name: 'Tableau' }));

    const titres = screen.getAllByRole('columnheader').map((t) => t.textContent);
    expect(titres).toEqual(['Nom', 'Animateur', 'Audio ou vidéo', 'Liens', 'Note', 'Nouveau', 'Dernier épisode', 'Premier épisode', 'Épisodes', 'Sujet', 'Région', 'Ville', 'Adresse e-mail', 'Téléphone']);
    expect(screen.getByText('71 / 100')).toBeTruthy();
    expect(screen.getByText('Bretagne (région probable)')).toBeTruthy();
    expect(screen.getByText('Nouveau au 01/12/2026')).toBeTruthy();
    expect(screen.getByText('15/11/2026')).toBeTruthy();
    expect(screen.getByText('Sur la fiche')).toBeTruthy();
    expect(screen.getByText('0100000000')).toBeTruthy();
    expect(screen.getByRole('link', { name: 'YouTube de ZZ Ondes' })).toBeTruthy();
  });

  it('exporte la liste filtrée, et dit ce que le fichier ne contient pas', async () => {
    const s = serveur();
    vi.stubGlobal('URL', Object.assign(URL, { createObjectURL: () => 'blob:x', revokeObjectURL: () => {} }));
    await monter();
    await screen.findByRole('button', { name: 'ZZ Ondes' });
    await userEvent.click(screen.getByRole('button', { name: 'Exporter' }));

    await waitFor(() => { expect(s.exports.length).toBe(1); });
    expect(lus(s.exports, 'media_type', 'nouveau', 'video')).toEqual(['podcast', 'oui', 'true']);
    expect(screen.getByText(/Les adresses publiées des podcasts n’y sont pas/)).toBeTruthy();
  });

  it('compte limité : pas de filtre sur les coordonnées, pas d’export, « masqué »', async () => {
    serveur([{ ...ligne, animateur: null, canaux: { youtube: { etat: 'masque' }, linkedin: { etat: 'masque' }, email: { etat: 'masque' } } }], {}, ['companies.view']);
    await monter();
    await screen.findByRole('button', { name: 'ZZ Ondes' });

    await waitFor(() => { expect(screen.queryByRole('button', { name: 'YouTube' })).toBeNull(); });
    expect(screen.queryByRole('button', { name: 'E-mail' })).toBeNull();
    expect(screen.queryByLabelText('On peut le joindre ?')).toBeNull();
    expect(screen.getByText('E-mail masqué')).toBeTruthy();
    expect(screen.queryByRole('button', { name: 'Exporter' })?.hasAttribute('disabled') ?? true).toBe(true);
  });

  it('un filtre refusé par le serveur est dit ; une panne n’est pas une liste vide', async () => {
    serveur([], { total: null });
    server.use(http.get(apiUrl('/media'), () => HttpResponse.json({ data: [], meta: { total: null, last_page: 1 }, indice: 'filtre_refuse', message: 'Votre compte ne voit pas les coordonnées : retirez ce filtre.' })));
    await monter('/podcasts?youtube=true');
    expect(await screen.findByText('Votre compte ne voit pas les coordonnées : retirez ce filtre.')).toBeTruthy();
  });

  it('panne : on le dit et on peut réessayer', async () => {
    serveur();
    server.use(http.get(apiUrl('/media'), () => HttpResponse.json({}, { status: 500 })));
    await monter();
    expect(await screen.findByRole('button', { name: /Réessayer/ })).toBeTruthy();
    expect(screen.queryByText('Aucun podcast pour l’instant')).toBeNull();
  });
});

describe('Page Podcasts, dans le CRM', () => {
  it('depuis la fiche d’un podcast, « Podcasts » ramène à sa liste et à ses filtres', async () => {
    server.use(http.get(apiUrl('/media/7'), () => HttpResponse.json({ data: { id: 7, name: 'ZZ Ondes', media_type: 'podcast', journalists: [], children: [], parent: null }, timeline: [] })));
    retenirListe('/podcasts', { video: 'true' });
    await renderScreen(<MediaDetailPage />, { path: '/media/$mediaId', url: '/media/7', landingRoutes: ['/podcasts', '/medias'] });
    expect((await screen.findByRole('link', { name: 'Podcasts' })).getAttribute('href')).toBe('/podcasts?video=%22true%22');
  });

  it('le fil d’Ariane dit Accueil › Médias › Podcasts', async () => {
    await renderScreen(<AutoBreadcrumbs />, { path: '/podcasts' });
    expect((await screen.findByRole('link', { name: 'Médias' })).getAttribute('href')).toBe('/medias');
    expect(screen.getByText('Podcasts')).toBeTruthy();
  });
});
