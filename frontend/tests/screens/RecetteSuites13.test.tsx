/** Recette, suites 13 : un échec se dit une fois, à la bonne personne ; aucun texte ne se perd ; un même texte ne part pas deux fois. Données FICTIVES (dépôt public). */
import type { ReactNode } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { act, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { QueryClient } from '@tanstack/react-query';
import type { HttpHandler } from 'msw';

const notes = vi.hoisted(() => ({ success: vi.fn(), error: vi.fn() }));
vi.mock('sonner', () => ({ toast: notes, Toaster: () => null }));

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

beforeEach(() => { demoDb.reinitialiser(); recus.length = 0; notes.success.mockClear(); notes.error.mockClear(); });

const OWNER = getJson('/auth/me', { user: { id: 'u', totp_enabled_at: '2026-12-01' }, roles: ['owner'], permissions: ['companies.view', 'users.manage', 'workspaces.manage', 'contacts.view_pii'] });
const NON_PARTIE = /Le serveur a rencontré un problème/;
const SANS_LISTE = /Aucun STOP n’est enregistré : la liste n’était pas affichée/;
const A_CONFIRMER = /quelqu’un l’a peut-être déjà traitée/;
const cliquer = async (nom: string | RegExp) => { await userEvent.click(await screen.findByRole('button', { name: nom })); };
const pause = () => act(async () => { await new Promise((ok) => { setTimeout(ok, 50); }); });
const relire = async (vue: Vue) => { await act(async () => { await vue.queryClient.invalidateQueries({ queryKey: ['envoi', 'reponses'] }); }); await pause(); };
const aller = async (vue: Vue, to: string) => { await act(async () => { await vue.router.navigate({ to }); }); };
const numero = (n: number) => `Test-${String(n).padStart(3, '0')}`;
const fiche = (n: number) => screen.findByRole('article', { name: `Réponse de Zoe ${numero(n)}` });
const champ = () => screen.getByLabelText('Votre réponse');
const erreurServeur = () => HttpResponse.json({}, { status: 500 });
/** Une porte fermée : la réponse du serveur attend `ouvrir()`. */
function porte() {
  let ouvrir = () => {};
  const attente = new Promise<void>((ok) => { ouvrir = ok; });
  return { attente, ouvrir: async () => { ouvrir(); await pause(); } };
}
/** Le geste sur la réponse `n` attend la porte, puis `rendre` ; rien rendu = la démo l'enregistre. */
const retenir = (n: number, geste: string, p: ReturnType<typeof porte>, rendre: () => Response | undefined = () => undefined) =>
  http.post(apiUrl(`/envoi/reponses/rep-t-${n}/${geste}`), async () => { await p.attente; return rendre(); });

const LISTES = { '/envoi/reponses': <ReponsesPage />, '/envoi/reponses/a-rattacher': <ReponsesARattacherPage />, '/envoi/reponses/traitees': <ReponsesTraiteesPage /> } as const;
const monter = (ecran: ReactNode, path: string, handlers: HttpHandler[] = []) =>
  renderScreen(ecran, { path, url: path, handlers: [...handlers, espion, ...reponses, OWNER], consoleFeatures: 'open', landingRoutes: ['/', ...Object.keys(LISTES)].filter((d) => d !== path) });
const ouvrir = (path: keyof typeof LISTES, handlers: HttpHandler[] = []) => monter(LISTES[path], path, handlers);
const aTraiter = (handlers: HttpHandler[] = []) => ouvrir('/envoi/reponses', handlers);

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
const question = { traitee: false, classement: 'question' } as const;
const inconnue = { traitee: false, classement: 'a_rattacher' } as const;

const aller1 = async (n: number) => { await userEvent.click(screen.getByRole('button', { name: new RegExp(`${numero(n)}.*Question`) })); await fiche(n); };
/** Tout ce que la page garde en mémoire (requêtes et gestes). */
const memoire = (vue: Vue) => JSON.stringify([vue.queryClient.getMutationCache().getAll().map((m) => m.state.variables), vue.queryClient.getQueryCache().getAll().map((q) => q.state.data)]);
const stockage = () => JSON.stringify([{ ...localStorage }, { ...sessionStorage }]);
const ecrire = async (texte: string) => { await userEvent.type(champ(), texte); };
const envoyer = () => cliquer('Envoyer la réponse');

describe('1. revenu sur la réponse avant la fin de son envoi', () => {
  it('l’échec se dit une seule fois, dans la fiche ; témoin : passé à la suivante, la page le dit', async () => {
    semer(2, question);
    const p = porte();
    await aTraiter([retenir(1, 'repondre', p, erreurServeur)]);
    await fiche(1);
    await ecrire('Texte fictif');
    await envoyer();
    await aller1(2);
    await aller1(1);
    await p.ouvrir();
    expect(within(await fiche(1)).getByRole('alert')).toHaveTextContent(NON_PARTIE);
    expect(screen.getAllByText(NON_PARTIE)).toHaveLength(1);
    await aller1(2);
    expect(screen.getByText(NON_PARTIE)).toHaveTextContent(`Envoi à Zoe ${numero(1)} :`);
  });
});

describe('2. après une déconnexion, personne n’est nommé', () => {
  const monterEt = (path: keyof typeof LISTES, handlers: HttpHandler[], queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } })) =>
    renderScreen(LISTES[path], { queryClient, path, url: path, handlers: [...handlers, espion, ...reponses, OWNER], consoleFeatures: 'open', landingRoutes: ['/', '/login'] });
  const CAS = [
    ['envoi', '/envoi/reponses', 'repondre', question, async () => { await fiche(1); await ecrire('Texte fictif'); await envoyer(); }],
    ['classement', '/envoi/reponses', 'classer', question, async () => { await fiche(1); await cliquer(/Pas intéressé/); }],
    ['rattachement', '/envoi/reponses/a-rattacher', 'rattacher', inconnue, async () => { await userEvent.click((await screen.findAllByRole('button', { name: 'Rattacher' }))[0]!); }],
    ['correction', '/envoi/reponses/traitees', 'classer', { traitee: true, classement: 'refus' }, async () => { await cliquer(`Corriger le classement de Zoe ${numero(1)}`); await cliquer('Absent'); }],
  ] as const;
  it.each(CAS)('%s en échec : rien sur l’écran de connexion ; témoin : ailleurs, c’est dit', async (_nom, path, geste, valeurs, faire) => {
    semer(1, valeurs);
    let p = porte();
    let vue = await monterEt(path, [http.post(apiUrl(`/envoi/reponses/rep-t-1/${geste}`), async () => { await p.attente; return erreurServeur(); })]);
    await faire();
    vue.queryClient.clear();
    await aller(vue, '/login');
    await p.ouvrir();
    expect(notes.error).not.toHaveBeenCalled();
    vue.unmount();
    p = porte();
    vue = await monterEt(path, [http.post(apiUrl(`/envoi/reponses/rep-t-1/${geste}`), async () => { await p.attente; return erreurServeur(); })]);
    await faire();
    await aller(vue, '/');
    await p.ouvrir();
    await waitFor(() => { expect(notes.error).toHaveBeenCalledTimes(1); });
  });

  it('un autre compte s’est connecté entre-temps : rien', async () => {
    semer(1, question);
    const p = porte();
    const vue = await monterEt('/envoi/reponses', [retenir(1, 'repondre', p, erreurServeur)]);
    vue.queryClient.setQueryData(['auth', 'me'], { user: { id: 'u' } });
    await fiche(1);
    await ecrire('Texte fictif');
    await envoyer();
    await aller(vue, '/login');
    vue.queryClient.clear();
    vue.queryClient.setQueryData(['auth', 'me'], { user: { id: 'autre' } });
    await aller(vue, '/');
    await p.ouvrir();
    expect(notes.error).not.toHaveBeenCalled();
  });

  it('témoin : un STOP non enregistré se dit toujours, même là, sans nommer personne', async () => {
    semer(1, question);
    const p = porte();
    const vue = await monterEt('/envoi/reponses', [retenir(1, 'classer', p, erreurServeur)]);
    await fiche(1);
    await userEvent.keyboard('s');
    await cliquer('Confirmer le STOP');
    await aller(vue, '/login');
    await p.ouvrir();
    await waitFor(() => { expect(notes.error).toHaveBeenCalledTimes(1); });
    expect(notes.error.mock.calls[0]![0]).toMatch(/Le STOP n’a pas été enregistré/);
    expect(notes.error.mock.calls[0]![0]).not.toContain('Zoe');
  });
});

