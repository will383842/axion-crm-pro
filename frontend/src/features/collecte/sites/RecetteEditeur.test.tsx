/** V4-14 — éditeur de recette : le formulaire produit une « recette.v2 » et l'envoie par l'import existant. */
import { describe, expect, it } from 'vitest';
import { act, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse } from 'msw';
import { SiteDetailPage } from './SiteDetailPage';
import { construireRecette, formDepuis, formVide } from './recetteForm';
import { renderScreen } from '../../../../tests/helpers/renderScreen';
import { apiUrl } from '../../../../tests/msw/handlers';
import { server } from '../../../../tests/msw/server';

const ID = '11111111-1111-4111-8111-111111111111';
const site = { id: ID, domaine: 'exemple.test', nom: 'Site exemple', reseau: null, statut: 'brouillon', cree_le: '2027-01-10T10:00:00Z', modifie_le: '2027-01-10T10:00:00Z', clic_autorise: false, respect_robots: true, plafond_jour: null, plafond_passage: 2000, delai_ms: 3000, concurrence: 1, plage_horaire: '09:00-19:00' };
const RECETTE = {
  format: 'recette.v2', site: 'exemple.test', moteur: 'http',
  decouverte: { mode: 'sitemap', depart: 'https://exemple.test/sitemap.xml' },
  fiche: { champs: { nom: [{ css: 'h1' }, { jsonld: 'name' }], email: [{ css: 'a.mail', decodeur: 'at_texte' }] } },
  classement: { cible: 'b2b' }, controle: { champs_attendus: ['nom'], seuil_casse_pct: 50 },
};

describe('V4-14 — construction de la recette', () => {
  it('relit puis reconstruit sans perdre le classement ni les extracteurs suivants', () => {
    const r = construireRecette(formDepuis(RECETTE), 'exemple.test', RECETTE);
    expect(r).toEqual(RECETTE);
  });
  it('un formulaire vide donne un format recette.v2 avec le site enregistré', () => {
    const f = formVide();
    f.depart = 'https://exemple.test/a'; f.champs.nom = { extracteur: 'css', valeur: 'h1', decodeur: '' };
    const r = construireRecette(f, 'exemple.test');
    expect(r).toMatchObject({ format: 'recette.v2', site: 'exemple.test', fiche: { champs: { nom: [{ css: 'h1' }] } } });
  });
  it('pagination : le modèle et le plafond partent dans pagination', () => {
    const f = formVide(); f.mode = 'pagination'; f.modele = 'https://exemple.test/p/{n}'; f.maxPages = '20';
    expect(construireRecette(f, 'exemple.test').decouverte).toMatchObject({ mode: 'pagination', pagination: { modele: 'https://exemple.test/p/{n}', max_pages: 20, arret_si_vide: true } });
  });
});

