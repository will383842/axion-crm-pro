/** PR-3 : champ « délai de recontact » (30 à 365 jours, ne peut que monter). Données fictives. */
import { describe, expect, it } from 'vitest';
import { screen } from '@testing-library/react';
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
  heure_de: '09:00',
  heure_a: '17:30',
  jours_ouvres_seulement: true,
};

function ouvrir(corps: unknown[] = []) {
  return renderScreen(<ReglesPrudencePage />, {
    path: '/envoi/reglages/regles',
    url: '/envoi/reglages/regles',
    handlers: [
      http.get('*/envoi/reglages/regles', () => HttpResponse.json(REGLES)),
      http.put('*/envoi/reglages/regles', async ({ request }) => {
        const c = await request.json();
        corps.push(c);
        return HttpResponse.json(c);
      }),
    ],
  });
}

describe('Délai de recontact', () => {
  it('affiche le champ avec la valeur lue', async () => {
    await ouvrir();
    expect(await screen.findByRole('spinbutton', { name: /recontacter/i })).toHaveValue(60);
  });

  it('refuse de descendre sous la valeur actuelle ou sous 30 jours, et enregistre une hausse', async () => {
    const user = userEvent.setup();
    const corps: unknown[] = [];
    await ouvrir(corps);
    const champ = await screen.findByRole('spinbutton', { name: /recontacter/i });
    await user.clear(champ);
    await user.type(champ, '20');
    expect(await screen.findByRole('alert')).toHaveTextContent(/recontact/i);
    expect(screen.getByRole('button', { name: 'Enregistrer' })).toBeDisabled();
    await user.clear(champ);
    await user.type(champ, '400');
    expect(screen.getByRole('button', { name: 'Enregistrer' })).toBeDisabled();
    await user.clear(champ);
    await user.type(champ, '90');
    expect(screen.queryByRole('alert')).toBeNull();
    await user.click(screen.getByRole('button', { name: 'Enregistrer' }));
    expect(await screen.findByRole('status')).toHaveTextContent(/enregistré/i);
    expect(corps[0]).toMatchObject({ delai_recontact_jours: 90 });
  });
});
