/**
 * V1-43/44 — écrans « Sites de commerciaux » : les 5 états, doublon 409, « Lancer en réel », essai, analyse et Claude inactifs avec motif,
 * recherche et pages côté serveur, issues de passage, droits (propriétaire, panne de /auth/me), archivage.
 */
import { describe, expect, it } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse } from 'msw';

import { QueryClient } from '@tanstack/react-query';
import { SitesListePage } from './SitesListePage';
import { SiteDetailPage } from './SiteDetailPage';
import { renderScreen } from '../../../../tests/helpers/renderScreen';
import { apiUrl } from '../../../../tests/msw/handlers';

const ID = '11111111-1111-4111-8111-111111111111';
const TOUT = ['companies.view', 'scraping.config', 'scraping.run', 'llm.view_usage'];
const moi = (permissions: string[], roles: string[] = ['owner']) => http.get(apiUrl('/auth/me'), () => HttpResponse.json({ permissions, roles }));
const site = (o = {}) => ({ id: ID, domaine: 'exemple.test', nom: 'Site exemple', reseau: null, statut: 'brouillon', cree_le: '2027-01-10T10:00:00Z', modifie_le: '2027-01-10T10:00:00Z', ...o });
const reglages = (o = {}) => ({ ...site(), clic_autorise: false, respect_robots: true, plafond_jour: null, plafond_passage: 2000, delai_ms: 3000, concurrence: 1, plage_horaire: '09:00-19:00', ...o });

const listeAvec = (data: unknown[]) => http.get(apiUrl('/collecte/sites'), () => HttpResponse.json({ data, page: 1, limite: 25, total: data.length }));
const monterListe = (h: Parameters<typeof renderScreen>[1] extends infer O ? NonNullable<O> extends { handlers?: infer H } ? H : never : never) =>
  renderScreen(<SitesListePage />, { path: '/collecte/sites', handlers: h });

describe('V1-43 — liste des sites', () => {
  it('chargement : un indicateur est visible avant la réponse', async () => {
    await monterListe([moi(TOUT), http.get(apiUrl('/collecte/sites'), async () => { await new Promise((r) => setTimeout(r, 200)); return HttpResponse.json({ data: [] }); })]);
    expect(await screen.findByRole('status', { name: 'Chargement des sites' })).toBeInTheDocument();
  });

  it('vide : message simple, pas d’erreur', async () => {
    await monterListe([moi(TOUT), listeAvec([])]);
    expect(await screen.findByText('Aucun site pour le moment')).toBeInTheDocument();
  });

  it('filtré vide : la recherche part au serveur (q), sans résultat se distingue du vide', async () => {
    const recus: string[] = [];
    await monterListe([moi(TOUT), http.get(apiUrl('/collecte/sites'), ({ request }) => {
      const q = new URL(request.url).searchParams.get('q');
      recus.push(q ?? '');
      return HttpResponse.json({ data: q ? [] : [site()], page: 1, limite: 25, total: q ? 0 : 1 });
    })]);
    await screen.findByText('Site exemple');
    await userEvent.setup().type(screen.getByLabelText('Chercher un site'), 'zzz');
    expect(await screen.findByText('Aucun site ne correspond')).toBeInTheDocument();
    expect(screen.queryByText('Aucun site pour le moment')).toBeNull();
    expect(recus).toContain('zzz');
  });

  it('pages côté serveur : page suivante demandée, jamais limite=100, total affiché', async () => {
    const urls: URL[] = [];
    await monterListe([moi(TOUT), http.get(apiUrl('/collecte/sites'), ({ request }) => {
      const u = new URL(request.url);
      urls.push(u);
      const page = Number(u.searchParams.get('page') ?? '1');
      return HttpResponse.json({ data: [site({ id: `id-${page}`, nom: `Site page ${page}` })], page, limite: 25, total: 60 });
    })]);
    expect(await screen.findByText('Site page 1')).toBeInTheDocument();
    expect(screen.getByText(/Page 1 sur 3 · 60 sites/)).toBeInTheDocument();
    await userEvent.setup().click(screen.getByRole('button', { name: 'Page suivante' }));
    expect(await screen.findByText('Site page 2')).toBeInTheDocument();
    expect(urls.every((u) => u.searchParams.get('limite') === '25')).toBe(true);
    expect(urls.some((u) => u.searchParams.get('page') === '2')).toBe(true);
  });

  it('erreur 500 : alerte « serveur en panne », jamais « vide »', async () => {
    await monterListe([moi(TOUT), http.get(apiUrl('/collecte/sites'), () => HttpResponse.json({ message: 'x' }, { status: 500 }))]);
    expect(await screen.findByRole('alert')).toHaveTextContent('Le serveur est en panne');
    expect(screen.queryByText('Aucun site pour le moment')).toBeNull();
  });

  it('sans droit (403) : message de droits, pas de bouton « Réessayer »', async () => {
    await monterListe([moi([]), http.get(apiUrl('/collecte/sites'), () => HttpResponse.json({ message: 'x' }, { status: 403 }))]);
    expect(await screen.findByRole('alert')).toHaveTextContent('pas les droits');
    expect(screen.queryByRole('button', { name: /réessayer/i })).toBeNull();
    expect(screen.getByRole('button', { name: 'Ajouter un site' })).toBeDisabled();
  });
});

