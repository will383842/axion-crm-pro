/** U4 (recette du 25/12/2026) : le lien du dossier d'une demande d'accès se voit, se copie, se refait ; un échec laisse la demande ouverte. */
import { afterEach, describe, expect, it, vi } from 'vitest';
import { fireEvent, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

import { RgpdRequestsPage } from '@/features/rgpd/RgpdRequestsPage';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, getJson, http, HttpResponse, ME_FIXTURE } from '../msw/handlers';

const ADRESSE = 'zz.acces@zz-rgpd.example.invalid';
const DANS_7_JOURS = new Date(Date.now() + 7 * 86_400_000).toISOString();

async function monter(initial: 'pending' | 'done', type = 'access', permissions = ['rgpd.view', 'rgpd.handle'], expire = DANS_7_JOURS) {
  const etat = { status: initial as string, traiter: 0, lien: 0, enPanne: false };
  const demande = () => ({ id: 5, type, status: etat.status, subject_email: ADRESSE, requested_at: '2026-12-20T08:00:00Z', processed_at: null, metadata: {}, export_expires_at: etat.status === 'done' ? expire : null });
  const panne = (message: string) => HttpResponse.json({ error: 'dossier_non_fabrique', message }, { status: 503 });
  await renderScreen(<RgpdRequestsPage />, {
    path: '/rgpd/requests',
    handlers: [
      getJson('/auth/me', { ...ME_FIXTURE, roles: [], permissions }),
      http.get(apiUrl('/rgpd/requests'), () => HttpResponse.json({ data: [demande()] })),
      http.post(apiUrl('/rgpd/requests/5/process'), () => {
        etat.traiter++;
        if (etat.enPanne) return panne('Le dossier n’a pas pu être fabriqué. La demande reste ouverte.');
        etat.status = 'done';
        return HttpResponse.json({ request: demande(), result: { token: 'v1.premier', expires_at: DANS_7_JOURS, size: 10 } });
      }),
      http.post(apiUrl('/rgpd/requests/5/lien'), () => {
        etat.lien++;
        if (etat.enPanne) return panne('Le nouveau lien n’a pas pu être fabriqué. L’ancien n’a pas changé.');
        return HttpResponse.json({ request: demande(), result: { token: 'v1.second', expires_at: DANS_7_JOURS, size: 10 } });
      }),
    ],
  });
  return etat;
}

async function traiter(user: ReturnType<typeof userEvent.setup>) {
  const bouton = await screen.findByRole('button', { name: 'Traiter' });
  await waitFor(() => expect(bouton).toBeEnabled());
  await user.click(bouton);
  await user.click(screen.getByRole('button', { name: 'Marquer comme traitée' }));
}

afterEach(() => vi.restoreAllMocks());

