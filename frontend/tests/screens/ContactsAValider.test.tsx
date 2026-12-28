/**
 * MC-07 — « Contacts à valider » (E-34) et son journal (E-34b). Données inventées.
 *
 * Gardes : chaque état dit juste (une panne n'est jamais « rien à valider ») ; un lot ne prend que les lignes sans doute, 50 au plus ; rien n'est
 * confirmé à la place de l'humain (`confirme_autre_personne`) ; une coordonnée fermée est dite avant de créer, sans dire qui s'est opposé ;
 * jamais la référence d'un apporteur ; un nom effacé reste masqué.
 */
import { describe, expect, it, vi } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse, type HttpHandler } from 'msw';

import { ContactsAValiderPage } from '@/features/contacts-a-valider/ListePage';
import { TransmissionPage } from '@/features/contacts-a-valider/DetailPage';
import { JournalAValiderPage } from '@/features/contacts-a-valider/JournalPage';
import { LignesAVerifier } from '@/features/contacts-a-valider/LignesAVerifier';
import { PRISE_PAR_LOT, envoyerLot } from '@/features/contacts-a-valider/lot';
import { construireRubriques } from '@/components/layout/navigationDeuxNiveaux';
import { DRAPEAUX_FERMES } from '@/components/layout/navigationRegistre';
import type { TransmissionDetail } from '@/features/contacts-a-valider/types';
import { EffacementsDemandesPage } from '@/features/rgpd/EffacementsDemandesPage';
import { RgpdRequestsPage } from '@/features/rgpd/RgpdRequestsPage';
import { renderScreen, type ScreenView } from '../helpers/renderScreen';
import { BASE, LOT, avecFiche, decision, detail, ligne, page } from '../helpers/contacts-a-valider';
import { server } from '../msw/server';
import { CONSOLE_FEATURES_OPEN, apiUrl, dynamicGet, getJson, getPending, getStatus, recordPost } from '../msw/handlers';

const ferme = { erreur: 'canal_ferme', message: 'La réception des contacts transmis par les apporteurs est fermée.' };
const refus = (methode: 'get' | 'post', chemin: string, status: number, corps: object): HttpHandler => http[methode](apiUrl(chemin), () => HttpResponse.json(corps, { status }));

const ouvrirListe = (handlers: HttpHandler[], url = '/contacts-a-valider'): Promise<ScreenView> =>
  renderScreen(<ContactsAValiderPage />, { path: '/contacts-a-valider', url, consoleFeatures: 'open', handlers, landingRoutes: ['/contacts-a-valider/journal', '/contacts-a-valider/$transmissionId'] });
const ouvrirDetail = (d: TransmissionDetail, handlers: HttpHandler[] = []): Promise<ScreenView> =>
  renderScreen(<TransmissionPage />, { path: '/contacts-a-valider/$transmissionId', url: `/contacts-a-valider/${d.id}`, consoleFeatures: 'open', handlers: [...handlers, getJson(`${BASE}/${d.id}`, { data: d })], landingRoutes: ['/contacts-a-valider', '/contacts-a-valider/journal'] });
const ouvrirJournal = (handlers: HttpHandler[]): Promise<ScreenView> =>
  renderScreen(<JournalAValiderPage />, { path: '/contacts-a-valider/journal', consoleFeatures: 'open', handlers, landingRoutes: ['/contacts-a-valider', '/contacts-a-valider/$transmissionId'] });
const texte = (): string => document.body.textContent ?? '';

describe('Le menu', () => {
  const entrees = (d: Partial<typeof DRAPEAUX_FERMES>, droits = ['companies.view']) => construireRubriques({ ...DRAPEAUX_FERMES, console_v2: true, ...d }, new Set(droits)).find((r) => r.id === 'a-faire')?.entrees.map((e) => e.to) ?? [];
  it('une page à part dans « À faire », seulement si le serveur annonce le module allumé et le droit présent', () => {
    expect(entrees({ a_valider: true })).toEqual(['/taches', '/a-traiter', '/contacts-a-valider']);
    expect(entrees({})).not.toContain('/contacts-a-valider');
    expect(entrees({ a_valider: true }, [])).not.toContain('/contacts-a-valider');
    expect(entrees({ a_valider: true, console_v2: false })).not.toContain('/contacts-a-valider');
  });
});

