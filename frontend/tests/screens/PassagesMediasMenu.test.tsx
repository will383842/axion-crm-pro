/**
 * Recette des écrans du 28/12/2026 — passages, médias, sites, événements, fédérations, menu. Fixtures FICTIVES ; aucun envoi, aucune collecte.
 */
import type { ReactElement } from 'react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { fireEvent, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse, type HttpHandler } from 'msw';

import { ScraperRunsPage } from '@/features/scraping/ScraperRunsPage';
import { MediaListPage } from '@/features/media/MediaListPage';
import { MediaDetailPage } from '@/features/media/MediaDetailPage';
import { JournalistDetailPage } from '@/features/media/JournalistDetailPage';
import { JournalistsListPage } from '@/features/media/JournalistsListPage';
import { JournalistesARattacherPage } from '@/features/media/JournalistesARattacherPage';
import { EnvoisPressePage } from '@/features/media/EnvoisPressePage';
import { SitesListePage } from '@/features/collecte/sites/SitesListePage';
import { SiteDetailPage } from '@/features/collecte/sites/SiteDetailPage';
import { CollecteSystemePage } from '@/features/collecte/CollecteSystemePage';
import { EvenementsPage } from '@/features/evenements/EvenementsPage';
import { EvenementDetailPage } from '@/features/evenements/EvenementDetailPage';
import { FederationsPage } from '@/features/federations/FederationsPage';
import { ReglagesTechniques } from '@/features/settings/ReglagesTechniques';
import { MenuDeuxNiveaux } from '@/components/layout/MenuDeuxNiveaux';
import { DRAPEAUX_FERMES } from '@/components/layout/navigationRegistre';
import { adresseActive, construireRubriques, rubriqueActive } from '@/components/layout/navigationDeuxNiveaux';
import { pagesDeRecherche } from '@/components/layout/recherchePages';
import { oublierListes, retenirListe } from '@/hooks/useEtatListe';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, getJson } from '../msw/handlers';

const DROITS = ['companies.view', 'companies.update', 'data.export', 'scraping.run', 'scraping.config', 'workspaces.manage', 'users.manage', 'rgpd.view', 'contacts.view_pii', 'audit.view'];
const MOI = getJson('/auth/me', { user: { id: 'u-1', current_workspace_id: 'ws-1' }, roles: ['owner'], permissions: DROITS });

/** Répond `corps` et note l'adresse de chaque demande. */
function noter(chemin: string, corps: object) {
  const urls: URL[] = [];
  return { urls, handler: http.get(apiUrl(chemin), ({ request }) => { urls.push(new URL(request.url)); return HttpResponse.json(corps); }) };
}
const derniere = (urls: URL[]) => urls.at(-1)?.searchParams;

afterEach(() => { oublierListes(); vi.useRealTimers(); });

