/** Suites de la recette du 28/12/2026 : ce que le serveur sait faire et que ces écrans ne montraient pas, ou disaient mal. Données FICTIVES (dépôt public). */
import { afterEach, describe, expect, it, vi } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

import { AutoBreadcrumbs } from '@/components/layout/AutoBreadcrumbs';
import { CompanyDetailPage } from '@/features/companies/CompanyDetailPage';
import { AjoutRapideContact } from '@/features/contacts/ajout-rapide/AjoutRapideContact';
import { ImportContacts } from '@/features/contacts/import/ImportContacts';
import { ChoixEntreprise } from '@/features/crm-console/ChoixEntreprise';
import { PersonneDetailPage } from '@/features/crm-console/PersonneDetailPage';
import { PersonTimelinePage } from '@/features/crm-console/PersonTimelinePage';
import { retenirListe } from '@/hooks/useEtatListe';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, getJson, http, HttpResponse, recordGet, recordPost, type HttpHandler } from '../msw/handlers';

const notes = vi.hoisted(() => ({ succes: vi.fn(), erreur: vi.fn(), prudence: vi.fn() }));
vi.mock('sonner', () => ({ toast: { success: notes.succes, error: notes.erreur, warning: notes.prudence } }));
afterEach(() => { Object.values(notes).forEach((n) => n.mockReset()); window.sessionStorage.clear(); });

const DROITS = ['companies.view', 'companies.update', 'companies.create', 'companies.delete', 'data.export'];
const moi = (role = 'owner') => getJson('/auth/me', { id: 'u1', roles: [role], permissions: DROITS });
const LIGNE = { id: 5, siren: '900000005', denomination: 'ZZ GARAGE' };

/** Un PATCH ou un POST dont on garde les corps. */
function garder(methode: 'patch' | 'post', route: string, reponse: object = {}, status = 200) {
  const corps: unknown[] = [];
  return { corps, handler: http[methode](apiUrl(route), async ({ request }) => { corps.push(await request.json().catch(() => null)); return HttpResponse.json(reponse, { status }); }) };
}

describe('fiche entreprise', () => {
  const ouvrir = (plus: object, handlers: HttpHandler[] = []) => renderScreen(<CompanyDetailPage />, { path: '/companies/$companyId', url: '/companies/5', landingRoutes: ['/companies', '/console/personnes/$personKey'],
    handlers: [...handlers, moi(), getJson('/companies/5', { ...LIGNE, contacts: [], ...plus })] });
  const SANS_MAIL = { id: 71, first_name: 'Zoé', last_name: 'ZZSANS', role: 'influencer', email: null, phone: '01 99 00 08 01', person_key: null };

  it('CA11 — une personne sans e-mail se corrige : seul ce qui change part, un numéro opposé est dit', async () => {
    const patch = garder('patch', '/crm/contacts/71', { etat_telephone: 'oppose' });
    await ouvrir({ contacts: [SANS_MAIL, { id: 72, last_name: 'ZZAVEC', person_key: 'k2' }] }, [patch.handler]);
    expect(await screen.findAllByRole('button', { name: /^Modifier / })).toHaveLength(1); // l'autre a sa fiche
    await userEvent.click(screen.getByRole('button', { name: 'Modifier Zoé ZZSANS' }));
    const fenetre = within(await screen.findByRole('dialog'));
    expect(fenetre.getByLabelText('Fonction')).toHaveValue('Prescripteur');
    expect(fenetre.getByRole('button', { name: 'Enregistrer' })).toBeDisabled();
    await userEvent.clear(fenetre.getByLabelText('Téléphone'));
    await userEvent.type(fenetre.getByLabelText('Téléphone'), '01 99 00 08 02');
    await userEvent.click(fenetre.getByRole('button', { name: 'Enregistrer' }));
    await waitFor(() => expect(patch.corps).toEqual([{ phone: '01 99 00 08 02' }]));
    await waitFor(() => expect(notes.prudence).toHaveBeenCalledWith(expect.stringMatching(/ne doit pas être appelé/)));
  });

  it('CA11 — et se retire, après confirmation', async () => {
    const retrait = garder('post', '/crm/contacts/71/retirer', { retire: true });
    await ouvrir({ contacts: [SANS_MAIL] }, [retrait.handler]);
    await userEvent.click(await screen.findByRole('button', { name: 'Retirer Zoé ZZSANS' }));
    expect(retrait.corps).toHaveLength(0);
    await userEvent.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Retirer' }));
    await waitFor(() => expect(retrait.corps).toHaveLength(1));
  });

});