describe('La liste : chaque état dit juste', () => {
  it('rien à valider : seulement quand le serveur a répondu zéro', async () => {
    await ouvrirListe([getJson(BASE, page([]))]);
    expect(await screen.findByText('Rien à valider')).toBeInTheDocument();
  });

  it('chargement : annoncé, sans rien affirmer', async () => {
    const { handler, release } = getPending(BASE, page([ligne(1)]));
    await ouvrirListe([handler]);
    expect(await screen.findByRole('status', { name: 'Chargement des contacts à valider' })).toBeInTheDocument();
    expect(texte()).not.toContain('Rien à valider');
    release();
    expect(await screen.findByRole('link', { name: 'Camille Exemple1' })).toBeInTheDocument();
  });

  it.each([
    ['panne', getStatus(BASE, 500), 'Le serveur est en panne'],
    ['503 qui n’est pas le module éteint', getStatus(BASE, 503), 'Le serveur est en panne'],
    ['réseau coupé', http.get(apiUrl(BASE), () => HttpResponse.error()), 'Serveur injoignable'],
    ['droit absent', refus('get', BASE, 403, { message: 'Réservé au rôle owner.' }), 'Vous n’avez pas les droits sur cette vue'],
    ['module éteint', refus('get', BASE, 503, ferme), 'Module éteint'],
    ['réponse sans liste', getJson(BASE, {}), 'Réponse vide du serveur'],
  ])('%s : dit comme tel, jamais « rien à valider »', async (_cas, handler, titre) => {
    await ouvrirListe([handler]);
    expect(await screen.findByText(titre)).toBeInTheDocument();
    expect(texte()).not.toContain('Rien à valider');
  });

  it('module éteint : dit qu’on ne sait pas s’il reste des contacts en attente', async () => {
    await ouvrirListe([refus('get', BASE, 503, ferme)]);
    expect(await screen.findByText(/ne dit pas s’il reste des contacts en attente/)).toBeInTheDocument();
  });

  it('aucune ligne pour un filtre n’est pas « rien à valider », et le filtre part au serveur', async () => {
    const { handler, urls } = dynamicGet(BASE, (_n, url) => page(url.searchParams.get('statut') === 'refusee' ? [] : [ligne(1)]));
    await ouvrirListe([handler]);
    await userEvent.selectOptions(await screen.findByLabelText('Statut'), 'refusee');
    expect(await screen.findByText('Aucune ligne pour ce filtre')).toBeInTheDocument();
    expect(new URL(urls.at(-1) ?? '').searchParams.get('statut')).toBe('refusee');
    expect(texte()).not.toContain('Rien à valider');
  });

  it('aucun filtre ni tri par apporteur, et l’effacement à vérifier se voit dès la liste', async () => {
    await ouvrirListe([getJson(BASE, page([ligne(1, { statut: 'a_arbitrer', action_proposee: 'creer', alerte: 'effacement_dans_le_carnet' })]))]);
    expect(await screen.findByText('Effacement à vérifier')).toBeInTheDocument();
    expect(screen.queryByLabelText(/apporteur/i)).toBeNull();
    expect(screen.queryByRole('checkbox')).toBeNull();
  });
});

describe('Valider par lot', () => {
  it('seules les lignes sans doute se choisissent', async () => {
    await ouvrirListe([getJson(BASE, page([ligne(1), ligne(2, { statut: 'a_arbitrer', action_proposee: 'a_arbitrer' }), ligne(3, { type: 'media' }), ligne(4, { alerte: 'effacement_dans_le_carnet' }), ligne(5, { action_proposee: 'mettre_a_jour', candidats: 1 })]))]);
    await screen.findByRole('link', { name: 'Camille Exemple1' });
    expect(screen.getAllByRole('checkbox', { name: /^Choisir / }).map((c) => c.getAttribute('aria-label'))).toEqual(['Choisir Camille Exemple1', 'Choisir Camille Exemple5']);
  });

  it('50 lignes au plus : la page n’en demande pas plus, et le plafond est tenu même si le serveur en rend davantage', async () => {
    const { handler, urls } = dynamicGet(BASE, () => page(Array.from({ length: 55 }, (_, i) => ligne(i + 1))));
    await ouvrirListe([handler]);
    await userEvent.click(await screen.findByRole('checkbox', { name: /^Tout choisir/ }));
    expect(PRISE_PAR_LOT).toBe(50);
    expect(await screen.findByText('50 lignes choisies')).toBeInTheDocument();
    expect(new URL(urls[0] ?? '').searchParams.get('per_page')).toBe('50');
    expect(screen.getByRole('checkbox', { name: 'Choisir Camille Exemple55' })).toBeDisabled();
  });

  /** Trois lignes choisies, prêtes à être validées. */
  async function preparer(ids: number[], handlers: HttpHandler[]): Promise<void> {
    await ouvrirListe([...handlers, getJson(BASE, page(ids.map((i) => ligne(i)))), ...ids.map((i) => getJson(`${BASE}/${i}`, { data: detail(i) }))]);
    await userEvent.click(await screen.findByRole('checkbox', { name: /^Tout choisir/ }));
    await userEvent.click(screen.getByRole('button', { name: 'Valider le lot' }));
  }

  it('demande confirmation, puis envoie chaque ligne avec son empreinte sous un même lot ; une ligne refusée n’arrête pas les autres', async () => {
    const corps: Record<string, unknown>[] = [];
    const post = http.post(apiUrl(`${BASE}/:id/valider`), async ({ params, request }) => {
      corps.push({ id: params['id'], ...((await request.json()) as object) });
      return params['id'] === '2' ? HttpResponse.json({ erreur: 'doublon_certain', message: 'Une fiche existe déjà.' }, { status: 409 }) : HttpResponse.json({ id: Number(params['id']), statut: 'validee', lot_id: LOT });
    });
    await preparer([1, 2, 3], [post]);
    const boite = await screen.findByRole('dialog', { name: 'Valider 3 lignes ?' });
    expect(corps).toEqual([]);
    await userEvent.click(within(boite).getByRole('button', { name: 'Valider' }));
    const bilan = await screen.findByRole('dialog', { name: '2 lignes sur 3 validées' });
    expect(within(bilan).getByText('Une fiche existe déjà.')).toBeInTheDocument();
    expect(corps).toEqual([
      { id: '1', action: 'creer', empreinte: detail(1).empreinte }, { id: '2', action: 'creer', empreinte: detail(2).empreinte, lot_id: LOT }, { id: '3', action: 'creer', empreinte: detail(3).empreinte, lot_id: LOT },
    ]);
  });

  it('une ligne devenue douteuse, ou dont une coordonnée est fermée, est mise de côté AVANT la confirmation', async () => {
    const { handler, bodies } = recordPost(`${BASE}/1/valider`, { id: 1, statut: 'validee', lot_id: LOT });
    await preparer([1, 2, 3, 4], [
      handler, getJson(`${BASE}/2`, { data: detail(2, { coordonnees_fermees: ['email'] }) }), getJson(`${BASE}/3`, { data: detail(3, { alerte: 'effacement_dans_le_carnet' }) }), getStatus(`${BASE}/4`, 500),
    ]);
    const boite = await screen.findByRole('dialog', { name: 'Valider 1 ligne ?' });
    expect(within(boite).getByText('3 lignes mises de côté')).toBeInTheDocument();
    expect(boite).toHaveTextContent('L’adresse ne sera pas écrite');
    expect(boite).toHaveTextContent('effacement');
    expect(boite).toHaveTextContent('n’a pas pu être lue');
    await userEvent.click(within(boite).getByRole('button', { name: 'Valider' }));
    await screen.findByRole('dialog', { name: '1 ligne sur 1 validée' });
    expect(bodies).toHaveLength(1);
  });

  it('réponse perdue : le lot s’arrête, et l’écran dit ce qu’il ne sait pas', async () => {
    const envoyees: unknown[] = [];
    await preparer([1, 2, 3], [http.post(apiUrl(`${BASE}/:id/valider`), ({ params }) => { envoyees.push(params['id']); return params['id'] === '2' ? HttpResponse.error() : HttpResponse.json({ id: 1, statut: 'validee', lot_id: LOT }); })]);
    await userEvent.click(within(await screen.findByRole('dialog', { name: 'Valider 3 lignes ?' })).getByRole('button', { name: 'Valider' }));
    const bilan = await screen.findByRole('dialog', { name: '1 ligne sur 3 validée' });
    expect(bilan).toHaveTextContent('nous ne savons pas si c’est fait');
    expect(bilan).toHaveTextContent('Pas envoyée');
    expect(envoyees).toEqual(['1', '2']);
  });

  it('trop de demandes (429) : la ligne attend et repart, elle n’est ni perdue ni comptée refusée', async () => {
    let n = 0;
    await preparer([1], [http.post(apiUrl(`${BASE}/1/valider`), () => { n += 1; return n === 1 ? HttpResponse.json({ message: 'Too Many Attempts.' }, { status: 429, headers: { 'Retry-After': '0' } }) : HttpResponse.json({ id: 1, statut: 'validee', lot_id: LOT }); })]);
    await userEvent.click(within(await screen.findByRole('dialog', { name: 'Valider 1 ligne ?' })).getByRole('button', { name: 'Valider' }));
    expect(await screen.findByRole('dialog', { name: '1 ligne sur 1 validée' })).toBeInTheDocument();
    expect(n).toBe(2);
  });
});

