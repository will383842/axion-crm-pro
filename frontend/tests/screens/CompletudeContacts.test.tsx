/** Suites de la recette du 28/12/2026 : ce que le serveur sait faire et que ces écrans ne montraient pas, ou disaient mal. Données FICTIVES (dépôt public). */
import { afterEach, describe, expect, it, vi } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

import { AutoBreadcrumbs } from '@/components/layout/AutoBreadcrumbs';
import { CompaniesListPage } from '@/features/companies/CompaniesListPage';
import { CompanyDetailPage } from '@/features/companies/CompanyDetailPage';
import { deriveTimelineFromSignals } from '@/features/companies/components/EnrichmentTimeline';
import { departementDuCodePostal } from '@/features/companies/departement';
import { AjoutRapideContact } from '@/features/contacts/ajout-rapide/AjoutRapideContact';
import { ContactsListPage } from '@/features/contacts/ContactsListPage';
import { ImportContacts } from '@/features/contacts/import/ImportContacts';
import { MesTachesPage } from '@/features/crm/taches/MesTachesPage';
import { ArbitragePage } from '@/features/crm-console/ArbitragePage';
import { CandidatesPage } from '@/features/crm-console/CandidatesPage';
import { ChoixEntreprise } from '@/features/crm-console/ChoixEntreprise';
import { ContactsHubPage } from '@/features/crm-console/ContactsHubPage';
import { PersonneDetailPage } from '@/features/crm-console/PersonneDetailPage';
import { PersonTimelinePage } from '@/features/crm-console/PersonTimelinePage';
import { segmentsDuRefus } from '@/features/listes/listes';
import { retenirListe } from '@/hooks/useEtatListe';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, getJson, http, HttpResponse, postStatus, recordGet, recordPost, type HttpHandler } from '../msw/handlers';

const notes = vi.hoisted(() => ({ succes: vi.fn(), erreur: vi.fn(), prudence: vi.fn() }));
vi.mock('sonner', () => ({ toast: { success: notes.succes, error: notes.erreur, warning: notes.prudence } }));
afterEach(() => { Object.values(notes).forEach((n) => n.mockReset()); window.sessionStorage.clear(); });

const DROITS = ['companies.view', 'companies.update', 'companies.create', 'companies.delete', 'data.export'];
const moi = (role = 'owner') => getJson('/auth/me', { id: 'u1', roles: [role], permissions: DROITS });
const CURSEUR = { per_page: 50, next_cursor: null, prev_cursor: null, has_more: false };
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

  it('CA24 — le département est celui du serveur ; à défaut, la Corse et l’outre-mer sont justes', async () => {
    await ouvrir({ department_code: '2A', postcode: '20000' });
    expect(await screen.findByText('Département 2A')).toBeVisible();
    expect(['20000', '20200', '97400', '69003', '', 'x'].map(departementDuCodePostal)).toEqual(['2A', '2B', '974', '69', null, null]);
  });

  it('CA25, A15 — plus de « détail indisponible » ; la note se recalcule', async () => {
    const calcul = garder('post', '/companies/5/recompute-score');
    await ouvrir({ quality_score: 40 }, [calcul.handler]);
    await userEvent.click(await screen.findByRole('button', { name: 'Recalculer la note' }));
    await waitFor(() => expect(calcul.corps).toHaveLength(1));
    expect(screen.queryByText(/Détail par dimension/)).toBeNull();
  });

  it('CA29 — le refus d’enrichir dit pourquoi', async () => {
    await ouvrir({}, [postStatus('/companies/5/enrich', 409, { message: 'Cette fiche est protégée.' })]);
    await userEvent.click(await screen.findByRole('button', { name: 'Enrichir maintenant' }));
    await waitFor(() => expect(notes.erreur).toHaveBeenCalledWith('Cette fiche est protégée.'));
  });

  it('CA20 — « Sources consultées » lit les clés que le serveur écrit', () => {
    const lues = deriveTimelineFromSignals({ legal: { dirigeants: [] }, bodacc: [{}], google_places: { enriched_at: '2026-12-01T10:00:00Z' }, ban: { city: 'x' }, llm_classification: { a: 1 }, recent: [] });
    expect(lues.map((s) => s.source)).toEqual(['legal', 'bodacc', 'google_places', 'ban', 'llm_classification']);
    expect(lues[2]).toMatchObject({ status: 'success', at: '2026-12-01T10:00:00Z' });
    expect(deriveTimelineFromSignals({ google_places_skipped: { raison: 'x' } })[0]?.status).toBe('skipped');
    expect(deriveTimelineFromSignals({ google_places_pending: { a: 1 } })[0]?.status).toBe('pending');
  });
});