it('3. envoi réussi : aucun texte parti ne reste en mémoire, échecs d’avant compris', async () => {
  semer(2, question);
  let casse = true;
  const p = porte();
  const vue = await aTraiter([http.post(apiUrl('/envoi/reponses/rep-t-1/repondre'), async () => { if (casse) return erreurServeur(); await p.attente; return HttpResponse.json({}); })]);
  await fiche(1);
  await ecrire('Texte fictif');
  await envoyer();
  await within(await fiche(1)).findByRole('alert');
  expect(memoire(vue)).toContain('Texte fictif');
  casse = false;
  await envoyer();
  // Fiche quittée pendant l'envoi : l'oubli ne dépend pas de l'écran.
  await aller1(2);
  await p.ouvrir();
  await waitFor(() => { expect(memoire(vue)).not.toContain('Texte fictif'); });
  await aller1(1);
  expect(champ()).toHaveValue('');
});

describe('4. « Aucun STOP n’est enregistré »', () => {
  const listeLente = (attente: Promise<void>) => http.get(apiUrl('/envoi/reponses'), async ({ request }) => {
    if (request.url.includes('classement=')) await attente;
    const data = demoDb.reponses.tous().filter((r) => r.id.startsWith('rep-t-') && !r.traitee);
    return HttpResponse.json({ data, meta: { page: 1, par_page: 100, total: data.length, pages: 1 }, par_file: { a_traiter: data.length, a_rattacher: 0, traitees: 0 }, par_classement: { question: data.length } });
  });
  const filtrerPuisS = async () => {
    await userEvent.click(within(screen.getByRole('group', { name: /Filtrer/ })).getByRole('button', { name: /Question/ }));
    await screen.findByRole('status', { name: 'Chargement des réponses…' });
    await userEvent.keyboard('s');
    await screen.findByText(SANS_LISTE);
  };

  it('s’efface au geste suivant fait dans la fiche', async () => {
    semer(2, question);
    const p = porte();
    await aTraiter([listeLente(p.attente)]);
    await fiche(1);
    await filtrerPuisS();
    await p.ouvrir();
    await fiche(1);
    await cliquer(/Pas intéressé/);
    await waitFor(() => { expect(screen.queryByText(SANS_LISTE)).toBeNull(); });
  });

  it('témoin : le résultat tardif d’un geste d’avant ne l’efface pas (le STOP n’est pas enregistré, il faut que ce soit lu)', async () => {
    semer(2, question);
    const [p, tard] = [porte(), porte()];
    await aTraiter([listeLente(p.attente), retenir(1, 'classer', tard, erreurServeur)]);
    await fiche(1);
    await cliquer(/Pas intéressé/);
    await filtrerPuisS();
    await tard.ouvrir();
    expect(screen.getByText(SANS_LISTE)).toBeVisible();
    await p.ouvrir();
  });
});

describe('5. texte écrit, jamais envoyé', () => {
  it('gardé en changeant de réponse et de page, en mémoire seulement ; chaque réponse a le sien', async () => {
    semer(2, question);
    const vue = await aTraiter();
    await fiche(1);
    await ecrire('Texte un');
    await userEvent.selectOptions(screen.getByLabelText('Attribuer à'), screen.getAllByRole('option')[1]!);
    const collegue1 = (screen.getByLabelText<HTMLSelectElement>('Attribuer à')).value;
    await aller1(2);
    expect(champ()).toHaveValue('');
    await ecrire('Texte deux');
    await aller1(1);
    expect(champ()).toHaveValue('Texte un');
    expect(screen.getByLabelText('Attribuer à')).toHaveValue(collegue1);
    await aller(vue, '/');
    await aller(vue, '/envoi/reponses');
    await fiche(1);
    expect(champ()).toHaveValue('Texte un');
    await aller1(2);
    expect(champ()).toHaveValue('Texte deux');
    expect(stockage()).not.toMatch(/Texte (un|deux)/);
    expect(recus).toEqual([]);
  });

  it('effacé à la main, il ne revient pas ; déconnecté, il n’existe plus', async () => {
    semer(2, question);
    const vue = await aTraiter([http.post(apiUrl('/envoi/reponses/rep-t-1/repondre'), erreurServeur)]);
    await fiche(1);
    await ecrire('Texte fictif');
    await envoyer();
    await within(await fiche(1)).findByRole('alert');
    await userEvent.clear(champ());
    await aller1(2);
    await aller1(1);
    expect(champ()).toHaveValue('');
    await ecrire('Autre texte');
    await aller(vue, '/');
    vue.queryClient.clear();
    expect(memoire(vue)).not.toMatch(/texte/i);
    await aller(vue, '/envoi/reponses');
    await fiche(1);
    expect(champ()).toHaveValue('');
  });
});

