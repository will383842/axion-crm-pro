/** « Serveurs et adresses IP » : lecture seule ; une adresse IP s'inscrit dans Réglages d'envoi. */
import { beforeEach, describe, expect, it } from 'vitest';
import { screen, within } from '@testing-library/react';

import { ServeursPage } from '@/features/envoi/infrastructure/ServeursPage';
import { demoDb } from '@/demo/base';
import { handlers as infra } from '@/demo/handlers/envoi/infrastructure.handlers';
import { handlers as conformite } from '@/demo/handlers/envoi/conformite.handlers';
import { renderScreen } from '../../helpers/renderScreen';

const handlers = [...infra, ...conformite];

async function monter() {
  const view = await renderScreen(<ServeursPage />, { path: '/envoi/serveurs', handlers });
  await screen.findByText('Serveur d’envoi 1 (démo)');
  return view;
}

describe('ServeursPage — en lecture', () => {
  beforeEach(() => demoDb.reinitialiser());

  it('montre les adresses IP des Réglages d’envoi, et y renvoie pour en inscrire une', async () => {
    await monter();
    expect(screen.getByRole('heading', { level: 1, name: 'Serveurs et adresses IP' })).toBeInTheDocument();
    const tableau = await screen.findByRole('table', { name: 'Adresses IP d’envoi' });
    const { ips } = await (await fetch('https://api.localhost/api/v1/envoi/reglages/ip-domaines')).json() as { ips: { ip: string }[] };
    expect(ips.length).toBeGreaterThan(0);
    for (const { ip } of ips) expect(within(tableau).getByText(ip)).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /Ajouter une adresse IP/ })).toBeNull();
    expect(screen.getByText(/ne serait pas gardée/)).toBeInTheDocument();
    expect(within(screen.getByRole('region', { name: 'Adresses IP' })).getByRole('link', { name: 'Réglages d’envoi' })).toHaveAttribute('href', '/envoi/reglages');
  });

  it('« Lancer le test » est grisé, avec sa raison', async () => {
    await monter();
    const bouton = screen.getAllByRole('button', { name: 'Lancer le test' })[0]!;
    expect(bouton).toBeDisabled();
    expect(bouton).toHaveAccessibleDescription(/Fermé pour l’instant/);
  });
});
