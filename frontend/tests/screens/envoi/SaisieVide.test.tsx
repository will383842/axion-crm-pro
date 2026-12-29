/** Saisie dans Envoi : un clic à vide répond, et les mots courts tiennent au téléphone. */
import { describe, expect, it } from 'vitest';
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

import { PuisJeEcrire } from '@/features/envoi/conformite/composants/PuisJeEcrire';
import { ETAPES } from '@/features/envoi/creation/Frise';
import { ChercherEnvoiPage } from '@/features/envoi/pilotage/ChercherEnvoiPage';
import { renderScreen } from '../../helpers/renderScreen';

describe('clic à vide', () => {
  it.each([
    ['Puis-je écrire', <PuisJeEcrire key="p" />, '/envoi/conformite', 'Vérifier', 'Adresse ou domaine'],
    ['Chercher un envoi', <ChercherEnvoiPage key="c" />, '/envoi/sante/chercher', 'Chercher', 'Adresse e-mail'],
  ])('%s : « Saisissez une adresse », effacé à la première lettre', async (_nom, ecran, chemin, bouton, champ) => {
    const user = userEvent.setup();
    await renderScreen(ecran, { path: chemin, handlers: [] });
    await user.click(await screen.findByRole('button', { name: bouton }));
    expect(await screen.findByRole('alert')).toHaveTextContent('Saisissez une adresse');
    await user.type(screen.getByLabelText(champ), 'a');
    expect(screen.queryByRole('alert')).toBeNull();
  });
});

it('les cinq étapes portent des mots courts', () => {
  expect(ETAPES).toEqual(['Cible', 'Message', 'Quand', 'Contrôle', 'Envoi']);
});