describe('Passages (5, 6, 16, 27, 33)', () => {
  const passage = (o = {}) => ({ id: 7, source: 'google-maps', source_libelle: 'Google Maps', status: 'partial', started_at: null, finished_at: null, created_at: '2026-12-01T08:00:00Z', ...o });
  const META = { total: 130, per_page: 25, current_page: 1, last_page: 6, suite: true, par_statut: { running: 1, pending: 2, success: 90, partial: 7, failed: 20, cancelled: 10 } };
  const monter = (data: object[], url = '/collecte/passages', ...plus: HttpHandler[]) => {
    const lu = noter('/scraper-runs', { data, meta: META });
    return renderScreen(<ScraperRunsPage />, { path: '/collecte/passages', url, handlers: [MOI, lu.handler, ...plus] }).then((vue) => ({ ...vue, urls: lu.urls }));
  };

  it('page, onglet et recherche se demandent au serveur et restent dans l’adresse ; les onglets comptent tout', async () => {
    const user = userEvent.setup();
    const { urls, router } = await monter([passage()]);
    expect(await screen.findByText(/Page 1 \/ 6/)).toHaveTextContent('130 passages');
    expect(screen.getByRole('tab', { name: /^Tous\s*130$/ })).toBeInTheDocument();
    expect(screen.getByRole('tab', { name: /^Partiels\s*7$/ })).toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: /Suivant/ }));
    await waitFor(() => { expect(derniere(urls)?.get('page')).toBe('2'); });
    await user.click(screen.getByRole('tab', { name: /^Partiels/ }));
    await waitFor(() => { expect(derniere(urls)?.get('statut')).toBe('partial'); });
    expect(derniere(urls)?.get('page')).toBe('1');
    await user.type(screen.getByLabelText(/Rechercher un passage/), 'google');
    await waitFor(() => { expect(derniere(urls)?.get('q')).toBe('google'); });
    await waitFor(() => { expect(router.state.location.search).toMatchObject({ statut: 'partial', q: 'google' }); });
  });

  it('« Partiel » et le nom de la source en français', async () => {
    await monter([passage()]);
    expect(await screen.findByTestId('run-row-7')).toHaveTextContent('Google Maps');
    expect(screen.getByTestId('run-row-7')).toHaveTextContent('Partiel');
    expect(screen.getByTestId('run-row-7')).not.toHaveTextContent('partial');
  });

  it('« Relancer » demande confirmation avant de partir', async () => {
    const user = userEvent.setup();
    const relances: string[] = [];
    await monter([passage({ status: 'failed' })], undefined, http.post(apiUrl('/scraper-runs/:id/retry'), ({ params }) => { relances.push(String(params['id'])); return HttpResponse.json(passage({ id: 8 }), { status: 201 }); }));
    await user.click(await screen.findByTestId('run-retry'));
    expect(relances).toEqual([]);
    await user.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Relancer le passage' }));
    await waitFor(() => { expect(relances).toEqual(['7']); });
  });

  it('l’export est celui du serveur, avec l’onglet affiché', async () => {
    const exporte = noter('/scraper-runs/export', {});
    await monter([passage()], '/collecte/passages?statut=partial', exporte.handler);
    await userEvent.click(await screen.findByTestId('scraper-runs-export'));
    await waitFor(() => { expect(exporte.urls).toHaveLength(1); });
    expect(derniere(exporte.urls)?.get('statut')).toBe('partial');
  });
});

