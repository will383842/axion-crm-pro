/** Recette, suites 10 : un geste ne touche que la réponse affichée, fenêtre du STOP jamais démontée, retour de page, gestes hors ligne. Données FICTIVES (dépôt public). */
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

type Vue = Awaited<ReturnType<typeof renderScreen>>;
type Reponse = ReturnType<typeof demoDb.reponses.tous>[number];

const recus: string[] = [];
/** Chaque écriture reçue par le serveur : « geste identifiant ». */
const espion = http.post(apiUrl('/envoi/reponses/:id/:geste'), ({ params }) => { recus.push(`${String(params['geste'])} ${String(params['id'])}`); return undefined; });

beforeEach(() => { demoDb.reinitialiser(); recus.length = 0; });
afterEach(() => { act(() => { onlineManager.setOnline(true); }); });

const OWNER = getJson('/auth/me', { user: { id: 'u', totp_enabled_at: '2026-12-01' }, roles: ['owner'], permissions: ['companies.view', 'users.manage', 'workspaces.manage', 'contacts.view_pii'] });
const PARTIE = /Cette réponse n’est plus dans cette liste/;
const RIEN_CLASSE = /Rien n’a été classé/;
const HORS_LIGNE = /Vous êtes hors ligne : rien n’est parti/;
const fenetre = () => within(screen.getByRole('dialog'));
const cliquer = async (nom: string | RegExp) => { await userEvent.click(await screen.findByRole('button', { name: nom })); };
const pause = () => act(async () => { await new Promise((ok) => { setTimeout(ok, 50); }); });
const relire = async (vue: Vue) => { await act(async () => { await vue.queryClient.invalidateQueries({ queryKey: ['envoi', 'reponses'] }); }); await pause(); };
const numero = (n: number) => `Test-${String(n).padStart(3, '0')}`;
const fiche = (n: number) => screen.findByRole('article', { name: `Réponse de Zoe ${numero(n)}` });

const monter = (ecran: ReactNode, path: string, handlers: HttpHandler[] = []) =>
  renderScreen(ecran, { path, url: path, handlers: [...handlers, espion, ...reponses, OWNER], consoleFeatures: 'open', landingRoutes: ['/', '/envoi/reponses', '/envoi/reponses/a-rattacher', '/envoi/reponses/traitees'].filter((d) => d !== path) });
const aTraiter = (handlers: HttpHandler[] = []) => monter(<ReponsesPage />, '/envoi/reponses', handlers);
const traitees = (handlers: HttpHandler[] = []) => monter(<ReponsesTraiteesPage />, '/envoi/reponses/traitees', handlers);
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
const arriver = () => { demoDb.reponses.ajouter({ ...demoDb.reponses.trouver('rep-t-1')!, id: 'rep-neuve', nom: 'Neuve', recue_le: '2030-01-01T00:00:00Z' }); };
/** Un collègue classe la réponse ailleurs. */
const collegue = (n: number) => { demoDb.reponses.modifier(`rep-t-${n}`, { traitee: true, classement: 'refus' }); };
const question = { traitee: false, classement: 'question' } as const;

