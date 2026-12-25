/** EM-12 — « Adresses IP et domaines d'envoi » : l'effet est dit avant le code, le même changement repart avec lui. Données fictives. */
import { beforeEach, describe, expect, it } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse } from 'msw';

import { IpEtDomaines } from '@/features/envoi/reglages/IpEtDomaines';
import { ReglagesEnvoiPage } from '@/features/envoi/reglages/ReglagesEnvoiPage';
import type { IpDomaines } from '@/features/envoi/conformite/composants/api';
import { handlers } from '@/demo/handlers/envoi/conformite.handlers';
import { demoDb } from '@/demo/base';
import { renderScreen } from '../../helpers/renderScreen';
import { apiUrl } from '../../msw/handlers';

const ID = '33333333-3333-4333-8333-333333333333';
const ETAT: IpDomaines = {
  domaines: [
    { nom: 'a.example', flux: 'prospection', adaptateur: 'faux', ip: '192.0.2.1', blocage: null },
    { nom: 'b.example', flux: 'prospection', adaptateur: 'kumo', ip: null, blocage: 'sans_ip' },
    { nom: 'c.example', flux: 'lettre', adaptateur: 'smtp', ip: '192.0.2.3', blocage: 'ip_hors_service' },
  ],
  ips: [
    { ip: '192.0.2.1', flux: 'prospection', en_service: true, domaines: ['a.example'] },
    { ip: '192.0.2.2', flux: 'prospection', en_service: true, domaines: [] },
    { ip: '192.0.2.4', flux: 'lettre', en_service: true, domaines: [] },
    { ip: '192.0.2.3', flux: 'lettre', en_service: false, domaines: ['c.example'] },
  ],
};

async function monter({ permissions = ['users.manage', 'workspaces.manage'], refus }: { permissions?: string[]; refus?: { statut: number; corps: object } } = {}) {
  const appels: { code: unknown[]; confirmer: unknown[] } = { code: [], confirmer: [] };
  await renderScreen(<IpEtDomaines />, {
    path: '/envoi/reglages',
    handlers: [
      http.get(apiUrl('/auth/me'), () => HttpResponse.json({ permissions })),
      http.get(apiUrl('/envoi/reglages/ip-domaines'), () => HttpResponse.json(ETAT)),
      http.post(apiUrl('/envoi/reglages/ip-domaines/code'), async ({ request }) => {
        appels.code.push(await request.json());
        return refus ? HttpResponse.json(refus.corps, { status: refus.statut }) : HttpResponse.json({ demande_id: ID, expire_le: '2027-01-12T10:10:00+00:00' }, { status: 202 });
      }),
      http.post(apiUrl('/envoi/reglages/ip-domaines/:id/confirmer'), async ({ request, params }) => {
        const corps = (await request.json()) as { code: string };
        appels.confirmer.push({ id: params['id'], ...corps });
        if (corps.code !== '123456') return HttpResponse.json({ error: 'code_invalide', message: 'Code invalide, expiré, déjà utilisé ou trop d’essais : demandez un nouveau code.' }, { status: 409 });
        return HttpResponse.json(ETAT);
      }),
    ],
  });
  await screen.findByText('a.example');
  return appels;
}

/** Ouvre la fenêtre, vérifie que l'effet y est dit AVANT toute demande de code. */
async function ouvrir(u: ReturnType<typeof userEvent.setup>, bouton: string) {
  await u.click(await screen.findByRole('button', { name: bouton }));
  const d = await screen.findByRole('dialog');
  expect(d).toHaveTextContent('retire le feu vert');
  expect(d).toHaveTextContent('essai à blanc');
  return d;
}

async function confirmer(u: ReturnType<typeof userEvent.setup>, d: HTMLElement) {
  await u.click(within(d).getByRole('button', { name: 'Recevoir un code' }));
  await u.type(await within(d).findByLabelText('Code reçu par courriel'), '123456');
  await u.click(within(d).getByRole('button', { name: 'Confirmer le changement' }));
  await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
}

