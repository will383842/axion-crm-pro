/**
 * ENV-ECRAN-BOITES — onglet « Adresses d'envoi » : une carte par boîte (48 lisibles à 390 px), état et motif,
 * envoyés/125, « Reculer » et « Mettre en pause » seulement, jamais « Monter ».
 */
import { beforeEach, describe, expect, it } from 'vitest';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse, type HttpHandler } from 'msw';

import { AdressesEnvoiPage } from '@/features/envoi/infrastructure/AdressesEnvoiPage';
import type { AdresseEnvoi } from '@/features/envoi/infrastructure/composants/api';
import { demoDb } from '@/demo/base';
import { handlers as handlersDemo } from '@/demo/handlers/envoi/infrastructure.handlers';
import { api } from '@/demo/outils';
import { renderScreen } from '../../helpers/renderScreen';

function ligne(i: number, extra: Partial<AdresseEnvoi> = {}): AdresseEnvoi {
  return {
    id: `00000000-0000-4000-8000-${String(i).padStart(12, '0')}`, adresse: `b${i}@dom-${i % 6}.example`, domaine: `dom-${i % 6}.example`,
    palier: 'P2', envoyes_aujourdhui: 30, limite_envoi: 125, plaintes_7j: 0, rebonds_durs_7j: 1, etat: 'active', motif: null,
    chauffe_id: `domaine:dom-${i % 6}.example`, peut_reculer: true, peut_pauser: true,
    ...extra,
  };
}

const lecture = (data: AdresseEnvoi[]): HttpHandler => http.get(api('/envoi/boites/adresses'), () => HttpResponse.json({ data }));

async function monter(...surcharges: HttpHandler[]) {
  await renderScreen(<AdressesEnvoiPage />, { path: '/envoi/boites/adresses', handlers: [...surcharges, ...handlersDemo] });
  await screen.findByRole('heading', { level: 1, name: 'Adresses d’envoi' });
}

