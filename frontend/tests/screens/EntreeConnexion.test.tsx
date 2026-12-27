/** `/login` : la vérification de session est annulée dès que la personne envoie le formulaire ou quitte l'écran. Données inventées. */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { EntreeConnexion } from '@/features/auth/EntreeConnexion';
import { api } from '@/lib/api';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, http, HttpResponse, postJson } from '../msw/handlers';
import { server } from '../msw/server';

beforeEach(() => { window.sessionStorage.clear(); });
afterEach(() => { vi.restoreAllMocks(); });

/** « /auth/me » ne répond qu'à l'appel de `repondre`. `signaux` : ceux que la vérification a passés à ses lectures. */
function verificationLente() {
  let repondre = () => {};
  const attente = new Promise<void>((ok) => { repondre = ok; });
  let recu = false;
  let droitsLus = 0;
  server.use(
    http.get(apiUrl('/auth/me'), async () => { recu = true; await attente; return HttpResponse.json({ user: { id: 'u1' }, roles: ['owner'] }); }),
    http.get(apiUrl('/config/features'), () => { droitsLus += 1; return HttpResponse.json({ console_v2: true }); }),
  );
  const lectures = vi.spyOn(api, 'get');
  return {
    signal: () => lectures.mock.calls.find(([url]) => url === '/auth/me')?.[1]?.signal as AbortSignal | undefined,
    demandee: () => waitFor(() => { expect(recu).toBe(true); }),
    droitsLus: () => droitsLus,
    repondre: () => act(async () => { repondre(); await new Promise((r) => { setTimeout(r, 200); }); }),
  };
}

const monter = () => renderScreen(<EntreeConnexion />, {
  path: '/login',
  outsideLayout: true,
  landingRoutes: ['/', '/companies'],
  handlers: [postJson('/auth/login', { requires_2fa: false })],
});

describe('/login : la vérification de session ne survit pas à l’écran', () => {
  it('connexion réussie pendant la vérification : elle est annulée et la page retenue reste affichée', async () => {
    window.sessionStorage.setItem('axion-crm:page-demandee', '/companies?page=3');
    const verification = verificationLente();
    const vue = await monter();
    await verification.demandee();
    expect(verification.signal()?.aborted).toBe(false);

    const user = userEvent.setup();
    await user.type(screen.getByLabelText('Adresse e-mail'), 'demo@example.test');
    await user.type(screen.getByLabelText('Mot de passe'), 'demo');
    await user.click(screen.getByRole('button', { name: 'Se connecter' }));
    expect(verification.signal()?.aborted).toBe(true);
    await waitFor(() => { expect(vue.router.state.location.href).toBe('/companies?page=3'); });

    await verification.repondre();
    expect(vue.router.state.location.href).toBe('/companies?page=3');
    expect(verification.droitsLus()).toBe(0);
  });

  it('écran démonté avant la réponse : la vérification est annulée et ne mène nulle part', async () => {
    const verification = verificationLente();
    const vue = await monter();
    await verification.demandee();
    vue.unmount();
    expect(verification.signal()?.aborted).toBe(true);

    await verification.repondre();
    expect(vue.router.state.location.pathname).toBe('/login');
    expect(verification.droitsLus()).toBe(0);
  });
});
