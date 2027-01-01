/** « Sans contact depuis plus de 3 ans » : deux gestes, aucun effacement direct, rien en masse. Données FICTIVES. */
import { describe, expect, it } from 'vitest';
import { cleanup, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { SansContactPage } from '@/features/rgpd/SansContactPage';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, getJson, http, HttpResponse } from '../msw/handlers';

const LIGNE = { contact_id: 7, nom: 'Camille Exemple', entreprise: 'Société Factice', dernier_contact_le: '2022-03-04T10:00:00+00:00', nature: 'rendez_vous', a_une_adresse: true };
const liste = (plus: Record<string, unknown> = {}) => getJson('/rgpd/sans-contact', {
  actif: true, peut_effacer: true, report_mois: 12, data: [LIGNE],
  meta: { total: 1, page: 1, dernier: 1, sans_date: 2, prepare_le: '2027-01-01T06:20:00+00:00' }, ...plus,
});

async function ouvrir(handlers: Parameters<typeof renderScreen>[1]) {
  await renderScreen(<SansContactPage />, { ...handlers, path: '/rgpd/sans-contact', landingRoutes: ['/rgpd/requests'] });
}

describe('SansContactPage', () => {
  it('montre le nom, l’entreprise, le dernier contact, sa nature et les dates inconnues comptées à part', async () => {
    await ouvrir({ handlers: [liste()] });
    const ligne = (await screen.findByText('Camille Exemple')).closest('tr') as HTMLElement;
    expect(ligne).toHaveTextContent('Société Factice');
    expect(ligne).toHaveTextContent('04/03/2022');
    expect(ligne).toHaveTextContent('rendez-vous');
    expect(screen.getByText(/2 fiches sans date connue/)).toBeInTheDocument();
  });

  it('dit ce qui compte comme contact, et que la liste n’est pas complète, même vide ou éteinte', async () => {
    for (const plus of [{}, { data: [], meta: { total: 0, page: 1, dernier: 1, sans_date: 0, prepare_le: null } }, { actif: false, data: [] }]) {
      await ouvrir({ handlers: [liste(plus)] });
      expect(await screen.findByText(/un message que vous avez envoyé, resté sans réponse, n’est pas un contact/)).toBeInTheDocument();
      expect(screen.getByText(/Les personnes venues du site \(lettre, guide\), les candidats et les journalistes n’y figurent pas/)).toBeInTheDocument();
      cleanup();
    }
  });

  it('« Effacer » demande confirmation avant d’ouvrir la demande, et n’envoie rien si on annule', async () => {
    const appels: string[] = [];
    await ouvrir({ handlers: [liste(), http.post(apiUrl('/rgpd/sans-contact/7/effacer'), () => { appels.push('effacer'); return HttpResponse.json({ demande_id: 3 }); })] });
    await userEvent.click(await screen.findByRole('button', { name: 'Effacer' }));
    await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Annuler' }));
    expect(appels).toEqual([]);
    await userEvent.click(screen.getByRole('button', { name: 'Effacer' }));
    await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Ouvrir la demande d’effacement' }));
    await waitFor(() => { expect(appels).toEqual(['effacer']); });
    expect(await screen.findByRole('link', { name: 'Voir la demande' })).toHaveAttribute('href', '/rgpd/requests?demande=3');
  });

  it('sans le droit du propriétaire ou sans adresse : « Marquer à effacer », jamais « Effacer »', async () => {
    await ouvrir({ handlers: [liste({ peut_effacer: false })] });
    expect(await screen.findByRole('button', { name: 'Marquer à effacer' })).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Effacer' })).not.toBeInTheDocument();
  });

  it('n’offre aucun geste en masse', async () => {
    await ouvrir({ handlers: [liste()] });
    await screen.findByText('Camille Exemple');
    expect(screen.queryByRole('checkbox')).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /tout/i })).not.toBeInTheDocument();
  });

  it('interrupteur éteint : l’écran le dit et ne propose aucun geste', async () => {
    await ouvrir({ handlers: [liste({ actif: false, data: [] })] });
    expect(await screen.findByText('Cette liste est éteinte')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Garder' })).not.toBeInTheDocument();
  });
});
