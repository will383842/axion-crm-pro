/** Recette, suites 9 : suite des listes de réponses, état d'entreprise inconnu, classement hors ligne, désinscription unique en démo. Données FICTIVES (dépôt public). */
import type { ReactNode } from 'react';
import { onlineManager } from '@tanstack/react-query';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import { act, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { HttpHandler } from 'msw';

import { demoDb } from '@/demo/base';
import { handlers as reponses } from '@/demo/handlers/envoi/reponses.handlers';
import { ReponsesARattacherPage } from '@/features/envoi/reponses/ReponsesARattacherPage';
import { ReponsesPage } from '@/features/envoi/reponses/ReponsesPage';
import { ReponsesTraiteesPage } from '@/features/envoi/reponses/ReponsesTraiteesPage';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, getJson, http, HttpResponse } from '../msw/handlers';

beforeEach(() => { demoDb.reinitialiser(); });
afterEach(() => { act(() => { onlineManager.setOnline(true); }); });

const OWNER = getJson('/auth/me', { user: { id: 'u', totp_enabled_at: '2026-12-01' }, roles: ['owner'], permissions: ['companies.view', 'users.manage', 'workspaces.manage', 'contacts.view_pii'] });
const ETENDRE = /^Étendre à toute l’organisation/;
const HORS_LIGNE = /Vous êtes hors ligne : rien n’est parti/;
const fenetre = () => within(screen.getByRole('dialog'));
/** Machine chargée : le premier rendu dépasse la seconde accordée par défaut. On attend plus longtemps, on n'exige pas moins. */
const PATIENCE = { timeout: 10_000 };
const cliquer = async (nom: string | RegExp) => { await userEvent.click(await screen.findByRole('button', { name: nom }, PATIENCE)); };
const pause = () => act(async () => { await new Promise((ok) => { setTimeout(ok, 50); }); });

const monter = (ecran: ReactNode, path: string, handlers: HttpHandler[] = []) =>
  renderScreen(ecran, { path, url: path, handlers: [...handlers, ...reponses, OWNER], consoleFeatures: 'open', landingRoutes: ['/', '/envoi/reponses', '/envoi/reponses/a-rattacher', '/envoi/reponses/traitees'].filter((d) => d !== path) });

type Reponse = ReturnType<typeof demoDb.reponses.tous>[number];
const connue = () => demoDb.entreprises.tous().find((e) => e.siren)!;
const numero = (n: number) => `Test-${String(n).padStart(3, '0')}`;

/** `combien` réponses fictives dans la file voulue, et elles seules, de la plus récente (001) à la plus ancienne. */
function semer(combien: number, valeurs: Partial<Reponse>): void {
  const modele = demoDb.reponses.tous()[0]!;
  const autre = valeurs.traitee === true ? { traitee: false } : { traitee: true, classement: 'refus' as const };
  // La démo ajoute ces quatre réponses à la première lecture : les poser ici les tient hors de la file.
  for (const id of ['rep-morin-autre', 'rep-demo-costa', 'rep-demo-perrin', 'rep-demo-meyer']) if (!demoDb.reponses.trouver(id)) demoDb.reponses.ajouter({ ...modele, id });
  for (const r of demoDb.reponses.tous()) demoDb.reponses.modifier(r.id, autre);
  for (let n = 1; n <= combien; n++) {
    demoDb.reponses.ajouter({ ...modele, id: `rep-t-${n}`, prenom: 'Zoe', nom: numero(n), de: `z${n}@essai.example`, organisation: connue().denomination, destinataire_id: null, suggestion: { classement: 'question', confiance: 80 }, recue_le: new Date(Date.UTC(2026, 0, 1) - n * 60_000).toISOString(), ...valeurs });
  }
}

