/** Trop d'essais : l'écran le dit, sans dire si le compte existe. Données fictives. */
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

import { PasswordResetPage } from '@/features/auth/PasswordResetPage';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, http, HttpResponse } from '../msw/handlers';

const toasts = vi.hoisted(() => ({ success: vi.fn(), error: vi.fn() }));
vi.mock('sonner', () => ({ toast: toasts }));
beforeEach(() => { vi.clearAllMocks(); });

const demander = async (statut: number) => {
  await renderScreen(<PasswordResetPage />, { path: '/password-reset', handlers: [http.post(apiUrl('/auth/password/forgot'), () => new HttpResponse(null, { status: statut }))] });
  await userEvent.type(await screen.findByLabelText('Adresse e-mail'), 'personne@exemple.test');
  await userEvent.click(screen.getByRole('button', { name: 'Envoyer le lien' }));
  await waitFor(() => expect(toasts.error).toHaveBeenCalled());
  return toasts.error.mock.calls[0]?.[0] as string;
};

describe('mot de passe oublié', () => {
  it('429 : trop d’essais, attendre', async () => {
    expect(await demander(429)).toBe('Trop d’essais. Attendez quelques minutes, puis recommencez.');
  });

  it('autre panne : le lien n’a pas pu être envoyé', async () => {
    expect(await demander(500)).toBe('Le lien n’a pas pu être envoyé. Réessayez dans un instant.');
  });
});