describe('6. texte d’une réponse qui a quitté la liste', () => {
  const GARDE = /Un texte écrit pour Zoe Test-001 est gardé/;
  const echouerPuisClasser = async (vueAvant?: () => Promise<void>) => {
    semer(2, question);
    const vue = await aTraiter([http.post(apiUrl('/envoi/reponses/rep-t-1/repondre'), erreurServeur)]);
    await fiche(1);
    await ecrire('Texte fictif');
    await envoyer();
    await within(await fiche(1)).findByRole('alert');
    expect(screen.queryByText(GARDE)).toBeNull();
    await (vueAvant ?? (() => cliquer(/Pas intéressé/)))();
    await fiche(2);
    return vue;
  };

  it('envoi en échec puis classement : la page le dit ; rouverte, le texte est là, rien ne part sans confirmation', async () => {
    await echouerPuisClasser();
    expect(await screen.findByText(GARDE)).toBeVisible();
    await cliquer(`Rouvrir la réponse de Zoe ${numero(1)}`);
    await fiche(1);
    expect(champ()).toHaveValue('Texte fictif');
    expect(screen.queryByText(GARDE)).toBeNull();
    recus.length = 0;
    await userEvent.keyboard('1');
    expect(await screen.findByText(/Rien n’a été classé/)).toBeVisible();
    await envoyer();
    expect(await screen.findByText(A_CONFIRMER)).toBeVisible();
    expect(recus).toEqual([]);
    // Le STOP reste possible, même d'ici.
    await userEvent.keyboard('s');
    expect(await screen.findByRole('dialog')).toHaveTextContent(`Mettre Zoe ${numero(1)} à l’écart`);
  });

  it('rouverte alors que sa fiche ne se charge pas : le STOP nomme quand même la personne', async () => {
    semer(2, question);
    let casse = false;
    await aTraiter([http.get(apiUrl('/envoi/reponses/rep-t-1'), () => (casse ? HttpResponse.json({}, { status: 403 }) : undefined))]);
    await fiche(1);
    await ecrire('Texte fictif');
    await cliquer(/Pas intéressé/);
    await fiche(2);
    casse = true;
    await cliquer(`Rouvrir la réponse de Zoe ${numero(1)}`);
    await pause();
    await userEvent.keyboard('s');
    expect(await screen.findByRole('dialog')).toHaveTextContent(`Mettre Zoe ${numero(1)} à l’écart`);
  });

  it('« Effacer le texte » : plus rien en mémoire, plus de message', async () => {
    const vue = await echouerPuisClasser();
    await cliquer(`Effacer le texte pour Zoe ${numero(1)}`);
    expect(screen.queryByText(GARDE)).toBeNull();
    expect(screen.queryByText(NON_PARTIE)).toBeNull();
    expect(memoire(vue)).not.toContain('Texte fictif');
  });

  it('STOP : on n’écrit plus à cette personne, son texte n’est ni gardé ni proposé', async () => {
    const vue = await echouerPuisClasser(async () => { await userEvent.click(screen.getByRole('heading', { level: 1 })); await userEvent.keyboard('s'); await cliquer('Confirmer le STOP'); });
    expect(demoDb.reponses.trouver('rep-t-1')?.classement).toBe('stop');
    expect(screen.queryByText(GARDE)).toBeNull();
    expect(memoire(vue)).not.toContain('Texte fictif');
  });

  it('STOP dont la réponse s’est perdue, confirmé par la relecture : son texte part aussi', async () => {
    semer(2, question);
    const vue = await aTraiter([http.post(apiUrl('/envoi/reponses/rep-t-1/classer'), () => { demoDb.reponses.modifier('rep-t-1', { traitee: true, classement: 'stop' }); return HttpResponse.error(); })]);
    await fiche(1);
    await ecrire('Texte fictif');
    await cliquer(/^STOP$/);
    await cliquer('Confirmer le STOP');
    await waitFor(() => { expect(notes.success).toHaveBeenCalledTimes(1); });
    await fiche(2);
    expect(screen.queryByText(GARDE)).toBeNull();
    expect(memoire(vue)).not.toContain('Texte fictif');
  });
});

describe('7. « À rattacher »', () => {
  const rattacher = async (n: number) => {
    const carte = await screen.findByRole('article', { name: `Réponse de z${n}@essai.example` });
    await userEvent.click((await within(carte).findAllByRole('button', { name: 'Rattacher' }))[0]!);
  };

  it('deux rattachements restés sans réponse coup sur coup : les deux sont suivis et nommés', async () => {
    semer(3, inconnue);
    const p = porte();
    let relecture = false;
    await ouvrir('/envoi/reponses/a-rattacher', [
      http.post(apiUrl('/envoi/reponses/:id/rattacher'), async ({ params }) => { await p.attente; demoDb.reponses.modifier(String(params['id']), { classement: 'question' }); relecture = true; return HttpResponse.error(); }),
    ]);
    await rattacher(1);
    await rattacher(2);
    await p.ouvrir();
    expect(relecture).toBe(true);
    const dit = await screen.findByText(/C’est confirmé/);
    await waitFor(() => { expect(screen.getByText(/C’est confirmé/)).toHaveTextContent('z2@essai.example'); });
    expect(dit).toHaveTextContent('z1@essai.example');
    expect(dit).not.toHaveTextContent('z3@essai.example');
  });

  it('un succès ensuite ne fait pas oublier celui qui reste sans réponse', async () => {
    semer(2, inconnue);
    const [perdu, lent] = [porte(), porte()];
    let listes = 0;
    await ouvrir('/envoi/reponses/a-rattacher', [
      http.get(apiUrl('/envoi/reponses'), async () => { listes += 1; if (listes === 2) await lent.attente; return undefined; }),
      http.post(apiUrl('/envoi/reponses/rep-t-1/rattacher'), async () => { await perdu.attente; demoDb.reponses.modifier('rep-t-1', { classement: 'question' }); return HttpResponse.error(); }),
    ]);
    await rattacher(1);
    await perdu.ouvrir();
    await rattacher(2);
    expect(await screen.findByText(/Rattachée à/)).toBeVisible();
    await lent.ouvrir();
    expect(await screen.findByText(/C’est confirmé/)).toBeVisible();
  });

  it('deux fiches proposées cliquées coup sur coup : un seul rattachement ; en échec, on peut recommencer', async () => {
    semer(1, inconnue);
    let p = porte();
    await ouvrir('/envoi/reponses/a-rattacher', [http.post(apiUrl('/envoi/reponses/rep-t-1/rattacher'), async () => { recus.push('rattacher rep-t-1'); await p.attente; return erreurServeur(); })]);
    const boutons = await screen.findAllByRole('button', { name: 'Rattacher' });
    expect(boutons.length).toBeGreaterThan(1);
    // Le même instant : aucun rendu entre les deux clics.
    act(() => { boutons[0]!.click(); boutons[1]!.click(); });
    await pause();
    expect(recus).toEqual(['rattacher rep-t-1']);
    for (const b of screen.getAllByRole('button', { name: 'Rattacher' })) expect(b).toBeDisabled();
    // Créer une fiche en même temps ferait un second rattachement.
    await cliquer(/Créer une nouvelle fiche/);
    expect(screen.getByRole('button', { name: 'Créer la fiche' })).toBeDisabled();
    await p.ouvrir();
    expect(screen.getByRole('button', { name: 'Créer la fiche' })).toBeEnabled();
    await cliquer('Annuler');
    p = porte();
    await userEvent.click((await screen.findAllByRole('button', { name: 'Rattacher' }))[1]!);
    await waitFor(() => { expect(recus).toHaveLength(2); });
    await p.ouvrir();
  });
});

it('8. plusieurs échecs : chaque bouton « Masquer » dit lequel ; seul, il garde son nom court', async () => {
  semer(3, question);
  await aTraiter([http.post(apiUrl('/envoi/reponses/:id/classer'), erreurServeur)]);
  for (const n of [1, 2]) {
    await fiche(n);
    await userEvent.keyboard('1');
    await waitFor(() => { expect(screen.getAllByText(/Le classement n’a pas pu être enregistré/)).toHaveLength(n); });
    await userEvent.keyboard('j');
  }
  const boutons = screen.getAllByRole('button', { name: /^Masquer ce message \(\d sur 2\)$/ });
  expect(new Set(boutons.map((b) => b.getAttribute('aria-label'))).size).toBe(2);
  expect(boutons[0]).toHaveAccessibleDescription(new RegExp(`^Zoe ${numero(1)} : `));
  expect(boutons[1]).toHaveAccessibleDescription(new RegExp(`^Zoe ${numero(2)} : `));
  await userEvent.click(boutons[0]!);
  expect(screen.getByRole('button', { name: 'Masquer ce message' })).toBeVisible();
  expect(screen.getByText(/Le classement n’a pas pu être enregistré/)).toHaveTextContent(numero(2));
});

