/**
 * V2-58 / V2-56 / V2-55 — écran Médias à onglets, fiche à onglets, journalistes à rattacher (3 piles).
 * Fixtures FICTIVES (dépôt public). Aucune route nouvelle : seules les API existantes sont simulées.
 */
import { describe, expect, it, vi } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

vi.mock('@/features/media/MediaListPage', () => ({ MediaListPage: () => <p>[liste des médias]</p>, MEDIA_TYPE_OPTIONS: [] }));
vi.mock('@/features/media/JournalistsListPage', () => ({ JournalistsListPage: () => <p>[liste des journalistes]</p> }));
vi.mock('@/features/media/EnvoisPressePage', () => ({ EnvoisPressePage: () => <p>[registre des envois]</p> }));

import { MediasHubPage, ongletMediasDeLAdresse } from '@/features/media/MediasHubPage';
import { MediaDetailPage } from '@/features/media/MediaDetailPage';
import { renderScreen } from '../helpers/renderScreen';
import { getJson } from '../msw/handlers';
import { construireMenu } from '@/components/layout/navigationRegistre';
import { DRAPEAUX_FERMES } from '@/components/layout/navigationRegistre';

const RATTACHEMENT = {
  data: [{ media_raw: 'Gazette Exemple', nb_contacts: 2, pile: 'b', contacts: [], candidats: [{ id: 7, name: 'La Gazette Exemple', city: 'Ville-Test', similarite: 0.9 }] }],
  meta: { total: 1, piles: { a: 0, b: 1, c: 0 } },
};

describe('Médias à onglets', () => {
  it('quatre onglets, « Communiqués envoyés » monte le registre /presse/envois', async () => {
    await renderScreen(<MediasHubPage />, { path: '/medias', url: '/medias?onglet=communiques', handlers: [] });
    const onglets = within(screen.getByRole('tablist')).getAllByRole('tab').map((t) => t.textContent);
    expect(onglets).toEqual(['Médias', 'Journalistes', 'Communiqués envoyés', 'Journalistes à rattacher']);
    expect(await screen.findByText('[registre des envois]')).toBeInTheDocument();
  });

  it('une adresse inconnue retombe sur l’onglet Médias', () => {
    expect(ongletMediasDeLAdresse('nimporte')).toBe('medias');
  });

  it('journalistes à rattacher : pile B, un bouton par candidat', async () => {
    await renderScreen(<MediasHubPage />, { path: '/medias', url: '/medias?onglet=a-rattacher', handlers: [getJson('/journalists/rattachement', RATTACHEMENT), getJson('/auth/me', { permissions: ['companies.view', 'companies.update'] })] });
    expect(await screen.findByText('Gazette Exemple')).toBeInTheDocument();
    expect(await screen.findByRole('button', { name: /Rattacher à ce média/ })).toBeInTheDocument();
    expect(screen.getByRole('tab', { name: /Une évidence\s*1/ })).toBeInTheDocument();
  });

  it('pile vide : le dit, sans rien inventer', async () => {
    await renderScreen(<MediasHubPage />, { path: '/medias', url: '/medias?onglet=a-rattacher', handlers: [getJson('/journalists/rattachement', { data: [], meta: { total: 0, piles: { a: 0, b: 0, c: 0 } } })] });
    expect(await screen.findByText('Rien à rattacher dans cette pile')).toBeInTheDocument();
  });
});

describe('Fiche média à onglets', () => {
  it('Vue d’ensemble par défaut, puis l’onglet Échanges seul montre l’historique', async () => {
    await renderScreen(<MediaDetailPage />, {
      path: '/media/$mediaId',
      url: '/media/1',
      handlers: [getJson('/media/1', { data: { id: 1, name: 'Média Test', media_type: 'presse_journal', journalists: [] }, timeline: [] })],
    });
    expect(await screen.findByText('Informations')).toBeInTheDocument();
    expect(screen.getByText(/Aucun échange consigné/)).toBeInTheDocument();
    await userEvent.click(screen.getByRole('tab', { name: /Échanges/ }));
    await waitFor(() => expect(screen.queryByText('Informations')).not.toBeInTheDocument());
    expect(screen.getByText(/Aucun échange consigné/)).toBeInTheDocument();
  });
});

describe('Menu derrière drapeau', () => {
  const adresses = (d: typeof DRAPEAUX_FERMES) => construireMenu(d).flatMap((s) => s.items.map((i) => i.to));
  it('fermé : ancien écran /media, pas /medias ; ouvert : l’inverse', () => {
    expect(adresses(DRAPEAUX_FERMES)).toContain('/media');
    expect(adresses(DRAPEAUX_FERMES)).not.toContain('/medias');
    const ouvert = adresses({ ...DRAPEAUX_FERMES, medias_ecrans: true });
    expect(ouvert).toContain('/medias');
    expect(ouvert).not.toContain('/media');
  });
});