describe('Médias (19, 20, 26, 27, 34, 35, 36, 39)', () => {
  it('19 : choisir « Émission de télévision » ouvre la famille ; revenir à « Médias » retire ce type', async () => {
    const lu = noter('/media', { data: [], meta: { total: 0, last_page: 1 } });
    await renderScreen(<MediaListPage />, { path: '/medias', handlers: [MOI, lu.handler] });
    await userEvent.selectOptions(await screen.findByLabelText('Type'), 'tv_emission');
    await waitFor(() => { expect(derniere(lu.urls)?.get('filter[media_type]')).toBe('tv_emission'); });
    expect(derniere(lu.urls)?.has('filter[media_family]')).toBe(false);
    expect(screen.getByLabelText('Famille')).toHaveValue('tous');
    await userEvent.selectOptions(screen.getByLabelText('Famille'), 'editorial');
    expect(screen.getByLabelText('Type')).toHaveValue('');
  });

  const MEDIA = { id: 1, name: 'Gazette ZZ', media_type: 'presse_mensuel', media_family: 'editorial', periodicity: 'mensuel', diffusion_zone: 'départemental', region_code: '84', source: 'cppap',
    website: 'https://devine.example', site_verifie: null, journalists: [{ id: 3, first_name: 'Zoé', last_name: 'ZZ', role: null, beat: null, email: null, opt_out: false }] };

  it('20, 26, 34, 39 : site non vérifié sans lien, mots français, tableau qui défile, retour vers /medias avec ses filtres', async () => {
    retenirListe('/media', { page: 3, media_type: 'radio' });
    const { router } = await renderScreen(<MediaDetailPage />, { path: '/media/$mediaId', url: '/media/1', landingRoutes: ['/medias'], handlers: [MOI, getJson('/media/1', { data: MEDIA, timeline: [] })] });
    expect(await screen.findByText(/non vérifié/)).toBeInTheDocument();
    expect(screen.queryByRole('link', { name: /devine/ })).toBeNull();
    for (const mot of ['Mensuel', 'Départementale', 'Auvergne-Rhône-Alpes', 'Registre de la presse (CPPAP)']) expect(screen.getByText(mot)).toBeInTheDocument();
    expect(screen.getByRole('group', { name: 'Tableau des journalistes' })).toHaveClass('overflow-x-auto');
    await userEvent.click(screen.getByRole('link', { name: 'Médias' }));
    await waitFor(() => { expect(router.state.location.pathname).toBe('/medias'); });
    expect(router.state.location.search).toEqual({ page: 3, media_type: 'radio' });
  });

  it('26, 35 : « Tous les journalistes » est un seul élément et ramène à l’onglet, à sa page', async () => {
    retenirListe('/journalists', { page: 2 });
    const { router } = await renderScreen(<JournalistDetailPage />, { path: '/journalists/$journalistId', url: '/journalists/3', landingRoutes: ['/medias'],
      handlers: [MOI, getJson('/journalists/3', { data: { id: 3, first_name: 'Zoé', last_name: 'ZZ', opt_out: false, media_id: null, media_raw: null, lien_linkedin: 'aucun' }, timeline: [] })] });
    const lien = await screen.findByRole('link', { name: /Tous les journalistes/ });
    expect(lien.querySelector('button')).toBeNull();
    await userEvent.click(lien);
    await waitFor(() => { expect(router.state.location.search).toEqual({ page: 2, onglet: 'journalistes' }); });
  });

  it('35 : aucun bouton « Envoyer un communiqué », même avec l’Envoi actif : une phrase dit que ce n’est pas ouvert', async () => {
    const produits = { crm: 'actif', envoi: 'actif' };
    const vue = await renderScreen(<EnvoisPressePage />, { path: '/presse/envois', landingRoutes: ['/envoi/campagnes/nouvelle'],
      handlers: [MOI, getJson('/config/features', { console_v2: true, universes: {}, produits }), getJson('/presse/envois', { data: [], meta: { total: 0 } })] });
    expect(await screen.findByText("L'envoi de communiqués par ce CRM n'est pas encore ouvert.")).toBeVisible();
    await waitFor(() => { expect(vue.queryClient.isFetching()).toBe(0); });
    expect(screen.queryByRole('link', { name: /Envoyer un communiqué/ })).toBeNull();
    expect(screen.queryByRole('button', { name: /Envoyer un communiqué/ })).toBeNull();
  });

  it.each([[0, '0 journaliste'], [1, '1 journaliste'], [2, '2 journalistes']])('36 : %i s’accorde', async (total, texte) => {
    const { container } = await renderScreen(<JournalistsListPage />, { path: '/journalists', handlers: [MOI, getJson('/journalists', { data: [], meta: { total, last_page: 1 } })] });
    await waitFor(() => { expect(container.textContent).toMatch(new RegExp(`${texte}(?!s)`)); });
  });

  it('27, 36 : un rattachement s’annule ; une base sans rien à rattacher le dit', async () => {
    const user = userEvent.setup();
    let fait = false;
    const recus: unknown[] = [];
    const groupe = { media_raw: 'Gazette (brut)', nb_contacts: 1, pile: 'b', contacts: [], candidats: [{ id: 9, name: 'Gazette ZZ', city: null, similarite: 1 }] };
    await renderScreen(<JournalistesARattacherPage />, { path: '/medias', handlers: [MOI,
      http.get(apiUrl('/journalists/rattachement'), () => HttpResponse.json(fait ? { data: [], meta: { total: 0, piles: { a: 0, b: 0, c: 0 } } } : { data: [groupe], meta: { total: 1, piles: { a: 0, b: 1, c: 0 } } })),
      http.post(apiUrl('/journalists/rattachement'), () => { fait = true; return HttpResponse.json({ fiches_rattachees: 1, annulation: 'jeton-1' }); }),
      http.post(apiUrl('/journalists/rattachement/annuler'), async ({ request }) => { recus.push(await request.json()); fait = false; return HttpResponse.json({ fiches_detachees: 1 }); })] });
    await user.click(await screen.findByRole('button', { name: 'Rattacher à ce média' }));
    expect(await screen.findByText('Aucun journaliste n’attend de rattachement.')).toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: 'Annuler ce rattachement' }));
    expect(await screen.findByRole('button', { name: 'Rattacher à ce média' })).toBeInTheDocument();
    expect(recus).toEqual([{ annulation: 'jeton-1' }]);
  });
});

