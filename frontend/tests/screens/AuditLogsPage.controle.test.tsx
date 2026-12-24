/** Journal des actions : le résultat du contrôle reste à l'écran et ne confond pas « pas pu lire » et « modifié ». */
import { describe, it, expect } from 'vitest';
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { AuditLogsPage } from '@/features/rgpd/AuditLogsPage';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, getJson, http, HttpResponse } from '../msw/handlers';

const BASE = { valid: false, premier_maillon: null, raison: null, verifie_le: '2026-12-24T10:00:00+01:00' };

async function controler(reponse: Record<string, unknown> | null) {
  await renderScreen(<AuditLogsPage />, {
    path: '/audit-logs',
    handlers: [
      getJson('/audit-logs', { data: [] }),
      reponse === null
        ? http.get(apiUrl('/audit-logs/verify-chain'), () => new HttpResponse(null, { status: 500 }))
        : getJson('/audit-logs/verify-chain', { ...BASE, ...reponse }),
    ],
  });
  // La zone d'annonce existe AVANT le contrôle : un lecteur d'écran n'annonce que ce qui change dedans.
  expect(await screen.findByRole('status')).toBeEmptyDOMElement();
  await userEvent.click(await screen.findByRole('button', { name: /Vérifier que rien/ }));
  return screen.findByTestId('resultat-controle');
}

describe('Journal des actions : résultat du contrôle', () => {
  it('chaîne intacte', async () => {
    expect(await controler({ etat: 'intacte', valid: true })).toHaveTextContent(/Rien n’a été modifié/);
  });

  it.each(['partielle', 'impossible', 'vide'])('état « %s » : la raison, jamais une modification annoncée', async (etat) => {
    const zone = await controler({ etat, raison: 'Raison du serveur.' });
    expect(zone).toHaveTextContent('Raison du serveur.');
    expect(zone).not.toHaveTextContent(/rupture constatée|a été détectée|aucune modification constatée/i);
  });

  it('rupture : numéro et date du premier maillon', async () => {
    const zone = await controler({ etat: 'rompue', premier_maillon: { id: 4217, date: '2026-11-03T09:30:00+01:00', nature: 'contenu' } });
    expect(zone).toHaveTextContent(/Rupture constatée/);
    expect(zone).toHaveTextContent(/n° 4217/);
    expect(zone).toHaveTextContent(/3 novembre 2026/);
  });

  it('rupture hors de l’espace : ni numéro ni date', async () => {
    const zone = await controler({ etat: 'rompue' });
    expect(zone).toHaveTextContent(/n’appartient pas à votre espace/);
    expect(zone).not.toHaveTextContent(/n° /);
  });

  it('serveur en panne : contrôle non abouti', async () => {
    const zone = await controler(null);
    expect(zone).toHaveTextContent(/n’a pas pu aboutir/);
    expect(zone).not.toHaveTextContent(/Rupture/);
  });
});
