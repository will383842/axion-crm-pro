/** Page Technique : un journal des actions qui n'écrit plus se voit ; sans échec, rien ne s'affiche. */
import { expect, it } from 'vitest';
import { screen } from '@testing-library/react';
import { ObservabilityPage } from '@/features/observability/ObservabilityPage';
import { renderScreen } from '../helpers/renderScreen';
import { getJson } from '../msw/handlers';

const RESUME = {
  waterfall_errors_24h: 0,
  hunter_quota_month: { used: 1, soft_limit: 500, percent: 0 },
  google_places_quota: { used: 1, soft_limit: 12000, percent: 0, pending_companies: 0 },
  archive_reasons: {},
  audience_failures_7d: 0,
  recent_events: [],
};

it.each([
  [3, /3 écriture\(s\) en échec/],
  [null, /impossible de savoir/],
  [0, null],
])('échecs sur 7 jours : %s', async (echecs, attendu) => {
  const journal_actions = { echecs_7j: echecs, dernier_echec_le: null };
  await renderScreen(<ObservabilityPage />, {
    path: '/admin/observability',
    handlers: [getJson('/observability/summary', { data: { ...RESUME, journal_actions } })],
  });
  await screen.findByRole('heading', { name: 'État des serveurs du CRM' });
  if (attendu === null) expect(screen.queryByText(/Journal des actions/)).not.toBeInTheDocument();
  else expect(screen.getByRole('alert')).toHaveTextContent(attendu);
});
