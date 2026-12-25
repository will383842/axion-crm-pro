/** EM-13 — « Accès au serveur d'envoi » : deux temps, aucun secret réaffiché ni gardé, propriétaire seul. Données fictives. */
import { beforeEach, describe, expect, it } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse } from 'msw';

import { AccesServeur } from '@/features/envoi/reglages/AccesServeur';
import { ReglagesEnvoiPage } from '@/features/envoi/reglages/ReglagesEnvoiPage';
import { handlers } from '@/demo/handlers/envoi/conformite.handlers';
import { demoDb } from '@/demo/base';
import { renderScreen } from '../../helpers/renderScreen';
import { apiUrl } from '../../msw/handlers';

const SECRET = 'secret-hmac-fictif-0123456789abcdef';
const PEM = 'contenu-pem-fictif';
const PROPRIETAIRE = ['users.manage', 'workspaces.manage'];
type Acces = 'enregistre' | 'illisible' | 'environnement' | 'aucun';
const etat = (acces: Acces, cle = true) => ({ cle_posee: cle, serveurs: [{ source: 'srv1', actif: true, acces, enregistre_le: acces === 'enregistre' ? '2027-01-12T10:00:00+00:00' : null }] });

interface Options { permissions?: string[]; acces?: Acces; cle?: boolean; refusCode?: { statut: number; corps: object } }

async function monter({ permissions = PROPRIETAIRE, acces = 'aucun', cle = true, refusCode }: Options = {}) {
  const appels: { code: unknown[]; confirmer: unknown[] } = { code: [], confirmer: [] };
  let courant = etat(acces, cle);
  await renderScreen(<AccesServeur />, {
    path: '/envoi/reglages',
    handlers: [
      http.get(apiUrl('/auth/me'), () => HttpResponse.json({ permissions })),
      http.get(apiUrl('/envoi/reglages/serveur-acces'), () => HttpResponse.json(courant)),
      http.post(apiUrl('/envoi/reglages/serveur-acces/code'), async ({ request }) => {
        appels.code.push(await request.json());
        if (refusCode) return HttpResponse.json(refusCode.corps, { status: refusCode.statut });
        return HttpResponse.json({ demande_id: '22222222-2222-4222-8222-222222222222', expire_le: '2027-01-12T10:10:00+00:00' }, { status: 202 });
      }),
      http.post(apiUrl('/envoi/reglages/serveur-acces/:id/confirmer'), async ({ request, params }) => {
        const corps = (await request.json()) as { code: string };
        appels.confirmer.push({ id: params['id'], ...corps });
        if (corps.code !== '123456') return HttpResponse.json({ error: 'code_invalide', message: 'Code invalide, expiré, déjà utilisé ou trop d’essais : demandez un nouveau code.' }, { status: 409 });
        courant = etat(acces === 'aucun' ? 'enregistre' : 'aucun');
        return HttpResponse.json(courant);
      }),
    ],
  });
  await screen.findByText('srv1');
  return appels;
}

async function remplir(u: ReturnType<typeof userEvent.setup>) {
  await u.click(await screen.findByRole('button', { name: 'Enregistrer un accès' }));
  const d = await screen.findByRole('dialog');
  await u.type(within(d).getByLabelText('Adresse du serveur'), 'https://envoi.example.test');
  await u.type(within(d).getByLabelText('Secret partagé'), SECRET);
  for (const nom of ['Autorité de certification', 'Certificat du CRM', 'Clé privée du CRM']) await u.type(within(d).getByLabelText(nom), PEM);
  await u.click(within(d).getByRole('button', { name: 'Recevoir un code' }));
  return d;
}

/** Tout ce que la page montre ou garde : texte, valeurs des champs, stockage du navigateur. */
const traces = () => document.body.innerHTML + Array.from(document.querySelectorAll('input, textarea'), (c) => (c as HTMLInputElement).value).join('|') + JSON.stringify({ ...localStorage, ...sessionStorage });

