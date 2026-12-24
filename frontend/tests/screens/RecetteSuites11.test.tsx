/** Recette, suites 11 : rien ne se classe sans sa fiche à l'écran, STOP toujours possible et visible, envoi confirmé si la réponse est partie, échecs nommés. Données FICTIVES (dépôt public). */
import type { ReactNode } from 'react';
import { beforeEach, describe, expect, it } from 'vitest';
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

type Vue = Awaited<ReturnType<typeof renderScreen>>;
type Reponse = ReturnType<typeof demoDb.reponses.tous>[number];

const recus: string[] = [];
/** Chaque écriture reçue par le serveur : « geste identifiant ». */
const espion = http.post(apiUrl('/envoi/reponses/:id/:geste'), ({ params }) => { recus.push(`${String(params['geste'])} ${String(params['id'])}`); return undefined; });

beforeEach(() => { demoDb.reinitialiser(); recus.length = 0; });

const OWNER = getJson('/auth/me', { user: { id: 'u', totp_enabled_at: '2026-12-01' }, roles: ['owner'], permissions: ['companies.view', 'users.manage', 'workspaces.manage', 'contacts.view_pii'] });
const PARTIE = /Cette réponse n’est plus dans cette liste/;
const SANS_FICHE = /Rien n’a été classé : la fiche de cette réponse n’est pas affichée/;
const DEJA_TRAITEE = /quelqu’un l’a peut-être déjà traitée/;
const ECHEC = /n’a pas pu être enregistré/;
const FERMEE = /la fenêtre s’est fermée/;
const fenetre = () => within(screen.getByRole('dialog'));
const cliquer = async (nom: string | RegExp) => { await userEvent.click(await screen.findByRole('button', { name: nom })); };
const pause = () => act(async () => { await new Promise((ok) => { setTimeout(ok, 50); }); });
const relire = async (vue: Vue) => { await act(async () => { await vue.queryClient.invalidateQueries({ queryKey: ['envoi', 'reponses'] }); }); await pause(); };
const numero = (n: number) => `Test-${String(n).padStart(3, '0')}`;
const fiche = (n: number) => screen.findByRole('article', { name: `Réponse de Zoe ${numero(n)}` });
const carte = (n: number) => screen.findByRole('article', { name: new RegExp(`z${n}@`) });
const erreurServeur = () => HttpResponse.json({}, { status: 500 });
/** Une porte fermée : la réponse du serveur attend `ouvrir()`. */
function porte() {
  let ouvrir = () => {};
  const attente = new Promise<void>((ok) => { ouvrir = ok; });
  return { attente, ouvrir: async () => { ouvrir(); await pause(); } };
}

const monter = (ecran: ReactNode, path: string, handlers: HttpHandler[] = []) =>
  renderScreen(ecran, { path, url: path, handlers: [...handlers, espion, ...reponses, OWNER], consoleFeatures: 'open', landingRoutes: ['/', '/envoi/reponses', '/envoi/reponses/a-rattacher', '/envoi/reponses/traitees'].filter((d) => d !== path) });
const aTraiter = (handlers: HttpHandler[] = []) => monter(<ReponsesPage />, '/envoi/reponses', handlers);
const aRattacher = (handlers: HttpHandler[] = []) => monter(<ReponsesARattacherPage />, '/envoi/reponses/a-rattacher', handlers);

/** `combien` réponses fictives dans la file voulue, et elles seules, de la plus récente (001) à la plus ancienne. */
function semer(combien: number, valeurs: Partial<Reponse>): void {
  const modele = demoDb.reponses.tous()[0]!;
  const autre = valeurs.traitee === true ? { traitee: false } : { traitee: true, classement: 'refus' as const };
  for (const id of ['rep-morin-autre', 'rep-demo-costa', 'rep-demo-perrin', 'rep-demo-meyer']) if (!demoDb.reponses.trouver(id)) demoDb.reponses.ajouter({ ...modele, id });
  for (const r of demoDb.reponses.tous()) demoDb.reponses.modifier(r.id, autre);
  for (let n = 1; n <= combien; n++) {
    demoDb.reponses.ajouter({ ...modele, id: `rep-t-${n}`, prenom: 'Zoe', nom: numero(n), de: `z${n}@essai.example`, organisation: demoDb.entreprises.tous().find((e) => e.siren)!.denomination, destinataire_id: null, suggestion: { classement: 'question', confiance: 80 }, recue_le: new Date(Date.UTC(2026, 0, 1) - n * 60_000).toISOString(), ...valeurs });
  }
}
/** Un collègue classe la réponse ailleurs. */
const collegue = (n: number) => { demoDb.reponses.modifier(`rep-t-${n}`, { traitee: true, classement: 'refus' }); };
const question = { traitee: false, classement: 'question' } as const;
const inconnue = { traitee: false, classement: 'a_rattacher' } as const;

