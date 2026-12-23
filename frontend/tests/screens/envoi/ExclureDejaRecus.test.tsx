/** « Exclure ceux qui ont déjà reçu » : case de l'assistant (campagne neuve) et compteur à l'écran de la campagne. */
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse } from 'msw';
import { CampagnesPage } from '@/features/envoi/campagnes/CampagnesPage';
import { NouvelleCampagnePage } from '@/features/envoi/campagnes/NouvelleCampagnePage';
import { CampagneSuiviPage } from '@/features/envoi/campagnes/CampagneSuiviPage';
import { handlers, ficheDemo } from '@/demo/handlers/envoi/campagnes.handlers';
import { handlers as handlersCreation } from '@/demo/handlers/envoi/creation.handlers';
import { demoDb } from '@/demo/base';
import { SAISIE_INITIALE, contenuEtape, saisieDepuis } from '@/features/envoi/creation/saisie';
import type { Brouillon } from '@/features/envoi/creation/api';
import { renderScreen } from '../../helpers/renderScreen';

const PHRASE = 'Même si la case est décochée, une personne ne reçoit jamais deux fois exactement le même message.';
const LANDING = ['/envoi/campagnes', '/envoi/campagnes/nouvelle', '/envoi/campagnes/$campagneId'];

beforeEach(() => { demoDb.reinitialiser(); });

const brouillon = (contenu: Record<string, unknown>) => ({ id: 'b', nom: 'B', etapes_faites: [1], contenu }) as unknown as Brouillon;

describe('case « déjà reçu » de l’assistant', () => {
  it('cochée par défaut ; rien n’est envoyé tant que la personne n’y touche pas', () => {
    expect(SAISIE_INITIALE.exclureDejaRecus).toBe(true);
    expect(contenuEtape(1, SAISIE_INITIALE)).not.toHaveProperty('exclure_deja_recus');
  });

  it('décochée puis recochée : la valeur part à l’étape 1 ; un brouillon décoché reste décoché', () => {
    expect(contenuEtape(1, { ...SAISIE_INITIALE, exclureDejaRecus: false, exclureModifie: true })).toMatchObject({ exclure_deja_recus: false });
    expect(contenuEtape(1, { ...SAISIE_INITIALE, exclureDejaRecus: true, exclureModifie: true })).toMatchObject({ exclure_deja_recus: true });
    expect(saisieDepuis(brouillon({ exclure_deja_recus: false })).exclureDejaRecus).toBe(false);
    expect(saisieDepuis(brouillon({})).exclureDejaRecus).toBe(true);
  });
});

async function monter(dejaRecu: number | undefined) {
  const id = demoDb.campagnes.tous()[0]!.id;
  const base = ficheDemo(demoDb.campagnes.trouver(id)!);
  const fiche = { ...base, preparation: { etat: 'terminee', motif: null, inscrits: 10, membres: 12, ...(dejaRecu ? { deja_recu: dejaRecu } : {}) } };
  await renderScreen(<CampagneSuiviPage />, {
    path: '/envoi/campagnes/$campagneId',
    url: `/envoi/campagnes/${id}`,
    handlers: [http.get(`*/envoi/campagnes/${id}`, () => HttpResponse.json(fiche)), ...handlers],
    landingRoutes: LANDING.slice(0, 2),
  });
  await screen.findByRole('heading', { level: 1 });
}

describe('écran de la campagne — compteur « déjà reçu »', () => {
  it('affiche le nombre de personnes écartées', async () => {
    await monter(2);
    expect(await screen.findByTestId('bandeau-deja-recu')).toHaveTextContent('Ont déjà reçu ce message : 2 personnes, écartées de la préparation.');
  });

  it('n’affiche rien quand personne n’est écarté', async () => {
    await monter(undefined);
    await screen.findByRole('heading', { level: 2, name: 'Compteurs réels' }).catch(() => undefined);
    expect(screen.queryByTestId('bandeau-deja-recu')).not.toBeInTheDocument();
  });
});

describe('démo : campagne préparée, copie décochée', () => {
  it('une campagne de démo montre le compteur ; les désinscrits n’y sont pas mélangés', () => {
    expect(ficheDemo(demoDb.campagnes.trouver('cmp-11')!).preparation).toMatchObject({ deja_recu: 12, membres: 76, inscrits: 64 });
    expect(ficheDemo(demoDb.campagnes.trouver('cmp-01')!).preparation).not.toHaveProperty('deja_recu');
  });
});

describe('la phrase « jamais deux fois » et le clavier', () => {
  it('assistant : la case est cochée, décrite par la phrase, se décoche à la barre d’espace, et l’étape 1 envoie le choix', async () => {
    const user = userEvent.setup();
    let corps: Record<string, unknown> | null = null;
    const espion = http.put('*/envoi/brouillons/:id/etapes/1', async ({ request }) => { corps = (await request.clone().json()) as Record<string, unknown>; });
    const chemin = '/envoi/campagnes/nouvelle';
    await renderScreen(<NouvelleCampagnePage />, { path: chemin, url: `${chemin}?etiquette=salon-artisans-2026`, handlers: [espion, ...handlersCreation], landingRoutes: ['/envoi/campagnes/$campagneId'] });
    const case_ = await screen.findByRole('checkbox', { name: 'Exclure ceux qui ont déjà reçu le premier message' });
    expect(case_).toBeChecked();
    expect(case_).toHaveAccessibleDescription(PHRASE);
    case_.focus();
    await user.keyboard(' ');
    expect(case_).not.toBeChecked();
    expect(case_).toHaveFocus();
    const suite = screen.getByRole('button', { name: /Continuer : message/ });
    await waitFor(() => { expect(suite).toBeEnabled(); });
    await user.click(suite);
    await vi.waitFor(() => { expect(corps).toMatchObject({ exclure_deja_recus: false }); });
  });

  it('dupliquer : même phrase ; une copie décochée sans les messages rouvre l’assistant avec la case décochée', async () => {
    const user = userEvent.setup();
    await renderScreen(<CampagnesPage />, { path: '/envoi/campagnes', url: '/envoi/campagnes', handlers, landingRoutes: LANDING.slice(1) });
    const ligne = await screen.findByRole('row', { name: /Clubs d’entreprises Savoie/ });
    await user.click(within(ligne).getByRole('button', { name: /^Dupliquer/ }));
    const dialogue = await screen.findByRole('dialog');
    const case_ = within(dialogue).getByRole('checkbox', { name: 'Exclure ceux qui ont déjà reçu' });
    expect(case_).toHaveAccessibleDescription(PHRASE);
    await user.click(case_);
    await user.click(within(dialogue).getByRole('checkbox', { name: 'Garder les messages' }));
    const avant = demoDb.campagnes.compter();
    await user.click(within(dialogue).getByRole('button', { name: /Créer la copie/ }));
    await waitFor(() => { expect(demoDb.campagnes.compter()).toBe(avant + 1); });
    const copie = demoDb.campagnes.tous().find((c) => c.nom === 'Clubs d’entreprises Savoie (copie)')!;

    cleanup();
    const chemin = '/envoi/campagnes/nouvelle';
    await renderScreen(<NouvelleCampagnePage />, { path: chemin, url: `${chemin}?brouillon=${copie.id}`, handlers: handlersCreation, landingRoutes: ['/envoi/campagnes/$campagneId'] });
    expect(await screen.findByRole('checkbox', { name: 'Exclure ceux qui ont déjà reçu le premier message' })).not.toBeChecked();
  });
});
