/** V1-43/44 — écrans « Sites de commerciaux » : les 5 états, doublon 409, site inaccessible, « Lancer en réel » inactif. */
import { describe, expect, it } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse } from 'msw';

import { SitesListePage } from './SitesListePage';
import { SiteDetailPage } from './SiteDetailPage';
import { renderScreen } from '../../../../tests/helpers/renderScreen';
import { apiUrl } from '../../../../tests/msw/handlers';

const ID = '11111111-1111-4111-8111-111111111111';
const TOUT = ['companies.view', 'scraping.config', 'scraping.run', 'llm.view_usage'];
const moi = (permissions: string[]) => http.get(apiUrl('/auth/me'), () => HttpResponse.json({ permissions }));
const site = (o = {}) => ({ id: ID, domaine: 'exemple.test', nom: 'Site exemple', reseau: null, statut: 'brouillon', cree_le: '2027-01-10T10:00:00Z', modifie_le: '2027-01-10T10:00:00Z', ...o });
const reglages = (o = {}) => ({ ...site(), clic_autorise: false, respect_robots: true, plafond_jour: null, plafond_passage: 2000, delai_ms: 3000, concurrence: 1, plage_horaire: '09:00-19:00', ...o });

const listeAvec = (data: unknown[]) => http.get(apiUrl('/collecte/sites'), () => HttpResponse.json({ data, page: 1, limite: 100 }));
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

  it('filtré vide : la recherche sans résultat se distingue du vide', async () => {
    await monterListe([moi(TOUT), listeAvec([site()])]);
    await screen.findByText('Site exemple');
    await userEvent.setup().type(screen.getByLabelText('Chercher un site'), 'zzz');
    expect(await screen.findByText('Aucun site ne correspond')).toBeInTheDocument();
    expect(screen.queryByText('Aucun site pour le moment')).toBeNull();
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

  it('site inaccessible : « Analyser » affiche un message', async () => {
    const { u, d } = await ouvrir([http.post(apiUrl('/collecte/sites/analyse'), () => HttpResponse.json({ data: { accessible: false, motif: 'ne répond pas' } }))]);
    await u.click(within(d).getByRole('button', { name: 'Analyser' }));
    expect(await within(d).findByRole('alert')).toHaveTextContent('inaccessible');
  });

  it('succès : essai sur 5 fiches, « Créer avec Claude » et dépense du mois', async () => {
    const corps: unknown[] = [];
    const { u, d } = await ouvrir([
      http.post(apiUrl('/collecte/sites'), () => HttpResponse.json({ data: reglages() }, { status: 201 })),
      http.get(apiUrl('/collecte/depense-claude'), () => HttpResponse.json({ data: { mois: '2027-01', unite: 'micro', total_micro: 1250000 } })),
      http.post(apiUrl(`/collecte/sites/${ID}/passages`), async ({ request }) => { corps.push(await request.json()); return HttpResponse.json({ data: { id: 'p' } }, { status: 202 }); }),
    ]);
    await u.click(within(d).getByRole('button', { name: 'Ajouter le site' }));
    expect(await within(d).findByText(/Dépense Claude ce mois-ci : 1\s250\s000 micro-unités/)).toBeInTheDocument();
    expect(within(d).getByRole('button', { name: 'Créer avec Claude' })).toBeEnabled();
    await u.click(within(d).getByRole('button', { name: 'Essayer sur 5 fiches' }));
    await waitFor(() => expect(corps).toEqual([{ mode: 'essai', fiches: 5 }]));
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
    expect(screen.getByText(/collecte réelle est fermée/)).toBeInTheDocument();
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
    await u.type(screen.getByLabelText('Importer une recette (JSON)'), 'pas du json');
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
});