describe('V1-43 — ajouter un site', () => {
  async function ouvrir(extra: Parameters<typeof monterListe>[0] = []) {
    await monterListe([moi(TOUT), listeAvec([]), ...extra]);
    const u = userEvent.setup();
    await waitFor(() => expect(screen.getByRole('button', { name: 'Ajouter un site' })).toBeEnabled());
    await u.click(screen.getByRole('button', { name: 'Ajouter un site' }));
    const d = await screen.findByRole('dialog');
    await u.type(within(d).getByLabelText('Nom de domaine'), 'exemple.test');
    return { u, d };
  }

  it('doublon : le 409 est affiché en français', async () => {
    const { u, d } = await ouvrir([http.post(apiUrl('/collecte/sites'), () => HttpResponse.json({ message: 'Ce site existe déjà dans cet espace.' }, { status: 409 }))]);
    await u.click(within(d).getByRole('button', { name: 'Ajouter le site' }));
    expect(await within(d).findByRole('alert')).toHaveTextContent('existe déjà');
  });

  it('après l’ajout : analyse, essai et « Créer avec Claude » grisés avec leur motif, aucun appel', async () => {
    const appels: string[] = [];
    const { u, d } = await ouvrir([
      http.post(apiUrl('/collecte/sites'), () => HttpResponse.json({ data: reglages() }, { status: 201 })),
      http.get(apiUrl('/collecte/depense-claude'), () => HttpResponse.json({ data: { mois: '2027-01', unite: 'micro', total_micro: 1250000 } })),
      http.post(apiUrl(`/collecte/sites/${ID}/passages`), () => { appels.push('passages'); return HttpResponse.json({ data: { id: 'p' } }, { status: 202 }); }),
      http.post(apiUrl(`/collecte/sites/${ID}/analyse`), () => { appels.push('analyse'); return HttpResponse.json({ data: {} }); }),
      http.post(apiUrl(`/collecte/sites/${ID}/recette-assistee`), () => { appels.push('claude'); return HttpResponse.json({ data: { version: 1 } }, { status: 201 }); }),
    ]);
    expect(within(d).queryByRole('button', { name: 'Analyser' })).toBeNull();
    await u.click(within(d).getByRole('button', { name: 'Ajouter le site' }));
    expect(await within(d).findByText(/Dépense Claude ce mois-ci : 1\s250\s000 micro-unités/)).toBeInTheDocument();
    for (const nom of ['Analyser le site', 'Essayer sur 5 fiches', 'Créer avec Claude']) {
      const b = within(d).getByRole('button', { name: nom });
      expect(b).toBeDisabled();
      await u.click(b);
    }
    expect(within(d).getByText(/PR #872 \(moteur de recettes\)/)).toBeInTheDocument();
    expect(within(d).getByText(/moteur d’essai/)).toBeInTheDocument();
    expect(appels).toEqual([]);
  });
});

describe('V1-44 — fiche d’un site', () => {
  const monterDetail = (h: Parameters<typeof monterListe>[0]) =>
    renderScreen(<SiteDetailPage />, { path: '/collecte/sites/$siteId', url: `/collecte/sites/${ID}`, handlers: h });
  const base = [http.get(apiUrl(`/collecte/sites/${ID}`), () => HttpResponse.json({ data: reglages() }))];

  it('« Lancer en réel » est inactif et dit pourquoi', async () => {
    await monterDetail([moi(TOUT), ...base]);
    const b = await screen.findByRole('button', { name: 'Lancer en réel' });
    expect(b).toBeDisabled();
    expect(screen.getByText(/collecte réelle est éteinte/)).toBeInTheDocument();
  });

  it('site introuvable : état d’erreur', async () => {
    await monterDetail([moi(TOUT), http.get(apiUrl(`/collecte/sites/${ID}`), () => HttpResponse.json({ message: 'x' }, { status: 404 }))]);
    expect(await screen.findByRole('alert')).toHaveTextContent('introuvable');
  });

  it('recette : vide → message ; avec recette → contenu lisible ; import JSON invalide refusé sans appel', async () => {
    let appels = 0;
    await monterDetail([moi(TOUT), ...base,
      http.get(apiUrl(`/collecte/sites/${ID}/recette`), () => HttpResponse.json({ data: null })),
      http.post(apiUrl(`/collecte/sites/${ID}/recettes`), () => { appels++; return HttpResponse.json({}, { status: 201 }); })]);
    expect(await screen.findByText('Pas encore de recette')).toBeInTheDocument();
    const u = userEvent.setup();
    await u.type(screen.getByLabelText('Importer une recette (texte collé)'), 'pas du json');
    await u.click(screen.getByRole('button', { name: 'Importer' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('pas une recette valide');
    expect(appels).toBe(0);
  });

  it('onglet Passages : 403 → droits ; liste vide → message', async () => {
    await monterDetail([moi(TOUT), ...base, http.get(apiUrl(`/collecte/sites/${ID}/passages`), () => HttpResponse.json({ message: 'x' }, { status: 403 }))]);
    await userEvent.setup().click(await screen.findByRole('tab', { name: 'Passages' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('pas les droits');
  });

  it('onglet Passages vide', async () => {
    await monterDetail([moi(TOUT), ...base, http.get(apiUrl(`/collecte/sites/${ID}/passages`), () => HttpResponse.json({ data: [] }))]);
    await userEvent.setup().click(await screen.findByRole('tab', { name: 'Passages' }));
    expect(await screen.findByText('Aucun passage')).toBeInTheDocument();
  });

  it('réglages : lecture seule sans scraping.config, avec la raison', async () => {
    await monterDetail([moi(['companies.view']), ...base]);
    await userEvent.setup().click(await screen.findByRole('tab', { name: 'Réglages' }));
    expect(await screen.findByText(/Lecture seule/)).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Enregistrer' })).toBeDisabled();
  });

  it('essai : bouton grisé avec motif tant que le moteur n’est pas branché, aucun passage créé', async () => {
    let appels = 0;
    await monterDetail([moi(TOUT), ...base, http.post(apiUrl(`/collecte/sites/${ID}/passages`), () => { appels++; return HttpResponse.json({ data: { id: 'p' } }, { status: 202 }); })]);
    const u = userEvent.setup();
    await u.click(await screen.findByRole('tab', { name: 'Essai' }));
    const b = screen.getByRole('button', { name: 'Lancer un essai' });
    expect(b).toBeDisabled();
    expect(screen.getByText(/moteur d’essai \(PR #872\)/)).toBeInTheDocument();
    await u.click(b);
    expect(appels).toBe(0);
  });

  it('passages : toutes les issues réelles ont un libellé français, une issue inconnue est dite', async () => {
    const issues = ['en_cours', 'reussi', 'echec', 'arrete_plafond_jour', 'arrete_plafond_passage', 'arrete_refus_site', 'arrete_recette_cassee', 'arrete_manuel', 'pause', 'nouvelle_issue'];
    const lignes = issues.map((issue, i) => ({ id: `p${i}`, systeme: 'sites', recette_version: 1, mode: 'essai', moteur: 'http', declencheur: 'ecran', debut_le: '2027-01-10T10:00:00Z', fin_le: null, issue, compteurs: null, motif_arret: null }));
    await monterDetail([moi(TOUT), ...base, http.get(apiUrl(`/collecte/sites/${ID}/passages`), () => HttpResponse.json({ data: lignes }))]);
    await userEvent.setup().click(await screen.findByRole('tab', { name: 'Passages' }));
    const liste = await screen.findByRole('table');
    for (const attendu of ['En cours', 'Réussi', 'Échec', 'plafond du jour atteint', 'plafond du passage atteint', 'le site refuse la lecture', 'la recette ne fonctionne plus', 'Arrêté à la main', 'En pause', 'Issue inconnue (nouvelle_issue)']) {
      expect(within(liste).getByText(new RegExp(attendu.replace(/[()]/g, '\\$&')))).toBeInTheDocument();
    }
    expect(liste.textContent).not.toMatch(/\b(arrete_|reussi|echec)\b/);
  });

  it('archivage : l’erreur du serveur est affichée (role=alert) et la liste est invalidée au succès', async () => {
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    let echec = true;
    await renderScreen(<SiteDetailPage />, {
      path: '/collecte/sites/$siteId', url: `/collecte/sites/${ID}`, queryClient,
      handlers: [moi(TOUT), ...base, http.post(apiUrl(`/collecte/sites/${ID}/archiver`), () => (echec ? HttpResponse.json({ message: 'Archivage refusé par le serveur.' }, { status: 403 }) : HttpResponse.json({ statut: 'modifie' })))],
    });
    const u = userEvent.setup();
    await u.click(await screen.findByRole('tab', { name: 'Réglages' }));
    await u.click(screen.getByRole('button', { name: 'Archiver le site' }));
    expect(await screen.findByRole('alert')).toHaveTextContent(/archiv/i);
    echec = false;
    queryClient.setQueryData(['collecte-sites', { archives: false, terme: '', page: 1 }], { data: [], page: 1, limite: 25, total: 0 });
    await u.click(screen.getByRole('button', { name: 'Archiver le site' }));
    await waitFor(() => expect(queryClient.getQueryState(['collecte-sites', { archives: false, terme: '', page: 1 }])?.isInvalidated).toBe(true));
  });

  it('réglages : champs réservés au propriétaire grisés pour un admin, ouverts pour le propriétaire', async () => {
    await monterDetail([moi(TOUT, ['admin']), ...base]);
    const u = userEvent.setup();
    await u.click(await screen.findByRole('tab', { name: 'Réglages' }));
    expect(screen.getByLabelText(/Fiches au plus par passage/)).toBeDisabled();
    expect(screen.getByLabelText(/Respecter le fichier robots.txt/)).toBeDisabled();
    expect(screen.getByLabelText(/Pause entre deux pages/)).toBeEnabled();
    expect(screen.getByText(/réservés au propriétaire/)).toBeInTheDocument();
  });

  it('réglages : le propriétaire peut tout régler', async () => {
    await monterDetail([moi(TOUT, ['owner']), ...base]);
    await userEvent.setup().click(await screen.findByRole('tab', { name: 'Réglages' }));
    await waitFor(() => expect(screen.getByLabelText(/Fiches au plus par passage/)).toBeEnabled());
    expect(screen.getByLabelText(/Respecter le fichier robots.txt/)).toBeEnabled();
  });

  it('réglages : une plage sans heure pile est refusée à l’écran, sans appel ; une plage correcte part au serveur', async () => {
    const recus: Array<Record<string, unknown>> = [];
    await monterDetail([moi(TOUT), ...base, http.put(apiUrl(`/collecte/sites/${ID}/reglages`), async ({ request }) => {
      recus.push((await request.json()) as Record<string, unknown>);
      return HttpResponse.json({ data: reglages() });
    })]);
    const u = userEvent.setup();
    await u.click(await screen.findByRole('tab', { name: 'Réglages' }));
    const champ = screen.getByLabelText(/Plage horaire/);
    await waitFor(() => expect(champ).toBeEnabled());
    const saisir = async (v: string) => { await u.clear(champ); await u.type(champ, v); };
    for (const refusee of ['09:15-09:45', '09:15-10:00']) {
      await saisir(refusee);
      expect(screen.getByRole('alert')).toHaveTextContent('aucune heure pile');
      expect(screen.getByRole('button', { name: 'Enregistrer' })).toBeDisabled();
    }
    await saisir('19:00-09:00');
    expect(screen.getByRole('alert')).toHaveTextContent('début avant la fin');
    await u.type(champ, '{Enter}');
    expect(recus).toEqual([]);

    await saisir('09:15-10:01');
    expect(screen.queryByRole('alert')).toBeNull();
    await u.click(screen.getByRole('button', { name: 'Enregistrer' }));
    await waitFor(() => expect(recus).toHaveLength(1));
    expect(recus[0]).toMatchObject({ plage_horaire: '09:15-10:01' });
  });

  it('réglages : une plage déjà enregistrée sans heure pile est signalée, sans bloquer les autres réglages', async () => {
    const recus: Array<Record<string, unknown>> = [];
    await monterDetail([moi(TOUT), http.get(apiUrl(`/collecte/sites/${ID}`), () => HttpResponse.json({ data: reglages({ plage_horaire: '09:15-09:45' }) })),
      http.put(apiUrl(`/collecte/sites/${ID}/reglages`), async ({ request }) => { recus.push((await request.json()) as Record<string, unknown>); return HttpResponse.json({ data: reglages() }); })]);
    const u = userEvent.setup();
    await u.click(await screen.findByRole('tab', { name: 'Réglages' }));
    expect(screen.getByRole('alert')).toHaveTextContent('aucune heure pile');
    await waitFor(() => expect(screen.getByRole('button', { name: 'Enregistrer' })).toBeEnabled());
    await u.click(screen.getByRole('button', { name: 'Enregistrer' }));
    await waitFor(() => expect(recus).toHaveLength(1));
    expect(recus[0]).not.toHaveProperty('plage_horaire');
  });

  it('panne de /auth/me : dite comme une panne, pas comme une permission manquante', async () => {
    await monterDetail([http.get(apiUrl('/auth/me'), () => HttpResponse.json({ message: 'x' }, { status: 500 })), ...base]);
    await userEvent.setup().click(await screen.findByRole('tab', { name: 'Réglages' }));
    expect(await screen.findByText(/droits n’ont pas pu être vérifiés/)).toBeInTheDocument();
    expect(screen.queryByText(/Il vous manque la permission/)).toBeNull();
    expect(screen.getByRole('button', { name: 'Enregistrer' })).toBeDisabled();
  });
});
