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
import { handlers as reglesDemo } from '@/demo/handlers/envoi/conformite.handlers';
import { handlers as campagnesDemo } from '@/demo/handlers/envoi/campagnes.handlers';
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
  const vue = await renderScreen(<NouvelleCampagnePage />, { path: CHEMIN, url, handlers: [temoin, ...plus, ...handlers, ...reglesDemo, ...campagnesDemo], landingRoutes: ['/envoi/campagnes'] });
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

  it('effet dit élément par élément : celui qui n’écarte personne est signalé, même si un autre agit', async () => {
    const { user } = await ouvrir();
    await user.type(await screen.findByLabelText('Exclure aussi (facultatif)'), '*.fictive.example, introuvable');
    const effets = await screen.findByRole('list', { name: 'Effet de vos exclusions' }, { timeout: 3000 });
    await waitFor(() => { expect(effets).toHaveTextContent('« introuvable » n’écarte personne : vérifiez son écriture.'); }, { timeout: 3000 });
    expect(effets).toHaveTextContent('« *.fictive.example » écarte 6 personnes.');
  });

  it.each([[1, '1 entreprise reste contactée'], [3, '3 entreprises restent contactées']])('adresse exclue mais %i entreprise(s) contactée(s) par une autre : on le dit', async (restent, attendu) => {
    const { user } = await ouvrir(LIEN, [http.post('*/envoi/brouillons/*/cible/estimation', () => HttpResponse.json({
      total: 9, exclus: 0, restant: 9, exclusions: { saisies: 0 }, exclusions_evaluees: true, complet: true,
      exclusions_par_element: [{ element: 'fictive.example', ecartees: restent, restent_contactees: restent }, { element: 'autre.example', ecartees: 2, restent_contactees: 0 }],
    }))]);
    await user.type(await screen.findByLabelText('Exclure aussi (facultatif)'), 'fictive.example, autre.example');
    const effets = await screen.findByRole('list', { name: 'Effet de vos exclusions' }, { timeout: 3000 });
    expect(effets).toHaveTextContent(`« fictive.example » écarte ${restent} ${restent > 1 ? 'personnes' : 'personne'}, mais ${attendu} par une autre adresse que celle exclue.`);
    expect(effets).toHaveTextContent('« autre.example » écarte 2 personnes.');
    expect(screen.queryByText(/ne retirent personne de plus/)).not.toBeInTheDocument();
  });

  it('lecture partielle : le nombre écarté vaut « parmi les personnes examinées », pas pour toute la cible', async () => {
    const { user } = await ouvrir(LIEN, [http.post('*/envoi/brouillons/*/cible/estimation', () => HttpResponse.json({
      total: 5000, exclus: 13, restant: 4987, exclusions: { saisies: 13 }, exclusions_evaluees: true, complet: false,
      exclusions_par_element: [{ element: 'fictive.example', ecartees: 12, restent_contactees: 0 }, { element: 'autre.example', ecartees: 1, restent_contactees: 1 }],
    }))]);
    await user.type(await screen.findByLabelText('Exclure aussi (facultatif)'), 'fictive.example, autre.example');
    const effets = await screen.findByRole('list', { name: 'Effet de vos exclusions' }, { timeout: 3000 });
    expect(effets).toHaveTextContent('« fictive.example » écarte 12 personnes parmi les personnes examinées.');
    expect(effets).toHaveTextContent('« autre.example » écarte 1 personne parmi les personnes examinées, mais 1 entreprise reste contactée par une autre adresse que celle exclue.');
  });

  it.each(['exemple.example autre.example', 'exemple.example (siège)', 'ex*mple.example'])('« %s » : refusé en clair, jamais accepté sans effet', async (saisi) => {
    const { user } = await ouvrir();
    await user.type(await screen.findByLabelText('Exclure aussi (facultatif)'), saisi);
    expect(await screen.findByText(/Un élément de « Exclure aussi » est illisible/, {}, { timeout: 3000 })).toBeVisible();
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

  it('campagne « à valider » rouverte après la date : « Retour », nouvelle date, puis un nouveau code se demande', async () => {
    let demandes = 0;
    brouillons().ajouter({
      id: 'bro-attente', nom: 'Attente', version: 6, statut: 'a_valider', etape_courante: 4, etapes_faites: [1, 2, 3], mis_a_jour_le: '2027-01-11T10:00:00.000Z', campagne_id: null, annulable_jusqua: null,
      contenu: { cible, sequence: [{ etape: 1, message_id: 'msg-1', delai_jours: 0 }], depart_immediat: false, debut_le: '2027-01-12T08:15:00.000Z' },
    });
    const { user } = await ouvrir(`${CHEMIN}?brouillon=bro-attente`, [
      // Comme le serveur : l'étape corrigée rend la campagne au brouillon, la version avance de deux.
      http.put('*/envoi/brouillons/bro-attente/etapes/3', async ({ request }) => {
        const b = brouillons().trouver('bro-attente')!;
        if (request.headers.get('If-Match') !== String(b.version)) return HttpResponse.json({ error: 'conflit_version', message: 'périmée' }, { status: 409 });
        const corps = (await request.json()) as Brouillon['contenu'];
        return HttpResponse.json(brouillons().modifier(b.id, { version: b.version! + 2, statut: 'brouillon', campagne_id: null, contenu: { ...b.contenu, ...corps } }));
      }),
      http.get('*/envoi/brouillons/*/controles', () => {
        const passee = brouillons().trouver('bro-attente')!.contenu.debut_le === '2027-01-12T08:15:00.000Z';
        return HttpResponse.json({ controles: passee ? [{ code: 'depart_passe', libelle: 'Date de départ', etat: 'bloquant', detail: 'La date de départ est passée.' }] : [], bloquants: passee ? 1 : 0 });
      }),
      http.post('*/envoi/brouillons/*/validation/code', ({ request }) => {
        demandes += 1;
        return request.headers.get('If-Match') === String(brouillons().trouver('bro-attente')!.version)
          ? HttpResponse.json({ envoye_a: 'c***@exemple.example', expire_le: '2027-01-12T09:00:00.000Z' })
          : HttpResponse.json({ error: 'conflit_version', message: 'périmée' }, { status: 409 });
      }),
    ]);
    expect(await screen.findByText('La date de départ est passée.')).toBeVisible();
    await user.click(screen.getByRole('button', { name: 'Retour' }));
    fireEvent.change(await screen.findByLabelText('Jour'), { target: { value: '2027-01-14' } });
    await user.click(await screen.findByRole('button', { name: /Continuer : vérification/ }));
    const lancement = await screen.findByRole('button', { name: /Continuer : lancement/ });
    await waitFor(() => { expect(lancement).toBeEnabled(); });
    await user.click(lancement);
    await user.click(await screen.findByRole('button', { name: 'Envoyer le code par e-mail' }));
    expect(await screen.findByLabelText('Code reçu par e-mail')).toBeVisible();
    expect(demandes).toBe(1);
    expect(screen.queryByText(/Modifié ailleurs/)).not.toBeInTheDocument();
  });

  it('campagne « à valider » rouverte avant la date : l’écran ne la dit pas programmée et propose de la modifier', async () => {
    brouillons().ajouter({
      id: 'bro-attente', nom: 'Attente', version: 6, statut: 'a_valider', etape_courante: 4, etapes_faites: [1, 2, 3], mis_a_jour_le: '2027-01-11T10:00:00.000Z', campagne_id: null, annulable_jusqua: null,
      contenu: { cible, sequence: [{ etape: 1, message_id: 'msg-1', delai_jours: 0 }], depart_immediat: false, debut_le: '2027-01-20T08:15:00.000Z' },
    });
    const { user } = await ouvrir(`${CHEMIN}?brouillon=bro-attente`, [http.get('*/envoi/brouillons/*/controles', () => HttpResponse.json({ controles: [], bloquants: 0 }))]);
    const lancement = await screen.findByRole('button', { name: /Continuer : lancement/ });
    await waitFor(() => { expect(lancement).toBeEnabled(); });
    await user.click(lancement);
    expect(await screen.findByRole('button', { name: 'Envoyer le code par e-mail' })).toBeVisible();
    expect(screen.queryByText('Campagne programmée')).not.toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: /Modifier la campagne/ }));
    expect(await screen.findByText(/la campagne est remise en brouillon/)).toBeVisible();
    expect(brouillons().trouver('bro-attente')).toMatchObject({ statut: 'brouillon', version: 7 });
    await waitFor(() => { expect(screen.queryByRole('button', { name: /Modifier la campagne/ })).not.toBeInTheDocument(); });
  });

  it('date passée au moment de valider : le brouillon est relu, une nouvelle date s’enregistre sans faux « modifié ailleurs »', async () => {
    const { user } = await ouvrir(LIEN, [
      http.get('*/envoi/brouillons/*/controles', () => HttpResponse.json({ controles: [], bloquants: 0 })),
      http.post('*/envoi/brouillons/:id/valider', ({ params }) => {
        const b = brouillons().trouver(String(params['id']))!;
        brouillons().modifier(b.id, { version: b.version! + 1, statut: 'brouillon' }); // rendu au brouillon par le serveur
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
    expect(screen.getByRole('button', { name: 'Envoyer le code par e-mail' })).toBeVisible(); // l'ancien code ne sert plus
    await user.click(screen.getByRole('button', { name: /Quand/ }));
    fireEvent.change(await screen.findByLabelText('Jour'), { target: { value: '2027-01-14' } });
    await continuer(/Continuer : vérification/);
    await waitFor(() => { expect(brouillons().tous()[0]!.contenu.debut_le).toBe('2027-01-14T08:00:00.000Z'); });
    expect(screen.queryByText(/Modifié ailleurs/)).not.toBeInTheDocument();
  });
});
