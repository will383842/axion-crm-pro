/**
 * La liste « 50 derniers événements » sort du même calcul gardé en mémoire que
 * les chiffres : elle dit son âge, pour qu'on ne la croie pas en direct.
 */
import { describe, expect, it } from 'vitest';
import { screen, within } from '@testing-library/react';

import { ObservabilityPage } from '@/features/observability/ObservabilityPage';
import { renderScreen } from '../helpers/renderScreen';
import { getJson } from '../msw/handlers';

const RESUME = {
  waterfall_errors_24h: 0,
  hunter_quota_month: { used: 10, soft_limit: 1000, percent: 1 },
  google_places_quota: { used: 100, soft_limit: 11500, percent: 0.9, pending_companies: 0 },
  archive_reasons: {},
  audience_failures_7d: 0,
  recent_events: [],
  calcule_le: new Date(Date.now() - 12 * 60_000).toISOString(),
};

describe('Santé du système — âge de la liste des événements', () => {
  it('dit de quand date la liste, à côté d’elle', async () => {
    await renderScreen(<ObservabilityPage />, {
      path: '/admin/observability',
      handlers: [getJson('/observability/summary', { data: RESUME })],
    });

    const titre = await screen.findByRole('heading', { name: '50 derniers événements' });
    expect(within(titre.parentElement as HTMLElement).getByText('Événements mis à jour il y a 12 min')).toBeInTheDocument();
  });
});
