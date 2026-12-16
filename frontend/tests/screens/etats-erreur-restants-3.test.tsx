/**
 * V1-11 (lot 3) — « une panne ne s'affiche jamais comme vide », sur deux écrans :
 * - CoveragePage : la carte reçoit TOUJOURS les cellules départementales ; si
 *   cette lecture échoue (niveau Régions/Villes), elle ne doit pas se dessiner
 *   « France sans couverture » en silence.
 * - MediaListPage : les indicateurs « sur toute la sélection » ne doivent pas
 *   rester sur « calcul en cours » quand `/media/stats` a échoué.
 * Sous-chaînes SANS ACCENT (voir `etats-erreur.test.tsx`).
 */
import { describe, it, expect, vi } from 'vitest';
import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

import { CoveragePage } from '@/features/coverage/CoveragePage';
import { MediaListPage } from '@/features/media/MediaListPage';

import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, getJson, http, HttpResponse } from '../msw/handlers';

// MapLibre exige WebGL : absent de jsdom, la carte est remplacée par un bouchon.
vi.mock('@/features/coverage/FranceCoverageMap', () => ({
  FranceCoverageMap: () => <div data-testid="carte-bouchon" />,
}));

const TEXTE_PANNE = 'serveur est en panne';
const texteEcran = (): string => document.body.textContent ?? '';
const en500 = (api: string) => http.get(apiUrl(api), () => new HttpResponse(null, { status: 500 }));

const MEDIAS_VIDES = { data: [], meta: { total: 0, current_page: 1, last_page: 1, per_page: 25 } };

describe('CoveragePage — cellules départementales de la carte', () => {
  const coverage = (departement: 'ok' | 500) =>
    http.get(apiUrl('/coverage'), ({ request }) => {
      const level = new URL(request.url).searchParams.get('level');
      if (level === 'department' && departement === 500) return new HttpResponse(null, { status: 500 });
      return HttpResponse.json({ cells: [] });
    });

  it('TEMOIN — 200 au niveau Régions : aucune panne', async () => {
    await renderScreen(<CoveragePage />, { path: '/coverage', handlers: [coverage('ok')] });
    await userEvent.click(await screen.findByRole('button', { name: 'Régions' }));
    await waitFor(() => expect(texteEcran()).toContain('Régions'));
    expect(texteEcran()).not.toContain(TEXTE_PANNE);
  });

  it('500 sur les départements, vu depuis Régions — la carte nomme la panne', async () => {
    await renderScreen(<CoveragePage />, { path: '/coverage', handlers: [coverage(500)] });
    await userEvent.click(await screen.findByRole('button', { name: 'Régions' }));
    await waitFor(() => expect(texteEcran()).toContain(TEXTE_PANNE));
    expect(texteEcran()).toContain('code HTTP 500');
    expect(screen.getAllByRole('button', { name: 'Réessayer' }).length).toBeGreaterThanOrEqual(1);
  });
});

describe('MediaListPage — indicateurs de la sélection', () => {
  it('TEMOIN — /media/stats en 200 : aucune panne', async () => {
    await renderScreen(<MediaListPage />, {
      path: '/media',
      handlers: [getJson('/media', MEDIAS_VIDES), getJson('/media/stats', { total: 0, avec_site_fiable: 0, avec_email: 0, top_type: null, computed_at: null })],
    });
    await waitFor(() => expect(texteEcran()).toContain('Avec site vérifié'));
    expect(texteEcran()).not.toContain(TEXTE_PANNE);
  });

  it('500 sur /media/stats — nomme la panne avec Réessayer, plus de « calcul en cours »', async () => {
    await renderScreen(<MediaListPage />, {
      path: '/media',
      handlers: [getJson('/media', MEDIAS_VIDES), en500('/media/stats')],
    });
    await waitFor(() => expect(texteEcran()).toContain(TEXTE_PANNE));
    expect(texteEcran()).toContain('code HTTP 500');
    expect(texteEcran()).not.toContain('calcul en cours');
    expect(screen.getAllByRole('button', { name: 'Réessayer' }).length).toBeGreaterThanOrEqual(1);
  });
});