describe('9. ce qui est déjà parti, avec son état réel', () => {
  const CONTENU = '11111111-1111-4111-8111-111111111111';
  const envoye = (etat: string, plus: object = {}) => ({ id: `e-${etat}`, sens: 'envoye', de: 'boite@essai.example', le: '2026-01-01T09:00:00Z', objet: '', corps: null, etape: 1, contenu_id: null, etat, ...plus });
  const avecFil = (fil: object[], plus: object = {}) => http.get(apiUrl('/envoi/reponses/rep-t-1'), () => HttpResponse.json({ reponse: demoDb.reponses.trouver('rep-t-1'), fil, suggestions_rattachement: [], ...plus }));
  const lignes = async () => within(await screen.findByRole('list', { name: 'Fil de la conversation' })).getAllByRole('listitem');

  it.each([
    ['parti', /^Envoyé.*remise non confirmée/],
    ['livre', /^Envoyé.*Remis/],
    ['non_remis', /^Envoyé.*Non remis/],
    ['a_verifier', /^Message.*nous ne savons pas s’il est parti/],
    ['en_attente', /^Message.*pas encore parti/],
    ['non_parti', /^Message.*Pas parti/],
  ])('%s', async (etat, dit) => {
    semer(1, question);
    await aTraiter([avecFil([envoye(etat)])]);
    const [ligne] = await lignes();
    expect(ligne!.textContent).toMatch(dit);
    expect(ligne).toHaveTextContent('Texte non affichable d’ici');
  });

  it('le texte se lit à la demande, avec son motif ; masqué ou refusé, c’est dit', async () => {
    semer(1, question);
    const corps: unknown[] = [];
    let rendre: () => Response = () => HttpResponse.json({ data: { contenu_id: CONTENU, statut: 'ok', message: null, objet: 'Objet parti', texte: 'Texte parti' } });
    const vue = await aTraiter([avecFil([envoye('livre', { contenu_id: CONTENU })]), http.post(apiUrl(`/envoi/registre/contenus/${CONTENU}/lecture`), async ({ request }) => { corps.push(await request.json()); return rendre(); })]);
    const [ligne] = await lignes();
    expect(ligne).not.toHaveTextContent('Texte parti');
    expect(corps).toEqual([]);
    await cliquer('Lire le texte envoyé');
    expect(await screen.findByText('Texte parti')).toBeVisible();
    expect(corps).toEqual([{ personne: 'z1@essai.example', motif: expect.stringMatching(/\S/) as string }]);
    await cliquer('Masquer le texte envoyé');
    expect(screen.queryByText('Texte parti')).toBeNull();
    rendre = () => HttpResponse.json({ data: { contenu_id: CONTENU, statut: 'masque', message: 'contenu masqué', objet: null, texte: null } });
    await cliquer('Lire le texte envoyé');
    expect(await screen.findByText(/contenu masqué/)).toBeVisible();
    await cliquer('Masquer le texte envoyé');
    rendre = erreurServeur;
    await cliquer('Lire le texte envoyé');
    expect(await screen.findByText(/n’a pas pu être lu/)).toHaveAttribute('role', 'alert');
    await aller(vue, '/');
    await pause();
    expect(memoire(vue)).not.toContain('Texte parti');
  });

  it('fil incomplet : c’est dit ; témoin : complet, rien', async () => {
    semer(1, question);
    let complet = false;
    const vue = await aTraiter([http.get(apiUrl('/envoi/reponses/rep-t-1'), () => HttpResponse.json({ reponse: demoDb.reponses.trouver('rep-t-1'), fil: [], suggestions_rattachement: [], fil_complet: complet }))]);
    expect(await screen.findByText(/n’ont pas pu être lus/)).toHaveAttribute('role', 'status');
    complet = true;
    await relire(vue);
    await waitFor(() => { expect(screen.queryByText(/n’ont pas pu être lus/)).toBeNull(); });
  });
});

describe('10. clé de rejeu', () => {
  const partis = () => demoDb.zone<{ id: string; reponse_id: string; corps: string }>('reponses', 'messages').filtrer((m) => m.reponse_id === 'rep-t-1').map((m) => m.corps);
  const cles: string[] = [];
  const noter = (rendre: () => Response | undefined) => http.post(apiUrl('/envoi/reponses/rep-t-1/repondre'), async ({ request }) => {
    cles.push(((await request.clone().json()) as { cle_rejeu: string }).cle_rejeu);
    return rendre();
  });
  beforeEach(() => { cles.length = 0; });

  it('réponse arrivée trop tard : le même texte renvoyé garde sa clé, et ne part qu’une fois', async () => {
    semer(1, question);
    let perdre = true;
    // Le serveur enregistre l'envoi, mais sa réponse se perd.
    const vraie = reponses.find((h) => String(h.info.header).includes('/repondre'))!;
    await aTraiter([http.post(apiUrl('/envoi/reponses/rep-t-1/repondre'), async ({ request }) => {
      cles.push(((await request.clone().json()) as { cle_rejeu: string }).cle_rejeu);
      const r = await vraie.run({ request: request.clone(), requestId: 'essai' });
      return perdre ? HttpResponse.error() : r!.response;
    })]);
    await fiche(1);
    await ecrire('Texte fictif');
    await envoyer();
    await screen.findByText(/pourrait partir deux fois/);
    perdre = false;
    await envoyer();
    await waitFor(() => { expect(champ()).toHaveValue(''); });
    expect(cles).toHaveLength(2);
    expect(cles[0]).toMatch(/^[0-9a-f-]{36}$/);
    expect(cles[1]).toBe(cles[0]);
    expect(partis()).toEqual(['Texte fictif']);
  });

  it('texte changé, ou même texte voulu une seconde fois après un succès : nouvelle clé', async () => {
    semer(1, question);
    let casse = true;
    await aTraiter([noter(() => (casse ? HttpResponse.error() : undefined))]);
    await fiche(1);
    await ecrire('Un');
    await envoyer();
    await screen.findByText(/pourrait partir deux fois/);
    await ecrire(' bis');
    casse = false;
    await envoyer();
    await waitFor(() => { expect(champ()).toHaveValue(''); });
    await ecrire('Un bis');
    await envoyer();
    await waitFor(() => { expect(partis()).toEqual(['Un bis', 'Un bis']); });
    expect(new Set(cles).size).toBe(3);
  });
});

