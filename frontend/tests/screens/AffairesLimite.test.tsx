/** Affaires : quand le serveur rend le plus qu'il peut rendre, l'écran le dit. Données fictives. */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { screen } from '@testing-library/react';

import { AffairesPage } from '@/features/crm/affaires/AffairesPage';
import { renderScreen } from '../helpers/renderScreen';
import { getJson } from '../msw/handlers';

const affaire = (id: number) => ({ id: String(id), titre: null, entreprise: `Exemple ${id}`, entreprise_id: id, montant: 10, etape: 'devis', chance: 50, signature_prevue: null, raison_perte: null, version: 'v' });
const monter = (nombre: number, limite: number) => renderScreen(<AffairesPage />, {
  path: '/affaires', handlers: [getJson('/crm/affaires', { aujourdhui: '2026-01-15', limite, data: Array.from({ length: nombre }, (_, i) => affaire(i + 1)) })],
});
const LIMITE = /affaires les plus récentes sont affichées/;

describe('affaires : la limite', () => {
  beforeEach(() => { vi.stubEnv('VITE_DEMO', '1'); });
  afterEach(() => { vi.unstubAllEnvs(); });

  it('atteinte : dite', async () => {
    await monter(2, 2);
    expect(await screen.findByText(LIMITE)).toHaveTextContent('Seules les 2 affaires');
  });

  it('pas atteinte : rien', async () => {
    await monter(1, 2);
    await screen.findByText('Exemple 1');
    expect(screen.queryByText(LIMITE)).not.toBeInTheDocument();
  });
});