describe('EM-13 — accès au serveur d’envoi', () => {
  beforeEach(() => { demoDb.reinitialiser(); });

  it('deux temps : cinq valeurs puis le code ; les secrets disparaissent dès l’étape 2', async () => {
    const u = userEvent.setup();
    const appels = await monter();
    const d = await remplir(u);
    const champ = await within(d).findByLabelText('Code reçu par courriel');
    expect(appels.code).toEqual([{ source: 'srv1', geste: 'pose', url: 'https://envoi.example.test', secret: SECRET, ac: PEM, certificat: PEM, cle_privee: PEM }]);
    expect(traces()).not.toContain(SECRET);
    expect(traces()).not.toContain(PEM);
    await u.type(champ, '000000');
    await u.click(within(d).getByRole('button', { name: 'Enregistrer l’accès' }));
    expect(await within(d).findByRole('alert')).toHaveTextContent('Code invalide');
    await u.type(within(d).getByLabelText('Code reçu par courriel'), '123456');
    await u.click(within(d).getByRole('button', { name: 'Enregistrer l’accès' }));
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    expect(screen.getByRole('status')).toHaveTextContent('Le feu vert est retiré');
    expect(await screen.findByText('Enregistré')).toBeInTheDocument();
    expect(appels.confirmer).toHaveLength(2);
  });

  it('le secret et la clé ne s’affichent pas en clair dans le champ du secret', async () => {
    const u = userEvent.setup();
    await monter();
    await u.click(await screen.findByRole('button', { name: 'Enregistrer un accès' }));
    expect(await screen.findByLabelText('Secret partagé')).toHaveAttribute('type', 'password');
    expect(screen.getByRole('button', { name: 'Recevoir un code' })).toBeDisabled();
  });

  it('refus du serveur : sa phrase est montrée ; panne imprévue : phrase simple, sans détail technique', async () => {
    const u = userEvent.setup();
    await monter({ refusCode: { statut: 422, corps: { error: 'adresse_refusee', message: 'Cette adresse est refusée : il faut une adresse https publique, sur le port 443, sans chemin.' } } });
    expect(await within(await remplir(u)).findByRole('alert')).toHaveTextContent('Cette adresse est refusée');
  });

  it('panne imprévue : aucun détail technique', async () => {
    const u = userEvent.setup();
    await monter({ refusCode: { statut: 500, corps: { message: 'RuntimeException interne' } } });
    const alerte = await within(await remplir(u)).findByRole('alert');
    expect(alerte).toHaveTextContent('Rien n’a été modifié');
    expect(alerte).not.toHaveTextContent('Runtime');
  });

  it('retirer : aucun secret demandé, code exigé', async () => {
    const u = userEvent.setup();
    const appels = await monter({ acces: 'enregistre' });
    await u.click(await screen.findByRole('button', { name: 'Retirer' }));
    const d = await screen.findByRole('dialog');
    await u.click(within(d).getByRole('button', { name: 'Recevoir un code' }));
    await u.type(await within(d).findByLabelText('Code reçu par courriel'), '123456');
    await u.click(within(d).getByRole('button', { name: 'Retirer l’accès' }));
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    expect(appels.code).toEqual([{ source: 'srv1', geste: 'retire' }]);
  });

  it('sans droit de propriétaire ou sans clé de chiffrement : aucun bouton pour enregistrer', async () => {
    const vue = await monter({ permissions: ['users.manage'], acces: 'environnement' });
    expect(screen.getByText('Réglé hors du CRM')).toBeInTheDocument();
    expect(screen.queryByRole('button')).toBeNull();
    expect(vue.code).toEqual([]);
  });

  it('clé de chiffrement absente : la phrase le dit, seul le retrait reste possible', async () => {
    await monter({ acces: 'illisible', cle: false });
    expect(screen.getByText(/la clé de chiffrement des accès n’est pas posée/)).toBeInTheDocument();
    expect(await screen.findByRole('button', { name: 'Retirer' })).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Enregistrer un accès' })).toBeNull();
  });

  it('le bloc est dans les réglages d’envoi existants', async () => {
    await renderScreen(<ReglagesEnvoiPage />, { path: '/envoi/reglages', url: '/envoi/reglages', handlers });
    expect(await screen.findByRole('heading', { name: 'Accès au serveur d’envoi' })).toBeInTheDocument();
    expect(await screen.findByText('serveur-1')).toBeInTheDocument();
  });
});
