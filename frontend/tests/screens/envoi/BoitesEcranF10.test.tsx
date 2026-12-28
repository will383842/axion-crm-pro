/**
 * L8-F10 — écran des boîtes d'envoi : liste, fiche, suspendre / réactiver selon
 * les permissions, 409 en clair, ajout désactivé (501 au contrat), aucun champ secret.
 */
import { beforeEach, describe, expect, it } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse } from 'msw';

import { BoitePage } from '@/features/envoi/infrastructure/BoitePage';
import { BoitesPage } from '@/features/envoi/infrastructure/BoitesPage';
import { demoDb } from '@/demo/base';
import { handlers } from '@/demo/handlers/envoi/infrastructure.handlers';
import { renderScreen } from '../../helpers/renderScreen';
import { apiUrl } from '../../msw/handlers';

const moi = (permissions: string[]) => http.get(apiUrl('/auth/me'), () => HttpResponse.json({ permissions }));
const TOUT = ['users.manage', 'workspaces.manage'];
/** Le vrai /auth/me ne renvoie que `roles` (jamais `permissions`). */
const moiRoles = (roles: string[]) => http.get(apiUrl('/auth/me'), () => HttpResponse.json({ roles }));

async function monterListe(permissions: string[] = TOUT) {
  const vue = await renderScreen(<BoitesPage />, { path: '/envoi/boites', handlers: [moi(permissions), ...handlers] });
  await screen.findByText('claire@prospection-a.example');
  return vue;
}

async function monterFiche(id: string, adresse: string, permissions: string[] = TOUT) {
  const vue = await renderScreen(<BoitePage />, { path: '/envoi/boites/$boiteId', url: `/envoi/boites/${id}`, handlers: [moi(permissions), ...handlers] });
  await screen.findByRole('heading', { level: 1, name: adresse });
  return vue;
}

describe('L8-F10 — liste des boîtes', () => {
  beforeEach(() => demoDb.reinitialiser());

  it('liste les boîtes avec statut, quota et refus, sans chauffe propre', async () => {
    await monterListe();
    expect(screen.getByRole('heading', { level: 1, name: 'Boîtes d’envoi' })).toBeInTheDocument();
    expect(screen.getAllByRole('link', { name: /@prospection-/ })).toHaveLength(demoDb.boites.tous().length);
    expect(screen.queryByText(/palier/i)).toBeNull();
  });

  it('dit qu’une boîte neuve est suspendue, et comment la réactiver', async () => {
    await monterListe();
    const note = screen.getByRole('note');
    expect(note).toHaveTextContent('Une boîte ajoutée ici est créée suspendue : elle n’envoie rien.');
    expect(note).toHaveTextContent('ouvrez-la, puis « Réactiver » (réservé au propriétaire)');
    expect(note).toHaveTextContent('La boîte fourre-tout, qui ne sert qu’à recevoir les retours, reste suspendue.');
  });

  it('F3-B2 : le propriétaire voit « Ajouter une boîte » ; le formulaire ne s’ouvre qu’au clic, sans champ secret avant le code', async () => {
    const u = userEvent.setup();
    await monterListe();
    expect(screen.queryByRole('button', { name: /bientôt disponible/ })).toBeNull();
    expect(screen.queryByRole('dialog')).toBeNull();
    await u.click(screen.getByRole('button', { name: 'Ajouter une boîte' }));
    const d = await screen.findByRole('dialog');
    expect(within(d).getByRole('button', { name: 'Recevoir un code' })).toBeInTheDocument();
    expect(within(d).queryByLabelText('Mot de passe de la boîte')).toBeNull();
    expect(screen.queryByRole('button', { name: /Tester la connexion/ })).toBeNull();
  });

  it('est accessible : un seul titre de page, tout lien et bouton nommé', async () => {
    await monterListe();
    expect(screen.getAllByRole('heading', { level: 1 })).toHaveLength(1);
    for (const el of [...screen.getAllByRole('link'), ...screen.getAllByRole('button')]) {
      expect(el).toHaveAccessibleName();
    }
  });
});

