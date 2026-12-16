/**
 * V3-06b — déclaration d'apporteur ambiguë (« 2 fiches possibles », E-17) : l'humain choisit la fiche ou refuse.
 * Fixtures FICTIVES (dépôt public).
 */
import { describe, expect, it } from 'vitest';
import userEvent from '@testing-library/user-event';
import { screen, waitFor } from '@testing-library/react';

import { ArbitragePage } from '@/features/crm-console/ArbitragePage';
import { renderScreen } from '../helpers/renderScreen';
import { getJson, recordPost } from '../msw/handlers';

const LIGNE = {
  activity_id: 55,
  kind: 'declaration_apporteur',
  title: 'Déclaration d’un apporteur — à rattacher (deux fiches possibles)',
  occurred_at: '2026-12-10T10:00:00Z',
  external_ref: 'apporteur-fixture-0001:declaration-fixture-0001',
  person_key: null,
  pending_match: {
    denomination: 'Société Fictive Test',
    motif: 'deux_fiches_possibles',
    candidats: [
      { id: 101, denomination: 'Siège fictif', siret: '12345678900012', postcode: '69003', city: 'Lyon' },
      { id: 102, denomination: 'Agence fictive', siret: '12345678900099', postcode: '69100', city: 'Villeurbanne' },
    ],
  },
};
const FILE = { data: [LIGNE], meta: { total: 1, per_page: 50 } };

describe('V3-06b — arbitrage d’une déclaration ambiguë', () => {
  it('montre l’étiquette et les deux fiches possibles, sans recherche libre', async () => {
    await renderScreen(<ArbitragePage />, { path: '/console/arbitrage', consoleFeatures: 'open', handlers: [getJson('/crm/arbitrage', FILE)] });
    await screen.findByText('Proposé par un apporteur');
    expect(screen.getAllByRole('radio')).toHaveLength(2);
    expect(screen.getByRole('button', { name: 'Refuser' })).toBeTruthy();
  });

  it('rattacher sans choisir ne poste rien ; avec un choix, poste la fiche choisie', async () => {
    const attach = recordPost('/crm/arbitrage/55/attach', { contact_created: true });
    await renderScreen(<ArbitragePage />, { path: '/console/arbitrage', consoleFeatures: 'open', handlers: [getJson('/crm/arbitrage', FILE), attach.handler] });
    const user = userEvent.setup();
    await user.click(await screen.findByRole('button', { name: 'Rattacher à cette fiche' }));
    expect(attach.bodies).toHaveLength(0);
    await user.click(screen.getAllByRole('radio')[1]);
    await user.click(screen.getByRole('button', { name: 'Rattacher à cette fiche' }));
    await waitFor(() => expect(attach.bodies).toEqual([{ company_id: 102 }]));
  });

  it('refuser exige un motif puis poste le refus (rien n’est rattaché)', async () => {
    const dismiss = recordPost('/crm/arbitrage/55/dismiss', { dismissed: true });
    await renderScreen(<ArbitragePage />, { path: '/console/arbitrage', consoleFeatures: 'open', handlers: [getJson('/crm/arbitrage', FILE), dismiss.handler] });
    const user = userEvent.setup();
    const bouton = await screen.findByRole('button', { name: 'Refuser' });
    expect((bouton as HTMLButtonElement).disabled).toBe(true);
    await user.type(screen.getByLabelText(/Motif d’écartement/), 'fiche inconnue');
    await user.click(bouton);
    await waitFor(() => expect(dismiss.bodies).toEqual([{ reason: 'fiche inconnue' }]));
  });
});
