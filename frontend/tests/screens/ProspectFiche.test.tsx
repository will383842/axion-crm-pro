/** V2-09 — fiche prospect apporteur (E-11). Fixtures FICTIVES (dépôt public). */
import { describe, it, expect } from 'vitest';
import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

import { ProspectFichePage } from '@/features/prospects-apporteurs/ProspectFichePage';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, getJson, http, HttpResponse } from '../msw/handlers';

const ID = '22222222-2222-4222-8222-222222222222';
const FICHE = {
  data: { id: ID, site_id: 's1', url: 'https://exemple.test/agent/a', nom: 'Agent Test', telephone: '+33102030405', code_postal: null, departement: null, region: null,
    vu_sur_sites: 2, oppositions: ['sms'], updated_at: '2026-12-22T08:00:00.000000Z', sources: [{ site_id: 's1', url: 'https://exemple.test/agent/a', vu_le: null }] },
};
const chemin = `/prospects-apporteurs/${ID}`;

describe('fiche prospect apporteur', () => {
  it('affiche la provenance (« vu sur 2 sites ») et les canaux ; un canal opposé n’a plus de bouton', async () => {
    await renderScreen(<ProspectFichePage />, { path: '/prospects-apporteurs/$prospectId', url: chemin, handlers: [getJson(chemin, FICHE)] });
    expect(await screen.findByText('Vu sur 2 sites')).toBeInTheDocument();
    expect(screen.getByTestId('canal-sms')).toHaveTextContent('Opposé');
    expect(screen.queryByRole('button', { name: 'Poser l’opposition sms' })).not.toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Poser l’opposition appel' })).toBeInTheDocument();
  });

  it('un conflit 409 « numero oppose » est affiché', async () => {
    await renderScreen(<ProspectFichePage />, {
      path: '/prospects-apporteurs/$prospectId', url: chemin,
      handlers: [getJson(chemin, FICHE), http.put(apiUrl(chemin), () => HttpResponse.json({ message: 'numero oppose' }, { status: 409 }))],
    });
    await userEvent.type(await screen.findByLabelText('Nom'), ' bis');
    await userEvent.click(screen.getByRole('button', { name: 'Enregistrer la correction' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('Ce numéro est opposé');
  });

  it('un refus sur le nom parle du nom, pas du numéro', async () => {
    await renderScreen(<ProspectFichePage />, {
      path: '/prospects-apporteurs/$prospectId', url: chemin,
      handlers: [getJson(chemin, FICHE), http.put(apiUrl(chemin), () => HttpResponse.json({ message: 'Données invalides.', erreurs: { nom: ['refus'] } }, { status: 422 }))],
    });
    await userEvent.clear(await screen.findByLabelText('Nom'));
    await userEvent.click(screen.getByRole('button', { name: 'Enregistrer la correction' }));
    const alerte = await screen.findByRole('alert');
    expect(alerte).toHaveTextContent('le nom ne peut pas être vide');
    expect(alerte).not.toHaveTextContent('vérifiez le numéro');
  });

  it('le code postal, le département et la région se corrigent', async () => {
    const recus: unknown[] = [];
    await renderScreen(<ProspectFichePage />, {
      path: '/prospects-apporteurs/$prospectId', url: chemin,
      handlers: [getJson(chemin, FICHE), http.put(apiUrl(chemin), async ({ request }) => { recus.push(await request.json()); return HttpResponse.json(FICHE); })],
    });
    await userEvent.type(await screen.findByLabelText('Code postal'), '01000');
    await userEvent.type(screen.getByLabelText('Département'), '01');
    await userEvent.type(screen.getByLabelText('Région'), 'Région Test');
    await userEvent.click(screen.getByRole('button', { name: 'Enregistrer la correction' }));
    await waitFor(() => expect(recus).toEqual([{ code_postal: '01000', departement: '01', region: 'Région Test', updated_at: FICHE.data.updated_at }]));
  });

  it('les questions remises à plus tard mènent à l’onglet « Plus tard »', async () => {
    await renderScreen(<ProspectFichePage />, {
      path: '/prospects-apporteurs/$prospectId', url: chemin,
      handlers: [getJson(chemin, { data: { ...FICHE.data, a_decider: 0, a_plus_tard: 2 } })],
    });
    expect(await screen.findByRole('link', { name: /Remis à plus tard : 2 questions/ })).toHaveAttribute('href', `/prospects-apporteurs/a-verifier?prospect=${ID}&vue=plus_tard`);
    expect(screen.queryByRole('link', { name: /À vérifier/ })).toBeNull();
  });

  it('une panne n’est pas présentée comme une fiche vide', async () => {
    await renderScreen(<ProspectFichePage />, { path: '/prospects-apporteurs/$prospectId', url: chemin, handlers: [http.get(apiUrl(chemin), () => HttpResponse.json({ message: 'panne' }, { status: 500 }))] });
    expect(await screen.findByText(/cette fiche prospect/)).toBeInTheDocument();
  });
});
