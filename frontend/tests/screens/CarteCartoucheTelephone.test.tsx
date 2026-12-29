/** Au téléphone, la valeur « Départements » doit tenir dans sa cartouche : taille réduite sous 640 px (mesuré à 390 px). */
import { describe, expect, it, vi } from 'vitest';
import { screen } from '@testing-library/react';

import { CoveragePage } from '@/features/coverage/CoveragePage';
import { renderScreen } from '../helpers/renderScreen';
import { getJson } from '../msw/handlers';

vi.mock('@/features/coverage/FranceCoverageMap', () => ({ FranceCoverageMap: () => null }));

describe('carte de France au téléphone', () => {
  it('la valeur du niveau prend la petite taille', async () => {
    await renderScreen(<CoveragePage />, { path: '/coverage', handlers: [getJson('/coverage', { cells: [] })] });
    const valeur = (await screen.findAllByText('Départements')).find((e) => e.className.includes('font-semibold tracking-tight'));
    expect(valeur).toHaveClass('text-xl', 'sm:text-2xl');
  });
});
