/**
 * Suites de la relecture de #1036 : rien n'est créé tant que rien n'est saisi, on n'est jamais ramené dans l'assistant après l'avoir
 * quitté, une date passée et une exclusion illisible se disent. Faux serveur local.
 */
import { beforeEach, describe, expect, it } from 'vitest';
import { act, fireEvent, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse, type HttpHandler } from 'msw';
import { NouvelleCampagnePage } from '@/features/envoi/campagnes/NouvelleCampagnePage';
import { handlers } from '@/demo/handlers/envoi/creation.handlers';
import { demoDb } from '@/demo/base';
import type { Brouillon } from '@/features/envoi/creation/api';
import { renderScreen } from '../../helpers/renderScreen';

const CHEMIN = '/envoi/campagnes/nouvelle';
const LIEN = `${CHEMIN}?etiquette=salon-artisans-2026`;
const brouillons = () => demoDb.zone<Brouillon>('creation', 'brouillons');
const attendre = (ms: number) => act(() => new Promise((r) => { setTimeout(r, ms); }));

/** Note toute requête qui laisse une ligne au journal d'audit du serveur (tout ce qui n'est pas une lecture). */
async function ouvrir(url = LIEN, plus: HttpHandler[] = []) {
  const ecritures: string[] = [];
  const temoin = http.all('*/envoi/*', ({ request }) => { if (request.method !== 'GET') ecritures.push(`${request.method} ${new URL(request.url).pathname}`); });
  const vue = await renderScreen(<NouvelleCampagnePage />, { path: CHEMIN, url, handlers: [temoin, ...plus, ...handlers], landingRoutes: ['/envoi/campagnes'] });
  await screen.findByRole('list', { name: 'Étapes' });
  return { ...vue, ecritures, user: userEvent.setup() };
}

beforeEach(() => { demoDb.reinitialiser(); });

describe('ouverture par un lien', () => {
  it('sans rien saisir : ni brouillon, ni écriture ; l’écran dit quand le compte viendra, puis le premier changement crée UN brouillon', async () => {
    const { ecritures, router, user } = await ouvrir();
    expect(await screen.findByRole('radio', { name: /salon-artisans-2026/ })).toBeChecked();
    await attendre(900);
    expect(ecritures).toEqual([]);
    expect(brouillons().compter()).toBe(0);
    expect(router.state.location.search).not.toHaveProperty('brouillon');
    expect(screen.getByText(/s’affichera à votre premier changement/)).toBeVisible();

    await user.type(screen.getByLabelText('Nom de la campagne'), ' bis');
    expect(await screen.findByText(/46 adresses retirées d’office/, {}, { timeout: 3000 })).toBeVisible();
    expect(brouillons().compter()).toBe(1);
    expect(brouillons().tous()[0]).toMatchObject({ nom: 'Campagne salon-artisans-2026 bis', contenu: { cible: { reference: 'salon-artisans-2026' } } });
    expect(router.state.location.search).toMatchObject({ brouillon: brouillons().tous()[0]!.id });
  });

  it('« Continuer » sans rien changer enregistre la cible du lien', async () => {
    const { user } = await ouvrir();
    await user.click(await screen.findByRole('button', { name: /Continuer : message/ }));
    await screen.findByLabelText('Message 1');
    expect(brouillons().tous()[0]!.contenu.cible).toMatchObject({ reference: 'salon-artisans-2026' });
  });
});

describe('écran quitté avant la réponse de création du brouillon', () => {
  it.each([
    ['par le menu', false],
    ['sans que l’assistant puisse retenir', true],
  ])('%s : la personne reste où elle est allée', async (_nom, ignoreBlocker) => {
    let repondre = () => {};
    const lente = new Promise<void>((r) => { repondre = r; });
    let demandee = false;
    const { router, user } = await ouvrir(LIEN, [http.post('*/envoi/brouillons', async () => { demandee = true; await lente; return undefined; })]);
    await user.type(await screen.findByLabelText('Nom de la campagne'), 'x');
    await waitFor(() => { expect(demandee).toBe(true); }, { timeout: 3000 });
    await act(async () => { void router.navigate({ to: '/envoi/campagnes', ignoreBlocker } as never); await Promise.resolve(); });
    if (ignoreBlocker) await screen.findByTestId('landing');
    repondre();
    await screen.findByTestId('landing');
    await attendre(300);
    expect(router.state.location.pathname).toBe('/envoi/campagnes');
    expect(router.state.location.search).not.toHaveProperty('brouillon');
  });
});