describe('1. à traiter : un geste ne touche que la réponse affichée', () => {
  it.each([
    ['à l’ouverture', 1, () => Promise.resolve()],
    ['après « Suivant »', 101, () => cliquer('Suivant')],
    ['après J en bas de page', 101, async () => { await cliquer(new RegExp(numero(100))); await userEvent.keyboard('j'); }],
  ])('liste décalée %s : la fiche reste sur la même personne, et la touche 1 ne classe qu’elle', async (_nom, n, aller) => {
    semer(230, question);
    const vue = await aTraiter();
    await fiche(1);
    await aller();
    await fiche(n);
    arriver();
    await relire(vue);
    expect(screen.getByRole('article')).toHaveAccessibleName(`Réponse de Zoe ${numero(n)}`);
    expect(screen.queryByText(PARTIE)).toBeNull();
    await userEvent.keyboard('1');
    await waitFor(() => { expect(recus).toEqual([`classer rep-t-${n}`]); });
  }, 30_000);

  it('K revient à la dernière ligne ; décalée, elle glisse sur l’autre page : c’est dit, la touche 1 ne classe personne', async () => {
    semer(230, question);
    const vue = await aTraiter();
    await cliquer('Suivant');
    await fiche(101);
    await userEvent.keyboard('k');
    await fiche(100);
    arriver();
    await relire(vue);
    expect(screen.getByRole('article')).toHaveAccessibleName(`Réponse de Zoe ${numero(100)}`);
    expect(screen.getByText(PARTIE)).toBeVisible();
    await userEvent.keyboard('1');
    expect(await screen.findByText(RIEN_CLASSE)).toBeVisible();
    await pause();
    expect(recus).toEqual([]);
  }, 30_000);

  it.each([['au clavier', () => userEvent.keyboard('1')], ['au bouton', () => cliquer(/Pas intéressé/)], ['par la suggestion', () => cliquer('Appliquer la suggestion')]])('réponse classée par un collègue, %s : dit, rien n’est classé ; puis la suivante, sur demande', async (_nom, classer) => {
    semer(3, question);
    const vue = await aTraiter();
    await cliquer(new RegExp(numero(2)));
    await fiche(2);
    collegue(2);
    await relire(vue);
    expect(screen.getByRole('article')).toHaveAccessibleName(`Réponse de Zoe ${numero(2)}`);
    expect(screen.getByText(PARTIE).closest('[role="status"]')).not.toBeNull();
    await classer();
    expect(await screen.findByText(RIEN_CLASSE)).toHaveAttribute('role', 'alert');
    await pause();
    expect(recus).toEqual([]);
    // Témoin : la suivante, demandée, se classe normalement.
    await cliquer('Passer à la suivante');
    await fiche(3);
    expect(screen.queryByText(PARTIE)).toBeNull();
    await classer();
    await waitFor(() => { expect(recus).toEqual(['classer rep-t-3']); });
    expect(screen.queryByText(RIEN_CLASSE)).toBeNull();
  });

  it('réponse partie de la liste : le STOP de la personne n’est jamais refusé ; J passe à la suivante', async () => {
    semer(3, question);
    const vue = await aTraiter();
    await fiche(1);
    collegue(1);
    await relire(vue);
    await userEvent.keyboard('s');
    await userEvent.click(fenetre().getByRole('button', { name: 'Confirmer le STOP' }));
    await waitFor(() => { expect(recus).toEqual(['classer rep-t-1']); });
    expect(demoDb.reponses.trouver('rep-t-1')?.classement).toBe('stop');
    await fiche(2);
    collegue(2);
    await relire(vue);
    await userEvent.keyboard('1');
    expect(await screen.findByText(RIEN_CLASSE)).toBeVisible();
    await userEvent.keyboard('j');
    await fiche(3);
    // Le refus parlait de la réponse précédente : il ne reste pas au-dessus de celle-ci.
    expect(screen.queryByText(RIEN_CLASSE)).toBeNull();
  });

  it('dernière de la page 2, classée par un collègue : la page recule, mais personne d’autre ne prend sa place', async () => {
    semer(101, question);
    const vue = await aTraiter();
    await cliquer('Suivant');
    await fiche(101);
    collegue(101);
    await relire(vue);
    await waitFor(() => { expect(screen.getAllByRole('listitem').length).toBeGreaterThanOrEqual(100); });
    await fiche(101);
    expect(screen.getByText(PARTIE)).toBeVisible();
    await userEvent.keyboard('1');
    await pause();
    expect(recus).toEqual([]);
  }, 30_000);

  it('liste vidée par un collègue : dit, puis « Tout est traité » sur demande', async () => {
    semer(1, question);
    const vue = await aTraiter();
    await fiche(1);
    collegue(1);
    await relire(vue);
    expect(screen.getByText(PARTIE)).toBeVisible();
    await cliquer('Passer à la suivante');
    expect(await screen.findByText('Aucune réponse à traiter')).toBeVisible();
    await userEvent.keyboard('1');
    await pause();
    expect(recus).toEqual([]);
  });

  it('témoin : classée ici, la suivante prend sa place sans avertissement, jusqu’à la dernière', async () => {
    semer(2, question);
    await aTraiter();
    await fiche(1);
    await userEvent.keyboard('1');
    await fiche(2);
    expect(screen.queryByText(PARTIE)).toBeNull();
    await cliquer(/Pas intéressé/);
    expect(await screen.findByText('Aucune réponse à traiter')).toBeVisible();
    expect(screen.queryByText(PARTIE)).toBeNull();
    expect(recus).toEqual(['classer rep-t-1', 'classer rep-t-2']);
  });

  it('fiche cachée par une erreur de lecture : la touche 1 ne classe personne ; témoin : relue, elle classe', async () => {
    semer(2, question);
    let casse = false;
    const vue = await aTraiter([http.get(apiUrl('/envoi/reponses'), () => (casse ? HttpResponse.json({}, { status: 500 }) : undefined))]);
    await fiche(1);
    casse = true;
    await relire(vue);
    expect(await screen.findByRole('button', { name: 'Réessayer' })).toBeVisible();
    await userEvent.keyboard('1');
    await pause();
    expect(recus).toEqual([]);
    casse = false;
    await cliquer('Réessayer');
    await fiche(1);
    await userEvent.keyboard('1');
    await waitFor(() => { expect(recus).toEqual(['classer rep-t-1']); });
  });

  it('un filtre garde la réponse affichée si elle y figure, sinon prend la première, sans avertissement', async () => {
    semer(3, question);
    demoDb.reponses.modifier('rep-t-2', { classement: 'interesse' });
    await aTraiter([http.get(apiUrl('/envoi/reponses'), ({ request }) => {
      const classe = new URL(request.url).searchParams.get('classement');
      const data = demoDb.reponses.tous().filter((r) => !r.traitee && (classe === null || r.classement === classe));
      return HttpResponse.json({ data, par_file: { a_traiter: 3, a_rattacher: 0, traitees: 0 }, par_classement: { question: 2, interesse: 1 } });
    })]);
    await cliquer(new RegExp(numero(3)));
    await cliquer('Question (2)');
    await fiche(3);
    await cliquer('Intéressé (1)');
    await fiche(2);
    expect(screen.queryByText(PARTIE)).toBeNull();
  });
});

