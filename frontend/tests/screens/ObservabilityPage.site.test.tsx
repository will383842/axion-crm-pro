/** Santé du système : les réceptions depuis le site et les envois vers le site se lisent, pas seulement leur panne. */
import { afterEach, expect, it, vi } from 'vitest';
import { screen, within } from '@testing-library/react';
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

afterEach(() => vi.unstubAllGlobals());

async function carte(extra: object) {
  await renderScreen(<ObservabilityPage />, {
    path: '/admin/observability',
    handlers: [getJson('/observability/summary', { data: { ...RESUME, ...extra } })],
  });
  await screen.findByRole('heading', { name: 'État des serveurs du CRM' });
  return screen.queryByRole('group', { name: 'Échanges avec le site' });
}

it('montre le nombre et la date du dernier reçu, et les envois en attente ou abandonnés', async () => {
  const bloc = await carte({
    site_sync: { ingested_today: 3, ingested_7d: 41, last_ingested_at: '2026-12-28 09:30:00+00' },
    outbound: { pending: 2, gave_up: 1 },
  });
  const b = within(bloc!);
  expect(b.getByText('Reçus aujourd’hui').nextElementSibling).toHaveTextContent('3');
  expect(b.getByText('Reçus sur 7 jours').nextElementSibling).toHaveTextContent('41');
  expect(b.getByText('Dernière réception').nextElementSibling).toHaveTextContent('28/12/2026');
  expect(b.getByText('Envois en attente').nextElementSibling).toHaveTextContent('2');
  expect(b.getByText('Envois abandonnés').nextElementSibling).toHaveTextContent('1');
});

it('dit « Aucune » sans réception, et « inconnu » quand une rubrique n’a pas pu être lue', async () => {
  const bloc = await carte({ site_sync: { ingested_today: 0, ingested_7d: 0, last_ingested_at: null }, outbound: null });
  const b = within(bloc!);
  expect(b.getByText('Dernière réception').nextElementSibling).toHaveTextContent('Aucune');
  expect(b.getByText(/Envois vers le site : lecture impossible/)).toBeInTheDocument();
});

it('ne montre rien avec un serveur qui ne rend pas ces rubriques', async () => {
  expect(await carte({})).not.toBeInTheDocument();
});

it('lit la date du serveur même avec un navigateur qui n’accepte que le format strict', async () => {
  const Vraie = Date;
  const STRICT = /^\d{4}-\d{2}-\d{2}(T\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:\d{2})?)?$/;
  vi.stubGlobal('Date', class extends Vraie {
    constructor(...a: unknown[]) {
      if (typeof a[0] === 'string') super(STRICT.test(a[0]) ? a[0] : Number.NaN);
      else super(...(a as []));
    }
  });
  const bloc = await carte({ site_sync: { ingested_today: 1, ingested_7d: 1, last_ingested_at: '2026-12-28 09:30:00.123456+00' } });
  expect(within(bloc!).getByText('Dernière réception').nextElementSibling).toHaveTextContent('28/12/2026 10:30:00');
});