describe('l’écran ne promet que ce que le serveur fait', () => {
  it('plus de case « Revérifier » : le serveur revérifie d’office, elle ne changeait rien', async () => {
    const corps: unknown[] = [];
    const { user } = await ouvrir(LIEN, [http.put('*/envoi/brouillons/:id/etapes/1', async ({ request }) => { corps.push(await request.clone().json()); })]);
    expect(screen.queryByText(/Revérifier/)).not.toBeInTheDocument();
    await user.click(await screen.findByRole('button', { name: /Continuer : message/ }));
    await waitFor(() => { expect(corps).toHaveLength(1); });
    expect(JSON.stringify(corps)).not.toContain('reverifier');
  });

  it('« Exclure aussi » : l’effet est dit, même nul ; une adresse e-mail est refusée en clair', async () => {
    const { user } = await ouvrir();
    const champ = await screen.findByLabelText('Exclure aussi (facultatif)');
    await user.type(champ, 'fictive.example');
    expect(await screen.findByText(/6 de plus selon vos exclusions/, {}, { timeout: 3000 })).toBeVisible();
    await user.clear(champ);
    await user.type(champ, 'personne@fictive.example');
    expect(await screen.findByText(/Un élément de « Exclure aussi » est illisible/, {}, { timeout: 3000 })).toBeVisible();
  });

  it('exclusions qui ne retirent personne : on le dit au lieu de se taire', async () => {
    const { user } = await ouvrir(LIEN, [http.post('*/envoi/brouillons/*/cible/estimation', () => HttpResponse.json({ total: 9, exclus: 0, restant: 9, exclusions: { saisies: 0 }, exclusions_evaluees: true, complet: true }))]);
    await user.type(await screen.findByLabelText('Exclure aussi (facultatif)'), 'introuvable');
    expect(await screen.findByText(/Vos exclusions ne retirent personne de plus/, {}, { timeout: 3000 })).toBeVisible();
  });

  it('estimation refusée : le motif du serveur, pas un chargement sans fin', async () => {
    const { user } = await ouvrir(LIEN, [http.post('*/envoi/brouillons/*/cible/estimation', () => HttpResponse.json({ error: 'exclusions_illisibles', message: 'Exclusion fictive illisible.' }, { status: 422 }))]);
    await user.type(await screen.findByLabelText('Nom de la campagne'), 'x');
    expect(await screen.findByText('Exclusion fictive illisible.', {}, { timeout: 4000 })).toBeVisible();
  });
});

describe('date de départ passée', () => {
  const cible = { type: 'etiquette', reference: 'salon-artisans-2026', libelle: 'salon-artisans-2026' } as const;

  it('vieux brouillon rouvert : la vérification bloque, « Continuer » dit pourquoi, une nouvelle date débloque', async () => {
    // « Maintenant » de la démo : 12 janvier 2027, 9 h 30 à Paris.
    brouillons().ajouter({
      id: 'bro-vieux', nom: 'Vieux', version: 4, etape_courante: 4, etapes_faites: [1, 2, 3], mis_a_jour_le: '2027-01-04T10:00:00.000Z', campagne_id: null, annulable_jusqua: null,
      contenu: { cible, sequence: [{ etape: 1, message_id: 'msg-1', delai_jours: 0 }], depart_immediat: false, debut_le: '2027-01-12T08:15:00.000Z' },
    });
    const { user } = await ouvrir(`${CHEMIN}?brouillon=bro-vieux`);
    expect(await screen.findByText(/La date de départ est passée \(12\/01\/2027 à 09:15/)).toBeVisible();
    await user.click(screen.getByRole('button', { name: 'Retour' }));
    const suite = await screen.findByRole('button', { name: /Continuer : vérification/ });
    await waitFor(() => { expect(suite).toBeEnabled(); });
    await user.click(suite);
    expect(await screen.findByRole('alert')).toHaveTextContent('La date de départ est passée');
    fireEvent.change(screen.getByLabelText('Jour'), { target: { value: '2027-01-13' } });
    await user.click(suite);
    await waitFor(() => { expect(brouillons().trouver('bro-vieux')!.contenu.debut_le).toBe('2027-01-13T08:15:00.000Z'); });
  });

  it('date passée au moment de valider : le brouillon est relu, une nouvelle date s’enregistre sans faux « modifié ailleurs »', async () => {
    const { user } = await ouvrir(LIEN, [
      http.get('*/envoi/brouillons/*/controles', () => HttpResponse.json({ controles: [], bloquants: 0 })),
      http.post('*/envoi/brouillons/:id/valider', ({ params }) => {
        const b = brouillons().trouver(String(params['id']))!;
        brouillons().modifier(b.id, { version: b.version! + 1 }); // rendu au brouillon par le serveur
        return HttpResponse.json({ error: 'depart_passe', message: 'La date de départ est passée : choisissez une nouvelle date.' }, { status: 422 });
      }),
    ]);
    const continuer = async (nom: RegExp) => {
      const b = await screen.findByRole('button', { name: nom });
      await waitFor(() => { expect(b).toBeEnabled(); });
      await user.click(b);
    };
    await continuer(/Continuer : message/);
    await continuer(/Continuer : quand/);
    await user.click(await screen.findByRole('button', { name: 'Demain 9:00' }));
    await continuer(/Continuer : vérification/);
    await continuer(/Continuer : lancement/);
    await user.click(await screen.findByRole('button', { name: 'Envoyer le code par e-mail' }));
    await user.type(await screen.findByLabelText('Code reçu par e-mail'), '123456');
    await user.click(screen.getByRole('button', { name: 'Valider et programmer' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('La date de départ est passée');
    await user.click(screen.getByRole('button', { name: /Quand/ }));
    fireEvent.change(await screen.findByLabelText('Jour'), { target: { value: '2027-01-14' } });
    await continuer(/Continuer : vérification/);
    await waitFor(() => { expect(brouillons().tous()[0]!.contenu.debut_le).toBe('2027-01-14T08:00:00.000Z'); });
    expect(screen.queryByText(/Modifié ailleurs/)).not.toBeInTheDocument();
  });
});
