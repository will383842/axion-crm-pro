/**
 * LOT 4 — CARTE DE FRANCE (maquette « MAQUETTES VALIDEES » de la PR #960) : raccourcis « Outre-mer » et
 * « Prochaine zone conseillée ». Aucune route ni donnée nouvelle ; un clic sélectionne, il ne lance rien.
 */
import { describe, it, expect, vi } from 'vitest';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

import { CoveragePage } from '@/features/coverage/CoveragePage';
import { RaccourcisCarte } from '@/features/coverage/RaccourcisCarte';
import { type Cell } from '@/features/coverage/statsCouverture';
import { handlers as fauxServeur } from '@/demo/handlers/crm/alimenter.handlers';
import { renderScreen } from '../helpers/renderScreen';
import { getJson, getStatus, getPending } from '../msw/handlers';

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
// Le serveur (`ZoneRotator::pickNextZone`, avec refroidissement) a la seule règle : l'écran la lit, il ne la recalcule pas.
const ZONE_73 = { zone: { department: '73', naf: null, size_category: null, company_count: 0 } };
const monter = (extra = [getJson('/coverage/next-zone', ZONE_73)], cells = CELLULES) =>
  renderScreen(<CoveragePage />, { path: '/coverage', handlers: [getJson('/coverage', { cells }), ...extra] });

describe('Carte de France — raccourcis du lot 4', () => {
  it('« Outre-mer » : cinq boutons, un clic sélectionne la zone sans rien lancer', async () => {
    await monter();
    await screen.findByRole('button', { name: 'zone 69' });
    const groupe = screen.getByRole('group', { name: 'Outre-mer' });
    expect(within(groupe).getAllByRole('button').map((b) => b.textContent)).toEqual(['Guadeloupe', 'Martinique', 'Guyane', 'La Réunion', 'Mayotte']);

    await userEvent.click(within(groupe).getByRole('button', { name: 'Guadeloupe' }));
    expect(await screen.findByText('Sélection')).toBeVisible();
    expect(screen.getByRole('button', { name: 'Récupérer 100 entreprises de ce département' })).toBeVisible();
    expect(screen.getByRole('button', { name: 'Guadeloupe' })).toHaveAttribute('aria-pressed', 'true');
  });

  it('« Outre-mer » : bouton désactivé, avec la raison, quand la zone est absente des données', async () => {
    await monter();
    await screen.findByRole('button', { name: 'zone 69' });
    const groupe = screen.getByRole('group', { name: 'Outre-mer' });
    for (const nom of ['Martinique', 'Guyane', 'La Réunion', 'Mayotte']) {
      const b = within(groupe).getByRole('button', { name: new RegExp(nom) });
      expect(b).toBeDisabled();
      expect(b).toHaveAccessibleDescription(/absente des données/);
    }
    expect(within(groupe).getByRole('button', { name: 'Guadeloupe' })).toBeEnabled();
    // Un clic sur un bouton désactivé ne sélectionne rien.
    await userEvent.click(within(groupe).getByRole('button', { name: /Martinique/ }));
    expect(screen.queryByText('Sélection')).toBeNull();
  });

  it('« Prochaine zone conseillée » : la zone vient de /coverage/next-zone, pas d’un calcul local', async () => {
    await monter();
    // Le calcul local aurait dit 38 (plus petit code sans entreprise) ; le serveur dit 73.
    const bouton = await screen.findByRole('button', { name: /Prochaine zone conseillée : département 73/ });
    expect(screen.queryByRole('button', { name: /département 38/ })).toBeNull();
    await userEvent.click(bouton);
    expect(await screen.findByText('Sélection')).toBeVisible();
  });

  it('prochaine zone absente des cellules : bouton désactivé et dit pourquoi', async () => {
    await monter([getJson('/coverage/next-zone', { zone: { department: '01', naf: null, size_category: null, company_count: 0 } })]);
    const bouton = await screen.findByRole('button', { name: /Prochaine zone conseillée : département 01/ });
    expect(bouton).toBeDisabled();
    expect(bouton).toHaveAccessibleDescription(/absente des données/);
  });

  it('le serveur ne propose aucune zone : le dit, sans bouton', async () => {
    await monter([getJson('/coverage/next-zone', { zone: null })]);
    expect(await screen.findByText('Aucune zone conseillée pour le moment.')).toBeVisible();
    expect(screen.queryByRole('button', { name: /Prochaine zone conseillée/ })).toBeNull();
  });

  it('le serveur est dégradé ou en échec : le dit, sans bouton', async () => {
    await monter([getStatus('/coverage/next-zone', 500)]);
    expect(await screen.findByText('Prochaine zone conseillée indisponible pour le moment.')).toBeVisible();
    expect(screen.queryByRole('button', { name: /Prochaine zone conseillée/ })).toBeNull();
  });

  it('en attente de la réponse : le dit', async () => {
    const { handler, release } = getPending('/coverage/next-zone', ZONE_73);
    await monter([handler]);
    expect(await screen.findByText('Prochaine zone conseillée : chargement…')).toBeVisible();
    release();
    expect(await screen.findByRole('button', { name: /département 73/ })).toBeEnabled();
  });
});

describe('RaccourcisCarte — cellules départementales pas prêtes', () => {
  const rendre = (etatCellules: 'chargement' | 'erreur') =>
    renderScreen(<RaccourcisCarte cells={[]} etatCellules={etatCellules} selected={null} onSelect={() => {}} />, {
      path: '/coverage',
      handlers: [getJson('/coverage/next-zone', ZONE_73)],
    });

  it('en chargement : tout est désactivé et l’écran le dit', async () => {
    await rendre('chargement');
    expect(await screen.findByText(/Carte des départements en cours de chargement/)).toBeVisible();
    for (const b of within(screen.getByRole('group', { name: 'Outre-mer' })).getAllByRole('button')) expect(b).toBeDisabled();
    expect(await screen.findByRole('button', { name: /département 73/ })).toBeDisabled();
  });

  it('en échec : tout est désactivé et l’écran le dit', async () => {
    await rendre('erreur');
    expect(await screen.findByText(/Carte des départements indisponible/)).toBeVisible();
    expect(await screen.findByRole('button', { name: /département 73/ })).toBeDisabled();
  });
});

describe('Carte de France — faux serveur de la démo', () => {
  it('sert /coverage/next-zone : la prochaine zone est proposée, sans réponse en échec', async () => {
    await renderScreen(<CoveragePage />, { path: '/coverage', handlers: fauxServeur });
    expect(await screen.findByRole('button', { name: /Prochaine zone conseillée : département \d+/ })).toBeVisible();
  });
});