describe('Sites (11, 12)', () => {
  const ID = '11111111-1111-4111-8111-111111111111';
  const site = (o = {}) => ({ id: ID, domaine: 'exemple.test', nom: 'Site exemple', reseau: null, statut: 'essai', clic_autorise: false, respect_robots: true, plafond_jour: null, plafond_passage: 2000, delai_ms: 3000, concurrence: 1, plage_horaire: '09:00-19:00', reel_ouvert: false, activation_refus: null, ...o });
  const monter = (statut: string, roles = ['owner']) => {
    const gestes: string[] = [];
    let courant = statut;
    const geste = (nom: string, apres: string) => http.post(apiUrl(`/collecte/sites/${ID}/${nom}`), () => { gestes.push(nom); courant = apres; return HttpResponse.json({ statut: 'modifie' }); });
    return renderScreen(<SiteDetailPage />, { path: '/collecte/sites/$siteId', url: `/collecte/sites/${ID}`, landingRoutes: ['/collecte/sites'], handlers: [
      getJson('/auth/me', { roles, permissions: DROITS }), http.get(apiUrl(`/collecte/sites/${ID}`), () => HttpResponse.json({ data: site({ statut: courant }) })),
      getJson(`/collecte/sites/${ID}/recette`, { data: null }), http.put(apiUrl(`/collecte/sites/${ID}/reglages`), () => { gestes.push('reglages'); return HttpResponse.json({ data: site() }); }), geste('archiver', 'archive'), geste('desarchiver', 'essai')] }).then(() => gestes);
  };

  it('archiver se confirme, puis se défait', async () => {
    const user = userEvent.setup();
    const gestes = await monter('essai');
    await user.click(await screen.findByRole('tab', { name: 'Réglages' }));
    await user.click(await screen.findByRole('button', { name: 'Archiver le site' }));
    expect(gestes).toEqual([]);
    await user.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Archiver' }));
    await user.click(await screen.findByRole('button', { name: 'Désarchiver le site' }));
    expect(await screen.findByRole('button', { name: 'Archiver le site' })).toBeInTheDocument();
    expect(gestes).toEqual(['archiver', 'desarchiver']);
  });

  it('un administrateur voit « Désarchiver » grisé, avec la raison', async () => {
    await monter('archive', ['admin']);
    await userEvent.click(await screen.findByRole('tab', { name: 'Réglages' }));
    expect(await screen.findByRole('button', { name: 'Désarchiver le site' })).toBeDisabled();
    expect(screen.getByText(/Réservé au propriétaire/)).toBeInTheDocument();
  });

  it('un site en pause que le serveur laisse reprendre redevient actif, interrupteur fermé', async () => {
    await monter('en_pause');
    expect(await screen.findByRole('button', { name: 'Rendre le site actif' })).toBeEnabled();
    expect(screen.getByText(/aucun site n’est lu, même actif/)).toBeInTheDocument();
  });
});

describe('Retour arrière et adresse (21, 22, 23)', () => {
  const cas: Array<[string, ReactElement, string, string, object, Record<string, string>]> = [
    ['sites', <SitesListePage key="s" />, '/collecte/sites', '?q=zz&archives=1&page=2', { data: [], total: 60 }, { q: 'zz', archives: '1', page: '2' }],
    ['journalistes', <JournalistsListPage key="j" />, '/journalists', '?personnes=tous&page=2', { data: [], meta: { total: 300, last_page: 3 } }, { 'filter[personne_reelle]': 'tous', page: '2' }],
    ['événements', <EvenementsPage key="e" />, '/evenements', '?region=84&q=zz&page=2', { data: [], meta: { total: 120, page: 2, per_page: 50 } }, { region: '84', q: 'zz', page: '2' }],
    ['fédérations', <FederationsPage key="f" />, '/federations', '?departement=69&q=zz&page=2', { data: [], meta: { total: 120, page: 2, per_page: 50 } }, { departement: '69', q: 'zz', page: '2' }],
  ];
  it.each(cas)('21 : %s relit filtres, recherche et page dans l’adresse', async (_nom, ecran, chemin, recherche, corps, attendu) => {
    const lu = noter(chemin, corps);
    await renderScreen(ecran, { path: chemin, url: chemin + recherche, handlers: [MOI, lu.handler] });
    await waitFor(() => { expect(Object.fromEntries(derniere(lu.urls) ?? [])).toMatchObject(attendu); });
  });

  it('21 : le nom cherché d’un journaliste ne va jamais dans l’adresse', async () => {
    const lu = noter('/journalists', { data: [], meta: { total: 0, last_page: 1 } });
    const { router } = await renderScreen(<JournalistsListPage />, { path: '/journalists', handlers: [MOI, lu.handler] });
    await userEvent.type(await screen.findByLabelText('Rechercher un journaliste par nom'), 'Zed');
    await waitFor(() => { expect(derniere(lu.urls)?.get('filter[nom]')).toBe('Zed'); });
    await waitFor(() => { expect((router.state.location.state as { liste?: { prives: object } }).liste?.prives).toEqual({ search: 'Zed' }); });
    expect(router.state.location.href).not.toContain('Zed');
  });

  it('22 : l’onglet des événements s’écrit dans l’adresse', async () => {
    const { router } = await renderScreen(<EvenementsPage />, { path: '/evenements', handlers: [MOI, getJson('/evenements', { data: [], meta: { total: 0 } })] });
    await userEvent.click(await screen.findByRole('tab', { name: 'Relances à faire' }));
    await waitFor(() => { expect(router.state.location.search).toEqual({ onglet: 'relances' }); });
    expect(screen.getByRole('tab', { name: 'Relances à faire' })).toHaveAttribute('aria-selected', 'true');
  });

  it('23 : un seul chiffre de département n’est jamais envoyé', async () => {
    const user = userEvent.setup();
    const lu = noter('/federations', { data: [], meta: { total: 0, page: 1, per_page: 50 } });
    await renderScreen(<FederationsPage />, { path: '/federations', handlers: [MOI, lu.handler] });
    await user.type(await screen.findByLabelText('Département'), '7');
    await new Promise((r) => { setTimeout(r, 450); });
    expect(lu.urls.some((u) => u.searchParams.has('departement'))).toBe(false);
    await user.type(screen.getByLabelText('Département'), '4');
    await waitFor(() => { expect(derniere(lu.urls)?.get('departement')).toBe('74'); });
  });
});

