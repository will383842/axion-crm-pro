/** Filtres « déjà contactée » : ce que l'écran demande au serveur, l'adresse, la liste vide. Données FICTIVES. */
import { describe, expect, it } from 'vitest';
import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { CompaniesListPage } from '@/features/companies/CompaniesListPage';
import { ContactsListPage } from '@/features/contacts/ContactsListPage';
import { ContactsHubPage } from '@/features/crm-console/ContactsHubPage';
import { filtreDepuisRecherche, rechercheDepuisFiltre } from '@/features/companies/filtresUrl';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, dynamicGet, FEATURES_LES_DEUX_PRODUITS, getJson, http, HttpResponse } from '../msw/handlers';

const CAMPAGNE = '11111111-2222-3333-4444-555555555555';
const PRODUITS = getJson('/config/features', FEATURES_LES_DEUX_PRODUITS);
const CAMPAGNES = getJson('/envoi/campagnes', { data: [{ id: CAMPAGNE, nom: 'Campagne ZZ' }], meta: { page: 1, par_page: 200, total: 1, pages: 1 } });

async function monter(url = '/contacts', campagnes = CAMPAGNES) {
  const serveur = dynamicGet('/contacts', () => ({ data: [], meta: { total: 0, per_page: 50, current_page: 1, last_page: 1 } }));
  const vue = await renderScreen(<ContactsListPage />, { path: '/contacts', url, handlers: [PRODUITS, campagnes, serveur.handler] });
  return { ...vue, demande: (nom: string) => new URL(serveur.urls.at(-1) ?? 'http://vide.test').searchParams.get(`filter[${nom}]`) };
}

describe('filtres « déjà contactée »', () => {
  it('jamais contactée, puis depuis moins de 90 jours : un seul des deux part au serveur', async () => {
    const { demande } = await monter();
    await userEvent.selectOptions(await screen.findByLabelText('Dernier message'), 'jamais');
    await waitFor(() => expect(demande('jamais_contactee')).toBe('1'));

    await userEvent.selectOptions(screen.getByLabelText('Dernier message'), '90');
    await waitFor(() => expect(demande('contactee_depuis')).toBe('90'));
    expect(demande('jamais_contactee')).toBeNull();
  });

  it('a reçu la campagne : choix par son nom ; liste vide dite « avec ces filtres »', async () => {
    const { demande } = await monter();
    await screen.findByRole('option', { name: 'Campagne ZZ' });
    await userEvent.selectOptions(screen.getByLabelText('A reçu la campagne'), CAMPAGNE);
    await waitFor(() => expect(demande('campagne')).toBe(CAMPAGNE));
    expect(await screen.findByText('Aucun résultat avec ces filtres.')).toBeInTheDocument();
  });

  it('un brouillon jamais lancé n’est pas proposé : personne n’a pu le recevoir', async () => {
    await monter('/contacts', getJson('/envoi/campagnes', {
      data: [{ id: CAMPAGNE, nom: 'Campagne ZZ', statut: 'terminee' }, { id: '99999999-2222-3333-4444-555555555555', nom: 'Brouillon ZZ', statut: 'brouillon' }],
      meta: { page: 1, par_page: 200, total: 2, pages: 1 },
    }));
    await screen.findByRole('option', { name: 'Campagne ZZ' });
    expect(screen.queryByRole('option', { name: 'Brouillon ZZ' })).toBeNull();
  });

  it('adresse reçue toute prête : le filtre est appliqué et affiché', async () => {
    const { demande } = await monter('/contacts?contactee_depuis=45');
    await waitFor(() => expect(demande('contactee_depuis')).toBe('45'));
    expect(screen.getByLabelText('Dernier message')).toHaveDisplayValue('Il y a moins de 45 jours');
  });

  it('un seul jour : au singulier', async () => {
    await monter('/contacts?contactee_depuis=1');
    expect(screen.getByLabelText('Dernier message')).toHaveDisplayValue('Il y a moins de 1 jour');
  });

  it('liste des campagnes en panne : c’est dit', async () => {
    await monter('/contacts', http.get(apiUrl('/envoi/campagnes'), () => HttpResponse.json({ message: 'non' }, { status: 403 })));
    expect(await screen.findByText('Liste des campagnes non lue.')).toBeInTheDocument();
  });

  it('adresse des Entreprises : les valeurs fausses sont ignorées, les bonnes gardées', () => {
    expect(rechercheDepuisFiltre(filtreDepuisRecherche({ jamais_contactee: 1, contactee_depuis: 999, campagne: 'abc' }))).toEqual({ jamais_contactee: '1' });
    expect(rechercheDepuisFiltre(filtreDepuisRecherche({ contactee_depuis: 30, campagne: CAMPAGNE }))).toEqual({ contactee_depuis: '30', campagne: CAMPAGNE });
  });

  it('sans le droit de lire les campagnes : ce choix n’est pas proposé, et rien n’est demandé', async () => {
    const lecture = getJson('/auth/me', { roles: ['viewer'], permissions: ['companies.view'] });
    const campagnes = dynamicGet('/envoi/campagnes', () => ({ data: [] }));
    await renderScreen(<ContactsListPage />, { path: '/contacts', url: '/contacts', handlers: [lecture, PRODUITS, campagnes.handler, getJson('/contacts', { data: [], meta: { total: 0, last_page: 1 } })] });
    await screen.findByLabelText('Dernier message');
    await waitFor(() => expect(screen.queryByLabelText('A reçu la campagne')).toBeNull());
    expect(screen.queryByText('Liste des campagnes non lue.')).toBeNull();
  });

  const REFUS = { data: [], meta: { total: null, last_page: 1, current_page: 1, per_page: 50, next_cursor: null, prev_cursor: null, has_more: false }, indice: 'filtre_refuse', message: 'Raison dite par le serveur.' };
  it.each([
    ['/contacts', '/contacts', <ContactsListPage key="c" />],
    ['/companies', '/companies', <CompaniesListPage key="e" />],
    ['/contacts', '/crm/contacts-hub', <ContactsHubPage key="h" />],
  ])('filtre refusé (%s, %s) : la raison du serveur est affichée, jamais une liste vide muette', async (chemin, route, ecran) => {
    const console = getJson('/config/features', { ...FEATURES_LES_DEUX_PRODUITS, console_v2: true, universes: { business: true, vivier: false } });
    await renderScreen(ecran, { path: chemin, url: `${chemin}?contactee_depuis=30`, handlers: [route === '/crm/contacts-hub' ? console : PRODUITS, CAMPAGNES, getJson(route, REFUS)] });
    expect(await screen.findByText('Raison dite par le serveur.')).toBeInTheDocument();
    expect(screen.getByText('Filtre à revoir')).toBeInTheDocument();
    expect(screen.queryByText(/Aucun résultat|Aucune fiche/)).toBeNull();
  });
});