describe('1. à traiter : aucune touche ne classe une réponse dont la fiche n’est pas affichée', () => {
  /** La fiche de la réponse 1 échoue tant que `etat.casse`, ou attend la porte. */
  const ficheUne = (repondre: () => Response | undefined | Promise<Response | undefined>) => http.get(apiUrl('/envoi/reponses/rep-t-1'), repondre);

  it('fiche en erreur : la touche 1 ne classe rien et le dit ; témoin : relue, la touche classe et le message est parti', async () => {
    semer(2, question);
    let casse = true;
    await aTraiter([ficheUne(() => (casse ? erreurServeur() : undefined))]);
    await screen.findByRole('button', { name: 'Réessayer' });
    await userEvent.keyboard('1');
    expect(await screen.findByText(SANS_FICHE)).toHaveAttribute('role', 'alert');
    await pause();
    expect(recus).toEqual([]);
    casse = false;
    await cliquer('Réessayer');
    await fiche(1);
    expect(screen.queryByText(SANS_FICHE)).toBeNull();
    await userEvent.keyboard('1');
    await waitFor(() => { expect(recus).toEqual(['classer rep-t-1']); });
  });

  it('fiche en chargement : la touche 1 ne classe rien et le dit ; témoin : arrivée, elle classe', async () => {
    semer(2, question);
    const p = porte();
    await aTraiter([ficheUne(async () => { await p.attente; return undefined; })]);
    await screen.findByRole('status', { name: 'Chargement de la réponse' });
    await userEvent.keyboard('1');
    expect(await screen.findByText(SANS_FICHE)).toBeVisible();
    expect(recus).toEqual([]);
    await p.ouvrir();
    await fiche(1);
    expect(screen.queryByText(SANS_FICHE)).toBeNull();
    await userEvent.keyboard('1');
    await waitFor(() => { expect(recus).toEqual(['classer rep-t-1']); });
  });

  it.each([['touche S', () => userEvent.keyboard('s')], ['bouton', () => cliquer('STOP')]])('fiche en erreur, STOP par %s : fenêtre visible, nommée, et le STOP est enregistré', async (_nom, stop) => {
    semer(2, question);
    await aTraiter([ficheUne(erreurServeur)]);
    await screen.findByRole('button', { name: 'Réessayer' });
    await stop();
    expect(await screen.findByRole('dialog')).toHaveTextContent(`Mettre Zoe ${numero(1)} à l’écart`);
    await userEvent.click(fenetre().getByRole('button', { name: 'Confirmer le STOP' }));
    await waitFor(() => { expect(demoDb.reponses.trouver('rep-t-1')?.classement).toBe('stop'); });
    await fiche(2);
    expect(screen.queryByRole('dialog')).toBeNull();
    expect(recus).toEqual(['classer rep-t-1']);
  });

  it('fiche en erreur, puis réponse partie de la liste : le STOP reste possible, et son échec se dit dans la fenêtre', async () => {
    semer(2, question);
    let refuse = true;
    const vue = await aTraiter([ficheUne(erreurServeur), http.post(apiUrl('/envoi/reponses/:id/classer'), () => (refuse ? erreurServeur() : undefined))]);
    await screen.findByRole('button', { name: 'Réessayer' });
    collegue(1);
    await relire(vue);
    expect(screen.getByText(PARTIE)).toBeVisible();
    await userEvent.keyboard('s');
    await userEvent.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Confirmer le STOP' }));
    expect(await fenetre().findByRole('alert')).toHaveTextContent(/n’a pas été enregistré/);
    refuse = false;
    await userEvent.click(fenetre().getByRole('button', { name: 'Confirmer le STOP' }));
    await waitFor(() => { expect(demoDb.reponses.trouver('rep-t-1')?.classement).toBe('stop'); });
  });

  it('fenêtre du STOP ouverte pendant le chargement : la case cochée reste quand la fiche arrive', async () => {
    semer(1, question);
    const p = porte();
    await aTraiter([ficheUne(async () => { await p.attente; return undefined; })]);
    await screen.findByRole('status', { name: 'Chargement de la réponse' });
    await userEvent.keyboard('s');
    const ouverte = await screen.findByRole('dialog');
    await userEvent.click(fenetre().getByRole('checkbox', { name: /Étendre/ }));
    await p.ouvrir();
    await fiche(1);
    expect(screen.getByRole('dialog')).toBe(ouverte);
    expect(fenetre().getByRole('checkbox', { name: /Étendre/ })).toBeChecked();
  });

  it('liste en erreur, fiche cachée : la touche 1 le dit ; S ouvre une fenêtre visible', async () => {
    semer(2, question);
    let casse = false;
    const vue = await aTraiter([http.get(apiUrl('/envoi/reponses'), () => (casse ? erreurServeur() : undefined))]);
    await fiche(1);
    casse = true;
    await relire(vue);
    expect(screen.queryByRole('article')).toBeNull();
    await userEvent.keyboard('1');
    expect(await screen.findByText(SANS_FICHE)).toBeVisible();
    expect(recus).toEqual([]);
    await userEvent.keyboard('s');
    expect(await screen.findByRole('dialog')).toHaveTextContent(`Mettre Zoe ${numero(1)} à l’écart`);
  });
});

