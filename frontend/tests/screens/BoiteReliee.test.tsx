/** ÉCRAN « Ma boîte e-mail » (EM-16) — `src/features/settings/BoiteReliee.tsx`. Données fictives. */
import { describe, it, expect } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse } from 'msw';

import { BoiteReliee } from '@/features/settings/BoiteReliee';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl } from '../msw/handlers';

const URL_BOITE = apiUrl('/compte/boite');
const SECRET = 'zz-secret-fictif';
const boite = (plus: object = {}) => ({
  adresse: 'moi@zz-boite.test', hote: 'imappro.zoho.eu', avec_texte: false, etat: 'branchee', point_rouge: false,
  branchee_le: '2026-12-20T10:00:00+00:00', derniere_lecture_le: '2026-12-21T10:00:00+00:00', ...plus,
});
const rendu = (b: object | null, disponible = true) => HttpResponse.json({ data: { disponible, boite: b } });

describe('Ma boîte e-mail', () => {
  it('éteinte et sans boîte : rien ne s’affiche', async () => {
    let lu = 0;
    await renderScreen(<BoiteReliee />, { path: '/compte', handlers: [http.get(URL_BOITE, () => { lu++; return rendu(null, false); })] });
    await waitFor(() => expect(lu).toBe(1));
    expect(screen.queryByText('Ma boîte e-mail')).toBeNull();
  });

  it('brancher : envoie la saisie, texte non coché par défaut, et n’affiche plus le mot de passe', async () => {
    const user = userEvent.setup();
    let envoye: unknown = null;
    const { container } = await renderScreen(<BoiteReliee />, {
      path: '/compte',
      handlers: [
        http.get(URL_BOITE, () => rendu(null)),
        http.post(URL_BOITE, async ({ request }) => { envoye = await request.json(); return rendu(boite()); }),
      ],
    });
    await user.selectOptions(await screen.findByLabelText('Votre messagerie'), 'imappro.zoho.eu');
    await user.type(screen.getByLabelText('Votre adresse e-mail'), 'moi@zz-boite.test');
    await user.type(screen.getByLabelText(/^Mot de passe d’application/), SECRET);
    expect(screen.getByRole('checkbox')).not.toBeChecked();
    await user.click(screen.getByRole('button', { name: 'Brancher ma boîte' }));
    expect(await screen.findByText('Branchée')).toBeVisible();
    expect(envoye).toEqual({ hote: 'imappro.zoho.eu', adresse: 'moi@zz-boite.test', mot_de_passe: SECRET, avec_texte: false });
    expect(container.innerHTML).not.toContain(SECRET);
  });

  it('un refus du serveur est dit, et le mot de passe est vidé', async () => {
    const user = userEvent.setup();
    await renderScreen(<BoiteReliee />, {
      path: '/compte',
      handlers: [
        http.get(URL_BOITE, () => rendu(null)),
        http.post(URL_BOITE, () => HttpResponse.json({ error: 'indisponible', message: 'Cette fonction n’est pas encore ouverte.' }, { status: 503 })),
      ],
    });
    await user.type(await screen.findByLabelText('Votre adresse e-mail'), 'moi@zz-boite.test');
    const champ = screen.getByLabelText(/^Mot de passe d’application/);
    await user.type(champ, SECRET);
    await user.click(screen.getByRole('button', { name: 'Brancher ma boîte' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('pas encore ouverte');
    expect(champ).toHaveValue('');
  });

  it('mot de passe refusé : point rouge, nouvelle saisie, aucun bouton « Réessayer »', async () => {
    await renderScreen(<BoiteReliee />, { path: '/compte', handlers: [http.get(URL_BOITE, () => rendu(boite({ etat: 'mot_de_passe_refuse', point_rouge: true })))] });
    expect(await screen.findByText('Mot de passe refusé')).toBeVisible();
    expect(screen.getByRole('button', { name: 'Enregistrer le mot de passe' })).toBeVisible();
    expect(screen.queryByRole('button', { name: /Réessayer|Lire maintenant/ })).toBeNull();
    expect(screen.queryByLabelText('Votre adresse e-mail')).toBeNull();
  });

  it('en panne : « Réessayer » demande une lecture', async () => {
    const user = userEvent.setup();
    await renderScreen(<BoiteReliee />, {
      path: '/compte',
      handlers: [
        http.get(URL_BOITE, () => rendu(boite({ etat: 'en_panne', point_rouge: true }))),
        http.post(apiUrl('/compte/boite/lire'), () => rendu(boite())),
      ],
    });
    expect(await screen.findByText('Ne répond pas')).toBeVisible();
    await user.click(screen.getByRole('button', { name: 'Réessayer' }));
    expect(await screen.findByText('Branchée')).toBeVisible();
  });

  it('débrancher : demande confirmation, possible même fonction éteinte', async () => {
    const user = userEvent.setup();
    let retraits = 0;
    await renderScreen(<BoiteReliee />, {
      path: '/compte',
      handlers: [http.get(URL_BOITE, () => rendu(boite(), false)), http.delete(URL_BOITE, () => { retraits++; return rendu(null, false); })],
    });
    await user.click(await screen.findByRole('button', { name: 'Débrancher' }));
    const dialogue = await screen.findByRole('dialog');
    expect(retraits).toBe(0);
    await user.click(within(dialogue).getByRole('button', { name: 'Oui, débrancher' }));
    await waitFor(() => expect(screen.queryByText('Ma boîte e-mail')).toBeNull());
    expect(retraits).toBe(1);
  });
});
