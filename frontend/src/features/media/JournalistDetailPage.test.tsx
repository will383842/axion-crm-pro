/** Un numéro opposé par un confrère : la fiche n'est pas opposée, mais son téléphone ne se propose pas à l'appel. Données inventées. */
import { describe, expect, it } from 'vitest';
import { screen } from '@testing-library/react';
import { http, HttpResponse } from 'msw';
import { server } from '../../../tests/msw/server';
import { renderScreen } from '../../../tests/helpers/renderScreen';
import { apiUrl } from '../../../tests/msw/handlers';
import { JournalistDetailPage } from './JournalistDetailPage';

const fiche = (etat?: string) => ({
  id: 7, first_name: 'Bob', last_name: 'Fictif', role: null, beat: null, email: 'bob@redaction.example.test', phone: '01 99 00 00 70', etat_telephone: etat, opt_out: false,
  media_id: null, media_raw: null, media: null, acces: null, linkedin_slug: null, lien_linkedin: 'inconnu', lien_linkedin_le: null, priorite: null, score: null, abonnes: null,
  media_portee_raw: null, media_support_raw: null, collecte_le: null, source: 'test', source_url: null,
});

describe('JournalistDetailPage — téléphone', () => {
  it.each([
    ['oppose', '01 99 00 00 70 · Ne pas appeler : numéro opposé'],
    ['inconnu', '01 99 00 00 70 · Ne pas appeler : oppositions illisibles'],
    [undefined, '01 99 00 00 70 · Ne pas appeler : oppositions illisibles'],
    ['ouvert', '01 99 00 00 70'],
  ])('état %s', async (etat, attendu) => {
    server.use(http.get(apiUrl('/journalists/:id'), () => HttpResponse.json({ data: fiche(etat), timeline: [] })));
    await renderScreen(<JournalistDetailPage />, { path: '/journalists/$journalistId', url: '/journalists/7' });
    expect(await screen.findByText(attendu)).toBeTruthy();
    expect(screen.getByText('bob@redaction.example.test')).toBeTruthy();
    expect(screen.queryByText(/Opposition RGPD/)).toBeNull();
  });
});

describe('JournalistDetailPage — personne qui a refusé', () => {
  const profil = 'https://www.linkedin.com/in/bob-fictif';
  const ouvrir = async (opt_out: boolean) => {
    const data = { ...fiche('ouvert'), opt_out, linkedin_slug: 'bob-fictif', source_url: profil };
    server.use(http.get(apiUrl('/journalists/:id'), () => HttpResponse.json({ data, timeline: [] })));
    const rendu = await renderScreen(<JournalistDetailPage />, { path: '/journalists/$journalistId', url: '/journalists/7' });
    await screen.findByText('bob@redaction.example.test');
    return rendu.container;
  };
  const joignables = (racine: HTMLElement) => racine.querySelectorAll('a[href*="linkedin.com"], a[href^="mailto:"], a[href^="tel:"]');

  it('aucun lien pour la joindre, et la raison est dite', async () => {
    const racine = await ouvrir(true);
    expect(joignables(racine)).toHaveLength(0);
    expect(screen.getByText('/in/bob-fictif')).toBeTruthy();
    expect(screen.getByText(profil)).toBeTruthy();
    expect(screen.getByText(/a refusé d’être contactée/)).toBeTruthy();
  });

  it('sans refus, les liens sont là', async () => {
    const racine = await ouvrir(false);
    expect(screen.getByRole('link', { name: '/in/bob-fictif' }).getAttribute('href')).toBe(profil);
    expect(joignables(racine)).toHaveLength(2);
    expect(screen.queryByText(/a refusé d’être contactée/)).toBeNull();
  });
});
