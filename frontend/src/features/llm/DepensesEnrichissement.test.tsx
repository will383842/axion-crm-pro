/** R10 — onglet « Enrichissement » : dépense tirée de la réponse, vide, refus hors de l'espace de prospection. Montants inventés. */
import { describe, expect, it } from 'vitest';
import { screen } from '@testing-library/react';
import { http, HttpResponse } from 'msw';

import { DepensesEnrichissement } from './DepensesEnrichissement';
import { renderScreen } from '../../../tests/helpers/renderScreen';
import { apiUrl } from '../../../tests/msw/handlers';

const monter = (reponse: () => Response) =>
  renderScreen(<DepensesEnrichissement />, { path: '/llm/router', handlers: [http.get(apiUrl('/enrichissement/depenses'), reponse)] });

describe('R10 — coûts d’enrichissement', () => {
  it('total et détail par mois et poste, tels que reçus', async () => {
    await monter(() =>
      HttpResponse.json({
        data: {
          unite: 'micro',
          total: { appels: 7, compte_micro: 4_500_000, reel_micro: 3_250_000 },
          lignes: [{ mois: '2027-02', poste: 'recherche-web', appels: 7, compte_micro: 4_500_000, reel_micro: 3_250_000 }],
        },
      }),
    );
    expect(await screen.findByRole('cell', { name: 'Recherche de sites' })).toBeInTheDocument();
    expect(screen.getByRole('cell', { name: 'février 2027' })).toBeInTheDocument();
    expect(screen.getAllByText(/3,25\s\$/).length).toBe(2);
    expect(screen.getAllByText(/4,50\s\$/).length).toBe(2);
  });

  it('aucune dépense : le dit', async () => {
    await monter(() => HttpResponse.json({ data: { unite: 'micro', total: { appels: 0, compte_micro: 0, reel_micro: 0 }, lignes: [] } }));
    expect(await screen.findByText('Aucune dépense d’enrichissement')).toBeInTheDocument();
  });

  it('hors de l’espace de prospection : la raison, sans montant', async () => {
    await monter(() => HttpResponse.json({ message: 'La dépense d’enrichissement se lit depuis l’espace de prospection.' }, { status: 403 }));
    expect(await screen.findByText(/se lit depuis l’espace de prospection/)).toBeInTheDocument();
    expect(document.body.textContent).not.toMatch(/\$/);
  });
});
