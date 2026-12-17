import { describe, it, expect } from 'vitest';
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse } from 'msw';
import { ReputationLotPage } from '@/features/envoi/pilotage/ReputationLotPage';
import { renderScreen } from '../../helpers/renderScreen';

const monter = (h: ReturnType<typeof http.post>[] = []) => renderScreen(<ReputationLotPage />, { path: '/envoi/sante/reputation/lot', handlers: h });

describe('ReputationLotPage — saisie groupée Postmaster / SNDS', () => {
  it('propose 12 lignes de domaine, une par domaine', async () => {
    await monter();
    expect(await screen.findAllByRole('row', { name: /ligne \d+/i })).toHaveLength(12);
  });

  it('n’envoie que les lignes remplies, en un seul appel, et annonce la chauffe retenue', async () => {
    let corps: { constats: Array<Record<string, string>> } | null = null;
    await monter([http.post('*/api/v1/envoi/reputation/constats/lot', async ({ request }) => {
      corps = (await request.json()) as typeof corps;
      return HttpResponse.json({ data: [], pauses_ouvertes: 1 }, { status: 201 });
    })]);
    await userEvent.type(await screen.findByLabelText('Domaine 1'), 'envoi-1.example.invalid');
    await userEvent.selectOptions(screen.getByLabelText('Réputation du domaine 1'), 'mauvaise');
    await userEvent.type(screen.getByLabelText('Ce qui a été lu, domaine 1'), 'Lu dans Postmaster : mauvaise ce jour.');
    await userEvent.click(screen.getByRole('button', { name: /enregistrer les constats/i }));
    expect(await screen.findByText(/palier de chauffe est retenu/i)).toBeVisible();
    expect(corps!.constats).toHaveLength(1);
    expect(corps!.constats[0]).toMatchObject({ ressource: 'envoi-1.example.invalid', reputation: 'mauvaise', source: 'google_postmaster' });
  });

  it('bouton inactif sans ligne complète ; refus 403 expliqué ; une pause n’est jamais levée', async () => {
    await monter([http.post('*/api/v1/envoi/reputation/constats/lot', () => HttpResponse.json({}, { status: 403 }))]);
    const bouton = await screen.findByRole('button', { name: /enregistrer les constats/i });
    expect(bouton).toBeDisabled();
    await userEvent.type(screen.getByLabelText('Domaine 2'), 'envoi-2.example.invalid');
    await userEvent.type(screen.getByLabelText('Ce qui a été lu, domaine 2'), 'Lu dans Postmaster : bonne ce jour.');
    await userEvent.click(bouton);
    expect(await screen.findByRole('alert')).toHaveTextContent(/propriétaire/i);
    expect(screen.queryByRole('button', { name: /lever|reprendre/i })).toBeNull();
  });
});
