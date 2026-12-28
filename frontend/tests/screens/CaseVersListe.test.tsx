/** A16 — la case « Entreprises » de la sélection ouvre la liste filtrée, au département comme à la région. */
import { describe, expect, it, vi } from 'vitest';
import { screen } from '@testing-library/react';

import { CoveragePage } from '@/features/coverage/CoveragePage';
import { renderScreen } from '../helpers/renderScreen';
import { getJson } from '../msw/handlers';

vi.mock('@/features/coverage/FranceCoverageMap', () => ({ FranceCoverageMap: () => <div /> }));

const monter = (url: string, code: string, name: string) =>
  renderScreen(<CoveragePage />, {
    path: '/coverage',
    url,
    handlers: [getJson('/coverage', { cells: [{ code, name, total: 12 }] }), getJson('/coverage/next-zone', { zone: null })],
    landingRoutes: ['/companies'],
  });

describe('A16 — de la case à la liste', () => {
  it('département : la case mène à la liste de ce département', async () => {
    await monter('/coverage?niveau=department&zone=69', '69', 'Rhône');
    expect(await screen.findByRole('link', { name: /12\s*Voir|Entreprises\s*12/ })).toHaveAttribute('href', '/companies?department_code=%2269%22');
  });

  it('région : la case mène à la liste de cette région', async () => {
    await monter('/coverage?niveau=region&zone=84', '84', 'Auvergne-Rhône-Alpes');
    expect(await screen.findByRole('link', { name: /Entreprises\s*12/ })).toHaveAttribute('href', '/companies?region_code=%2284%22');
  });
});