describe('1. au-delà de 100 réponses : la suite de la liste', () => {
  const lignes = () => within(screen.getByRole('list', { name: 'Réponses traitées' })).getAllByRole('listitem');

  it('réponses traitées : le vrai total, la page suivante au clavier, et le plus ancien STOP s’étend', async () => {
    semer(230, { traitee: true, classement: 'stop' });
    await monter(<ReponsesTraiteesPage />, '/envoi/reponses/traitees');
    const pages = await screen.findByRole('navigation', { name: 'Pages des réponses' });
    expect(pages).toHaveTextContent('Page 1 sur 3 · 230 réponses');
    expect(lignes()).toHaveLength(100);
    expect(within(pages).getByRole('button', { name: 'Précédent' })).toBeDisabled();

    for (const attendue of [2, 3]) {
      within(screen.getByRole('navigation', { name: 'Pages des réponses' })).getByRole('button', { name: 'Suivant' }).focus();
      await userEvent.keyboard('{Enter}');
      expect(await screen.findByText(new RegExp(`Page ${attendue} sur 3`))).toBeVisible();
      // Le clavier repart du haut de la nouvelle page, jamais d'un bouton disparu.
      expect(document.activeElement).not.toBe(document.body);
    }
    expect(screen.getByRole('button', { name: 'Suivant' })).toBeDisabled();
    expect(lignes()).toHaveLength(30);
    await cliquer(`Étendre à toute l’organisation le STOP de Zoe ${numero(230)}`);
    await userEvent.click(fenetre().getByRole('button', { name: ETENDRE }));
    expect(await screen.findByText(/L’entreprise n’est plus à démarcher/)).toBeVisible();
    // Le geste ne ramène pas à la première page.
    expect(await screen.findByText(/Page 3 sur 3/)).toBeVisible();
    await cliquer('Précédent');
    expect(await screen.findByText(/Page 2 sur 3/)).toBeVisible();
  }, 30_000);

  it('un filtre repart de la première page, avec son propre total ; témoin : jusqu’à 100 réponses, pas de pages', async () => {
    semer(120, { traitee: true, classement: 'refus' });
    demoDb.reponses.modifier('rep-t-1', { classement: 'question' });
    await monter(<ReponsesTraiteesPage />, '/envoi/reponses/traitees');
    await cliquer('Suivant');
    expect(await screen.findByText(/Page 2 sur 2 · 120 réponses/)).toBeVisible();
    await userEvent.selectOptions(screen.getByLabelText('Classement'), 'refus');
    expect(await screen.findByText(/Page 1 sur 2 · 119 réponses/)).toBeVisible();
    await userEvent.selectOptions(screen.getByLabelText('Classement'), 'question');
    await waitFor(() => { expect(lignes()).toHaveLength(1); });
    expect(screen.queryByRole('navigation', { name: 'Pages des réponses' })).toBeNull();
  }, 30_000);

  it('réponses à traiter : J passe à la page suivante, K revient à la dernière ligne ; page vidée : retour à la précédente', async () => {
    semer(101, { traitee: false, classement: 'question' });
    await monter(<ReponsesPage />, '/envoi/reponses');
    expect(await screen.findByText(/Page 1 sur 2 · 101 réponses/)).toBeVisible();
    await userEvent.click(screen.getByRole('button', { name: new RegExp(numero(100)) }));
    await userEvent.keyboard('j');
    expect(await screen.findByRole('article', { name: `Réponse de Zoe ${numero(101)}` })).toBeVisible();
    await userEvent.keyboard('j');
    await userEvent.keyboard('k');
    expect(await screen.findByRole('article', { name: `Réponse de Zoe ${numero(100)}` })).toBeVisible();
    await userEvent.keyboard('j');
    await screen.findByRole('article', { name: `Réponse de Zoe ${numero(101)}` });
    await userEvent.keyboard('1');
    expect(await screen.findByRole('article', { name: /^Réponse de Zoe/ })).toBeVisible();
    await waitFor(() => { expect(screen.queryByText(/Page 2/)).toBeNull(); });
    expect(within(screen.getByRole('list', { name: 'Réponses à traiter' })).getAllByRole('listitem')).toHaveLength(100);
  }, 30_000);

  it('réponses à traiter : « Intéressées » compte toutes les pages, pas la seule affichée', async () => {
    semer(101, { traitee: false, classement: 'question' });
    await monter(<ReponsesPage />, '/envoi/reponses', [http.get(apiUrl('/envoi/reponses'), () => HttpResponse.json({
      data: demoDb.reponses.tous().filter((r) => !r.traitee).slice(0, 100), meta: { page: 1, par_page: 100, total: 101, pages: 2 },
      par_file: { a_traiter: 101, a_rattacher: 0, traitees: 0 }, par_classement: { question: 94, interesse: 7 },
    }))]);
    expect((await screen.findByText('Intéressées')).parentElement?.parentElement).toHaveTextContent('7');
  });

  it('à rattacher : le vrai total ; changer de page ne confirme pas un rattachement resté sans réponse', async () => {
    semer(101, { traitee: false, classement: 'a_rattacher' });
    // Une fiche proposée à chaque carte ; le rattachement reste sans réponse et n'est pas enregistré.
    await monter(<ReponsesARattacherPage />, '/envoi/reponses/a-rattacher', [
      http.get(apiUrl('/envoi/reponses/:id'), ({ params }) => HttpResponse.json({ reponse: demoDb.reponses.trouver(String(params['id'])), fil: [], suggestions_rattachement: params['id'] === 'rep-t-1' ? [{ type: 'contact', reference: '1', libelle: 'Zoe Test', raison: 'essai' }] : [] })),
      http.post(apiUrl('/envoi/reponses/:id/rattacher'), () => HttpResponse.error()),
    ]);
    expect(await screen.findByText(/101 adresses inconnues/)).toBeVisible();
    await cliquer('Rattacher');
    expect(await screen.findByText(/nous ne savons pas si/)).toBeVisible();
    await cliquer('Suivant');
    expect(await screen.findByText(/Page 2 sur 2 · 101 réponses/)).toBeVisible();
    expect(screen.queryByText(/C’est confirmé/)).toBeNull();
  }, 30_000);

  it('à rattacher, plusieurs pages : une réponse partie de la page n’est pas dite rattachée, elle a pu glisser à la suivante', async () => {
    semer(101, { traitee: false, classement: 'a_rattacher' });
    await monter(<ReponsesARattacherPage />, '/envoi/reponses/a-rattacher', [
      http.get(apiUrl('/envoi/reponses/:id'), ({ params }) => HttpResponse.json({ reponse: demoDb.reponses.trouver(String(params['id'])), fil: [], suggestions_rattachement: params['id'] === 'rep-t-1' ? [{ type: 'contact', reference: '1', libelle: 'Zoe Test', raison: 'essai' }] : [] })),
      http.post(apiUrl('/envoi/reponses/:id/rattacher'), () => { demoDb.reponses.modifier('rep-t-1', { recue_le: '2020-01-01T00:00:00Z' }); return HttpResponse.error(); }),
    ]);
    await cliquer('Rattacher');
    expect(await screen.findByText(/n’est plus sur cette page/, undefined, PATIENCE)).toBeVisible();
    expect(screen.queryByText(/C’est confirmé/)).toBeNull();
  }, 30_000);
});