describe('L8-F10 — fiche d’une boîte', () => {
  beforeEach(() => demoDb.reinitialiser());

  it('résume la chauffe du domaine dans la fiche', async () => {
    await monterFiche('boi-paul', 'paul@prospection-c.example');
    const bloc = await screen.findByRole('region', { name: 'Chauffe' });
    await waitFor(() => expect(within(bloc).getByText(/P2/)).toBeInTheDocument());
    expect(within(bloc).getByText(/6 jours/)).toBeInTheDocument();
    expect(within(bloc).getByText(/20/)).toBeInTheDocument();
  });

  it('ne propose aucun réglage que le serveur refuse : le pied de message renvoie aux réglages de l’espace', async () => {
    await monterFiche('boi-claire', 'claire@prospection-a.example');
    const bloc = await screen.findByRole('region', { name: 'Pied de message et absence' });
    expect(within(bloc).queryByRole('textbox')).toBeNull();
    expect(within(bloc).queryByRole('button')).toBeNull();
    expect(within(bloc).getByRole('link', { name: 'la signature' })).toHaveAttribute('href', '/envoi/reglages/identite');
  });

  it('est accessible : titre unique, champs étiquetés, boutons nommés', async () => {
    await monterFiche('boi-claire', 'claire@prospection-a.example');
    await screen.findByRole('region', { name: 'Pied de message et absence' });
    expect(screen.getAllByRole('heading', { level: 1 })).toHaveLength(1);
    for (const el of [...screen.queryAllByRole('textbox'), ...screen.queryAllByRole('checkbox'), ...screen.getAllByRole('button')]) {
      expect(el).toHaveAccessibleName();
    }
  });
});

describe('L8-F10 — suspendre et réactiver', () => {
  beforeEach(() => demoDb.reinitialiser());

  it('« Suspendre » exige users.manage', async () => {
    const u = userEvent.setup();
    await monterFiche('boi-claire', 'claire@prospection-a.example', ['workspaces.manage']);
    const bouton = await screen.findByRole('button', { name: 'Suspendre' });
    await waitFor(() => expect(bouton).toBeDisabled());
    expect(screen.getByText(/users\.manage/)).toBeInTheDocument();
    await u.click(bouton);
    expect(demoDb.boites.trouver('boi-claire')?.statut).toBe('prete');
  });

  it('suspend la boîte avec users.manage', async () => {
    const u = userEvent.setup();
    await monterFiche('boi-claire', 'claire@prospection-a.example', ['users.manage']);
    const bouton = await screen.findByRole('button', { name: 'Suspendre' });
    await waitFor(() => expect(bouton).toBeEnabled());
    await u.click(bouton);
    // Une confirmation d'abord, comme dans « Adresses d'envoi ».
    expect(demoDb.boites.trouver('boi-claire')?.statut).toBe('prete');
    await u.click(await screen.findByRole('button', { name: 'Suspendre la boîte' }));
    expect(await screen.findByRole('button', { name: 'Réactiver' })).toBeInTheDocument();
    expect(demoDb.boites.trouver('boi-claire')?.statut).toBe('suspendue');
  });

  it('« Réactiver » exige workspaces.manage', async () => {
    await monterFiche('boi-marc', 'marc@prospection-d.example', ['users.manage']);
    const bouton = await screen.findByRole('button', { name: 'Réactiver' });
    await waitFor(() => expect(bouton).toBeDisabled());
    expect(screen.getByText(/workspaces\.manage/)).toBeInTheDocument();
  });

  it('réactive une boîte suspendue avec workspaces.manage', async () => {
    const u = userEvent.setup();
    await monterFiche('boi-marc', 'marc@prospection-d.example', ['workspaces.manage']);
    const bouton = await screen.findByRole('button', { name: 'Réactiver' });
    await waitFor(() => expect(bouton).toBeEnabled());
    await u.click(bouton);
    expect(await screen.findByRole('button', { name: 'Suspendre' })).toBeInTheDocument();
    expect(demoDb.boites.trouver('boi-marc')?.statut).not.toBe('suspendue');
  });

  it('affiche le 409 en clair quand le frein est actif', async () => {
    const u = userEvent.setup();
    demoDb.etatEnvois.modifier({ etat: 'arrete' });
    await monterFiche('boi-marc', 'marc@prospection-d.example', TOUT);
    const bouton = await screen.findByRole('button', { name: 'Réactiver' });
    await waitFor(() => expect(bouton).toBeEnabled());
    await u.click(bouton);
    const alerte = await screen.findByRole('alert');
    expect(alerte).toHaveTextContent('pause de frein ou pause automatique');
    expect(alerte).not.toHaveTextContent('tant que le frein est actif');
    expect(demoDb.boites.trouver('boi-marc')?.statut).toBe('suspendue');
  });
});

