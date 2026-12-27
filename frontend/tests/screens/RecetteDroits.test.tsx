/**
 * Recette V3-V4, D10 et D11 : l'organisation obligatoire et le vrai motif d'un refus ; les gestes sans le droit grisés avec la raison,
 * et une consigne claire pour un STOP. Données FICTIVES (jeu de démo, dépôt public).
 */
import { beforeEach, describe, expect, it } from 'vitest';
import { cleanup, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse, type HttpHandler } from 'msw';

import { demoDb } from '@/demo/base';
import { ficheDemo, handlers as campagnes } from '@/demo/handlers/envoi/campagnes.handlers';
import { handlers as reponses } from '@/demo/handlers/envoi/reponses.handlers';
import { api } from '@/demo/outils';
import { CampagneSuiviPage } from '@/features/envoi/campagnes/CampagneSuiviPage';
import { ReponsesARattacherPage } from '@/features/envoi/reponses/ReponsesARattacherPage';
import { ReponsesPage } from '@/features/envoi/reponses/ReponsesPage';
import { renderScreen } from '../helpers/renderScreen';
import { getJson } from '../msw/handlers';

beforeEach(() => demoDb.reinitialiser());

const moi = (permissions: string[]) => getJson('/auth/me', { user: { id: 'u', totp_enabled_at: '2026-12-01' }, roles: [], permissions });
const PROPRIETAIRE = ['companies.view', 'users.manage', 'workspaces.manage'];
const ADMINISTRATEUR = ['companies.view', 'users.manage'];

const aRattacher = (h: HttpHandler[] = []) => renderScreen(<ReponsesARattacherPage />, { path: '/envoi/reponses/a-rattacher', url: '/envoi/reponses/a-rattacher', handlers: [...h, ...reponses, moi(PROPRIETAIRE)] });
const lesReponses = (permissions: string[], h: HttpHandler[] = []) => renderScreen(<ReponsesPage />, { path: '/envoi/reponses', url: '/envoi/reponses', handlers: [...h, ...reponses, moi(permissions)] });
const carte = () => screen.findByRole('article', { name: /p\.morin@boulangerie/ });

async function ouvrirFiche(user: ReturnType<typeof userEvent.setup>) {
  await user.click(within(await carte()).getByRole('button', { name: 'Créer une nouvelle fiche dans le CRM' }));
  return screen.findByRole('dialog');
}

async function ouvrirPaul(user: ReturnType<typeof userEvent.setup>) {
  const liste = await screen.findByRole('list', { name: 'Réponses à traiter' });
  await user.click(await within(liste).findByRole('button', { name: /Paul Morin/ }));
  return screen.findByRole('article', { name: /Réponse de Paul Morin/ });
}

describe('D10 : créer une fiche depuis « À rattacher »', () => {
  it('l’organisation est marquée obligatoire', async () => {
    const user = userEvent.setup();
    await aRattacher();
    expect(within(await ouvrirFiche(user)).getByRole('textbox', { name: 'Organisation' })).toBeRequired();
  });

  it('un refus dit sa vraie raison et propose un chemin quand l’organisation est inconnue', async () => {
    const user = userEvent.setup();
    const raison = 'Indiquez une organisation déjà connue : la création d’une organisation n’est pas possible depuis cet écran.';
    await aRattacher([http.post(api('/envoi/reponses/:id/creer-fiche'), () => HttpResponse.json({ error: 'validation', message: raison }, { status: 422 }))]);
    const dialogue = await ouvrirFiche(user);
    await user.click(within(dialogue).getByRole('button', { name: 'Créer la fiche' }));
    const alerte = await within(dialogue).findByRole('alert');
    expect(alerte).toHaveTextContent(raison);
    expect(alerte).not.toHaveTextContent('Vérifiez les champs');
    expect(within(alerte).getByRole('link', { name: /Chercher dans Entreprises/ })).toHaveAttribute('href', expect.stringMatching(/^\/companies/));
  });
});

describe('D11 : un geste sans le droit est grisé avec la raison', () => {
  async function campagne(permissions: string[], statut: string) {
    const fiche = ficheDemo(demoDb.campagnes.trouver('cmp-01')!);
    await renderScreen(<CampagneSuiviPage />, {
      path: '/envoi/campagnes/$campagneId', url: '/envoi/campagnes/cmp-01', landingRoutes: ['/envoi/campagnes'],
      handlers: [getJson('/envoi/campagnes/cmp-01', { ...fiche, campagne: { ...fiche.campagne, statut } }), ...campagnes, moi(permissions)],
    });
  }

  it('campagne : l’administrateur voit les gestes grisés, avec la raison ; le propriétaire les a actifs', async () => {
    await campagne(ADMINISTRATEUR, 'en_pause');
    await waitFor(() => expect(screen.getByRole('button', { name: 'Reprendre' })).toBeDisabled());
    for (const nom of ['Changer la date', 'Dupliquer', 'Terminer', 'Arrêter']) expect(screen.getByRole('button', { name: nom })).toBeDisabled();
    expect(screen.getByRole('button', { name: 'Arrêter' })).toHaveAccessibleDescription(/propriétaire/);
    cleanup();
    await campagne(PROPRIETAIRE, 'en_pause');
    expect(await screen.findByRole('button', { name: 'Arrêter' })).toBeEnabled();
  });

  it('STOP sans le droit : la consigne est immédiate, sans « Confirmer » ni « Réessayez »', async () => {
    const user = userEvent.setup();
    await lesReponses(ADMINISTRATEUR);
    const detail = await ouvrirPaul(user);
    await waitFor(() => expect(within(detail).getByRole('button', { name: 'Intéressé' })).toBeDisabled());
    await user.click(within(detail).getByRole('button', { name: /STOP/ }));
    const dialogue = await screen.findByRole('dialog');
    expect(dialogue).toHaveTextContent(/Prévenez tout de suite le propriétaire/);
    expect(dialogue).not.toHaveTextContent(/Réessayez/i);
    expect(within(dialogue).queryByRole('button', { name: /Confirmer/ })).not.toBeInTheDocument();
  });

  it('STOP refusé par le serveur (403) : la même consigne, jamais « Réessayez »', async () => {
    const user = userEvent.setup();
    await lesReponses(PROPRIETAIRE, [http.post(api('/envoi/reponses/:id/classer'), () => HttpResponse.json({ message: 'This action is unauthorized.' }, { status: 403 }))]);
    const detail = await ouvrirPaul(user);
    await user.click(within(detail).getByRole('button', { name: /STOP/ }));
    await user.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Confirmer le STOP' }));
    await waitFor(() => expect(document.body).toHaveTextContent(/Prévenez tout de suite le propriétaire/));
    expect(document.body).not.toHaveTextContent(/cette personne n’est pas encore à l’écart\. Réessayez/);
  });
});