it('2. à rattacher : rattachée pendant que sa fenêtre est ouverte, le succès est dit, sans faux message ; témoin : prise par un collègue, la fermeture est dite', async () => {
  semer(2, inconnue);
  const p = porte();
  const vue = await aRattacher([http.post(apiUrl('/envoi/reponses/:id/rattacher'), async () => { await p.attente; return undefined; })]);
  await userEvent.click((await within(await carte(1)).findAllByRole('button', { name: 'Rattacher' }))[0]!);
  await userEvent.click(within(await carte(1)).getByRole('button', { name: /Créer une nouvelle fiche/ }));
  expect(screen.getByRole('dialog')).toHaveTextContent('z1@essai.example');
  await p.ouvrir();
  expect(await screen.findByRole('status', { name: 'Rattachement terminé' })).toBeVisible();
  await waitFor(() => { expect(screen.queryByRole('article', { name: /z1@/ })).toBeNull(); });
  expect(screen.queryByText(FERMEE)).toBeNull();
  await userEvent.click(within(await carte(2)).getByRole('button', { name: /Créer une nouvelle fiche/ }));
  collegue(2);
  await relire(vue);
  expect(screen.getByText(FERMEE)).toBeVisible();
});

describe('3. répondre à une réponse partie de la liste', () => {
  it('prévenu avant l’envoi, rien ne part sans confirmation ; confirmé, elle part une fois', async () => {
    semer(2, question);
    const vue = await aTraiter();
    await fiche(1);
    await userEvent.type(screen.getByLabelText('Votre réponse'), 'Texte fictif');
    collegue(1);
    await relire(vue);
    expect(screen.getByText(PARTIE)).not.toHaveTextContent(/Seul un STOP/);
    expect(screen.getByText(PARTIE)).toHaveTextContent(/confirmation/);
    await cliquer('Envoyer la réponse');
    expect(await screen.findByText(DEJA_TRAITEE)).toBeVisible();
    await pause();
    expect(recus).toEqual([]);
    await cliquer('Ne pas envoyer');
    expect(screen.queryByText(DEJA_TRAITEE)).toBeNull();
    expect(screen.getByLabelText('Votre réponse')).toHaveValue('Texte fictif');
    expect(screen.getByRole('form', { name: 'Répondre dans le même fil' })).toHaveFocus();
    await cliquer('Envoyer la réponse');
    await cliquer('Envoyer quand même');
    await waitFor(() => { expect(recus).toEqual(['repondre rep-t-1']); });
    await waitFor(() => { expect(screen.getByLabelText('Votre réponse')).toHaveValue(''); });
    expect(screen.queryByText(DEJA_TRAITEE)).toBeNull();
  });

  it('témoin : encore dans la liste, elle part sans question', async () => {
    semer(1, question);
    await aTraiter();
    await fiche(1);
    await userEvent.type(screen.getByLabelText('Votre réponse'), 'Texte fictif');
    await cliquer('Envoyer la réponse');
    await waitFor(() => { expect(recus).toEqual(['repondre rep-t-1']); });
    expect(screen.queryByText(DEJA_TRAITEE)).toBeNull();
  });
});