describe('1 bis. les deux autres listes', () => {
  it.each([['Corriger', 'Question', 'classer'], ['Annuler', 'Annuler le classement', 'annuler']])('réponses traitées, « %s » : réponse partie pendant que la fenêtre est ouverte, dit et rien n’est parti', async (geste, bouton, route) => {
    semer(2, { traitee: true, classement: 'refus' });
    const vue = await traitees();
    await cliquer(`${geste} le classement de Zoe ${numero(1)}`);
    demoDb.reponses.modifier('rep-t-1', { traitee: false });
    await relire(vue);
    await userEvent.click(fenetre().getByRole('button', { name: bouton }));
    expect(await screen.findByText(RIEN_CLASSE)).toHaveAttribute('role', 'alert');
    await pause();
    expect(recus).toEqual([]);
    expect(screen.queryByRole('dialog')).toBeNull();
    // Témoin : une réponse encore dans la liste, décalée, se traite, elle et elle seule.
    await cliquer(`${geste} le classement de Zoe ${numero(2)}`);
    arriver();
    await relire(vue);
    await userEvent.click(fenetre().getByRole('button', { name: bouton }));
    await waitFor(() => { expect(recus).toEqual([`${route} rep-t-2`]); });
  });

  it('réponses traitées, STOP sur une réponse partie : jamais refusé', async () => {
    semer(1, { traitee: true, classement: 'refus' });
    const vue = await traitees();
    await cliquer(/^Corriger le classement/);
    await userEvent.click(fenetre().getByRole('button', { name: 'STOP' }));
    demoDb.reponses.modifier('rep-t-1', { traitee: false });
    await relire(vue);
    await userEvent.click(fenetre().getByRole('button', { name: 'Confirmer le STOP' }));
    await waitFor(() => { expect(demoDb.reponses.trouver('rep-t-1')?.classement).toBe('stop'); });
  });

  it('à rattacher : la fenêtre « nouvelle fiche » se ferme avec sa réponse, et c’est dit ; témoin : liste décalée, elle reste sur la même', async () => {
    semer(2, { traitee: false, classement: 'a_rattacher' });
    const vue = await aRattacher();
    await userEvent.click(within(await screen.findByRole('article', { name: /z2@/ })).getByRole('button', { name: /Créer une nouvelle fiche/ }));
    arriver();
    await relire(vue);
    expect(screen.getByRole('dialog')).toHaveTextContent('z2@essai.example');
    expect(screen.queryByText(/la fenêtre s’est fermée/)).toBeNull();
    collegue(2);
    await relire(vue);
    expect(screen.queryByRole('dialog')).toBeNull();
    expect(screen.getByText(/la fenêtre s’est fermée/)).toBeVisible();
    expect(recus).toEqual([]);
  });
});