describe('Quitter pendant un lot', () => {
  const pret = (id: number) => ({ id, nom: `Ligne ${id}`, action: 'creer' as const, empreinte: 'a'.repeat(64) });

  it('arrêté pendant l’attente d’un 429 : la ligne ne repart pas, et toutes sont dites « pas envoyées »', async () => {
    let n = 0;
    let arrete = false;
    server.use(http.post(apiUrl(`${BASE}/:id/valider`), () => { n += 1; return HttpResponse.json({}, { status: 429, headers: { 'Retry-After': '0' } }); }));
    const r = await envoyerLot([pret(1), pret(2)], { avance: () => undefined, attente: (enAttente) => { if (enAttente) arrete = true; }, arrete: () => arrete });
    expect(n).toBe(1);
    expect(r).toEqual({ lot: null, validees: 0, restees: [1, 2].map((id) => ({ id, nom: `Ligne ${id}`, raison: 'Pas envoyée : le lot s’est arrêté avant.' })) });
  });

  it.each([['une attente demandée par le serveur', '60'], ['l’envoi d’une ligne', null]])('« Arrêter après cette ligne » pendant %s : « Arrêt demandé » tout de suite, annoncé', async (_nom, delai) => {
    await ouvrirListe([getJson(BASE, page([ligne(1)])), getJson(`${BASE}/1`, { data: detail(1) }), http.post(apiUrl(`${BASE}/1/valider`), () => (delai === null ? new Promise<Response>(() => undefined) : HttpResponse.json({}, { status: 429, headers: { 'Retry-After': delai } })))]);
    await userEvent.click(await screen.findByRole('checkbox', { name: /^Tout choisir/ }));
    await userEvent.click(screen.getByRole('button', { name: 'Valider le lot' }));
    await userEvent.click(within(await screen.findByRole('dialog', { name: 'Valider 1 ligne ?' })).getByRole('button', { name: 'Valider' }));
    const envoi = within(await screen.findByRole('dialog', { name: 'Validation en cours' }));
    const annonce = await envoi.findByText(delai === null ? 'Gardez cette page ouverte.' : /La suite repart toute seule/);
    await userEvent.click(envoi.getByRole('button', { name: 'Arrêter après cette ligne' }));
    // La même zone d'annonce, déjà dans la page : un lecteur d'écran lit le changement.
    expect(envoi.getByRole('status')).toBe(annonce);
    expect(annonce).toHaveTextContent('Arrêt demandé');
    expect(annonce).not.toHaveTextContent(/repart|Gardez/);
  });

  /** Un lot dont l'envoi reste en vol. */
  async function enVol(): Promise<{ vue: ScreenView; finir: () => void }> {
    let finir!: () => void;
    const porte = new Promise<void>((suite) => { finir = suite; });
    const vue = await ouvrirListe([getJson(BASE, page([ligne(1)])), getJson(`${BASE}/1`, { data: detail(1) }), http.post(apiUrl(`${BASE}/1/valider`), async () => { await porte; return HttpResponse.json({ id: 1, statut: 'validee', lot_id: LOT }); })]);
    await userEvent.click(await screen.findByRole('checkbox', { name: /^Tout choisir/ }));
    await userEvent.click(screen.getByRole('button', { name: 'Valider le lot' }));
    await userEvent.click(within(await screen.findByRole('dialog', { name: 'Valider 1 ligne ?' })).getByRole('button', { name: 'Valider' }));
    await screen.findByRole('dialog', { name: 'Validation en cours' });
    return { vue, finir };
  }
  const fermerOnglet = (): boolean => { const e = new Event('beforeunload', { cancelable: true }); window.dispatchEvent(e); return e.defaultPrevented; };

  it('changer de page demande confirmation ; refuser garde le lot, et le bilan arrive', async () => {
    const demande = vi.spyOn(window, 'confirm').mockReturnValue(false);
    const { vue, finir } = await enVol();
    void vue.router.navigate({ to: '/contacts-a-valider/journal' });
    await waitFor(() => { expect(demande).toHaveBeenCalledTimes(1); });
    expect(demande.mock.calls[0]?.[0]).toContain('Un lot est en cours');
    expect(vue.router.state.location.pathname).toBe('/contacts-a-valider');
    finir();
    expect(await screen.findByRole('dialog', { name: '1 ligne sur 1 validée' })).toBeInTheDocument();
    demande.mockRestore();
  });

  it('fermer l’onglet : le navigateur prévient pendant l’envoi, plus une fois le bilan là', async () => {
    const { finir } = await enVol();
    expect(fermerOnglet()).toBe(true);
    finir();
    await screen.findByRole('dialog', { name: '1 ligne sur 1 validée' });
    // Le bilan s'affiche un instant avant que React retire la garde.
    await waitFor(() => { expect(fermerOnglet()).toBe(false); });
  });
});