// ── Relecture de #1149 ──────────────────────────────────────────────────────
const NON_ENREGISTRE = /Le STOP n’a pas été enregistré/;
describe('11. réponse rouverte pour son texte, puis fenêtre du STOP', () => {
  const rouvrir = async (handlers: HttpHandler[] = []) => {
    semer(3, question);
    const vue = await aTraiter(handlers);
    await fiche(1);
    await ecrire('Texte fictif');
    await cliquer(/Pas intéressé/);
    await fiche(2);
    await cliquer(`Rouvrir la réponse de Zoe ${numero(1)}`);
    await fiche(1);
    recus.length = 0;
    return vue;
  };

  it('« Annuler » laisse la même fiche ; une touche tapée ensuite ne classe personne d’autre', async () => {
    await rouvrir();
    await userEvent.keyboard('s');
    await screen.findByRole('dialog');
    await cliquer('Annuler');
    await pause();
    await fiche(1);
    expect(champ()).toHaveValue('Texte fictif');
    await userEvent.keyboard('1');
    await pause();
    expect(recus).toEqual([]);
  });

  it('STOP refusé puis « Annuler » : la fiche le dit encore ; quittée, la page le dit en nommant la personne ; témoin : enregistré, plus rien', async () => {
    let casse = true;
    await rouvrir([http.post(apiUrl('/envoi/reponses/rep-t-1/classer'), async ({ request }) => (casse && ((await request.clone().json()) as { classement: string }).classement === 'stop' ? erreurServeur() : undefined))]);
    await userEvent.keyboard('s');
    await cliquer('Confirmer le STOP');
    await within(await screen.findByRole('dialog')).findByText(NON_ENREGISTRE);
    await cliquer('Annuler');
    expect(within(await fiche(1)).getByText(NON_ENREGISTRE)).toBeVisible();
    await aller1(2);
    expect(screen.getByText(NON_ENREGISTRE)).toHaveTextContent(`Zoe ${numero(1)} :`);
    await cliquer(`Rouvrir la réponse de Zoe ${numero(1)}`);
    await fiche(1);
    expect(screen.getAllByText(NON_ENREGISTRE)).toHaveLength(1);
    casse = false;
    await userEvent.keyboard('s');
    await cliquer('Confirmer le STOP');
    await waitFor(() => { expect(demoDb.reponses.trouver('rep-t-1')?.classement).toBe('stop'); });
    await waitFor(() => { expect(screen.queryByText(NON_ENREGISTRE)).toBeNull(); });
  });

  it('réponses traitées : STOP sans réponse du serveur, fenêtre fermée, la page le dit encore', async () => {
    semer(1, { traitee: true, classement: 'refus' });
    await ouvrir('/envoi/reponses/traitees', [http.post(apiUrl('/envoi/reponses/rep-t-1/classer'), () => HttpResponse.error())]);
    await cliquer(`Corriger le classement de Zoe ${numero(1)}`);
    await cliquer('STOP');
    await cliquer('Confirmer le STOP');
    await within(await screen.findByRole('dialog')).findByText(/Confirmez de nouveau le STOP/);
    await cliquer('Annuler');
    expect(await screen.findByText(/Confirmez de nouveau le STOP/)).toHaveTextContent(`Zoe ${numero(1)}`);
  });
});

describe('12. STOP enregistré : le texte est oublié, et l’écran ne dit plus qu’il est gardé', () => {
  const GARDE = /est gardé/;
  const stopPerdu = () => http.post(apiUrl('/envoi/reponses/rep-t-1/classer'), () => { demoDb.reponses.modifier('rep-t-1', { traitee: true, classement: 'stop' }); return HttpResponse.error(); });

  it('STOP étendu, réponse perdue, extension non enregistrée : la relecture suffit à oublier le texte', async () => {
    semer(2, question);
    const vue = await aTraiter([stopPerdu()]);
    await fiche(1);
    await ecrire('Texte fictif');
    await cliquer(/^STOP$/);
    await userEvent.click(within(await screen.findByRole('dialog')).getByRole('checkbox'));
    await cliquer('Confirmer le STOP');
    await waitFor(() => { expect(memoire(vue)).not.toContain('Texte fictif'); });
    await cliquer('Annuler');
    await fiche(2);
    expect(screen.queryByText(GARDE)).toBeNull();
  });

  it.each([['liste entière', false], ['liste filtrée, où elle ne figure plus', true]])('corrigée en STOP depuis « Traitées », réponse perdue (%s)', async (_nom, filtree) => {
    semer(1, question);
    const vue = await renderScreen(<ReponsesPage />, {
      path: '/envoi/reponses', url: '/envoi/reponses', handlers: [stopPerdu(), espion, ...reponses, OWNER], consoleFeatures: 'open',
      landingRoutes: [{ path: '/envoi/reponses/traitees', element: <ReponsesTraiteesPage /> }, '/envoi/reponses/a-rattacher'],
    });
    await fiche(1);
    await ecrire('Texte fictif');
    demoDb.reponses.modifier('rep-t-1', { traitee: true, classement: 'refus' });
    await aller(vue, '/envoi/reponses/traitees');
    if (filtree) await userEvent.selectOptions(await screen.findByLabelText('Classement'), 'refus');
    await cliquer(`Corriger le classement de Zoe ${numero(1)}`);
    await cliquer('STOP');
    expect(memoire(vue)).toContain('Texte fictif');
    await cliquer('Confirmer le STOP');
    await waitFor(() => { expect(memoire(vue)).not.toContain('Texte fictif'); });
  });

  it('l’échec d’envoi déjà dit par la page s’en va avec le texte', async () => {
    semer(2, question);
    const p = porte();
    await aTraiter([retenir(1, 'repondre', p, erreurServeur)]);
    await fiche(1);
    await ecrire('Texte fictif');
    await envoyer();
    await aller1(2);
    await p.ouvrir();
    expect(await screen.findByText(NON_PARTIE)).toHaveTextContent(GARDE);
    await aller1(1);
    await cliquer(/^STOP$/);
    await cliquer('Confirmer le STOP');
    await fiche(2);
    await pause();
    expect(screen.queryByText(GARDE)).toBeNull();
    expect(screen.queryByText(NON_PARTIE)).toBeNull();
  });

  it('envoi encore en route pendant le STOP, puis en échec : rien n’est dit gardé, rien ne reste', async () => {
    semer(2, question);
    const p = porte();
    const vue = await aTraiter([retenir(1, 'repondre', p, erreurServeur)]);
    await fiche(1);
    await ecrire('Texte fictif');
    await envoyer();
    await cliquer(/^STOP$/);
    await cliquer('Confirmer le STOP');
    await fiche(2);
    await p.ouvrir();
    expect(screen.queryByText(GARDE)).toBeNull();
    expect(memoire(vue)).not.toContain('Texte fictif');
  });
});

describe('13. un autre compte sur le même navigateur', () => {
  const clientDe = (id: string) => { const c = new QueryClient({ defaultOptions: { queries: { retry: false } } }); c.setQueryData(['auth', 'me'], { user: { id } }); return c; };
  const monterAvec = (queryClient: QueryClient, handlers: HttpHandler[] = []) =>
    renderScreen(<ReponsesPage />, { queryClient, path: '/envoi/reponses', url: '/envoi/reponses', handlers: [...handlers, espion, ...reponses, getJson('/auth/me', { user: { id: 'u' } })], consoleFeatures: 'open', landingRoutes: ['/', '/login'] });

  it('déconnecté, puis un autre connecté mais pas encore lu : personne n’est nommé', async () => {
    semer(1, question);
    const p = porte();
    const vue = await monterAvec(clientDe('u'), [retenir(1, 'classer', p, erreurServeur)]);
    await fiche(1);
    await cliquer(/Pas intéressé/);
    vue.queryClient.clear();
    await aller(vue, '/login');
    await aller(vue, '/');
    await p.ouvrir();
    expect(notes.error).not.toHaveBeenCalled();
  });

  it('déconnecté dans un autre onglet : le compte relu est un autre, le texte s’en va du champ et de la mémoire ; témoin : le même compte relu, il reste', async () => {
    semer(2, question);
    const p = porte();
    const vue = await monterAvec(clientDe('u'), [retenir(2, 'repondre', p, erreurServeur)]);
    await fiche(1);
    await ecrire('Texte fictif');
    await aller1(2);
    await ecrire('Texte envoyé');
    await envoyer();
    await aller1(1);
    await act(async () => { vue.queryClient.setQueryData(['auth', 'me'], { user: { id: 'u' }, relu: true }); await Promise.resolve(); });
    await pause();
    expect(champ()).toHaveValue('Texte fictif');
    await act(async () => { vue.queryClient.setQueryData(['auth', 'me'], { user: { id: 'autre' } }); await Promise.resolve(); });
    await pause();
    expect(champ()).toHaveValue('');
    expect(memoire(vue)).not.toMatch(/Texte (fictif|envoyé)/);
    await aller(vue, '/');
    await p.ouvrir();
    expect(notes.error).not.toHaveBeenCalled();
    // Le nouveau compte écrit pour lui : son texte est gardé comme d'habitude.
    await aller(vue, '/envoi/reponses');
    await fiche(1);
    await ecrire('Le mien');
    await aller1(2);
    await aller1(1);
    expect(champ()).toHaveValue('Le mien');
  });

  it('le texte s’en va même si l’écran des réponses n’est plus affiché', async () => {
    semer(1, question);
    const vue = await monterAvec(clientDe('u'));
    await fiche(1);
    await ecrire('Texte fictif');
    await aller(vue, '/');
    vue.queryClient.setQueryData(['auth', 'me'], { user: { id: 'autre' } });
    expect(memoire(vue)).not.toContain('Texte fictif');
  });
});