it.each([['vide', false], ['en erreur', true]])('2. STOP étendu à la réponse perdue, seul sur la page 2, qui devient %s : la fenêtre, la case et le message restent', async (_nom, erreur) => {
  semer(101, question);
  let casse = false;
  const vue = await aTraiter([
    http.post(apiUrl('/envoi/reponses/:id/classer'), () => HttpResponse.error()),
    http.get(apiUrl('/envoi/reponses'), () => (casse ? HttpResponse.json({}, { status: 500 }) : undefined)),
  ]);
  await cliquer('Suivant');
  await fiche(101);
  await cliquer('STOP');
  await userEvent.click(await fenetre().findByRole('checkbox', { name: /Étendre/ }));
  await userEvent.click(fenetre().getByRole('button', { name: 'Confirmer le STOP' }));
  expect(await fenetre().findByRole('alert')).toHaveTextContent(/nous ne savons pas/);
  const ouverte = screen.getByRole('dialog');
  collegue(101);
  casse = erreur;
  await relire(vue);
  // La même fenêtre, jamais remontée.
  expect(screen.getByRole('dialog')).toBe(ouverte);
  expect(fenetre().getByRole('checkbox', { name: /Étendre/ })).toBeChecked();
  expect(fenetre().getByRole('alert')).toHaveTextContent(/nous ne savons pas/);
  // Témoin : fenêtre fermée, la page vide recule (ou l'erreur se dit) comme avant.
  casse = false;
  await userEvent.click(fenetre().getByRole('button', { name: 'Annuler' }));
  if (erreur) await cliquer('Réessayer');
  await waitFor(() => { expect(within(screen.getByRole('list', { name: 'Réponses à traiter' })).getAllByRole('listitem')).toHaveLength(100); });
}, 30_000);

it('3. changer de filtre puis revenir repart de la page 1', async () => {
  semer(120, { traitee: true, classement: 'refus' });
  await traitees();
  await cliquer('Suivant');
  expect(await screen.findByText(/Page 2 sur 2/)).toBeVisible();
  const filtre = screen.getByLabelText('Classement');
  await userEvent.selectOptions(filtre, 'question');
  expect(await screen.findByText(/Aucune réponse/)).toBeVisible();
  await userEvent.selectOptions(filtre, '');
  expect(await screen.findByText(/Page 1 sur 2/)).toBeVisible();
}, 30_000);

