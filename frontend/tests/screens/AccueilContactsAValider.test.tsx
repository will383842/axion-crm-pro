/**
 * Accueil « À faire » : la carte « Contacts à valider ». Le serveur n'envoie le
 * chiffre qu'à qui a le droit de voir ces contacts (module allumé) : sans lui,
 * pas de carte.
 */
import { describe, expect, it } from 'vitest';
import { screen, waitFor } from '@testing-library/react';

import { AFaire } from '@/features/dashboard/components/AFaire';
import { renderScreen } from '../helpers/renderScreen';
import { getJson } from '../msw/handlers';

const OWNER = getJson('/auth/me', { user: { id: 'moi', name: 'Moi', email: 'moi@exemple.test' }, roles: ['owner'] });

const ouvrir = (compteurs: Record<string, number>) =>
  renderScreen(<AFaire consoleOuverte />, {
    path: '/',
    handlers: [OWNER, getJson('/crm/a-traiter/compteurs', { doublons: 0, a_rattacher: 0, ...compteurs })],
    landingRoutes: ['/contacts-a-valider', '/doublons', '/console/arbitrage'],
  });

describe('Accueil — contacts à valider', () => {
  it('montre le nombre et mène à la liste', async () => {
    await ouvrir({ contacts_a_valider: 3 });
    const carte = await screen.findByRole('link', { name: '3 contacts à valider — ouvrir' });
    expect(carte).toHaveAttribute('href', '/contacts-a-valider');
  });

  it('sans le chiffre du serveur : pas de carte', async () => {
    await ouvrir({});
    await waitFor(() => { expect(screen.getByRole('link', { name: '0 doublons à vérifier — ouvrir' })).toBeInTheDocument(); });
    expect(screen.queryByTestId('a-faire-contacts-a-valider')).toBeNull();
  });
});
