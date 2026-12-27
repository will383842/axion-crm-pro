/** PR-11 (C6) — formulaire « Accès de relève » : écriture seule, secret jamais pré-rempli ni conservé. Données fictives. */
import { beforeEach, describe, expect, it } from 'vitest';
import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse } from 'msw';

import { BoitePage } from '@/features/envoi/infrastructure/BoitePage';
import { demoDb } from '@/demo/base';
import { handlers } from '@/demo/handlers/envoi/infrastructure.handlers';
import { renderScreen } from '../../helpers/renderScreen';
import { apiUrl } from '../../msw/handlers';

const SECRET = 'secret-de-test-invente-pr11';
const ID = 'boi-camille';
const moi = (permissions: string[]) => http.get(apiUrl('/auth/me'), () => HttpResponse.json({ permissions }));

async function monter(permissions: string[], statut = 200) {
  const corps: unknown[] = [];
  const put = http.put(apiUrl(`/envoi/boites/${ID}/acces-imap`), async ({ request }) => {
    corps.push(await request.json());
    return statut === 200 ? HttpResponse.json({ acces: 'pose' }) : HttpResponse.json({ error: 'x', message: `eco ${SECRET}` }, { status: statut });
  });
  await renderScreen(<BoitePage />, { path: '/envoi/boites/$boiteId', url: `/envoi/boites/${ID}`, handlers: [moi(permissions), put, ...handlers] });
  await screen.findByRole('heading', { level: 1, name: 'camille@prospection-b.example' });
  return corps;
}

async function remplir(u: ReturnType<typeof userEvent.setup>) {
  await u.click(await screen.findByRole('button', { name: 'Saisir l’accès de relève' }));
  await u.type(await screen.findByLabelText('Identifiant de relève'), 'releve@boites.example.test');
  await u.type(screen.getByLabelText('Mot de passe de relève'), SECRET);
}

describe('AccesReleveBoite', () => {
  beforeEach(() => demoDb.reinitialiser());

  it('propriétaire : champ mot de passe vide, envoi PUT, secret vidé puis jamais réaffiché', async () => {
    const u = userEvent.setup();
    const corps = await monter(['users.manage', 'workspaces.manage']);
    expect(await screen.findByRole('button', { name: 'Saisir l’accès de relève' })).toBeInTheDocument();
    expect(screen.queryByLabelText('Mot de passe de relève')).toBeNull();
    await remplir(u);
    const champ = screen.getByLabelText('Mot de passe de relève');
    expect(champ).toHaveAttribute('type', 'password');
    await u.click(screen.getByRole('button', { name: 'Enregistrer l’accès' }));
    expect(await screen.findByText(/Accès de relève enregistré/)).toBeInTheDocument();
    expect(corps).toEqual([{ hote: 'imap.gmail.com', port: 993, identifiant: 'releve@boites.example.test', secret: SECRET }]);
    expect(screen.getByLabelText('Mot de passe de relève')).toHaveValue('');
    expect(document.body.innerHTML).not.toContain(SECRET);
    expect(JSON.stringify(window.localStorage) + JSON.stringify(window.sessionStorage)).not.toContain(SECRET);
  });

  it('refus du serveur : message fixe sans écho du secret, champ vidé', async () => {
    const u = userEvent.setup();
    await monter(['users.manage', 'workspaces.manage'], 422);
    await remplir(u);
    await u.click(screen.getByRole('button', { name: 'Enregistrer l’accès' }));
    expect(await screen.findByText(/Accès refusé/)).toBeInTheDocument();
    await waitFor(() => expect(screen.getByLabelText('Mot de passe de relève')).toHaveValue(''));
    expect(document.body.innerHTML).not.toContain(SECRET);
  });

  it('sans la permission workspaces.manage : aucun formulaire', async () => {
    await monter(['users.manage']);
    expect(screen.queryByRole('button', { name: 'Saisir l’accès de relève' })).toBeNull();
  });

  it('bouton grisé tant que l’identifiant ou le mot de passe manque', async () => {
    const u = userEvent.setup();
    await monter(['users.manage', 'workspaces.manage']);
    await u.click(await screen.findByRole('button', { name: 'Saisir l’accès de relève' }));
    expect(await screen.findByRole('button', { name: 'Enregistrer l’accès' })).toBeDisabled();
  });

  it('liste les services par leur nom, sans Microsoft, et envoie l’hôte choisi', async () => {
    const u = userEvent.setup();
    const corps = await monter(['users.manage', 'workspaces.manage']);
    await remplir(u);
    const noms = screen.getAllByRole('option').map((o) => o.textContent);
    expect(noms).toHaveLength(10);
    expect(noms).toContain('Gmail (imap.gmail.com)');
    expect(noms).toContain('Infomaniak (mail.infomaniak.com)');
    expect(noms.join(' ')).not.toMatch(/outlook|office365|Microsoft/i);
    await u.selectOptions(screen.getByLabelText('Serveur de relève'), 'imappro.zoho.eu');
    await u.click(screen.getByRole('button', { name: 'Enregistrer l’accès' }));
    await screen.findByText(/Accès de relève enregistré/);
    expect(corps).toMatchObject([{ hote: 'imappro.zoho.eu' }]);
  });

  it('Gmail et Yahoo demandent un « mot de passe d’application », pas les autres', async () => {
    const u = userEvent.setup();
    await monter(['users.manage', 'workspaces.manage']);
    await remplir(u);
    const choix = screen.getByLabelText('Serveur de relève');
    expect(screen.getByText(/mot de passe d’application/)).toBeInTheDocument();
    await u.selectOptions(choix, 'imap.mail.yahoo.com');
    expect(screen.getByText(/mot de passe d’application/)).toBeInTheDocument();
    await u.selectOptions(choix, 'imap.orange.fr');
    expect(screen.queryByText(/mot de passe d’application/)).toBeNull();
  });
});