describe('L8-F10 — droits déduits des rôles (vrai /auth/me sans permissions)', () => {
  beforeEach(() => demoDb.reinitialiser());

  async function fiche(id: string, adresse: string, roles: string[]) {
    await renderScreen(<BoitePage />, { path: '/envoi/boites/$boiteId', url: `/envoi/boites/${id}`, handlers: [moiRoles(roles), ...handlers] });
    await screen.findByRole('heading', { level: 1, name: adresse });
  }

  it.each(['owner', 'admin'])('%s : « Suspendre » actif', async (role) => {
    await fiche('boi-claire', 'claire@prospection-a.example', [role]);
    const bouton = await screen.findByRole('button', { name: 'Suspendre' });
    await waitFor(() => expect(bouton).toBeEnabled());
  });

  it('owner : « Réactiver » actif', async () => {
    await fiche('boi-marc', 'marc@prospection-d.example', ['owner']);
    const bouton = await screen.findByRole('button', { name: 'Réactiver' });
    await waitFor(() => expect(bouton).toBeEnabled());
  });

  it('admin : « Réactiver » grisé avec sa raison', async () => {
    await fiche('boi-marc', 'marc@prospection-d.example', ['admin']);
    const bouton = await screen.findByRole('button', { name: 'Réactiver' });
    expect(await screen.findByText(/workspaces\.manage/)).toBeInTheDocument();
    expect(bouton).toBeDisabled();
  });

  it('viewer : « Suspendre » grisé avec sa raison', async () => {
    await fiche('boi-claire', 'claire@prospection-a.example', ['viewer']);
    const bouton = await screen.findByRole('button', { name: 'Suspendre' });
    expect(await screen.findByText(/users\.manage/)).toBeInTheDocument();
    expect(bouton).toBeDisabled();
  });

  it('n’affiche pas « permission manquante » tant que /auth/me charge', async () => {
    let liberer: () => void = () => {};
    const attente = new Promise<void>((r) => { liberer = r; });
    const lent = http.get(apiUrl('/auth/me'), async () => { await attente; return HttpResponse.json({ roles: ['owner'] }); });
    await renderScreen(<BoitePage />, { path: '/envoi/boites/$boiteId', url: '/envoi/boites/boi-claire', handlers: [lent, ...handlers] });
    await screen.findByRole('heading', { level: 1, name: 'claire@prospection-a.example' });
    expect(screen.queryByText(/Il vous manque la permission/)).toBeNull();
    liberer();
    const bouton = await screen.findByRole('button', { name: 'Suspendre' });
    await waitFor(() => expect(bouton).toBeEnabled());
    expect(screen.queryByText(/Il vous manque la permission/)).toBeNull();
  });
});

describe('L8-F10 — aucun secret à l’écran', () => {
  beforeEach(() => demoDb.reinitialiser());

  it('ni liste ni fiche n’ont de champ d’identifiant, d’hôte, de port ou de mot de passe', async () => {
    const liste = await monterListe();
    const interdit = /mot de passe|identifiant|h[ôo]te|\bport\b|imap|smtp|password/i;
    expect(document.body.textContent ?? '').not.toMatch(interdit);
    expect(document.querySelector('input[type="password"]')).toBeNull();
    liste.unmount();
    await monterFiche('boi-claire', 'claire@prospection-a.example');
    await screen.findByRole('region', { name: 'Pied de message et absence' });
    expect(document.body.textContent ?? '').not.toMatch(interdit);
    expect(document.querySelector('input[type="password"]')).toBeNull();
    expect(document.querySelector('input[name*="host" i], input[name*="port" i], input[name*="pass" i]')).toBeNull();
  });
});