// ── Seconde relecture de #1149 ──────────────────────────────────────────────
const A_REDEMANDER = /Confirmez de nouveau le STOP/;
const A_L_ECART = /à l’écart des envois : on ne lui écrit plus/;
/** Les deux vraies pages, pour passer de l'une à l'autre. */
const deuxPages = (depart: '/envoi/reponses' | '/envoi/reponses/traitees', handlers: HttpHandler[] = [], queryClient?: QueryClient) => renderScreen(LISTES[depart], {
  ...(queryClient ? { queryClient } : {}), path: depart, url: depart, handlers: [...handlers, espion, ...reponses, OWNER], consoleFeatures: 'open',
  landingRoutes: ['/', '/login', '/envoi/reponses/a-rattacher', ...(['/envoi/reponses', '/envoi/reponses/traitees'] as const).filter((d) => d !== depart).map((d) => ({ path: d, element: LISTES[d] }))],
});
/** Comme en vrai : une fiche lue sert 30 secondes sans relecture. */
const clientReel = () => new QueryClient({ defaultOptions: { queries: { retry: false, staleTime: 30_000 } } });
const stopAilleurs = (n: number) => { demoDb.reponses.modifier(`rep-t-${n}`, { traitee: true, classement: 'stop' }); };
const relireListe = async (vue: Vue) => { await act(async () => { await vue.queryClient.refetchQueries({ queryKey: ['envoi', 'reponses', 'liste'] }); }); await pause(); };
/** Un collègue classe la réponse 1, sans STOP. */
const collegue = (n: number) => { demoDb.reponses.modifier(`rep-t-${n}`, { traitee: true, classement: 'refus' }); };
const collegueClasse = () => { collegue(1); };
const demanderStop = async () => { await cliquer(/^STOP$/); await cliquer('Confirmer le STOP'); };

describe('14. un STOP non enregistré se dit jusqu’au bout, dans les deux écrans', () => {
  it('refusé dans « À traiter », page quittée puis rouverte : toujours dit, nommé, ici et dans « Traitées » ; réussi, plus rien', async () => {
    semer(2, question);
    let casse = true;
    const vue = await deuxPages('/envoi/reponses', [http.post(apiUrl('/envoi/reponses/rep-t-1/classer'), () => (casse ? erreurServeur() : undefined))]);
    await fiche(1);
    await demanderStop();
    await within(await screen.findByRole('dialog')).findByText(NON_ENREGISTRE);
    await cliquer('Annuler');
    await aller(vue, '/envoi/reponses/traitees');
    expect(await screen.findByText(NON_ENREGISTRE)).toHaveTextContent(`Zoe ${numero(1)} :`);
    await aller(vue, '/envoi/reponses');
    expect(within(await fiche(1)).getByText(NON_ENREGISTRE)).toBeVisible();
    expect(screen.getAllByText(NON_ENREGISTRE)).toHaveLength(1);
    await aller1(2);
    expect(screen.getByText(NON_ENREGISTRE)).toHaveTextContent(`Zoe ${numero(1)} :`);
    expect(stockage()).not.toMatch(NON_ENREGISTRE);
    casse = false;
    await aller1(1);
    await demanderStop();
    await fiche(2);
    await waitFor(() => { expect(screen.queryByText(NON_ENREGISTRE)).toBeNull(); });
  });

  it.each([['refusé', erreurServeur, NON_ENREGISTRE], ['réponse perdue', () => HttpResponse.error(), A_REDEMANDER]])('« Traitées », %s : nommé, et corriger une autre personne ne l’efface pas ; « Masquer » l’efface', async (_nom, rendre, dit) => {
    semer(2, { traitee: true, classement: 'refus' });
    await deuxPages('/envoi/reponses/traitees', [http.post(apiUrl('/envoi/reponses/rep-t-1/classer'), () => rendre())]);
    await cliquer(`Corriger le classement de Zoe ${numero(1)}`);
    await cliquer('STOP');
    await cliquer('Confirmer le STOP');
    if (dit === A_REDEMANDER) { await within(await screen.findByRole('dialog')).findByText(dit); await cliquer('Annuler'); }
    expect(await screen.findByText(dit)).toHaveTextContent(`Zoe ${numero(1)} :`);
    await cliquer(`Corriger le classement de Zoe ${numero(2)}`);
    await cliquer('Absent');
    await waitFor(() => { expect(demoDb.reponses.trouver('rep-t-2')?.classement).toBe('absence'); });
    await pause();
    expect(screen.getByText(dit)).toHaveTextContent(`Zoe ${numero(1)} :`);
    await cliquer('Masquer ce message');
    expect(screen.queryByText(dit)).toBeNull();
  });

  it('deux personnes : les deux sont dites ; une relecture qui montre l’un enregistré ne retire que celui-là', async () => {
    semer(3, { traitee: true, classement: 'refus' });
    const vue = await deuxPages('/envoi/reponses/traitees', [http.post(apiUrl('/envoi/reponses/:id/classer'), erreurServeur)]);
    for (const n of [1, 2]) {
      await cliquer(`Corriger le classement de Zoe ${numero(n)}`);
      await cliquer('STOP');
      await cliquer('Confirmer le STOP');
      await waitFor(() => { expect(screen.getAllByText(NON_ENREGISTRE)).toHaveLength(n); });
    }
    stopAilleurs(1);
    await relireListe(vue);
    expect(screen.getByText(NON_ENREGISTRE)).toHaveTextContent(`Zoe ${numero(2)} :`);
  });

  it('page quittée pendant le STOP : la notification ne nomme personne, l’écran au retour le fait ; déconnecté, plus aucun nom', async () => {
    semer(1, question);
    const p = porte();
    const vue = await deuxPages('/envoi/reponses', [retenir(1, 'classer', p, erreurServeur)]);
    await fiche(1);
    await demanderStop();
    await aller(vue, '/');
    await p.ouvrir();
    expect(notes.error.mock.calls[0]![0]).not.toContain('Zoe');
    await aller(vue, '/envoi/reponses/traitees');
    expect(await screen.findByText(NON_ENREGISTRE)).toHaveTextContent(`Zoe ${numero(1)} :`);
    await aller(vue, '/login');
    vue.queryClient.clear();
    expect(memoire(vue)).not.toContain(numero(1));
  });

  it('déconnecté pendant le STOP : la session suivante ne voit aucun nom', async () => {
    semer(1, question);
    const p = porte();
    const vue = await deuxPages('/envoi/reponses', [retenir(1, 'classer', p, erreurServeur)]);
    await fiche(1);
    await demanderStop();
    await aller(vue, '/login');
    vue.queryClient.clear();
    await p.ouvrir();
    expect(notes.error).toHaveBeenCalledTimes(1);
    await aller(vue, '/envoi/reponses/traitees');
    await screen.findByRole('heading', { level: 1 });
    expect(screen.queryByText(NON_ENREGISTRE)).toBeNull();
  });
});