describe('contacts', () => {
  it('CA8, CA10 — sans e-mail, avec un téléphone : le contact part', async () => {
    const post = recordPost<Record<string, unknown>>('/crm/contacts', { resultat: 'cree', fiche: {} }, 201);
    await renderScreen(<AjoutRapideContact open onClose={() => undefined} />, { path: '/x', handlers: [post.handler, getJson('/crm/entreprises/choix', { data: [{ id: 49, denomination: 'HP', siren: null, siret: null, code_postal: null, ville: null }], indice: null })] });
    const fenetre = within(await screen.findByRole('dialog'));
    await userEvent.type(fenetre.getByLabelText(/^Nom/), 'ZZ');
    await userEvent.type(fenetre.getByLabelText('Téléphone'), '01 99 00 08 01');
    await userEvent.type(fenetre.getByRole('combobox', { name: /^Organisation/ }), 'HP');
    await userEvent.click(await fenetre.findByRole('option', { name: /HP/ }));
    await userEvent.selectOptions(fenetre.getByLabelText(/^Provenance/), 'salon');
    await userEvent.click(fenetre.getByRole('button', { name: 'Ajouter ce contact' }));
    await waitFor(() => expect(post.bodies[0]).toMatchObject({ email: '', phone: '01 99 00 08 01', company_id: 49 }));
  });

  it('CA26 — un ajout refusé dit toutes les erreurs du serveur, pas seulement la première', async () => {
    const post = garder('post', '/crm/contacts', { message: 'Première erreur. (et une autre)', errors: { last_name: ['Première erreur.'], phone: ['Seconde erreur.'] } }, 422);
    await renderScreen(<AjoutRapideContact open onClose={() => undefined} />, { path: '/x', handlers: [post.handler, getJson('/crm/entreprises/choix', { data: [{ id: 49, denomination: 'HP', siren: null, siret: null, code_postal: null, ville: null }], indice: null })] });
    const fenetre = within(await screen.findByRole('dialog'));
    await userEvent.type(fenetre.getByLabelText(/^Nom/), 'ZZ');
    await userEvent.type(fenetre.getByRole('combobox', { name: /^Organisation/ }), 'HP');
    await userEvent.click(await fenetre.findByRole('option', { name: /HP/ }));
    await userEvent.selectOptions(fenetre.getByLabelText(/^Provenance/), 'salon');
    await userEvent.click(fenetre.getByRole('button', { name: 'Ajouter ce contact' }));
    expect(await fenetre.findByText('Première erreur.')).toBeVisible();
    expect(fenetre.getByText('Seconde erreur.')).toBeVisible();
  });

  it('CA8 — un fichier sans colonne d’e-mail s’importe, et l’écran le dit', async () => {
    await renderScreen(<ImportContacts open onClose={() => undefined} />, { path: '/x' });
    await userEvent.upload(await screen.findByLabelText(/^Fichier à importer/), new File(['nom;organisation\nZZ;ZZ GARAGE'], 'zz.csv', { type: 'text/csv' }));
    expect(await screen.findByText(/seront ajoutées sans adresse/)).toBeVisible();
    expect(screen.getByRole('button', { name: 'Contrôler le fichier' })).toBeEnabled();
  });

  it('un nom de deux lettres se cherche ; sans réponse exacte, l’écran dit quoi taper', async () => {
    const choix = recordGet('/crm/entreprises/choix', { data: [], indice: 'trop_court' });
    await renderScreen(<ChoixEntreprise valeur={null} onChange={() => undefined} />, { path: '/x', handlers: [choix.handler] });
    await userEvent.type(await screen.findByRole('combobox', { name: 'Entreprise' }), 'zq');
    await waitFor(() => expect(choix.urls).toHaveLength(1));
    expect(await screen.findByText(/ou son nom entier s’il est plus court/)).toBeVisible();
  });

});

