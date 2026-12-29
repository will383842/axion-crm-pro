/** La démo sert les chiffres de la carte « Échanges avec le site », avec des valeurs fictives. */
import { beforeEach, expect, it } from 'vitest';
import { getResponse } from 'msw';

import { demoDb } from '@/demo/base';
import { handlers } from '@/demo/handlers';

beforeEach(() => demoDb.reinitialiser());

it('la santé du système porte les réceptions et les envois vers le site', async () => {
  const r = await getResponse(handlers, new Request('http://localhost/api/v1/observability/summary'));
  const { data } = (await r!.json()) as { data: { site_sync?: { ingested_today: number; ingested_7d: number; last_ingested_at: string }; outbound?: { pending: number; gave_up: number } } };
  expect(data.site_sync!.ingested_7d).toBeGreaterThanOrEqual(data.site_sync!.ingested_today);
  expect(Number.isNaN(Date.parse(data.site_sync!.last_ingested_at))).toBe(false);
  expect(data.outbound!.pending).toBeGreaterThan(0);
});