describe('2. état de l’entreprise illisible : dit inconnu, jamais « pas exclue »', () => {
  it.each([['inconnu', { etat: 'inconnu', exclue: null, organisation: null }], ['absent (ancien serveur)', undefined], ['témoin : possible', { etat: 'possible', exclue: false, organisation: 'X' }]])('%s', async (_nom, extension_stop) => {
    semer(1, { traitee: true, classement: 'stop' });
    await monter(<ReponsesTraiteesPage />, '/envoi/reponses/traitees', [http.get(apiUrl('/envoi/reponses'), () => HttpResponse.json({ data: [{ ...demoDb.reponses.trouver('rep-t-1'), extension_stop }], par_file: { a_traiter: 0, a_rattacher: 0, traitees: 1 } }))]);
    const ligne = within(await screen.findByRole('listitem', { name: /Réponse de Zoe/ }));
    const lisible = extension_stop?.etat === 'possible';
    expect(ligne.queryAllByText(/État de l’entreprise inconnu/)).toHaveLength(lisible ? 0 : 1);
    expect(ligne.queryAllByText(/pas encore exclue/)).toHaveLength(lisible ? 1 : 0);
  });
});

describe('4. fenêtre du STOP quand le serveur ne donne pas l’état', () => {
  const ouvrir = async (organisation: string | null, detail: HttpHandler) => {
    semer(1, { traitee: true, classement: 'refus', organisation });
    await monter(<ReponsesTraiteesPage />, '/envoi/reponses/traitees', [detail]);
    await cliquer(/^Corriger le classement/);
    await userEvent.click(fenetre().getByRole('button', { name: 'STOP' }));
  };
  const repondre = (extension_stop?: object) => http.get(apiUrl('/envoi/reponses/:id'), () => HttpResponse.json({ reponse: { ...demoDb.reponses.trouver('rep-t-1'), ...(extension_stop ? { extension_stop } : {}) }, fil: [], suggestions_rattachement: [] }));

  it('état absent : la recherche se termine, la raison est dite, et le STOP de la personne se confirme', async () => {
    await ouvrir(null, repondre());
    expect(await fenetre().findByText(/seul le STOP de cette personne/)).toBeVisible();
    expect(fenetre().queryByText(/Recherche de l’entreprise/)).toBeNull();
    await userEvent.click(fenetre().getByRole('button', { name: 'Confirmer le STOP' }));
    await waitFor(() => { expect(demoDb.reponses.trouver('rep-t-1')?.classement).toBe('stop'); });
  });
  it('état inconnu, organisation affichée : dit, et l’extension reste proposée', async () => {
    await ouvrir('Organisation Fictive', repondre({ etat: 'inconnu', exclue: null, organisation: null }));
    expect(await fenetre().findByText(/État de l’entreprise inconnu/)).toBeVisible();
    expect(fenetre().getByRole('checkbox', { name: 'Étendre à toute l’organisation (Organisation Fictive)' })).not.toBeChecked();
  });
  it('témoin : tant que le serveur n’a pas répondu, la recherche est dite', async () => {
    await ouvrir(null, http.get(apiUrl('/envoi/reponses/:id'), () => new Promise<Response>(() => undefined)));
    expect(fenetre().getByText(/Recherche de l’entreprise/)).toBeVisible();
  });
});