describe('Demandes RGPD : remettre le dossier', () => {
  it.each(['access', 'portability'])('%s : l’écran montre le lien, à qui le donner, sa durée, et le copie au clavier', async (type) => {
    const user = userEvent.setup();
    await monter('pending', type);
    await traiter(user);

    const fenetre = within(await screen.findByRole('dialog', { name: 'Le dossier est prêt' }));
    const champ = fenetre.getByRole<HTMLInputElement>('textbox', { name: 'Lien du dossier' });
    expect(champ.value).toBe(apiUrl('/rgpd/export/v1.premier'));
    expect(fenetre.getByText(ADRESSE)).toBeVisible();
    expect(fenetre.getByText(/pendant 7 jours, jusqu’au/)).toBeVisible();
    expect(fenetre.getByText(/ne sera plus affiché/)).toBeVisible();
    expect(fenetre.getByText(/Le CRM n’envoie rien/)).toBeVisible();

    fenetre.getByRole('button', { name: 'Copier' }).focus();
    await user.keyboard('{Enter}');
    expect(await fenetre.findByText('Lien copié.')).toBeVisible();
    expect(await navigator.clipboard.readText()).toBe(champ.value);

    await user.click(fenetre.getByRole('button', { name: /fermer$/ }));
    expect(screen.queryByRole('dialog')).toBeNull();
    expect(document.body.innerHTML).not.toContain('v1.premier');
  });

  it('copie refusée par le navigateur : le lien est sélectionné et l’écran le dit', async () => {
    const user = userEvent.setup();
    await monter('pending');
    await traiter(user);
    const champ = await screen.findByRole<HTMLInputElement>('textbox', { name: 'Lien du dossier' });
    vi.spyOn(navigator.clipboard, 'writeText').mockRejectedValue(new Error('refusé'));
    await user.click(screen.getByRole('button', { name: 'Copier' }));
    expect(await screen.findByText(/Copie impossible/)).toBeVisible();
    expect(champ).toHaveFocus();
    expect(champ.selectionEnd).toBe(champ.value.length);
  });

  it('dossier non fabriqué : la fenêtre le dit, aucun lien, la demande reste à traiter', async () => {
    const user = userEvent.setup();
    const etat = await monter('pending');
    etat.enPanne = true;
    await traiter(user);
    expect(await screen.findByRole('alert')).toHaveTextContent('La demande reste ouverte');
    expect(screen.queryByRole('textbox', { name: 'Lien du dossier' })).toBeNull();
    expect(screen.getByText('En attente')).toBeInTheDocument();

    etat.enPanne = false;
    await user.click(screen.getByRole('button', { name: 'Marquer comme traitée' }));
    expect(await screen.findByRole('textbox', { name: 'Lien du dossier' })).toBeVisible();
  });

  it('double clic : une seule demande part', async () => {
    const user = userEvent.setup();
    const etat = await monter('pending');
    const bouton = await screen.findByRole('button', { name: 'Traiter' });
    await waitFor(() => expect(bouton).toBeEnabled());
    await user.click(bouton);
    // Deux clics dans la même tâche : le bouton n'a pas encore eu le temps de se griser.
    const marquer = screen.getByRole('button', { name: 'Marquer comme traitée' });
    fireEvent.click(marquer);
    fireEvent.click(marquer);
    await screen.findByRole('textbox', { name: 'Lien du dossier' });
    expect(etat.traiter).toBe(1);

    await user.click(screen.getByRole('button', { name: /fermer$/ }));
    await user.click(await screen.findByRole('button', { name: 'Refaire le lien' }));
    const refaire = screen.getByRole('button', { name: 'Fabriquer un nouveau lien' });
    fireEvent.click(refaire);
    fireEvent.click(refaire);
    await screen.findByRole('textbox', { name: 'Lien du dossier' });
    expect(etat.lien).toBe(1);
  });

  it('lien perdu : « Refaire le lien » prévient que l’ancien s’arrête, puis montre le nouveau', async () => {
    const user = userEvent.setup();
    const etat = await monter('done');
    const bouton = await screen.findByRole('button', { name: 'Refaire le lien' });
    await waitFor(() => expect(bouton).toBeEnabled());
    expect(screen.getByText(/Lien valable jusqu’au/)).toBeInTheDocument();
    await user.click(bouton);
    expect(screen.getByText(/L’ancien lien cessera de marcher/)).toBeVisible();
    expect(etat.lien).toBe(0);

    etat.enPanne = true;
    await user.click(screen.getByRole('button', { name: 'Fabriquer un nouveau lien' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('L’ancien n’a pas changé');
    etat.enPanne = false;
    await user.click(screen.getByRole('button', { name: 'Fabriquer un nouveau lien' }));
    expect((await screen.findByRole<HTMLInputElement>('textbox', { name: 'Lien du dossier' })).value).toBe(apiUrl('/rgpd/export/v1.second'));
  });

  it('un lien expiré le dit ; un compte qui n’est pas propriétaire ne peut pas le refaire', async () => {
    await monter('done', 'access', ['rgpd.view'], '2026-01-01T00:00:00Z');
    expect(await screen.findByText('Lien expiré')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Refaire le lien' })).toBeDisabled();
  });

  it('un effacement traité ne propose aucun lien', async () => {
    await monter('done', 'erasure');
    await screen.findByText(ADRESSE);
    expect(screen.queryByRole('button', { name: 'Refaire le lien' })).toBeNull();
  });
});