describe('Relance passée, système inconnu (29, 37, 38)', () => {
  it('29 : une date déjà passée avertit, sans bloquer', async () => {
    const fiche = { id: 1, nom: 'Salon ZZ', type: 'salon', date_debut: null, date_fin: null, appel_intervenants: 'non', verifie: true, participation: 'aucune', intervention: 'aucune', prochaine_relance_at: null, organisateurs: [], historique: [], demarche_note: null };
    await renderScreen(<EvenementDetailPage />, { path: '/evenements/$eventId', url: '/evenements/1', landingRoutes: ['/evenements'], handlers: [MOI, getJson('/evenements/1', fiche)] });
    fireEvent.change(await screen.findByLabelText('Prochaine relance'), { target: { value: '2020-01-01' } });
    expect(await screen.findByText(/déjà passée/)).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Enregistrer' })).toBeEnabled();
    fireEvent.change(screen.getByLabelText('Prochaine relance'), { target: { value: '2999-01-01' } });
    expect(screen.queryByText(/déjà passée/)).toBeNull();
  });

  const SYSTEMES = getJson('/collecte/systemes', { data: [{ cle: 'presse', libelle: 'Presse et médias', etat: 'repos', anomalie: false }] });
  it('37 : clé inconnue, un seul message', async () => {
    await renderScreen(<CollecteSystemePage />, { path: '/collecte/systemes/$cle', url: '/collecte/systemes/zz', landingRoutes: ['/collecte'], handlers: [MOI, SYSTEMES, http.get(apiUrl('/collecte/systemes/zz/passages'), () => HttpResponse.json({}, { status: 404 }))] });
    expect(await screen.findByText('Système inconnu')).toBeInTheDocument();
    expect(screen.queryByTestId('bouton-lancer')).toBeNull();
    expect(screen.queryByText('Journal des passages')).toBeNull();
    expect(screen.queryByRole('alert')).toBeNull();
  });

  it('38 : la barre du haut et l’onglet du navigateur portent le nom du système', async () => {
    await renderScreen(<p>écran</p>, { path: '/collecte/systemes/$cle', url: '/collecte/systemes/presse', withLayout: true, handlers: [MOI, SYSTEMES] });
    await waitFor(() => { expect(document.title).toBe('Presse et médias · Axion CRM Pro'); });
    expect(within(screen.getByRole('banner')).getByText('Presse et médias')).toBeInTheDocument();
  });
});