describe('Une transmission', () => {
  it('nouvelle fiche : « Transmis par » dit Apporteur inconnu, jamais la référence, même si un ancien serveur la rend', async () => {
    await ouvrirDetail(detail(7, { transmis_par: 'Apporteur site:apporteur:00000000-0000-4000-8000-0000000000a1' }));
    expect(await screen.findByText('Apporteur inconnu')).toBeInTheDocument();
    expect(document.body.innerHTML).not.toContain('site:apporteur');
  });

  it.each([
    ['actif', 'Apporteur actif'], ['suspendu', 'Apporteur suspendu'], ['termine', 'Apporteur terminé'], ['en_attente', 'Apporteur en attente'], ['autre', 'Apporteur connu, état à vérifier'], [null, 'Inconnu du CRM'],
  ])('« Transmis par » : apporteur %s au CRM', async (statut, mots) => {
    await ouvrirDetail(detail(7, { apporteur: statut === null ? null : { id: 'ap-7', statut } }));
    expect(await screen.findByText(mots)).toBeInTheDocument();
    expect(screen.queryByText('Apporteur inconnu')).toBeNull();
    const lien = screen.queryByRole('link', { name: 'Voir la fiche de l’apporteur' });
    if (statut === null) expect(lien).toBeNull();
    else expect(lien).toHaveAttribute('href', expect.stringMatching(/\/apporteurs\/ap-7$/));
  });

  it('entreprise créée entre-temps : le clic est refusé, « Recharger » montre la fiche, et la personne s’y rattache', async () => {
    let lu = 0;
    const apres = avecFiche(7, { personnes_candidates: [], empreinte: 'b'.repeat(64) });
    const envoyes: unknown[] = [];
    await ouvrirDetail(detail(7), [
      http.get(apiUrl(`${BASE}/7`), () => { lu += 1; return HttpResponse.json({ data: lu === 1 ? detail(7) : apres }); }),
      http.post(apiUrl(`${BASE}/7/valider`), async ({ request }) => {
        const corps = (await request.json()) as { empreinte: string };
        envoyes.push(corps);
        return corps.empreinte === apres.empreinte ? HttpResponse.json({ id: 7, statut: 'validee', lot_id: LOT }) : HttpResponse.json({ erreur: 'situation_changee', message: 'La situation a changé.' }, { status: 409 });
      }),
    ]);
    await userEvent.click(await screen.findByRole('button', { name: 'Créer la fiche' }));
    await userEvent.click(await screen.findByRole('button', { name: 'Recharger' }));
    expect(await screen.findByText('Même SIREN')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /^Créer/ })).toBeNull();
    await userEvent.click(screen.getByRole('button', { name: 'Rattacher la personne seule' }));
    await waitFor(() => { expect(envoyes.at(-1)).toEqual({ action: 'rattacher', empreinte: apres.empreinte, cible_entreprise_id: 4102 }); });
    expect(envoyes).toHaveLength(2);
  });

  it('une personne « sans suite » est montrée comme telle, pas « en attente »', async () => {
    await ouvrirDetail(detail(7, { apporteur: { id: 'ap-7', statut: 'en_attente', etape: 'sans_suite' } }));
    expect(await screen.findByText('Sans suite')).toBeInTheDocument();
    expect(screen.queryByText('Apporteur en attente')).toBeNull();
  });

  it('une fiche proche qui a refusé est signalée avant le clic « c’est une autre personne »', async () => {
    const d = avecFiche(9, { statut: 'a_arbitrer', action_proposee: 'a_arbitrer' });
    d.personnes_candidates = d.personnes_candidates.map((c) => ({ ...c, a_refuse: true }));
    await ouvrirDetail(d);
    expect(await screen.findByText(/Une fiche proche a refusé d’être contactée/)).toBeInTheDocument();
    expect(screen.getByText('A refusé d’être contactée')).toBeInTheDocument();
  });

  it('sans refus, aucun avertissement', async () => {
    await ouvrirDetail(avecFiche(9));
    expect(await screen.findByRole('button', { name: 'Mettre à jour la fiche' })).toBeInTheDocument();
    expect(screen.queryByText(/a refusé d’être contactée/i)).toBeNull();
  });

  it('un doute avec le même SIREN : « Créer une autre fiche » n’est pas proposé, le serveur le refuserait toujours', async () => {
    await ouvrirDetail(avecFiche(9, { statut: 'a_arbitrer', action_proposee: 'a_arbitrer' }));
    await userEvent.click(await screen.findByRole('radio', { name: 'Aucune : c’est une autre personne' }));
    expect(screen.getByRole('button', { name: 'Rattacher la personne seule' })).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /^Créer/ })).toBeNull();
  });

  it('un nom connu est montré', async () => {
    await ouvrirDetail(detail(7, { transmis_par: 'Dominique Fictif' }));
    expect(await screen.findByText('Dominique Fictif')).toBeInTheDocument();
  });

  it('créer : envoie l’empreinte affichée, sans confirmation que personne n’a donnée', async () => {
    const { handler, bodies } = recordPost(`${BASE}/7/valider`, { id: 7, statut: 'validee', lot_id: LOT });
    const vue = await ouvrirDetail(detail(7), [handler]);
    await userEvent.click(await screen.findByRole('button', { name: 'Créer la fiche' }));
    await waitFor(() => { expect(vue.router.state.location.pathname).toBe('/contacts-a-valider'); });
    expect(bodies).toEqual([{ action: 'creer', empreinte: detail(7).empreinte }]);
  });

  it('effacement dans le carnet : alerte montrée, rien ne part sans le geste explicite de l’humain, puis la confirmation part', async () => {
    const { handler, bodies } = recordPost(`${BASE}/7/valider`, { id: 7, statut: 'validee', lot_id: LOT });
    await ouvrirDetail(detail(7, { alerte: 'effacement_dans_le_carnet', statut: 'a_arbitrer' }), [handler]);
    expect(await screen.findByRole('heading', { name: 'Une personne de ce carnet a demandé son effacement' })).toBeInTheDocument();
    const creer = screen.getByRole('button', { name: 'Créer la fiche' });
    const case_ = screen.getByRole('checkbox', { name: 'J’ai vérifié : c’est une autre personne' });
    expect(case_).not.toBeChecked();
    expect(creer).toBeDisabled();
    expect(screen.getByRole('button', { name: 'Refuser' })).toBeEnabled();
    await userEvent.click(case_);
    await userEvent.click(creer);
    await waitFor(() => { expect(bodies).toEqual([{ action: 'creer', empreinte: detail(7).empreinte, confirme_autre_personne: true }]); });
  });

  it('l’alerte arrive au moment de valider : la fiche est relue, la case apparaît, décochée', async () => {
    const lectures = dynamicGet(`${BASE}/7`, (n) => ({ data: detail(7, n === 1 ? {} : { alerte: 'effacement_dans_le_carnet', empreinte: 'b'.repeat(64) }) }));
    await ouvrirDetail(detail(7), [lectures.handler, refus('post', `${BASE}/7/valider`, 409, { erreur: 'effacement_dans_le_carnet', message: 'Une personne de ce carnet a demandé l’effacement de ses données.' })]);
    await userEvent.click(await screen.findByRole('button', { name: 'Créer la fiche' }));
    expect(await screen.findByRole('checkbox', { name: 'J’ai vérifié : c’est une autre personne' })).not.toBeChecked();
    expect(screen.getByRole('alert')).toHaveTextContent('Validation refusée');
  });

  it('case cochée, puis réponse perdue : la relecture la décoche, même si rien n’a changé', async () => {
    const lectures = dynamicGet(`${BASE}/7`, () => ({ data: detail(7, { alerte: 'effacement_dans_le_carnet', statut: 'a_arbitrer' }) }));
    await ouvrirDetail(detail(7), [lectures.handler, http.post(apiUrl(`${BASE}/7/valider`), () => HttpResponse.error())]);
    const nom = 'J’ai vérifié : c’est une autre personne';
    await userEvent.click(await screen.findByRole('checkbox', { name: nom }));
    await userEvent.click(screen.getByRole('button', { name: 'Créer la fiche' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('nous ne savons pas si c’est fait');
    await waitFor(() => { expect(lectures.urls).toHaveLength(2); });
    await waitFor(() => { expect(screen.getByRole('checkbox', { name: nom })).not.toBeChecked(); });
    expect(screen.getByRole('button', { name: 'Créer la fiche' })).toBeDisabled();
  });

  it('coordonnée fermée : dit avant de créer, sans dire qui s’est opposé', async () => {
    await ouvrirDetail(detail(7, { coordonnees_fermees: ['email', 'telephone'] }));
    const avis = await screen.findByRole('note', { name: 'Avant de créer' });
    expect(avis).toHaveTextContent('L’adresse et le numéro ne seront pas écrits');
    expect(avis.textContent).not.toMatch(/oppos|refus|rebond|collègue/i);
    expect(screen.getByRole('button', { name: 'Créer la fiche' })).toBeEnabled();
  });

  it('coordonnée illisible (null) : l’écran dit qu’il ne sait pas', async () => {
    await ouvrirDetail(detail(7, { coordonnees_fermees: null }));
    expect(await screen.findByRole('note', { name: 'Avant de créer' })).toHaveTextContent('On n’a pas pu vérifier');
  });

  it('valeur corrigée : le serveur est interrogé avant de créer, et la correction part avec la validation', async () => {
    const controle = recordPost(`${BASE}/7/coordonnees`, { data: { fermees: ['telephone'] } });
    const envoi = recordPost(`${BASE}/7/valider`, { id: 7, statut: 'validee', lot_id: LOT });
    await ouvrirDetail(detail(7), [controle.handler, envoi.handler]);
    await userEvent.click(await screen.findByRole('button', { name: 'Corriger' }));
    const champ = screen.getByRole('textbox', { name: 'Téléphone' });
    await userEvent.clear(champ);
    await userEvent.type(champ, '01 99 00 00 99');
    await userEvent.click(screen.getByRole('button', { name: 'Garder ces corrections' }));
    expect(await screen.findByRole('note', { name: 'Avant de créer' })).toHaveTextContent('Le numéro ne sera pas écrit');
    expect(controle.bodies).toEqual([{ valeurs_modifiees: { personne: { telephone: '01 99 00 00 99' } } }]);
    await userEvent.click(screen.getByRole('button', { name: 'Créer la fiche' }));
    await waitFor(() => { expect(envoi.bodies).toEqual([{ action: 'creer', empreinte: detail(7).empreinte, valeurs_modifiees: { personne: { telephone: '01 99 00 00 99' } } }]); });
  });

  it('corriger : une saisie fausse est dite au champ, et rien n’est gardé', async () => {
    await ouvrirDetail(detail(7));
    await userEvent.click(await screen.findByRole('button', { name: 'Corriger' }));
    const email = screen.getByRole('textbox', { name: 'E-mail' });
    await userEvent.clear(email);
    await userEvent.type(email, 'pas-une-adresse');
    await userEvent.click(screen.getByRole('button', { name: 'Garder ces corrections' }));
    expect(email).toHaveAccessibleDescription('Adresse e-mail incorrecte.');
    expect(email).toHaveFocus();
    expect(screen.getByRole('textbox', { name: 'SIREN (non modifiable)' })).toHaveAttribute('readonly');
  });

  it('fiche existante : avant, transmis, après ; accepter une valeur différente part avec la validation', async () => {
    const { handler, bodies } = recordPost(`${BASE}/8/valider`, { id: 8, statut: 'validee', lot_id: LOT });
    await ouvrirDetail(avecFiche(8), [handler]);
    await userEvent.click(await screen.findByRole('checkbox', { name: 'Prendre la valeur transmise : Nom' }));
    expect(screen.queryByRole('button', { name: /^Créer/ })).toBeNull();
    await userEvent.click(screen.getByRole('button', { name: 'Mettre à jour la fiche' }));
    await waitFor(() => { expect(bodies).toEqual([{ action: 'mettre_a_jour', empreinte: avecFiche(8).empreinte, cible_entreprise_id: 4102, cible_contact_id: 812, champs_conflit_acceptes: ['entreprise.denomination'] }]); });
  });

  it('doute : rien n’est choisi à la place de l’humain ; « une autre personne » rattache sans fiche de personne', async () => {
    const { handler, bodies } = recordPost(`${BASE}/9/valider`, { id: 9, statut: 'validee', lot_id: LOT });
    await ouvrirDetail(avecFiche(9, { statut: 'a_arbitrer', action_proposee: 'a_arbitrer' }), [handler]);
    const groupe = await screen.findByRole('radiogroup', { name: 'Personne : laquelle ?' });
    expect(within(groupe).getAllByRole('radio').every((r) => !(r as HTMLInputElement).checked)).toBe(true);
    expect(screen.queryByRole('button', { name: 'Mettre à jour la fiche' })).toBeNull();
    await userEvent.click(within(groupe).getByRole('radio', { name: 'Aucune : c’est une autre personne' }));
    await userEvent.click(screen.getByRole('button', { name: 'Rattacher la personne seule' }));
    await waitFor(() => { expect(bodies).toEqual([{ action: 'rattacher', empreinte: avecFiche(9).empreinte, cible_entreprise_id: 4102 }]); });
  });

  it.each([
    ['situation_changee', 409, 'La situation a changé depuis l’affichage : rechargez avant de décider.', 'Recharger'],
    ['siren_requis', 422, 'Une entreprise ne se crée pas sans SIREN ni SIRET.', null],
  ])('refus %s : le message du serveur est dit, la fiche reste', async (erreur, status, message, bouton) => {
    await ouvrirDetail(detail(7), [refus('post', `${BASE}/7/valider`, status, { erreur, message })]);
    await userEvent.click(await screen.findByRole('button', { name: 'Créer la fiche' }));
    expect(await screen.findByRole('alert')).toHaveTextContent(message);
    if (bouton !== null) expect(screen.getByRole('button', { name: bouton })).toBeInTheDocument();
    expect(screen.getByRole('heading', { level: 1, name: 'Camille Exemple7' })).toBeInTheDocument();
  });

  it('réponse perdue : ni « fait » ni « refusé »', async () => {
    await ouvrirDetail(detail(7), [http.post(apiUrl(`${BASE}/7/valider`), () => HttpResponse.error())]);
    await userEvent.click(await screen.findByRole('button', { name: 'Créer la fiche' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('nous ne savons pas si c’est fait');
    expect(texte()).not.toContain('Validation refusée');
  });

  it('refuser : demandé deux fois, sans rien envoyer avant', async () => {
    const { handler, bodies } = recordPost(`${BASE}/7/refuser`, { id: 7, statut: 'refusee' });
    const vue = await ouvrirDetail(detail(7), [handler]);
    await userEvent.click(await screen.findByRole('button', { name: 'Refuser' }));
    const boite = await screen.findByRole('dialog', { name: 'Refuser cette transmission ?' });
    expect(bodies).toHaveLength(0);
    await userEvent.click(within(boite).getByRole('button', { name: 'Refuser' }));
    await waitFor(() => { expect(vue.router.state.location.pathname).toBe('/contacts-a-valider'); });
    expect(bodies).toHaveLength(1);
  });

  it('un média ne peut être que refusé ; un contenu retiré ne montre ni nom ni geste', async () => {
    const vue = await ouvrirDetail(detail(7, { type: 'media', action_proposee: 'a_arbitrer', statut: 'a_arbitrer' }));
    expect(await screen.findByRole('button', { name: 'Refuser' })).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /Créer|Corriger/ })).toBeNull();
    vue.unmount();
    await ouvrirDetail(detail(8, { statut: 'opposee', transmis: null }));
    expect((await screen.findAllByText('Contenu retiré')).length).toBeGreaterThan(0);
    expect(screen.queryByRole('button', { name: /Créer|Corriger|Refuser/ })).toBeNull();
  });

  it.each([
    ['inconnue', refus('get', `${BASE}/7`, 404, { erreur: 'introuvable', message: 'Introuvable dans cet espace.' }), 'Ressource introuvable'],
    ['module éteint', refus('get', `${BASE}/7`, 503, ferme), 'Module éteint'],
    ['panne', getStatus(`${BASE}/7`, 500), 'Le serveur est en panne'],
    ['droit absent', getStatus(`${BASE}/7`, 403), 'Vous n’avez pas les droits sur cette vue'],
  ])('%s : dit comme tel', async (_cas, handler, titre) => {
    await ouvrirDetail(detail(7), [handler]);
    expect(await screen.findByText(titre)).toBeInTheDocument();
  });
});

describe('Le journal', () => {
  const jeu = (decisions = [decision(5188), decision(5187, { contact_id: 802, contact_nom: null, intitule: null, gestes: [{ ...decision(1).gestes[1]!, geste: 'champ_rempli', entite_id: 802, nom: null, champ: 'email' }] })]) => getJson(`${BASE}/journal`, page(decisions));

  it('un lot, ses décisions, des noms ; une personne effacée reste masquée', async () => {
    await ouvrirJournal([jeu()]);
    expect(await screen.findByText('Lou Exemple')).toBeInTheDocument();
    expect(screen.getAllByRole('button', { name: /^Annuler ce lot/ })).toHaveLength(1);
    expect(screen.getAllByText(/nom masqué/).length).toBeGreaterThan(0);
    await userEvent.click(screen.getAllByText('1 geste')[0]!);
    expect(screen.getByText(/valeur masquée/)).toBeInTheDocument();
  });

  it('annuler un lot : aperçu d’abord, avec les noms ; l’annulation ne part qu’au second geste', async () => {
    const { handler, bodies } = recordPost(`${BASE}/lots/${LOT}/annuler`, {
      lot: LOT, apercu: true, corbeille: [{ entite: 'personne', entite_id: 801, nom: 'Lou Exemple' }], propositions_refermees: 1,
      remises: [{ entite: 'entreprise', entite_id: 4090, nom: 'Menuiserie Inventée', champ: 'city', valeur_actuelle: 'Lyon', valeur_remise: null }],
      laissees: [{ entite: 'personne', entite_id: 802, nom: null, champ: 'email', raison: 'a_la_corbeille', message: 'fiche déjà à la corbeille, laissée telle quelle' }],
    });
    await ouvrirJournal([jeu(), handler]);
    await userEvent.click(await screen.findByRole('button', { name: /^Annuler ce lot/ }));
    const boite = await screen.findByRole('dialog', { name: 'Annuler ce lot ?' });
    expect(await within(boite).findByText('Lou Exemple')).toBeInTheDocument();
    expect(boite).toHaveTextContent('Rien n’est encore changé');
    expect(bodies).toEqual([{ apercu: true }]);
    await userEvent.click(within(boite).getByRole('button', { name: 'Annuler le lot' }));
    await waitFor(() => { expect(bodies).toEqual([{ apercu: true }, { apercu: false }]); });
    await waitFor(() => { expect(screen.queryByRole('dialog')).toBeNull(); });
  });

  it('plus de 90 jours : pas de bouton, et la raison', async () => {
    await ouvrirJournal([jeu([decision(1, { annulable: false })])]);
    expect(await screen.findByText('Plus de 90 jours : ne s’annule plus')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /^Annuler ce lot/ })).toBeNull();
  });

  it.each([
    ['vide', getJson(`${BASE}/journal`, page([])), 'Aucune décision pour le moment'],
    ['panne', getStatus(`${BASE}/journal`, 500), 'Le serveur est en panne'],
    ['module éteint', refus('get', `${BASE}/journal`, 503, ferme), 'Module éteint'],
  ])('%s : dit comme tel', async (cas, handler, titre) => {
    await ouvrirJournal([handler]);
    expect(await screen.findByText(titre)).toBeInTheDocument();
    if (cas !== 'vide') expect(texte()).not.toContain('Aucune décision');
  });
});

