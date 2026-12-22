/**
 * LOT 4 — CARTE DE FRANCE (maquette « MAQUETTES VALIDEES » de la PR #960) : raccourcis « Outre-mer » et
 * « Prochaine zone conseillée ». Aucune route ni donnée nouvelle ; un clic sélectionne, il ne lance rien.
 */
import { describe, it, expect, vi } from 'vitest';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

import { CoveragePage } from '@/features/coverage/CoveragePage';
import { prochaineZone, type Cell } from '@/features/coverage/statsCouverture';
import { renderScreen } from '../helpers/renderScreen';
import { getJson } from '../msw/handlers';

vi.mock('@/features/coverage/FranceCoverageMap', () => ({
  FranceCoverageMap: ({ cells, onZoneClick }: { cells: Cell[]; onZoneClick?: (code: string) => void }) => (
    <div>
      {cells.map((c) => (
        <button key={c.code} type="button" onClick={() => onZoneClick?.(c.code)}>{`zone ${c.code}`}</button>
      ))}
    </div>
  ),
}));

const CELLULES: Cell[] = [
  { code: '69', name: 'Rhône', total: 1200 },
  { code: '73', name: 'Savoie', total: 0 },
  { code: '38', name: 'Isère', total: 0 },
  { code: '971', name: 'Guadeloupe', total: 40 },
];

describe('prochaineZone', () => {
  it('la zone sans aucune entreprise au plus petit code ; null quand tout est couvert ou vide', () => {
    expect(prochaineZone(CELLULES)?.code).toBe('38');
    expect(prochaineZone([{ code: '69', name: 'Rhône', total: 5 }])).toBeNull();
    expect(prochaineZone([])).toBeNull();
  });
});

describe('Carte de France — raccourcis du lot 4', () => {
  it('« Outre-mer » : cinq boutons, un clic sélectionne la zone sans rien lancer', async () => {
    await renderScreen(<CoveragePage />, { path: '/coverage', handlers: [getJson('/coverage', { cells: CELLULES })] });
    await screen.findByRole('button', { name: 'zone 69' });
    const groupe = screen.getByRole('group', { name: 'Outre-mer' });
    expect(within(groupe).getAllByRole('button').map((b) => b.textContent)).toEqual(['Guadeloupe', 'Martinique', 'Guyane', 'La Réunion', 'Mayotte']);

    await userEvent.click(within(groupe).getByRole('button', { name: 'Guadeloupe' }));
    expect(await screen.findByText('Sélection')).toBeVisible();
    expect(screen.getByRole('button', { name: 'Récupérer 100 entreprises de ce département' })).toBeVisible();
    expect(screen.getByRole('button', { name: 'Guadeloupe' })).toHaveAttribute('aria-pressed', 'true');
  });

  it('« Prochaine zone conseillée » : nomme la zone et la sélectionne au clic', async () => {
    await renderScreen(<CoveragePage />, { path: '/coverage', handlers: [getJson('/coverage', { cells: CELLULES })] });
    const bouton = await screen.findByRole('button', { name: /Prochaine zone conseillée : département 38/ });
    await userEvent.click(bouton);
    expect(await screen.findByText('Sélection')).toBeVisible();
  });
});
