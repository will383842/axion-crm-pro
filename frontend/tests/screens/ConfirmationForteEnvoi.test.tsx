/**
 * ENV-L4B — un geste d'envoi refusé faute de confirmation ouvre la fenêtre de code, puis LA MÊME requête repart avec le code en en-tête.
 */
import { describe, it, expect } from 'vitest';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse } from 'msw';

import { ConfirmationForte } from '@/features/settings/securite/ConfirmationForte';
import { api } from '@/lib/api';
import { apiUrl } from '../msw/handlers';
import { server } from '../msw/server';

const CHEMIN = '/envoi/campagnes/7/lancer';

/** Serveur factice : n'accepte que « 123456 ». Rend les requêtes vues (clé de rejeu, code). */
function serveur(methode: 'totp' | 'email' = 'totp') {
  const vues: (string | null)[][] = [];
  server.use(
    http.post(apiUrl(CHEMIN), ({ request }) => {
      const code = request.headers.get('X-Code-Confirmation');
      vues.push([request.headers.get('Idempotency-Key'), code]);
      if (code === '123456') return HttpResponse.json({ statut: 'en_cours' });
      const error = code === null ? 'confirmation_requise' : 'confirmation_refusee';
      return HttpResponse.json({ error, message: code === null ? 'Confirmez ce geste.' : 'Code incorrect.', methode }, { status: 403 });
    }),
  );
  return vues;
}
const lancer = () => api.post<{ statut: string }>(CHEMIN, undefined, { headers: { 'Idempotency-Key': 'cle-0001' } });

describe('Confirmation forte des gestes d’envoi', () => {
  it('demande le code, le redemande s’il est faux, puis rejoue la même requête', async () => {
    const user = userEvent.setup();
    const vues = serveur();
    render(<ConfirmationForte />);
    const reponse = lancer();
    for (const [message, code] of [['Confirmez ce geste.', '000000'], ['Code incorrect.', '123456']] as const) {
      await screen.findByText(message);
      expect(screen.queryByRole('button', { name: /par e-mail/ })).toBeNull();
      await user.type(screen.getByRole('textbox'), code);
      await user.click(screen.getByRole('button', { name: 'Confirmer' }));
    }
    expect((await reponse).data.statut).toBe('en_cours');
    expect(vues).toEqual([['cle-0001', null], ['cle-0001', '000000'], ['cle-0001', '123456']]);
    expect(screen.queryByRole('dialog')).toBeNull();
  });

  it('annuler : le refus du serveur remonte à l’écran, rien n’est rejoué', async () => {
    const user = userEvent.setup();
    const vues = serveur('email');
    render(<ConfirmationForte />);
    const issue = lancer().then(() => 'passé', (e: { response?: { data?: { error?: string } } }) => e.response?.data?.error);
    expect(await screen.findByRole('button', { name: /Envoyer le code par e-mail/ })).toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: 'Annuler' }));
    expect(await issue).toBe('confirmation_requise');
    await waitFor(() => expect(vues).toHaveLength(1));
  });
});