describe('Après un effacement : le lien vers la ligne à vérifier', () => {
  const monter = (total: number, ids: number[], ouvert: boolean) => renderScreen(<LignesAVerifier total={total} ids={ids} />, { path: '/rgpd/requests', landingRoutes: ['/contacts-a-valider/$transmissionId'], handlers: [getJson('/config/features', { ...CONSOLE_FEATURES_OPEN, lectures: { a_valider: ouvert } })] });

  it('mène directement à la ligne', async () => {
    const vue = await monter(1, [5210], true);
    await userEvent.click(await screen.findByRole('link', { name: 'Voir la transmission n° 5210' }));
    await waitFor(() => { expect(vue.router.state.location.pathname).toBe('/contacts-a-valider/5210'); });
  });

  it('module éteint ou droit absent : le nombre reste dit, sans lien qui mènerait à un refus', async () => {
    await monter(2, [1, 2], false);
    expect(await screen.findByText(/2 contacts transmis à vérifier/)).toBeInTheDocument();
    expect(await screen.findByText(/n’est pas ouvert/)).toBeInTheDocument();
    expect(screen.queryByRole('link')).toBeNull();
  });

  const demande = (plus: object = {}) => ({ id: 5, type: 'erasure', status: 'pending', subject_email: 'camille@example.test', requested_at: '2026-12-20T09:00:00Z', processed_at: null, metadata: {}, ...plus });
  const bilan = { deleted: { transmissions_a_verifier: 2 }, transmissions_a_verifier_ids: [5210] };
  const droits = [getJson('/auth/me', { roles: ['owner'], permissions: ['rgpd.handle', 'rgpd.view_pii', 'companies.view'] }), getJson('/config/features', { ...CONSOLE_FEATURES_OPEN, lectures: { a_valider: true } })];

  it.each([
    ['Demandes RGPD', <RgpdRequestsPage key="a" />, 'Marquer comme traitée'],
    ['Demandes des personnes', <EffacementsDemandesPage key="b" />, 'Marquer comme traité (mise à l’écart faite)'],
  ])('%s : traiter un effacement au doute montre aussitôt le lien', async (_titre, ecran, geste) => {
    await renderScreen(ecran, { path: '/rgpd/requests', landingRoutes: ['/contacts-a-valider/$transmissionId'], handlers: [...droits, getJson('/rgpd/requests', { data: [demande()] }), recordPost('/rgpd/requests/5/process', { request: demande({ status: 'done' }), result: bilan }).handler] });
    const ouvrir = await screen.findByRole('button', { name: geste === 'Marquer comme traitée' ? 'Traiter' : /Marquer comme traité/ });
    await waitFor(() => { expect(ouvrir).toBeEnabled(); });
    await userEvent.click(ouvrir);
    await userEvent.click(within(await screen.findByRole('dialog')).getByRole('button', { name: geste }));
    expect(await screen.findByRole('link', { name: 'Voir la transmission n° 5210' })).toBeInTheDocument();
    expect(screen.getByText('1 n’est pas dans cet espace.')).toBeInTheDocument();
  });

  it('demande déjà traitée : le lien reste dans la liste', async () => {
    await renderScreen(<RgpdRequestsPage />, { path: '/rgpd/requests', landingRoutes: ['/contacts-a-valider/$transmissionId'], handlers: [...droits, getJson('/rgpd/requests', { data: [demande({ status: 'done', metadata: { result: bilan } })] })] });
    expect(await screen.findByRole('link', { name: 'Voir la transmission n° 5210' })).toBeInTheDocument();
  });

  it('rien à vérifier : rien à l’écran', async () => {
    await monter(0, [], true);
    expect(texte()).not.toContain('vérifier');
  });
});