describe('4. classement au bouton, puis passage à la suivante', () => {
  it.each([
    ['refusé par le serveur', erreurServeur, ECHEC],
    ['réponse du serveur perdue', () => HttpResponse.error(), /nous ne savons pas/],
  ])('%s : la page le dit en nommant la réponse', async (_nom, rendre, texte) => {
    semer(2, question);
    const p = porte();
    await aTraiter([http.post(apiUrl('/envoi/reponses/rep-t-1/classer'), async () => { await p.attente; return rendre(); })]);
    await fiche(1);
    await cliquer(/Pas intéressé/);
    await userEvent.keyboard('j');
    await fiche(2);
    await p.ouvrir();
    const dit = await screen.findByText(texte);
    expect(dit).toHaveAttribute('role', 'alert');
    expect(dit).toHaveTextContent(`Zoe ${numero(1)} :`);
    expect(screen.getByRole('article')).toHaveAccessibleName(`Réponse de Zoe ${numero(2)}`);
  });

  it('témoins : resté sur la réponse, l’échec se dit dans sa fiche, une seule fois ; réussi après J, aucun échec et le résumé est affiché', async () => {
    semer(2, question);
    let refuse = true;
    const p = porte();
    await aTraiter([http.post(apiUrl('/envoi/reponses/rep-t-1/classer'), async () => { if (refuse) return erreurServeur(); await p.attente; return undefined; })]);
    await fiche(1);
    await cliquer(/Pas intéressé/);
    expect(await within(await fiche(1)).findByText(ECHEC)).toBeVisible();
    expect(screen.getAllByText(ECHEC)).toHaveLength(1);
    refuse = false;
    await cliquer(/Pas intéressé/);
    await userEvent.keyboard('j');
    await fiche(2);
    await p.ouvrir();
    expect(await screen.findByRole('status', { name: 'Résumé envoyé au CRM' })).toHaveTextContent(numero(1));
    expect(screen.queryByText(ECHEC)).toBeNull();
  });
});

it('5. à rattacher : relecture de la liste en erreur, la fenêtre « nouvelle fiche » reste avec sa saisie ; témoin : fermée, l’erreur se dit', async () => {
  semer(2, inconnue);
  let casse = false;
  const vue = await aRattacher([http.get(apiUrl('/envoi/reponses'), () => (casse ? erreurServeur() : undefined))]);
  await userEvent.click(within(await carte(2)).getByRole('button', { name: /Créer une nouvelle fiche/ }));
  const ouverte = screen.getByRole('dialog');
  await userEvent.clear(fenetre().getByLabelText('Nom'));
  await userEvent.type(fenetre().getByLabelText('Nom'), 'Saisie');
  casse = true;
  await relire(vue);
  expect(screen.getByRole('dialog')).toBe(ouverte);
  expect(fenetre().getByLabelText('Nom')).toHaveValue('Saisie');
  expect(screen.getByText(/L’état n’a pas pu être relu/)).toBeInTheDocument();
  await userEvent.click(fenetre().getByRole('button', { name: 'Annuler' }));
  expect(await screen.findByRole('button', { name: 'Réessayer' })).toBeVisible();
  expect(screen.queryByRole('article')).toBeNull();
});

it('6. démo, réponses traitées : comme le serveur, le nom ou un bout d’adresse ne trouve rien ; témoin : l’adresse entière, casse et espaces indifférents', async () => {
  semer(2, { traitee: true, classement: 'refus' });
  await monter(<ReponsesTraiteesPage />, '/envoi/reponses/traitees');
  const champ = await screen.findByRole('searchbox', { name: 'Rechercher une adresse e-mail exacte' });
  await screen.findByRole('listitem', { name: `Réponse de Zoe ${numero(1)}` });
  for (const q of ['Zoe', 'z1@essai', numero(1)]) {
    await userEvent.clear(champ);
    await userEvent.type(champ, q);
    expect(await screen.findByText(/seulement l’adresse e-mail exacte/)).toBeVisible();
  }
  await userEvent.clear(champ);
  await userEvent.type(champ, ' Z1@Essai.example ');
  expect(await screen.findByRole('listitem', { name: `Réponse de Zoe ${numero(1)}` })).toBeVisible();
  expect(screen.queryByRole('listitem', { name: `Réponse de Zoe ${numero(2)}` })).toBeNull();
});