describe('liste des entreprises', () => {
  const ouvrir = (handlers: HttpHandler[]) => renderScreen(<CompaniesListPage />, { path: '/companies', landingRoutes: ['/coverage', '/companies/$companyId'],
    handlers: [...handlers, moi(), getJson('/companies', { data: [LIGNE], meta: { current_page: 1, last_page: 1, per_page: 100, total: 1 } }), getJson('/referentiels/geo', { regions: [], departments: [] })] });

  it('A15 — « Enrichir la sélection » confirme (sources payantes), puis envoie les fiches cochées', async () => {
    const lot = recordPost('/companies/bulk-enrich', { queued: 1 });
    await ouvrir([lot.handler]);
    await userEvent.click(await screen.findByRole('checkbox', { name: 'Sélectionner toutes les fiches affichées' }));
    await userEvent.click(await screen.findByRole('button', { name: 'Enrichir la sélection' }));
    const fenetre = within(await screen.findByRole('dialog'));
    expect(fenetre.getByText(/payantes/)).toBeVisible();
    expect(lot.bodies).toHaveLength(0);
    await userEvent.click(fenetre.getByRole('button', { name: 'Enrichir' }));
    await waitFor(() => expect(lot.bodies).toEqual([{ ids: [5] }]));
  });

  it('A3 — un nom déjà pris est montré, puis créé si on le confirme ; corriger la saisie redemande', async () => {
    const corps: Array<{ malgre_doublons: boolean }> = [];
    const vue = await ouvrir([http.post(apiUrl('/companies'), async ({ request }) => {
      const d = (await request.json()) as { malgre_doublons: boolean };
      corps.push(d);
      return d.malgre_doublons ? HttpResponse.json({ id: 9 }, { status: 201 })
        : HttpResponse.json({ error: 'doublons', message: 'Une entreprise porte déjà ce nom dans cette ville.', doublons: [{ id: 5, denomination: 'ZZ GARAGE', siren: '900000005', ville: 'Lyon', code_postal: '69003' }] }, { status: 409 });
    })]);
    await userEvent.click(await screen.findByRole('button', { name: 'Créer une entreprise' }));
    const fenetre = within(await screen.findByRole('dialog'));
    await userEvent.type(fenetre.getByLabelText(/^SIREN/), '900 000 009');
    expect(fenetre.getByRole('button', { name: 'Créer' })).toBeDisabled();
    await userEvent.type(fenetre.getByLabelText(/^Nom/), 'ZZ Garage');
    await userEvent.click(fenetre.getByRole('button', { name: 'Créer' }));
    expect(await fenetre.findByRole('link', { name: 'ZZ GARAGE' })).toHaveAttribute('href', '/companies/5');
    await userEvent.type(fenetre.getByLabelText('Ville'), 'Lille');
    expect(fenetre.queryByRole('button', { name: 'Créer quand même' })).toBeNull();
    await userEvent.click(fenetre.getByRole('button', { name: 'Créer' }));
    await userEvent.click(await fenetre.findByRole('button', { name: 'Créer quand même' }));
    await waitFor(() => expect(vue.router.state.location.pathname).toBe('/companies/9'));
    expect(corps).toEqual([false, false, true].map((malgre, i) => ({ siren: '900000009', denomination: 'ZZ Garage', city: i === 0 ? '' : 'Lille', postcode: '', malgre_doublons: malgre })));
  });

  it('A3 — un SIREN déjà connu ne se force pas', async () => {
    await ouvrir([postStatus('/companies', 409, { error: 'siren_existant', message: 'Une fiche à ce SIREN existe déjà.', doublons: [{ id: 5, denomination: 'ZZ GARAGE', siren: '900000005', ville: null, code_postal: null }] })]);
    await userEvent.click(await screen.findByRole('button', { name: 'Créer une entreprise' }));
    const fenetre = within(await screen.findByRole('dialog'));
    await userEvent.type(fenetre.getByLabelText(/^SIREN/), '900000005');
    await userEvent.type(fenetre.getByLabelText(/^Nom/), 'ZZ');
    await userEvent.click(fenetre.getByRole('button', { name: 'Créer' }));
    expect(await fenetre.findByText('Une fiche à ce SIREN existe déjà.')).toBeVisible();
    expect(fenetre.getByRole('button', { name: 'Créer' })).toBeDisabled();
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

  it('CA8 — un fichier sans colonne d’e-mail s’importe, et l’écran le dit', async () => {
    await renderScreen(<ImportContacts open onClose={() => undefined} />, { path: '/x' });
    await userEvent.upload(await screen.findByLabelText(/^Fichier à importer/), new File(['nom;organisation\nZZ;ZZ GARAGE'], 'zz.csv', { type: 'text/csv' }));
    expect(await screen.findByText(/seront ajoutées sans adresse/)).toBeVisible();
    expect(screen.getByRole('button', { name: 'Contrôler le fichier' })).toBeEnabled();
  });

  it('CA26 — toutes les erreurs de champ du serveur s’affichent', async () => {
    await renderScreen(<AjoutRapideContact open onClose={() => undefined} />, { path: '/x', handlers: [postStatus('/crm/contacts', 422, { message: 'Première.', errors: { phone: ['Numéro trop long.'], fonction: ['Fonction trop longue.'] } }),
      getJson('/crm/entreprises/choix', { data: [{ id: 49, denomination: 'ZZ GARAGE', siren: null, siret: null, code_postal: null, ville: null }], indice: null })] });
    const fenetre = within(await screen.findByRole('dialog'));
    await userEvent.type(fenetre.getByLabelText(/^Nom/), 'ZZ');
    await userEvent.type(fenetre.getByRole('combobox', { name: /^Organisation/ }), 'garage');
    await userEvent.click(await fenetre.findByRole('option', { name: /ZZ GARAGE/ }));
    await userEvent.selectOptions(fenetre.getByLabelText(/^Provenance/), 'salon');
    await userEvent.click(fenetre.getByRole('button', { name: 'Ajouter ce contact' }));
    expect(await fenetre.findByText('Numéro trop long.')).toBeVisible();
    expect(fenetre.getByText('Fonction trop longue.')).toBeVisible();
  });

  it('un nom de deux lettres se cherche ; sans réponse exacte, l’écran dit quoi taper', async () => {
    const choix = recordGet('/crm/entreprises/choix', { data: [], indice: 'trop_court' });
    await renderScreen(<ChoixEntreprise valeur={null} onChange={() => undefined} />, { path: '/x', handlers: [choix.handler] });
    await userEvent.type(await screen.findByRole('combobox', { name: 'Entreprise' }), 'zq');
    await waitFor(() => expect(choix.urls).toHaveLength(1));
    expect(await screen.findByText(/ou son nom entier s’il est plus court/)).toBeVisible();
  });

  it.each([
    ['Contacts', <ContactsHubPage key="1" />, '/console/contacts', '/crm/contacts-hub'],
    ['ancienne liste', <ContactsListPage key="2" />, '/contacts', '/contacts'],
  ])('CA22 — %s : les entreprises fermées s’affichent sur demande', async (_nom, ecran, path, route) => {
    const liste = recordGet(route, { data: [], meta: { ...CURSEUR, total: 0, last_page: 1 } });
    await renderScreen(ecran, { path, consoleFeatures: 'open', handlers: [moi(), getJson('/crm/contacts-hub/counts', { total: 0, by_relation_type: {}, by_lifecycle_stage: {} }), liste.handler] });
    await userEvent.click(await screen.findByRole('checkbox', { name: 'Inclure les fermées' }));
    await waitFor(() => expect(new URL(liste.urls.at(-1)!).searchParams.get('fermees')).toBe('inclure'));
    expect(new URL(liste.urls[0]!).searchParams.has('fermees')).toBe(false);
  });

  it.each([
    ['Contacts', <ContactsHubPage key="1" />, '/console/contacts', '/crm/contacts-hub', 'opportunite'],
    ['Candidats', <CandidatesPage key="2" />, '/console/vivier', '/crm/candidates', 'nouveau'],
  ])('CA39 — %s : on filtre par étape, et l’adresse la garde', async (_nom, ecran, path, route, valeur) => {
    const liste = recordGet(route, { data: [], meta: CURSEUR });
    const vue = await renderScreen(ecran, { path, consoleFeatures: 'vivier', handlers: [moi(), getJson(`${route}/counts`, { total: 0, by_relation_type: {}, by_lifecycle_stage: {} }), liste.handler] });
    await userEvent.selectOptions(await screen.findByLabelText('Étape'), valeur);
    await waitFor(() => expect(new URL(liste.urls.at(-1)!).searchParams.get('lifecycle_stage')).toBe(valeur));
    await waitFor(() => expect(vue.router.state.location.search).toMatchObject({ etape: valeur }));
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

  it('A10 — le propriétaire lit d’où vient un contact transmis ; un autre rôle ne demande rien', async () => {
    const tiers = recordGet('/crm/contacts/7/provenances-tiers', { data: [{ id: 1, origine: 'partenaire-fictif', reference_externe: 'ref-1', information_tiers_version: null, information_suffisante: false, recu_le: '2026-12-01' }] });
    const vue = await ouvrir('operator', [tiers.handler]);
    await screen.findByText('Provenance : Salon ou événement');
    expect(tiers.urls).toHaveLength(0);
    vue.unmount();
    await ouvrir('owner', [tiers.handler]);
    const bloc = within(await screen.findByRole('region', { name: 'Transmis par un tiers' }));
    expect(bloc.getByText('partenaire-fictif')).toBeVisible();
    expect(bloc.getByText(/aucun envoi possible/)).toBeVisible();
  });

  it('une personne désabonnée : la raison est son désabonnement', async () => {
    await renderScreen(<PersonneDetailPage />, { path: '/console/lettre-et-guide/$personneId', url: '/console/lettre-et-guide/3', consoleFeatures: 'open', landingRoutes: ['/console/personnes/$personKey'], handlers: [moi(),
      getJson('/crm/personnes/3', { personne: { id: 3, person_key: 'a'.repeat(64), email: 'zz@example.invalid', first_name: null, last_name: null, email_nature: 'pro', premiere_source: 'newsletter', premiere_source_at: null, legal_basis: 'precontractual', statut_lettre: 'desabonne', prospection_autorisee: false }, abonnement: null, entreprise: null, taches: [], timeline: [] })] });
    expect(await screen.findByRole('note')).toHaveTextContent(/s’est désabonnée/);
  });
});

describe('messages du serveur', () => {
  it('CA28 — « Écarter » refusé : la raison du serveur, pas « le motif est obligatoire »', async () => {
    await renderScreen(<ArbitragePage />, { path: '/console/arbitrage', consoleFeatures: 'open', handlers: [moi(), postStatus('/crm/arbitrage/8/dismiss', 409, { message: 'Cet événement est déjà rattaché.' }),
      getJson('/crm/arbitrage', { data: [{ activity_id: 8, kind: 'form_submission', title: 'ZZ', occurred_at: null, external_ref: null, person_key: null, pending_match: { denomination: 'ZZ' } }], meta: { total: 1, per_page: 50 } })] });
    await userEvent.type(await screen.findByLabelText(/motif/i), 'hors sujet');
    await userEvent.click(screen.getByRole('button', { name: /Écarter/ }));
    await waitFor(() => expect(notes.erreur).toHaveBeenCalledWith('Cet événement est déjà rattaché.'));
  });

  it('CA27 — une tâche de moins de 3 caractères ne part pas, et l’écran dit pourquoi', async () => {
    await renderScreen(<MesTachesPage />, { path: '/taches', consoleFeatures: 'open', landingRoutes: ['/', '/affaires'], handlers: [moi(), getJson('/crm/taches', { data: [], aujourdhui: '2026-12-28' })] });
    await userEvent.click(await screen.findByRole('button', { name: 'Ajouter une tâche' }));
    const fenetre = within(await screen.findByRole('dialog'));
    await userEvent.type(fenetre.getByLabelText(/^Intitulé/), 'ab');
    expect(fenetre.getByText('3 caractères au moins.')).toBeVisible();
    expect(fenetre.getByRole('button', { name: 'Enregistrer' })).toBeDisabled();
    await userEvent.type(fenetre.getByLabelText(/^Intitulé/), 'c');
    expect(fenetre.getByRole('button', { name: 'Enregistrer' })).toBeEnabled();
  });

  it('CA37 — les segments qui retiennent une liste sont nommés', () => {
    expect(segmentsDuRefus({ response: { data: { audiences: [{ id: 1, nom: 'Garages du Rhône' }] } } })).toEqual(['« Garages du Rhône »']);
    expect(segmentsDuRefus(new Error('x'))).toEqual([]);
  });
});

it('le fil d’Ariane ramène à la liste avec ses filtres', async () => {
  retenirListe('/companies', { tag: 'vip', page: 2 });
  await renderScreen(<AutoBreadcrumbs />, { path: '/companies/$companyId', url: '/companies/5', landingRoutes: ['/companies', '/'] });
  const lien = await screen.findByRole('link', { name: 'Entreprises' });
  expect(lien.getAttribute('href')).toMatch(/^\/companies\?(?=.*tag=vip)(?=.*page=2)/);
});