describe('Menu (24, 25 et ajout du 28/12)', () => {
  const OUVERT = { ...DRAPEAUX_FERMES, console_v2: true, vivier: true, envoi: true, linkedin: true, apporteurs_reseau: true, owner: true };
  const rubriques = construireRubriques(OUVERT, new Set(DROITS));

  it.each([
    ['/collecte', '/collecte', 'collecte'], ['/collecte/systemes/presse', '/collecte', 'collecte'], ['/collecte/passages', '/collecte/passages', 'collecte'],
    ['/federations/9', '/federations', 'presse'], ['/podcasts', '/podcasts', 'presse'], ['/medias', '/medias', 'presse'], ['/media/12', '/medias', 'presse'], ['/journalists/3', '/journalists', 'presse'],
    ['/audiences/4', '/audiences', 'ma-base'], ['/console/lettre-et-guide', '/console/lettre-et-guide', 'ma-base'], ['/console/vivier', '/console/vivier', 'ma-base'],
    ['/prospects-apporteurs/a-verifier', '/prospects-apporteurs', 'ma-base'], ['/reglages/secteurs', '/reglages/secteurs', 'reglages'], ['/rgpd/ai-act', '/rgpd/ai-act', 'reglages'],
  ])('%s surligne %s dans %s', (chemin, entree, rubrique) => {
    expect(adresseActive(rubriques, chemin)).toBe(entree);
    expect(rubriqueActive(rubriques, chemin)).toBe(rubrique);
  });

  it.each(['/llm/router', '/llm/proxy-providers', '/llm/rotations', '/console/journal', '/console/droits'])('%s, sans entrée, ouvre Réglages', (chemin) => {
    expect(rubriqueActive(rubriques, chemin)).toBe('reglages');
  });

  // Filet modifié : pourquoi — « Registre de l’IA » demande désormais au menu le droit du serveur (`companies.view`).
  it('chaque nouvelle entrée garde le droit et l’interrupteur de son écran', () => {
    const vues = (d: typeof OUVERT, droits: string[]) => construireRubriques(d, new Set(droits)).flatMap((r) => r.entrees.map((e) => e.to));
    expect(vues(OUVERT, ['companies.view'])).not.toEqual(expect.arrayContaining(['/collecte']));
    for (const to of ['/collecte', '/reglages/secteurs']) expect(vues(OUVERT, ['companies.view'])).not.toContain(to);
    expect(vues(OUVERT, ['companies.view'])).toContain('/rgpd/ai-act');
    expect(vues(OUVERT, ['contacts.view_pii'])).not.toContain('/rgpd/ai-act');
    for (const to of ['/console/lettre-et-guide', '/console/vivier']) expect(vues({ ...OUVERT, console_v2: false }, DROITS)).not.toContain(to);
    expect(vues({ ...OUVERT, vivier: false }, DROITS)).not.toContain('/console/vivier');
  });

  it('Ctrl+K : journal du CRM, droits, secteurs, rattachement ; rangés sous les rubriques du menu affiché', () => {
    const pages = pagesDeRecherche(OUVERT, new Set(DROITS));
    const adresses = pages.map((p) => p.to);
    for (const to of ['/console/journal', '/console/droits', '/reglages/secteurs', '/medias']) expect(adresses).toContain(to);
    expect(pages.find((p) => p.to === '/medias')?.motsCles.join(' ')).toContain('rattacher');
    const noms = new Set(rubriques.map((r) => r.label));
    expect(pages.filter((p) => !noms.has(p.section)).map((p) => `${p.to} : ${p.section}`)).toEqual([]);
    expect(pagesDeRecherche(OUVERT, new Set(['companies.view'])).map((p) => p.to)).not.toContain('/console/droits');
  });

  it('E-mails : un seul lien vers la santé des envois ; « Créer » se ferme au clic ailleurs', async () => {
    await renderScreen(<><MenuDeuxNiveaux rubriques={rubriques} chemin="/envoi/campagnes" pastilles={{}} /><p>ailleurs</p></>, { path: '/', landingRoutes: ['/envoi/sante'] });
    expect(document.querySelectorAll('a[href="/envoi/sante"]')).toHaveLength(1);
    expect(screen.getByText('État des envois')).toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: 'Créer' }));
    expect(screen.getByRole('menu', { name: 'Créer' })).toBeInTheDocument();
    await userEvent.click(screen.getByText('ailleurs'));
    expect(screen.queryByRole('menu', { name: 'Créer' })).toBeNull();
  });

  it('État des serveurs : trois liens vers les écrans techniques', async () => {
    await renderScreen(<ReglagesTechniques />, { path: '/admin/observability', landingRoutes: ['/llm/router', '/llm/proxy-providers', '/llm/rotations'] });
    const nav = screen.getByRole('navigation', { name: 'Écrans techniques' });
    expect(within(nav).getAllByRole('link').map((a) => a.getAttribute('href'))).toEqual(['/llm/router', '/llm/proxy-providers', '/llm/rotations']);
  });
});