describe('EM-12 — adresses IP et domaines d’envoi', () => {
  beforeEach(() => { demoDb.reinitialiser(); });

  it('dit en clair quel domaine n’envoie pas, et pourquoi', async () => {
    await monter();
    expect(screen.getByText('Relié à l’adresse IP 192.0.2.1.')).toBeInTheDocument();
    expect(screen.getByText('Aucune adresse IP : ce domaine n’envoie rien.')).toBeInTheDocument();
    expect(screen.getByText(/192\.0\.2\.3 est hors service : ce domaine n’envoie rien/)).toBeInTheDocument();
  });

  it('adaptateur : code faux refusé, puis le même changement repart avec le bon code', async () => {
    const u = userEvent.setup();
    const appels = await monter();
    const d = await ouvrir(u, 'Faire partir a.example par le serveur d’envoi');
    expect(appels.code).toEqual([]);
    await u.click(within(d).getByRole('button', { name: 'Recevoir un code' }));
    await u.type(await within(d).findByLabelText('Code reçu par courriel'), '000000');
    await u.click(within(d).getByRole('button', { name: 'Confirmer le changement' }));
    expect(await within(d).findByRole('alert')).toHaveTextContent('Code invalide');
    await u.type(within(d).getByLabelText('Code reçu par courriel'), '123456');
    await u.click(within(d).getByRole('button', { name: 'Confirmer le changement' }));
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    const c = { geste: 'adaptateur', domaine: 'a.example', adaptateur: 'kumo' };
    expect(appels.code).toEqual([c]);
    expect(appels.confirmer).toEqual([{ id: ID, ...c, code: '000000' }, { id: ID, ...c, code: '123456' }]);
    expect(screen.getByRole('status')).toHaveTextContent('Le feu vert est retiré');
  });

  it('relier : seules les adresses IP en service du même usage sont proposées', async () => {
    const u = userEvent.setup();
    const appels = await monter();
    const d = await ouvrir(u, 'Changer l’adresse IP de b.example');
    expect(within(d).getAllByRole('option').map((o) => o.textContent)).toEqual(['192.0.2.1', '192.0.2.2']);
    await u.selectOptions(within(d).getByLabelText('Adresse IP'), '192.0.2.2');
    await confirmer(u, d);
    expect(appels.code).toEqual([{ geste: 'lien', domaine: 'b.example', ip: '192.0.2.2' }]);
  });

  it('ajouter puis mettre hors service une adresse IP', async () => {
    const u = userEvent.setup();
    const appels = await monter();
    let d = await ouvrir(u, 'Ajouter une adresse IP');
    expect(within(d).getByRole('button', { name: 'Recevoir un code' })).toBeDisabled();
    await u.type(within(d).getByLabelText('Adresse IP'), ' 192.0.2.9');
    await u.selectOptions(within(d).getByLabelText('Usage'), 'lettre');
    await confirmer(u, d);
    d = await ouvrir(u, 'Mettre 192.0.2.2 hors service');
    await confirmer(u, d);
    expect(appels.code).toEqual([{ geste: 'ip_ajoutee', ip: '192.0.2.9', flux: 'lettre' }, { geste: 'ip_retiree', ip: '192.0.2.2' }]);
  });

  it('une adresse IP utilisée ou déjà hors service n’a pas de bouton de retrait ; « smtp » n’est jamais proposé', async () => {
    await monter();
    await screen.findByRole('button', { name: 'Mettre 192.0.2.2 hors service' });
    expect(screen.queryByRole('button', { name: 'Mettre 192.0.2.1 hors service' })).toBeNull();
    expect(screen.queryByRole('button', { name: 'Mettre 192.0.2.3 hors service' })).toBeNull();
    expect(document.body).not.toHaveTextContent(/smtp|kumo|adaptateur/i);
  });

  it.each([
    { refus: { statut: 409, corps: { error: 'ip_indisponible', message: 'Cette adresse IP n’est pas disponible pour cet espace.' } }, attendu: 'n’est pas disponible' },
    { refus: { statut: 500, corps: { message: 'Server Error' } }, attendu: 'Rien n’a été modifié' },
    { refus: { statut: 403, corps: { message: 'User does not have the right permissions.' } }, attendu: 'Seul le propriétaire' },
  ])('refus $refus.statut : une phrase simple', async ({ refus, attendu }) => {
    const u = userEvent.setup();
    await monter({ refus });
    const d = await ouvrir(u, 'Remettre b.example en essai');
    await u.click(within(d).getByRole('button', { name: 'Recevoir un code' }));
    expect(await within(d).findByRole('alert')).toHaveTextContent(attendu);
  });

  it('sans droit de propriétaire : lecture seule', async () => {
    const appels = await monter({ permissions: ['users.manage'] });
    expect(screen.queryByRole('button')).toBeNull();
    expect(appels.code).toEqual([]);
  });

  it('le bloc est dans les réglages d’envoi, et la démo suit le changement', async () => {
    const u = userEvent.setup();
    await renderScreen(<ReglagesEnvoiPage />, { path: '/envoi/reglages', url: '/envoi/reglages', handlers: [http.get(apiUrl('/auth/me'), () => HttpResponse.json({ permissions: ['users.manage', 'workspaces.manage'] })), ...handlers] });
    expect(await screen.findByRole('heading', { name: 'Adresses IP et domaines d’envoi' })).toBeInTheDocument();
    const d = await ouvrir(u, 'Changer l’adresse IP de prospection-b.example');
    await confirmer(u, d);
    expect(await screen.findByText(/Sert à prospection-a\.example, prospection-b\.example\./)).toBeInTheDocument();
  });
});
