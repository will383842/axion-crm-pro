/** Fenêtre « Ajouter un outil d’IA » : corps envoyé, erreur affichée, droit. Données inventées. */
import { describe, expect, it, vi } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { toast } from 'sonner';
import { http, HttpResponse } from 'msw';

import { AiActRegisterPage } from '@/features/rgpd/AiActRegisterPage';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, getJson } from '../msw/handlers';

vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn(), info: vi.fn() } }));

describe('ajouter une entrée au registre de l’IA', () => {
  it('envoie la saisie et affiche le refus du serveur', async () => {
    let corps: unknown;
    await renderScreen(<AiActRegisterPage />, {
      handlers: [
        getJson('/ai-act/register', { data: [] }),
        http.post(apiUrl('/ai-act/register'), async ({ request }) => { corps = await request.json(); return HttpResponse.json({ message: 'Refus d’essai.' }, { status: 422 }); }),
      ],
    });
    await userEvent.click(await screen.findByRole('button', { name: 'Ajouter une entrée' }));
    await userEvent.type(screen.getByLabelText('Nom de l’outil'), 'Outil fictif');
    await userEvent.type(screen.getByLabelText('À quoi il sert'), 'Trier');
    await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Ajouter' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('Refus d’essai.');
    expect(corps).toEqual({ system_name: 'Outil fictif', purpose: 'Trier', risk_class: 'minimal', provider: '', model: '' });
  });

  it.each([[200, 'info', 'Cette entrée est déjà au registre'], [201, 'success', 'Outil ajouté au registre']] as const)('réponse %i : le message dit ce qui s’est passé', async (statut, genre, message) => {
    await renderScreen(<AiActRegisterPage />, {
      handlers: [getJson('/ai-act/register', { data: [] }), http.post(apiUrl('/ai-act/register'), () => HttpResponse.json({ data: { id: 1 } }, { status: statut }))],
    });
    await userEvent.click(await screen.findByRole('button', { name: 'Ajouter une entrée' }));
    await userEvent.type(screen.getByLabelText('Nom de l’outil'), 'Outil fictif');
    await userEvent.type(screen.getByLabelText('À quoi il sert'), 'Trier');
    await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Ajouter' }));
    await waitFor(() => expect(toast[genre]).toHaveBeenCalledWith(message));
  });

  it('n’offre pas le bouton sans le droit', async () => {
    await renderScreen(<AiActRegisterPage />, {
      handlers: [getJson('/ai-act/register', { data: [] }), http.get(apiUrl('/auth/me'), () => HttpResponse.json({ roles: ['viewer'], permissions: [] }))],
    });
    await waitFor(() => expect(screen.queryByRole('button', { name: 'Ajouter une entrée' })).toBeNull());
  });
});
