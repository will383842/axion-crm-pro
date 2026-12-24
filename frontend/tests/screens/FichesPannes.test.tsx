/**
 * RECETTE V1-V2 — une panne n'est pas une fiche supprimée. Quatre fiches annonçaient « introuvable ou
 * supprimée » pour tout échec (500, droits refusés, réseau). « Introuvable » est réservé au vrai 404.
 */
import type { ReactElement } from 'react';
import { describe, expect, it } from 'vitest';
import { screen } from '@testing-library/react';

import { EvenementDetailPage } from '@/features/evenements/EvenementDetailPage';
import { FederationDetailPage } from '@/features/federations/FederationDetailPage';
import { JournalistDetailPage } from '@/features/media/JournalistDetailPage';
import { MediaDetailPage } from '@/features/media/MediaDetailPage';
import { renderScreen } from '../helpers/renderScreen';
import { getStatus } from '../msw/handlers';

const FICHES: Array<[string, ReactElement, string, string, string, RegExp]> = [
  ['média', <MediaDetailPage key="m" />, '/media/$mediaId', '/media/7', '/media/7', /Média introuvable/],
  ['journaliste', <JournalistDetailPage key="j" />, '/journalists/$journalistId', '/journalists/7', '/journalists/7', /Contact introuvable/],
  ['fédération', <FederationDetailPage key="f" />, '/federations/$companyId', '/federations/7', '/federations/7', /Organisme introuvable/],
  ['événement', <EvenementDetailPage key="e" />, '/evenements/$eventId', '/evenements/7', '/evenements/7', /Événement introuvable/],
];

describe.each(FICHES)('Fiche %s', (_nom, ecran, path, url, route, introuvable) => {
  const ouvrir = (statut: number) =>
    renderScreen(ecran, { path, url, landingRoutes: ['/evenements', '/federations', '/media', '/journalists'], handlers: [getStatus(route, statut)] });

  it('500 : la panne est dite, avec « Réessayer »', async () => {
    await ouvrir(500);
    expect(await screen.findByText('Le serveur est en panne')).toBeVisible();
    expect(screen.getByRole('button', { name: 'Réessayer' })).toBeVisible();
    expect(screen.queryByText(introuvable)).toBeNull();
  });

  it('403 : le refus est dit', async () => {
    await ouvrir(403);
    expect(await screen.findByText(/pas les droits/)).toBeVisible();
    expect(screen.queryByText(introuvable)).toBeNull();
  });

  it('404 : introuvable', async () => {
    await ouvrir(404);
    expect(await screen.findByText(introuvable)).toBeVisible();
  });
});