describe('AdressesEnvoiPage', () => {
  beforeEach(() => demoDb.reinitialiser());

  it('48 boîtes : 48 cartes, chacune avec domaine, palier, envoyés sur 125, plaintes et rebonds', async () => {
    await monter(lecture(Array.from({ length: 48 }, (_, i) => ligne(i))));
    const liste = await screen.findByRole('list', { name: 'Adresses d’envoi' });
    const cartes = within(liste).getAllByRole('listitem');
    expect(cartes).toHaveLength(48);
    const c = cartes[1]!;
    expect(c).toHaveTextContent('b1@dom-1.example');
    expect(c).toHaveTextContent('dom-1.example');
    expect(c).toHaveTextContent('P2');
    expect(c).toHaveTextContent('30/125');
    expect(c).toHaveTextContent(/plaintes \(7 jours\)\s*0/i);
    expect(c).toHaveTextContent(/rebonds durs \(7 jours\)\s*1/i);
  });

  it('lisible à 390 px : une colonne sur mobile, pas de tableau, textes qui passent à la ligne', async () => {
    await monter(lecture([ligne(1)]));
    const liste = await screen.findByRole('list', { name: 'Adresses d’envoi' });
    expect(liste.className).toMatch(/grid-cols-1|grid(?!.*grid-cols-[2-9])/);
    expect(screen.queryByRole('table')).toBeNull();
    expect(within(liste).getByText('b1@dom-1.example').className).toMatch(/break-all/);
  });

  it('affiche les quatre états avec leur motif', async () => {
    await monter(lecture([
      ligne(1),
      ligne(2, { etat: 'en_pause', motif: 'suspension_manuelle', peut_pauser: false }),
      ligne(3, { etat: 'bloquee', motif: 'Refus 5.7.x : 3 aujourd’hui sur le domaine' }),
      ligne(4, { etat: 'marquee_spam', motif: 'Message classé indésirable chez une boîte témoin' }),
    ]));
    expect(await screen.findByRole('listitem', { name: /b1@/ })).toHaveTextContent(/^.*Active/s);
    expect(screen.getByRole('listitem', { name: /b2@/ })).toHaveTextContent(/En pause/);
    const bloquee = screen.getByRole('listitem', { name: /b3@/ });
    expect(bloquee).toHaveTextContent(/Bloquée/);
    expect(bloquee).toHaveTextContent('Refus 5.7.x : 3 aujourd’hui sur le domaine');
    const spam = screen.getByRole('listitem', { name: /b4@/ });
    expect(spam).toHaveTextContent(/Marquée spam/);
    expect(spam).toHaveTextContent(/indésirable chez une boîte témoin/);
  });

  it('n’offre que « Reculer » et « Mettre en pause », jamais « Monter »', async () => {
    await monter(lecture([ligne(1), ligne(2, { peut_reculer: false, peut_pauser: false, etat: 'en_pause', motif: 'x' })]));
    await screen.findByRole('list', { name: 'Adresses d’envoi' });
    const noms = screen.getAllByRole('button').map((b) => b.getAttribute('aria-label') ?? b.textContent ?? '');
    expect(noms.length).toBeGreaterThan(0);
    for (const n of noms) expect(n).toMatch(/^(Reculer|Mettre en pause)/);
    expect(screen.queryByRole('button', { name: /monter|avancer|reprendre|réactiver/i })).toBeNull();
    const deux = screen.getByRole('listitem', { name: /b2@/ });
    expect(within(deux).queryByRole('button')).toBeNull();
  });

  it('administrateur (peut_reculer=false) : pas de « Reculer » (la route exige le propriétaire), « Mettre en pause » reste offert', async () => {
    await monter(lecture([ligne(1, { peut_reculer: false })]));
    const carte = await screen.findByRole('listitem', { name: /b1@/ });
    expect(within(carte).queryByRole('button', { name: /Reculer/ })).toBeNull();
    expect(within(carte).getByRole('button', { name: /Mettre en pause : b1@/ })).toBeInTheDocument();
  });

  it('reculer demande confirmation, puis recule le DOMAINE de la boîte', async () => {
    const u = userEvent.setup();
    const appels: string[] = [];
    await monter(lecture([ligne(1)]), http.post(api('/envoi/chauffe/:id/reculer'), ({ params }) => { appels.push(String(params['id'])); return HttpResponse.json({}); }));
    await u.click(await screen.findByRole('button', { name: /Reculer d’un palier : b1@dom-1.example/ }));
    const dialogue = await screen.findByRole('dialog');
    expect(dialogue).toHaveTextContent(/dom-1\.example/);
    await u.click(within(dialogue).getByRole('button', { name: 'Annuler' }));
    expect(appels).toEqual([]);
    await u.click(screen.getByRole('button', { name: /Reculer d’un palier : b1@/ }));
    await u.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Reculer' }));
    expect(await screen.findByRole('status')).toHaveTextContent(/reculé/i);
    expect(appels).toEqual(['domaine:dom-1.example']);
  });

  it('mettre en pause suspend la boîte après confirmation', async () => {
    const u = userEvent.setup();
    const appels: string[] = [];
    await monter(lecture([ligne(1)]), http.post(api('/envoi/boites/:id/suspendre'), ({ params }) => { appels.push(String(params['id'])); return HttpResponse.json({}); }));
    await u.click(await screen.findByRole('button', { name: /Mettre en pause : b1@dom-1.example/ }));
    await u.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Mettre en pause' }));
    expect(await screen.findByRole('status')).toHaveTextContent(/en pause/i);
    expect(appels).toEqual([ligne(1).id]);
  });

  it('403 : message clair, aucune donnée affichée', async () => {
    await monter(http.get(api('/envoi/boites/adresses'), () => HttpResponse.json({ error: 'interdit', message: 'Accès refusé.' }, { status: 403 })));
    expect(await screen.findByRole('alert')).toBeInTheDocument();
    expect(screen.queryByRole('list', { name: 'Adresses d’envoi' })).toBeNull();
  });

  it('démo : la liste des boîtes de démonstration se lit sans erreur', async () => {
    await monter();
    const liste = await screen.findByRole('list', { name: 'Adresses d’envoi' });
    expect(within(liste).getAllByRole('listitem').length).toBeGreaterThan(0);
  });
});