describe('15. STOP posé ailleurs', () => {
  const INVITE = /Un texte écrit pour Zoe Test-001 est gardé/;
  const ecrireUnPuisDeux = async (handlers: HttpHandler[] = []) => {
    semer(3, question);
    const vue = await deuxPages('/envoi/reponses', handlers, clientReel());
    await fiche(1);
    await ecrire('Texte fictif');
    await aller1(2);
    return vue;
  };

  it('la réponse manque à la liste relue : sa fiche est relue avant toute invitation, le texte est oublié ; témoin : classée autrement, l’invitation vient', async () => {
    const vue = await ecrireUnPuisDeux();
    stopAilleurs(1);
    await relireListe(vue);
    await waitFor(() => { expect(memoire(vue)).not.toContain('Texte fictif'); });
    expect(screen.queryByText(INVITE)).toBeNull();
    // Un STOP ne se défait pas : le témoin est une autre personne.
    await aller1(3);
    await ecrire('Autre texte');
    await aller1(2);
    collegue(3);
    await relireListe(vue);
    expect(await screen.findByText(/Un texte écrit pour Zoe Test-003 est gardé/)).toBeVisible();
  });

  it('fiche illisible : aucune invitation à rouvrir, le texte reste ; relue, l’invitation vient', async () => {
    let casse = false;
    const vue = await ecrireUnPuisDeux([http.get(apiUrl('/envoi/reponses/rep-t-1'), () => (casse ? erreurServeur() : undefined))]);
    casse = true;
    collegueClasse();
    await relireListe(vue);
    expect(await screen.findByText(/nous n’avons pas pu vérifier/)).toHaveTextContent(`Zoe ${numero(1)}`);
    expect(screen.queryByRole('button', { name: /Rouvrir/ })).toBeNull();
    expect(memoire(vue)).toContain('Texte fictif');
    casse = false;
    await cliquer(`Vérifier de nouveau la réponse de Zoe ${numero(1)}`);
    expect(await screen.findByRole('button', { name: `Rouvrir la réponse de Zoe ${numero(1)}` })).toBeVisible();
  });

  it('STOP posé après l’invitation : « Rouvrir » relit la fiche, sans se fier au cache ; ni champ ni texte', async () => {
    const vue = await ecrireUnPuisDeux();
    collegueClasse();
    await relireListe(vue);
    const rouvrir = await screen.findByRole('button', { name: `Rouvrir la réponse de Zoe ${numero(1)}` });
    stopAilleurs(1);
    await userEvent.click(rouvrir);
    await fiche(1);
    expect(screen.getByText(A_L_ECART)).toBeVisible();
    expect(screen.queryByLabelText('Votre réponse')).toBeNull();
    expect(memoire(vue)).not.toContain('Texte fictif');
  });

  it('STOP posé pendant que la fiche est affichée : « Envoyer » n’envoie rien ; témoin : sans STOP, le texte part', async () => {
    semer(2, question);
    const vue = await deuxPages('/envoi/reponses', [], clientReel());
    await fiche(1);
    await ecrire('Texte fictif');
    stopAilleurs(1);
    await envoyer();
    expect(await screen.findByText(A_L_ECART)).toBeVisible();
    expect(recus).toEqual([]);
    expect(memoire(vue)).not.toContain('Texte fictif');
    await aller1(2);
    await ecrire('Pour la deux');
    await envoyer();
    await waitFor(() => { expect(recus).toEqual(['repondre rep-t-2']); });
  });

  it('fiche illisible au moment d’envoyer : rien ne part, c’est dit, le texte reste', async () => {
    semer(1, question);
    let casse = false;
    await deuxPages('/envoi/reponses', [http.get(apiUrl('/envoi/reponses/rep-t-1'), () => (casse ? HttpResponse.error() : undefined))], clientReel());
    await fiche(1);
    await ecrire('Texte fictif');
    casse = true;
    await envoyer();
    expect(await screen.findByText(/Rien n’est parti : .*vérifier/)).toHaveAttribute('role', 'alert');
    expect(champ()).toHaveValue('Texte fictif');
    expect(recus).toEqual([]);
  });
});

describe('16. suites courtes', () => {
  it('STOP réussi sur une réponse rouverte : sa fiche reste, sans champ de réponse', async () => {
    semer(2, question);
    await aTraiter();
    await fiche(1);
    await ecrire('Texte fictif');
    await cliquer(/Pas intéressé/);
    await fiche(2);
    await cliquer(`Rouvrir la réponse de Zoe ${numero(1)}`);
    await fiche(1);
    await demanderStop();
    expect(await screen.findByText(A_L_ECART)).toBeVisible();
    expect(screen.queryByLabelText('Votre réponse')).toBeNull();
  });

  it('deux soumissions au même instant : une seule requête', async () => {
    semer(1, question);
    const p = porte();
    let recues = 0;
    await aTraiter([http.post(apiUrl('/envoi/reponses/rep-t-1/repondre'), async () => { recues += 1; await p.attente; return undefined; })]);
    await fiche(1);
    await ecrire('Texte fictif');
    const formulaire = screen.getByRole<HTMLFormElement>('form', { name: 'Répondre dans le même fil' });
    act(() => { formulaire.requestSubmit(); formulaire.requestSubmit(); });
    await pause();
    await p.ouvrir();
    await waitFor(() => { expect(champ()).toHaveValue(''); });
    expect(recues).toBe(1);
  });

  it('STOP : les textes des autres réponses de la même personne sont oubliés ; témoin : une autre personne garde le sien', async () => {
    semer(3, question);
    demoDb.reponses.modifier('rep-t-2', { de: 'Z1@essai.example' });
    const vue = await aTraiter();
    await fiche(1);
    for (const n of [2, 3, 1]) {
      await userEvent.click(screen.getByRole('button', { name: new RegExp(`${numero(n)}.*Question`) }));
      await fiche(n);
      await ecrire(`Pour ${numero(n)}`);
    }
    await demanderStop();
    await waitFor(() => { expect(demoDb.reponses.trouver('rep-t-1')?.classement).toBe('stop'); });
    await pause();
    expect(memoire(vue)).not.toMatch(/Pour Test-00[12]/);
    expect(memoire(vue)).toContain(`Pour ${numero(3)}`);
  });
});

// ── Troisième relecture de #1149 ────────────────────────────────────────────
/** La fiche `n` se lit normalement, sauf une fois `retenir()` appelé : la lecture, faite tout de suite, attend alors la porte. */
function relectureRetenue(n: number) {
  const p = porte();
  let tenue = false;
  return {
    handler: http.get(apiUrl(`/envoi/reponses/rep-t-${n}`), async () => {
      if (!tenue) return undefined;
      tenue = false;
      const lue = { reponse: { ...demoDb.reponses.trouver(`rep-t-${n}`)! }, fil: [], suggestions_rattachement: [] };
      await p.attente;
      return HttpResponse.json(lue);
    }),
    retenir: () => { tenue = true; },
    ouvrir: p.ouvrir,
  };
}

