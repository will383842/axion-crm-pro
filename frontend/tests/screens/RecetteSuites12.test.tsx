/** Recette, suites 12 : ce que le serveur répond après que la personne est passée à autre chose se dit, nommé, et rien d'écrit ne se perd. Données FICTIVES (dépôt public). */
import type { ReactNode } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { act, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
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
const SANS_FICHE = /la fiche de cette réponse n’est pas affichée/;
const ECHEC = /Le classement n’a pas pu être enregistré/;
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
/** Un collègue classe la réponse ailleurs. */
const collegue = (n: number) => { demoDb.reponses.modifier(`rep-t-${n}`, { traitee: true, classement: 'refus' }); };
const question = { traitee: false, classement: 'question' } as const;
const inconnue = { traitee: false, classement: 'a_rattacher' } as const;

it('1. classement au bouton puis S : le succès du classement ne ferme pas la fenêtre du STOP ; témoin : le STOP confirmé, lui, la ferme', async () => {
  semer(2, question);
  const p = porte();
  await aTraiter([retenir(1, 'classer', p)]);
  await fiche(1);
  await cliquer(/Pas intéressé/);
  await userEvent.keyboard('s');
  const fenetre = await screen.findByRole('dialog');
  await p.ouvrir();
  await waitFor(() => { expect(demoDb.reponses.trouver('rep-t-1')?.classement).toBe('refus'); });
  await pause();
  expect(screen.getByRole('dialog')).toBe(fenetre);
  expect(fenetre).toHaveTextContent(`Mettre Zoe ${numero(1)} à l’écart`);
  await userEvent.click(within(fenetre).getByRole('button', { name: 'Confirmer le STOP' }));
  await waitFor(() => { expect(screen.queryByRole('dialog')).toBeNull(); });
  expect(demoDb.reponses.trouver('rep-t-1')?.classement).toBe('stop');
  await fiche(2);
});

it('2. « fiche pas affichée » ne revient pas sur la réponse suivante ; témoin : une touche tapée sur celle-ci le dit de nouveau', async () => {
  semer(2, question);
  const [un, deux] = [porte(), porte()];
  await aTraiter([1, 2].map((n) => http.get(apiUrl(`/envoi/reponses/rep-t-${n}`), async () => { await [un, deux][n - 1]!.attente; return undefined; })));
  await screen.findByRole('status', { name: 'Chargement de la réponse' });
  await userEvent.keyboard('1');
  expect(await screen.findByText(SANS_FICHE)).toBeVisible();
  await un.ouvrir();
  await fiche(1);
  expect(screen.queryByText(SANS_FICHE)).toBeNull();
  await userEvent.keyboard('j');
  await screen.findByRole('status', { name: 'Chargement de la réponse' });
  expect(screen.queryByText(SANS_FICHE)).toBeNull();
  await userEvent.keyboard('1');
  expect(await screen.findByText(SANS_FICHE)).toHaveAttribute('role', 'alert');
  expect(recus).toEqual([]);
  await deux.ouvrir();
});

describe('3. confirmer un envoi après un premier envoi', () => {
  it.each([
    ['perdu : l’écran n’affirme pas que rien n’est parti', () => HttpResponse.error(), /nous ne savons pas si votre premier envoi est parti/i, /Rien n’est encore parti/],
    ['refusé (témoin) : rien n’est parti, et c’est dit', erreurServeur, /Rien n’est encore parti/, /premier envoi/],
  ])('%s', async (_nom, rendre, dit, tu) => {
    semer(2, question);
    const vue = await aTraiter([http.post(apiUrl('/envoi/reponses/rep-t-1/repondre'), () => rendre())]);
    await fiche(1);
    await userEvent.type(champ(), 'Texte fictif');
    await cliquer('Envoyer la réponse');
    await within(await fiche(1)).findByRole('alert');
    collegue(1);
    await relire(vue);
    await cliquer('Envoyer la réponse');
    const question1 = await screen.findByText(A_CONFIRMER);
    expect(question1).toHaveTextContent(dit);
    expect(question1).not.toHaveTextContent(tu);
  });
});

it('4. filtre changé, liste en chargement : S le dit, même une fois la liste arrivée ; témoin : S ouvre alors la fenêtre et le message part', async () => {
  semer(2, question);
  const p = porte();
  await aTraiter([http.get(apiUrl('/envoi/reponses'), async ({ request }) => {
    if (request.url.includes('classement=')) await p.attente;
    const data = demoDb.reponses.tous().filter((r) => r.id.startsWith('rep-t-'));
    return HttpResponse.json({ data, meta: { page: 1, par_page: 100, total: 2, pages: 1 }, par_file: { a_traiter: 2, a_rattacher: 0, traitees: 0 }, par_classement: { question: 2 } });
  })]);
  await fiche(1);
  await userEvent.click(within(screen.getByRole('group', { name: /Filtrer/ })).getByRole('button', { name: /Question/ }));
  await screen.findByRole('status', { name: 'Chargement des réponses…' });
  await userEvent.keyboard('s');
  expect(await screen.findByText(SANS_LISTE)).toHaveAttribute('role', 'alert');
  expect(screen.queryByRole('dialog')).toBeNull();
  await p.ouvrir();
  await fiche(1);
  expect(screen.getByText(SANS_LISTE)).toBeVisible();
  await userEvent.keyboard('s');
  expect(await screen.findByRole('dialog')).toHaveTextContent(`Mettre Zoe ${numero(1)} à l’écart`);
  expect(screen.queryByText(SANS_LISTE)).toBeNull();
});

describe('5. page quittée pendant un geste : son échec est notifié, nommé', () => {
  it.each([
    ['au bouton', () => cliquer(/Pas intéressé/)],
    ['au clavier', () => userEvent.keyboard('1')],
  ])('classement %s ; témoin : réussi, aucune notification', async (_nom, classer) => {
    semer(3, question);
    const [un, deux] = [porte(), porte()];
    const vue = await aTraiter([retenir(1, 'classer', un, erreurServeur), retenir(2, 'classer', deux)]);
    await fiche(1);
    await classer();
    await userEvent.keyboard('j');
    await fiche(2);
    await classer();
    await aller(vue, '/');
    await deux.ouvrir();
    expect(notes.error).not.toHaveBeenCalled();
    await un.ouvrir();
    await waitFor(() => { expect(notes.error).toHaveBeenCalledTimes(1); });
    expect(notes.error.mock.calls[0]![0]).toMatch(ECHEC);
    expect(notes.error.mock.calls[0]![0]).toContain(`Zoe ${numero(1)} :`);
  });

  it.each([
    ['correction', 'classer', async () => { await cliquer(`Corriger le classement de Zoe ${numero(1)}`); await cliquer('Absent'); }],
    ['annulation', 'annuler', async () => { await cliquer(`Annuler le classement de Zoe ${numero(1)}`); await cliquer('Annuler le classement'); }],
  ])('réponses traitées, %s', async (_nom, geste, faire) => {
    semer(1, { traitee: true, classement: 'refus' });
    const p = porte();
    const vue = await ouvrir('/envoi/reponses/traitees', [retenir(1, geste, p, erreurServeur)]);
    await faire();
    await aller(vue, '/');
    await p.ouvrir();
    await waitFor(() => { expect(notes.error).toHaveBeenCalledTimes(1); });
    expect(notes.error.mock.calls[0]![0]).toContain(`Zoe ${numero(1)} :`);
  });

  it('réponses traitées, STOP : une seule notification, comme avant', async () => {
    semer(1, { traitee: true, classement: 'refus' });
    const p = porte();
    const vue = await ouvrir('/envoi/reponses/traitees', [retenir(1, 'classer', p, erreurServeur)]);
    await cliquer(`Corriger le classement de Zoe ${numero(1)}`);
    await cliquer('STOP');
    await cliquer('Confirmer le STOP');
    await aller(vue, '/');
    await p.ouvrir();
    await waitFor(() => { expect(notes.error).toHaveBeenCalledTimes(1); });
    expect(notes.error.mock.calls[0]![0]).toMatch(/Le STOP n’a pas été enregistré/);
  });

  it.each([
    ['rattachement', 'rattacher', async () => { await userEvent.click((await screen.findAllByRole('button', { name: 'Rattacher' }))[0]!); }],
    ['nouvelle fiche', 'creer-fiche', async () => { await cliquer(/Créer une nouvelle fiche/); await cliquer('Créer la fiche'); }],
  ])('à rattacher, %s ; témoin : resté sur la page, l’échec s’y dit, sans notification', async (_nom, geste, faire) => {
    semer(1, inconnue);
    let p = porte();
    const vue = await ouvrir('/envoi/reponses/a-rattacher', [http.post(apiUrl(`/envoi/reponses/rep-t-1/${geste}`), async () => { await p.attente; return erreurServeur(); })]);
    await faire();
    await p.ouvrir();
    expect(await screen.findByRole('alert')).toBeVisible();
    expect(notes.error).not.toHaveBeenCalled();
    p = porte();
    await userEvent.click(screen.getAllByRole('button', { name: geste === 'rattacher' ? 'Rattacher' : 'Créer la fiche' })[0]!);
    await aller(vue, '/');
    await p.ouvrir();
    await waitFor(() => { expect(notes.error).toHaveBeenCalledTimes(1); });
    expect(notes.error.mock.calls[0]![0]).toContain('z1@essai.example :');
  });
});

describe('6. envoi d’une réponse, puis passage à la suivante', () => {
  it.each([
    ['refusé', erreurServeur, NON_PARTIE],
    ['perdu', () => HttpResponse.error(), /pourrait partir deux fois/],
  ])('%s : la page le dit en nommant la réponse, et le texte y est gardé, en mémoire seulement', async (_nom, rendre, texte) => {
    semer(2, question);
    const p = porte();
    await aTraiter([retenir(1, 'repondre', p, rendre)]);
    await fiche(1);
    await userEvent.type(champ(), 'Texte fictif');
    await cliquer('Envoyer la réponse');
    await userEvent.click(screen.getByRole('button', { name: new RegExp(numero(2)) }));
    await fiche(2);
    expect(champ()).toHaveValue('');
    await p.ouvrir();
    const dit = await screen.findByText(texte);
    expect(dit).toHaveAttribute('role', 'alert');
    expect(dit).toHaveTextContent(`Envoi à Zoe ${numero(1)} :`);
    expect(champ()).toHaveValue('');
    await userEvent.click(screen.getByRole('button', { name: new RegExp(numero(1)) }));
    await fiche(1);
    expect(champ()).toHaveValue('Texte fictif');
    expect(within(await fiche(1)).getByRole('alert')).toHaveTextContent(texte);
    expect(JSON.stringify([{ ...localStorage }, { ...sessionStorage }])).not.toContain('Texte fictif');
  });

  it('page quittée : l’échec est notifié, et le texte retrouvé au retour ; témoin : renvoyé avec succès, le champ se vide et reste vide', async () => {
    semer(2, question);
    const p = porte();
    let casse = true;
    const vue = await aTraiter([http.post(apiUrl('/envoi/reponses/rep-t-1/repondre'), async () => { await p.attente; return casse ? erreurServeur() : undefined; })]);
    await fiche(1);
    await userEvent.type(champ(), 'Texte fictif');
    await cliquer('Envoyer la réponse');
    await aller(vue, '/');
    await p.ouvrir();
    await waitFor(() => { expect(notes.error).toHaveBeenCalledTimes(1); });
    expect(notes.error.mock.calls[0]![0]).toMatch(NON_PARTIE);
    expect(notes.error.mock.calls[0]![0]).toContain(`Envoi à Zoe ${numero(1)} :`);
    await aller(vue, '/envoi/reponses');
    await fiche(1);
    expect(champ()).toHaveValue('Texte fictif');
    casse = false;
    await cliquer('Envoyer la réponse');
    await waitFor(() => { expect(champ()).toHaveValue(''); });
    await userEvent.keyboard('{Escape}');
    await userEvent.click(screen.getByRole('button', { name: new RegExp(numero(2)) }));
    await fiche(2);
    await userEvent.click(screen.getByRole('button', { name: new RegExp(numero(1)) }));
    await fiche(1);
    expect(champ()).toHaveValue('');
  });

  it('revenu pendant l’envoi : il est toujours en cours, rien ne part deux fois ; réussi, le champ se vide', async () => {
    semer(2, question);
    const p = porte();
    await aTraiter([retenir(1, 'repondre', p)]);
    await fiche(1);
    await userEvent.type(champ(), 'Texte fictif');
    await cliquer('Envoyer la réponse');
    await userEvent.click(screen.getByRole('button', { name: new RegExp(numero(2)) }));
    await fiche(2);
    await userEvent.click(screen.getByRole('button', { name: new RegExp(numero(1)) }));
    await fiche(1);
    expect(champ()).toHaveValue('Texte fictif');
    expect(screen.getByRole('button', { name: /Envoyer la réponse/ })).toBeDisabled();
    await p.ouvrir();
    await waitFor(() => { expect(champ()).toHaveValue(''); });
  });

  it('texte complété pendant l’envoi : le succès ne l’efface pas', async () => {
    semer(1, question);
    const p = porte();
    await aTraiter([retenir(1, 'repondre', p)]);
    await fiche(1);
    await userEvent.type(champ(), 'Texte fictif');
    await cliquer('Envoyer la réponse');
    await userEvent.type(champ(), ', suite');
    await p.ouvrir();
    await waitFor(() => { expect(screen.getByRole('button', { name: /Envoyer la réponse/ })).toBeEnabled(); });
    expect(champ()).toHaveValue('Texte fictif, suite');
  });
});

describe('7. deux classements qui échouent coup sur coup', () => {
  it('au clavier et au bouton : les deux sont dits, nommés ; reclassée avec succès, la première n’est plus en échec', async () => {
    semer(3, question);
    let casse = true;
    const p = porte();
    await aTraiter([http.post(apiUrl('/envoi/reponses/:id/classer'), async () => { if (!casse) return undefined; await p.attente; return erreurServeur(); })]);
    await fiche(1);
    await userEvent.keyboard('1');
    await userEvent.keyboard('j');
    await fiche(2);
    await cliquer(/Pas intéressé/);
    await userEvent.keyboard('j');
    await fiche(3);
    await p.ouvrir();
    const noms = () => screen.queryAllByText(ECHEC).map((e) => /Test-\d+/.exec(e.textContent ?? '')?.[0]).sort();
    expect(noms()).toEqual([numero(1), numero(2)]);
    casse = false;
    await userEvent.click(screen.getByRole('button', { name: new RegExp(numero(1)) }));
    await fiche(1);
    await userEvent.keyboard('1');
    await waitFor(() => { expect(demoDb.reponses.trouver('rep-t-1')?.classement).toBe('refus'); });
    expect(noms()).toEqual([numero(2)]);
    await cliquer('Masquer ce message');
    expect(noms()).toEqual([]);
  });

  it('le second geste part après l’échec du premier : le premier reste dit', async () => {
    semer(3, question);
    await aTraiter([http.post(apiUrl('/envoi/reponses/:id/classer'), erreurServeur)]);
    await fiche(1);
    await userEvent.keyboard('1');
    await screen.findByText(ECHEC);
    await userEvent.keyboard('j');
    await fiche(2);
    await userEvent.keyboard('1');
    await waitFor(() => { expect(screen.getAllByText(ECHEC)).toHaveLength(2); });
  });
});

it('8. classement perdu, puis confirmé par la relecture une fois passé à la suivante : la confirmation nomme la réponse', async () => {
  semer(2, question);
  const p = porte();
  let lectures = 0;
  await aTraiter([
    http.get(apiUrl('/envoi/reponses/rep-t-1'), async () => { lectures += 1; if (lectures > 1) await p.attente; return undefined; }),
    http.post(apiUrl('/envoi/reponses/rep-t-1/classer'), () => { collegue(1); return HttpResponse.error(); }),
  ]);
  await fiche(1);
  await cliquer(/Pas intéressé/);
  // Classée d'ici, elle quitte la liste relue : la suivante s'affiche, la relecture de sa fiche est encore en route.
  await fiche(2);
  expect(notes.success).not.toHaveBeenCalled();
  await p.ouvrir();
  await waitFor(() => { expect(notes.success).toHaveBeenCalledTimes(1); });
  expect(notes.success.mock.calls[0]![0]).toContain(`Zoe ${numero(1)} :`);
});