describe('5. classer sans réseau : c’est dit, rien n’est parti, et rien ne part tout seul au retour', () => {
  const recues: string[] = [];
  const espions = ['classer', 'annuler'].map((geste) => http.post(apiUrl(`/envoi/reponses/:id/${geste}`), () => { recues.push(geste); return undefined; }));
  const couper = () => { act(() => { onlineManager.setOnline(false); }); };
  const rienNePart = async () => {
    expect(await screen.findByText(HORS_LIGNE)).toHaveAttribute('role', 'alert');
    act(() => { onlineManager.setOnline(true); });
    await pause();
    expect(recues).toEqual([]);
  };
  beforeEach(() => { recues.length = 0; });

  it.each([['au clavier', () => userEvent.keyboard('1')], ['au bouton', () => cliquer(/Pas intéressé/)], ['par la suggestion', () => cliquer('Appliquer la suggestion')]])('réponses à traiter, %s', async (_nom, classer) => {
    semer(1, { traitee: false, classement: 'question' });
    await monter(<ReponsesPage />, '/envoi/reponses', espions);
    await screen.findByRole('article', { name: /Réponse de Zoe/ });
    couper();
    await classer();
    await rienNePart();
    // Témoin : le même geste, réseau revenu, part une fois et efface le message.
    await classer();
    expect(await screen.findByText(/Résumé envoyé au CRM/)).toBeVisible();
    expect(recues).toEqual(['classer']);
    expect(screen.queryByText(HORS_LIGNE)).toBeNull();
  });

  it.each([['Corriger', async () => { await userEvent.click(fenetre().getByRole('button', { name: 'Question' })); }], ['Annuler', async () => { await userEvent.click(fenetre().getByRole('button', { name: 'Annuler le classement' })); }]])('réponses traitées, « %s »', async (geste, confirmer) => {
    semer(1, { traitee: true, classement: 'refus' });
    await monter(<ReponsesTraiteesPage />, '/envoi/reponses/traitees', espions);
    await cliquer(new RegExp(`^${geste} le classement`));
    couper();
    await confirmer();
    await rienNePart();
    expect(screen.queryByRole('dialog')).toBeNull();
  });

  it('témoin : un STOP hors ligne n’est jamais refusé, il attend dans sa fenêtre et part au retour', async () => {
    semer(1, { traitee: false, classement: 'question' });
    await monter(<ReponsesPage />, '/envoi/reponses', espions);
    await cliquer('STOP');
    couper();
    await userEvent.click(fenetre().getByRole('button', { name: 'Confirmer le STOP' }));
    expect(await fenetre().findByText(/rien n’est encore parti/)).toBeVisible();
    act(() => { onlineManager.setOnline(true); });
    await waitFor(() => { expect(recues).toEqual(['classer']); });
  });
});

it('6. démo : étendre un STOP déjà classé n’ajoute ni seconde désinscription ni seconde opposition', async () => {
  semer(1, { traitee: false, classement: 'question' });
  const siennes = () => [demoDb.desinscriptions.tous().filter((d) => d.adresse === 'z1@essai.example').length, demoDb.opposition.tous().filter((o) => o.valeur === 'z1@essai.example').length];
  expect(siennes()).toEqual([0, 0]);
  await monter(<ReponsesPage />, '/envoi/reponses');
  await cliquer('STOP');
  await userEvent.click(fenetre().getByRole('button', { name: 'Confirmer le STOP' }));
  await waitFor(() => { expect(siennes()).toEqual([1, 1]); });
  await fetch(apiUrl('/envoi/reponses/rep-t-1/classer'), { method: 'POST', body: JSON.stringify({ classement: 'stop', toute_organisation: true }) });
  expect(demoDb.zone<{ id: string; siren: string }>('reponses', 'ne_pas_demarcher').tous().map((x) => x.siren)).toEqual([connue().siren]);
  expect(siennes()).toEqual([1, 1]);
});