describe('fiche d’une personne', () => {
  const FICHE = { contact_id: 7, first_name: 'Zoé', last_name: 'ZZ', email: 'zoe@zz.example.invalid', telephone: '01 99 00 08 01', fonction: 'influencer', organisation: 'ZZ', etape: 'nouveau', provenance: 'salon', retire_le: null,
    droit_ecrire: { verdict: 'non', raison: 'ne_pas_demarcher' }, envois: [], rappel_le: null, rappel_note: null };
  const ouvrir = (role: string, handlers: HttpHandler[]) => renderScreen(<PersonTimelinePage />, { path: '/console/personnes/$personKey', url: '/console/personnes/k1', consoleFeatures: 'open', landingRoutes: ['/companies/$companyId'],
    handlers: [...handlers, moi(role), getJson('/crm/persons/k1/chronologie', { data: [], suivant: null }),
      getJson('/crm/persons/k1/timeline', { person_key: 'k1', universes: { business: { accessible: true, exists: true }, vivier: { accessible: true, exists: false } }, data: [], subjects: [], fiche: FICHE })] });

  it('CA9, CA10 — provenance relue, téléphone corrigé ; le code d’import ne s’écrit ni ne repart', async () => {
    const patch = garder('patch', '/crm/contacts/7', { data: { person_key: 'k1' }, etat_telephone: 'ouvert' });
    await ouvrir('operator', [patch.handler]);
    expect(await screen.findByText('Provenance : Salon ou événement')).toBeVisible();
    expect(screen.getByText('Son entreprise est sur la liste « ne pas démarcher ».')).toBeVisible();
    await userEvent.click(screen.getByRole('button', { name: 'Modifier' }));
    const fenetre = within(await screen.findByRole('dialog'));
    expect(fenetre.getByLabelText('Fonction')).toHaveValue('Prescripteur');
    await userEvent.clear(fenetre.getByLabelText('Téléphone'));
    await userEvent.type(fenetre.getByLabelText('Téléphone'), '01 99 00 08 02');
    await userEvent.click(fenetre.getByRole('button', { name: 'Enregistrer' }));
    await waitFor(() => expect(patch.corps).toHaveLength(1));
    expect(patch.corps[0]).toMatchObject({ phone: '01 99 00 08 02' });
    expect(patch.corps[0]).not.toHaveProperty('fonction');
  });

  it('une personne désabonnée : la raison est son désabonnement', async () => {
    await renderScreen(<PersonneDetailPage />, { path: '/console/lettre-et-guide/$personneId', url: '/console/lettre-et-guide/3', consoleFeatures: 'open', landingRoutes: ['/console/personnes/$personKey'], handlers: [moi(),
      getJson('/crm/personnes/3', { personne: { id: 3, person_key: 'a'.repeat(64), email: 'zz@example.invalid', first_name: null, last_name: null, email_nature: 'pro', premiere_source: 'newsletter', premiere_source_at: null, legal_basis: 'precontractual', statut_lettre: 'desabonne', prospection_autorisee: false }, abonnement: null, entreprise: null, taches: [], timeline: [] })] });
    expect(await screen.findByRole('note')).toHaveTextContent(/s’est désabonnée/);
  });
});

it('le fil d’Ariane ramène à la liste avec ses filtres', async () => {
  retenirListe('/companies', { tag: 'vip', page: 2 });
  await renderScreen(<AutoBreadcrumbs />, { path: '/companies/$companyId', url: '/companies/5', landingRoutes: ['/companies', '/'] });
  const lien = await screen.findByRole('link', { name: 'Entreprises' });
  expect(lien.getAttribute('href')).toMatch(/^\/companies\?(?=.*tag=vip)(?=.*page=2)/);
});