describe('V4-14 — écran', () => {
  const monter = (corps: unknown[], recette: unknown = RECETTE, reponse = () => HttpResponse.json({ data: { version: 2 } }, { status: 201 })) =>
    renderScreen(<SiteDetailPage />, { path: "/collecte/sites/$siteId", url: `/collecte/sites/${ID}`, handlers: [
      http.get(apiUrl('/auth/me'), () => HttpResponse.json({ permissions: ['companies.view', 'scraping.config'], roles: ['owner'] })),
      http.get(apiUrl(`/collecte/sites/${ID}`), () => HttpResponse.json({ data: site })),
      http.get(apiUrl(`/collecte/sites/${ID}/recette`), () => HttpResponse.json({ data: recette === null ? null : { version: 1, etat: 'active', moteur: 'http', origine: 'ecran', definition: recette, cree_le: '2027-01-10T10:00:00Z' } })),
      http.post(apiUrl(`/collecte/sites/${ID}/recettes`), async ({ request }) => { corps.push(await request.json()); return reponse(); }),
    ] });

  it('enregistre la recette modifiée par l’import existant', async () => {
    const corps: unknown[] = [];
    await monter(corps);
    await userEvent.click(await screen.findByRole('button', { name: 'Modifier la recette à l’écran' }));
    const css = await screen.findByLabelText('Valeur nom');
    await userEvent.clear(css); await userEvent.type(css, 'h2');
    await userEvent.click(screen.getByRole('button', { name: 'Enregistrer une nouvelle version' }));
    await waitFor(() => expect(corps).toHaveLength(1));
    expect(corps[0]).toMatchObject({ definition: { format: 'recette.v2', site: 'exemple.test', fiche: { champs: { nom: [{ css: 'h2' }, { jsonld: 'name' }] } } } });
  });

  it.each([['éditeur', 'Enregistrer une nouvelle version'], ['texte collé', 'Importer']])('double clic, %s : une seule version demandée ; une reprise après échec garde la même clé', async (ou, bouton) => {
    const cles: Array<string | null> = [];
    let echec = true;
    await monter([], RECETTE);
    server.use(http.post(apiUrl(`/collecte/sites/${ID}/recettes`), ({ request }) => { cles.push(request.headers.get('Idempotency-Key')); return echec ? HttpResponse.json({ message: 'x' }, { status: 500 }) : HttpResponse.json({ data: { version: 2 } }, { status: 201 }); }));
    if (ou === 'éditeur') await userEvent.click(await screen.findByRole('button', { name: 'Modifier la recette à l’écran' }));
    else { await userEvent.click(await screen.findByLabelText('Importer une recette (texte collé)')); await userEvent.paste(JSON.stringify(RECETTE)); }
    const b = await screen.findByRole('button', { name: bouton });
    await waitFor(() => expect(b).toBeEnabled());
    act(() => { b.click(); b.click(); });
    expect(await screen.findByRole('alert')).toBeInTheDocument();
    expect(cles).toHaveLength(1);
    echec = false;
    await waitFor(() => expect(screen.getByRole('button', { name: bouton })).toBeEnabled());
    await userEvent.click(screen.getByRole('button', { name: bouton }));
    await waitFor(() => expect(cles).toHaveLength(2));
    expect(cles[1]).toBe(cles[0]);
    expect(cles[0]).toMatch(/^[A-Za-z0-9._-]{8,64}$/);
  });

  it('une erreur 422 du serveur affiche le champ fautif, avec le nom de l’écran', async () => {
    await monter([], RECETTE, () => HttpResponse.json({ message: 'x', erreurs: { 'decouverte.depart': 'L’URL doit rester dans le domaine du site.' } }, { status: 422 }));
    await userEvent.click(await screen.findByRole('button', { name: 'Modifier la recette à l’écran' }));
    await userEvent.click(await screen.findByRole('button', { name: 'Enregistrer une nouvelle version' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('Adresse de départ : L’URL doit rester');
    expect(screen.queryByText(/decouverte\.depart/)).toBeNull();
    expect(screen.getByText(/L’URL doit rester dans le domaine du site\./)).toBeInTheDocument();
  });

  it('lecture de la recette en échec : le bouton d’édition reste désactivé', async () => {
    await renderScreen(<SiteDetailPage />, { path: '/collecte/sites/$siteId', url: `/collecte/sites/${ID}`, handlers: [
      http.get(apiUrl('/auth/me'), () => HttpResponse.json({ permissions: ['companies.view', 'scraping.config'], roles: ['owner'] })),
      http.get(apiUrl(`/collecte/sites/${ID}`), () => HttpResponse.json({ data: site })),
      http.get(apiUrl(`/collecte/sites/${ID}/recette`), () => HttpResponse.json({ message: 'panne' }, { status: 500 })),
    ] });
    const b = await screen.findByRole('button', { name: /la recette à l’écran/ });
    await waitFor(() => expect(screen.queryByText(/Chargement/)).not.toBeInTheDocument());
    expect(b).toBeDisabled();
  });

  it('sans recette : « Écrire la recette à l’écran »', async () => {
    await monter([], null);
    const b = await screen.findByRole('button', { name: 'Écrire la recette à l’écran' });
    await waitFor(() => expect(b).toBeEnabled());
  });
});