describe('17. pendant la relecture qui précède l’envoi', () => {
  const ARRETE = /Envoi à Zoe Test-001 arrêté avant de partir/;

  it('STOP enregistré entre-temps : rien ne part, et c’est annoncé ; témoin : sans STOP, le texte part', async () => {
    semer(3, question);
    const [un, trois] = [relectureRetenue(1), relectureRetenue(3)];
    await aTraiter([un.handler, trois.handler]);
    await fiche(1);
    await ecrire('Texte fictif');
    un.retenir();
    await envoyer();
    await demanderStop();
    await fiche(2);
    await un.ouvrir();
    expect(recus).toEqual(['classer rep-t-1']);
    expect(await screen.findByText(ARRETE)).toHaveAttribute('role', 'alert');
    await aller1(3);
    await ecrire('Pour la trois');
    trois.retenir();
    await envoyer();
    await pause();
    expect(recus).toHaveLength(1);
    await trois.ouvrir();
    await waitFor(() => { expect(recus).toEqual(['classer rep-t-1', 'repondre rep-t-3']); });
  });

  it.each([
    ['déconnecté', (vue: Vue) => { vue.queryClient.clear(); }],
    ['un autre compte est relu', (vue: Vue) => { vue.queryClient.setQueryData(['auth', 'me'], { user: { id: 'autre' } }); }],
  ])('%s : rien ne part, personne n’est nommé', async (_nom, changer) => {
    semer(1, question);
    const un = relectureRetenue(1);
    const client = clientReel();
    client.setQueryData(['auth', 'me'], { user: { id: 'u' } });
    const vue = await deuxPages('/envoi/reponses', [un.handler], client);
    await fiche(1);
    await ecrire('Texte fictif');
    un.retenir();
    await envoyer();
    await act(async () => { changer(vue); await Promise.resolve(); });
    await aller(vue, '/login');
    await un.ouvrir();
    await pause();
    expect(recus).toEqual([]);
    expect(notes.error).not.toHaveBeenCalled();
    await aller(vue, '/envoi/reponses/traitees');
    await screen.findByRole('heading', { level: 1 });
    expect(screen.queryByText(/arrêté|effacé/)).toBeNull();
  });
});

describe('18. extension à l’organisation non confirmée', () => {
  const EXTENSION = /extension à toute l’organisation n’est pas confirmée/;
  const perdre = (n: number) => http.post(apiUrl(`/envoi/reponses/rep-t-${n}/classer`), () => { stopAilleurs(n); return HttpResponse.error(); });

  it('STOP étendu, réponse perdue : dit, nommé, dans les deux écrans, fiche et page quittées ; relue enregistrée, plus rien', async () => {
    semer(2, question);
    const vue = await deuxPages('/envoi/reponses', [perdre(1)]);
    await fiche(1);
    await cliquer(/^STOP$/);
    await userEvent.click(within(await screen.findByRole('dialog')).getByRole('checkbox'));
    await cliquer('Confirmer le STOP');
    await within(screen.getByRole('dialog')).findByText(A_REDEMANDER);
    await pause();
    await cliquer('Annuler');
    await fiche(2);
    expect(await screen.findByText(EXTENSION)).toHaveTextContent(`Zoe ${numero(1)} :`);
    await aller(vue, '/envoi/reponses/traitees');
    expect(await screen.findByText(EXTENSION)).toHaveTextContent(`Zoe ${numero(1)} :`);
    const siren = demoDb.entreprises.tous().find((e) => e.siren)!.siren;
    demoDb.zone<{ id: string; siren: string }>('reponses', 'ne_pas_demarcher').ajouter({ id: siren, siren });
    await relireListe(vue);
    await waitFor(() => { expect(screen.queryByText(EXTENSION)).toBeNull(); });
  });

  it.each([['perdue', () => HttpResponse.error()], ['refusée', erreurServeur]])('demandée depuis « Traitées », %s : dite et nommée dans « À traiter », jusqu’à « Masquer »', async (_nom, rendre) => {
    semer(1, { traitee: true, classement: 'stop' });
    const vue = await deuxPages('/envoi/reponses/traitees', [http.post(apiUrl('/envoi/reponses/rep-t-1/classer'), () => rendre())]);
    await cliquer(new RegExp(`Étendre à toute l’organisation le STOP de Zoe ${numero(1)}`));
    await userEvent.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Étendre à toute l’organisation' }));
    await pause();
    if (screen.queryByRole('dialog')) await cliquer('Annuler');
    await aller(vue, '/envoi/reponses');
    expect(await screen.findByText(EXTENSION)).toHaveTextContent(`Zoe ${numero(1)} :`);
    await cliquer('Masquer ce message');
    expect(screen.queryByText(EXTENSION)).toBeNull();
  });
});

describe('19. une adresse en STOP', () => {
  const EFFACE = /texte a été effacé/;
  const memeAdresse = () => { semer(2, question); demoDb.reponses.modifier('rep-t-2', { de: 'Z1@essai.example' }); };

  it('STOP lu dans « Traitées » : le texte écrit pour une autre réponse de cette adresse est effacé, et c’est dit jusqu’à « Masquer » ; témoin : rien d’écrit, rien de dit', async () => {
    memeAdresse();
    stopAilleurs(1);
    const vue = await deuxPages('/envoi/reponses');
    await fiche(2);
    await ecrire('Texte fictif');
    await aller(vue, '/envoi/reponses/traitees');
    const dit = await screen.findByText(EFFACE);
    expect(dit).toHaveTextContent(`Zoe ${numero(2)} :`);
    expect(dit).toHaveAttribute('role', 'alert');
    expect(screen.getAllByText(EFFACE)).toHaveLength(1);
    expect(memoire(vue)).not.toContain('Texte fictif');
    await aller(vue, '/envoi/reponses');
    expect(await screen.findByText(EFFACE)).toBeVisible();
    await cliquer('Masquer ce message');
    expect(screen.queryByText(EFFACE)).toBeNull();
  });

  it('STOP d’ici : l’autre réponse de cette adresse n’a plus de champ ; témoin : une autre adresse garde le sien', async () => {
    semer(3, question);
    demoDb.reponses.modifier('rep-t-2', { de: 'Z1@essai.example' });
    await aTraiter();
    await fiche(1);
    await demanderStop();
    await fiche(2);
    expect(await screen.findByText(A_L_ECART)).toBeVisible();
    expect(screen.queryByLabelText('Votre réponse')).toBeNull();
    await aller1(3);
    expect(champ()).toBeVisible();
  });

  it('envoi arrêté par un STOP posé ailleurs : annoncé, et le clavier reste dans la fiche', async () => {
    semer(1, question);
    const vue = await deuxPages('/envoi/reponses', [], clientReel());
    await fiche(1);
    await ecrire('Texte fictif');
    stopAilleurs(1);
    await userEvent.tab();
    await userEvent.tab();
    expect(screen.getByRole('button', { name: 'Envoyer la réponse' })).toHaveFocus();
    await userEvent.keyboard('{Enter}');
    expect(await screen.findByText(/Envoi à Zoe Test-001 arrêté avant de partir/)).toHaveAttribute('role', 'alert');
    await waitFor(() => { expect(screen.getByRole('region', { name: 'Répondre' })).toHaveFocus(); });
    expect(recus).toEqual([]);
    expect(memoire(vue)).not.toContain('Texte fictif');
  });
});
