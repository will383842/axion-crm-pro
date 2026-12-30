/** Règles de prudence : les deux délais entre deux campagnes (0 à 365 jours, avec confirmation). Données fictives. */
import { describe, expect, it } from 'vitest';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse } from 'msw';

import { ReglesPrudencePage } from '@/features/envoi/reglages/ReglesPrudencePage';
import { renderScreen } from '../../helpers/renderScreen';

const REGLES = {
  pause_si_refus_pct: 2,
  pause_si_plaintes_pour_mille: 1,
  test_du_matin_bloquant: true,
  frein_reponses_par_jour: 15,
  pression_max_par_organisation_30j: 3,
  delai_recontact_jours: 60,
  delai_entreprise_jours: 90,
  heure_de: '09:00',
  heure_a: '17:30',
  jours_ouvres_seulement: true,
};

function ouvrir(corps: unknown[] = [], regles: Record<string, unknown> = REGLES) {
  return renderScreen(<ReglesPrudencePage />, {
    path: '/envoi/reglages/regles',
    url: '/envoi/reglages/regles',
    handlers: [
      http.get('*/envoi/reglages/regles', () => HttpResponse.json(regles)),
      http.put('*/envoi/reglages/delais', async ({ request }) => {
        const c = (await request.json()) as { delai_entreprise_jours: number; delai_personne_jours: number };
        corps.push(c);
        return HttpResponse.json({ ...regles, delai_entreprise_jours: c.delai_entreprise_jours, delai_recontact_jours: c.delai_personne_jours });
      }),
      http.put('*/envoi/reglages/regles', async ({ request }) => {
        const c = await request.json();
        corps.push(c);
        return HttpResponse.json(c);
      }),
    ],
  });
}

describe('Délais entre deux campagnes', () => {
  const entreprise = () => screen.findByRole('spinbutton', { name: /même entreprise/i });
  const personne = () => screen.getByRole('spinbutton', { name: /même personne/i });
  const bouton = () => screen.getByRole('button', { name: 'Enregistrer les délais' });

  it('affiche les deux délais appliqués, tels que le serveur les donne', async () => {
    await ouvrir();
    expect(await entreprise()).toHaveValue(90);
    expect(personne()).toHaveValue(60);
    expect(bouton()).toBeDisabled();
  });

  it('refuse hors de 0 à 365 et un champ vidé (jamais converti en 0)', async () => {
    const user = userEvent.setup();
    await ouvrir();
    const champ = await entreprise();
    for (const faux of ['366', '-1', '1.5']) {
      await user.clear(champ);
      await user.type(champ, faux);
      expect(bouton()).toBeDisabled();
    }
    await user.clear(champ);
    expect(bouton()).toBeDisabled();
    expect(screen.getByRole('alert')).toHaveTextContent('de 0 à 365 jours');
  });

  it('demande confirmation, puis enregistre une baisse comme une hausse', async () => {
    const user = userEvent.setup();
    const corps: unknown[] = [];
    await ouvrir(corps);
    const champ = await entreprise();
    await user.clear(champ);
    await user.type(champ, '0');
    await user.click(bouton());
    const fenetre = await screen.findByRole('dialog');
    expect(fenetre).toHaveTextContent('Même entreprise : 90 jours → aucun délai');
    expect(fenetre).toHaveTextContent(/plus tôt/);
    expect(corps).toHaveLength(0);
    await user.click(within(fenetre).getByRole('button', { name: 'Confirmer' }));
    expect(await screen.findByText('Délais enregistrés.')).toBeVisible();
    expect(corps).toEqual([{ delai_entreprise_jours: 0, delai_personne_jours: 60 }]);
  });

  it('annuler la confirmation n’enregistre rien', async () => {
    const user = userEvent.setup();
    const corps: unknown[] = [];
    await ouvrir(corps);
    await entreprise();
    await user.clear(personne());
    await user.type(personne(), '120');
    await user.click(bouton());
    await user.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Annuler' }));
    expect(screen.queryByRole('dialog')).toBeNull();
    expect(corps).toHaveLength(0);
  });

  it('les autres règles s’enregistrent sans envoyer de délai', async () => {
    const user = userEvent.setup();
    const corps: unknown[] = [];
    await ouvrir(corps, { ...REGLES, delai_recontact_jours: 0, delai_entreprise_jours: 0 });
    expect(await entreprise()).toHaveValue(0);
    const pression = screen.getByRole('spinbutton', { name: /messages par organisation/i });
    await user.clear(pression);
    await user.type(pression, '2');
    await user.click(screen.getByRole('button', { name: 'Enregistrer' }));
    expect(await screen.findByRole('status')).toHaveTextContent(/enregistré/i);
    expect(corps[0]).toMatchObject({ pression_max_par_organisation_30j: 2 });
    expect(corps[0]).not.toHaveProperty('delai_recontact_jours');
    expect(corps[0]).not.toHaveProperty('delai_entreprise_jours');
  });

  it('délai non reçu du serveur : aucun nombre inventé', async () => {
    await ouvrir([], { ...REGLES, delai_recontact_jours: undefined });
    expect(await screen.findByRole('spinbutton', { name: /messages par organisation/i })).toBeVisible();
    expect(screen.queryByRole('spinbutton', { name: /même personne|même entreprise/i })).toBeNull();
  });
});