it.each([
  ['à traiter', aTraiter, question],
  ['traitées', traitees, { traitee: true, classement: 'refus' }],
  ['à rattacher', aRattacher, { traitee: false, classement: 'a_rattacher' }],
] as const)('4. %s : page 2 en échec, un bouton ramène à la page 1 ; témoin : pas de bouton si la page 1 échoue', async (_nom, ouvrir, valeurs) => {
  semer(101, valeurs);
  let enEchec = '2';
  const vue = await ouvrir([http.get(apiUrl('/envoi/reponses'), ({ request }) => (new URL(request.url).searchParams.get('page') === enEchec ? HttpResponse.json({}, { status: 500 }) : undefined))]);
  await cliquer('Suivant');
  expect(await screen.findByRole('button', { name: 'Réessayer' })).toBeVisible();
  await cliquer('Revenir à la page précédente');
  expect(await screen.findByText(/Page 1 sur 2/)).toBeVisible();
  enEchec = '1';
  await relire(vue);
  expect(await screen.findByRole('button', { name: 'Réessayer' })).toBeVisible();
  expect(screen.queryByRole('button', { name: 'Revenir à la page précédente' })).toBeNull();
}, 30_000);

describe('5. hors ligne : dit, rien n’est parti, rien ne part seul au retour ; témoin : recommencé en ligne, il part une fois', () => {
  const inconnue = { traitee: false, classement: 'a_rattacher' } as const;
  it.each([
    ['répondre', aTraiter, question, 'repondre', async () => { await userEvent.type(await screen.findByLabelText('Votre réponse'), 'Bonjour'); }, 'Envoyer la réponse'],
    ['rattacher', aRattacher, inconnue, 'rattacher', async () => { await screen.findAllByRole('button', { name: 'Rattacher' }); }, 'Rattacher'],
    ['créer une fiche', aRattacher, inconnue, 'creer-fiche', () => cliquer(/Créer une nouvelle fiche/), 'Créer la fiche'],
  ] as const)('%s', async (_nom, ouvrir, valeurs, route, preparer, bouton) => {
    semer(1, valeurs);
    await ouvrir();
    await preparer();
    const appuyer = async () => { await userEvent.click((await screen.findAllByRole('button', { name: bouton }))[0]!); };
    act(() => { onlineManager.setOnline(false); });
    await appuyer();
    expect(await screen.findByText(HORS_LIGNE)).toHaveAttribute('role', 'alert');
    if (route === 'repondre') expect(screen.getByLabelText('Votre réponse')).toHaveValue('Bonjour');
    if (route === 'creer-fiche') expect(fenetre().getByLabelText('Nom')).toHaveValue(numero(1));
    act(() => { onlineManager.setOnline(true); });
    await pause();
    expect(recus).toEqual([]);
    await appuyer();
    await waitFor(() => { expect(recus).toEqual([`${route} rep-t-1`]); });
    await waitFor(() => { expect(screen.queryByText(HORS_LIGNE)).toBeNull(); });
  });
});

it('6. réponses traitées : la recherche annonce l’adresse exacte, seule chose que le serveur trouve', async () => {
  semer(1, { traitee: true, classement: 'refus' });
  const cherches: (string | null)[] = [];
  await traitees([http.get(apiUrl('/envoi/reponses'), ({ request }) => { cherches.push(new URL(request.url).searchParams.get('q')); return undefined; })]);
  const champ = await screen.findByRole('searchbox', { name: 'Rechercher une adresse e-mail exacte' });
  expect(screen.queryByPlaceholderText(/Nom|organisation/)).toBeNull();
  await userEvent.type(champ, 'absente@essai.example');
  expect(await screen.findByText(/seulement l’adresse e-mail exacte/)).toBeVisible();
  // Témoin : l'adresse entière trouve sa réponse, et part telle quelle.
  await userEvent.clear(champ);
  await userEvent.type(champ, 'z1@essai.example');
  expect(await screen.findByRole('listitem', { name: `Réponse de Zoe ${numero(1)}` })).toBeVisible();
  expect(cherches).toContain('z1@essai.example');
});
