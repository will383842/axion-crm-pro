/** Recette des écrans du 28/12/2026 — entreprises, contacts, newsletter. Un essai par défaut corrigé. Données FICTIVES (dépôt public). */
import { afterEach, describe, expect, it, vi } from 'vitest';
import { fireEvent, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

import { CompaniesListPage } from '@/features/companies/CompaniesListPage';
import { CompanyDetailPage } from '@/features/companies/CompanyDetailPage';
import { CompanyRow } from '@/features/companies/components/CompanyRow';
import { AjoutRapideContact } from '@/features/contacts/ajout-rapide/AjoutRapideContact';
import { ContactsHubPage } from '@/features/crm-console/ContactsHubPage';
import { PersonneDetailPage } from '@/features/crm-console/PersonneDetailPage';
import { PersonnesPage } from '@/features/crm-console/PersonnesPage';
import { PersonTimelinePage } from '@/features/crm-console/PersonTimelinePage';
import { ListeManuelleDetailPage } from '@/features/listes/ListeManuelleDetailPage';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, getJson, http, HttpResponse, recordGet, recordPost, type HttpHandler } from '../msw/handlers';

const notes = vi.hoisted(() => ({ succes: vi.fn(), erreur: vi.fn() }));
vi.mock('sonner', () => ({ toast: { success: notes.succes, error: notes.erreur } }));
afterEach(() => { notes.succes.mockReset(); notes.erreur.mockReset(); window.sessionStorage.clear(); });

const MOI = getJson('/auth/me', { id: 'u1', roles: ['owner'], permissions: ['companies.view', 'companies.update', 'companies.create', 'data.export'] });
const CURSEUR = { per_page: 50, next_cursor: null, prev_cursor: null, has_more: false };

// ── Entreprises ────────────────────────────────────────────────────────────
const LIGNE = { id: 5, siren: '900000005', denomination: 'ZZ GARAGE' };
const TAGS = { data: [{ id: 1, slug: 'vip', name: 'VIP' }, { id: 2, slug: 'vip-salon', name: 'VIP salon' }], meta: { total: 2 } };

describe('1. le menu « … » d’une entreprise sort de sa ligne', () => {
  const monter = () => renderScreen(<CompanyRow company={LIGNE} />, { path: '/x', landingRoutes: ['/companies/$companyId'] });

  it('il n’est plus enfermé dans la ligne, et le clavier y entre et en sort', async () => {
    await monter();
    const bouton = await screen.findByRole('button', { name: 'Actions' });
    await userEvent.click(bouton);
    const menu = screen.getByRole('menu');
    expect(menu.closest('[role="row"]')).toBeNull();
    expect(within(menu).getByRole('menuitem', { name: 'Voir la fiche' })).toHaveFocus();
    await userEvent.keyboard('{Escape}');
    expect(screen.queryByRole('menu')).toBeNull();
    expect(bouton).toHaveFocus();
  });

  it('cliquer ailleurs ou défiler le ferme : il ne flotte jamais loin de sa ligne', async () => {
    await monter();
    const bouton = await screen.findByRole('button', { name: 'Actions' });
    await userEvent.click(bouton);
    fireEvent.mouseDown(document.body);
    expect(screen.queryByRole('menu')).toBeNull();
    await userEvent.click(bouton);
    fireEvent.scroll(window);
    await waitFor(() => expect(screen.queryByRole('menu')).toBeNull());
  });
});

describe('2. une étiquette se choisit par son nom', () => {
  // Le tableau virtualisé ne rend de lignes que si son cadre a une hauteur.
  const monter = async (url: string, plus: HttpHandler[] = []) => {
    const compagnies = recordGet('/companies', { data: [LIGNE], meta: { current_page: 1, last_page: 1, per_page: 100, total: 1 } });
    const tags = recordGet('/tags', TAGS);
    const vue = await renderScreen(<CompaniesListPage />, { path: '/companies', url, landingRoutes: ['/coverage', '/companies/$companyId'],
      handlers: [...plus, MOI, compagnies.handler, tags.handler, getJson('/referentiels/geo', { regions: [], departments: [] })] });
    return { compagnies, tags, vue };
  };

  it('filtre : on cherche « VIP », on choisit, et c’est son code qui part au serveur et dans l’adresse', async () => {
    const { compagnies, tags, vue } = await monter('/companies');
    await userEvent.click(await screen.findByRole('button', { name: /^Plus de filtres/ }));
    const champ = screen.getByRole('combobox', { name: 'Étiquette' });
    await userEvent.type(champ, 'VIP');
    await userEvent.click(await screen.findByRole('option', { name: 'VIP' }));
    // Une étiquette de provenance se filtre aussi : la recherche n'est pas réduite à celles qu'on peut poser.
    expect(new URL(tags.urls[0]!).searchParams.has('posables')).toBe(false);
    await waitFor(() => expect(new URL(compagnies.urls.at(-1)!).searchParams.get('filter[tag]')).toBe('vip'));
    // Seul le choix part, jamais les lettres tapées.
    expect(compagnies.urls.some((u) => new URL(u).searchParams.get('filter[tag]') === 'VIP')).toBe(false);
    await waitFor(() => expect(vue.router.state.location.search).toMatchObject({ tag: 'vip' }));
    expect(champ).toHaveValue('VIP');
  });

  it('filtre venu de l’adresse : le nom s’affiche, et vider le champ enlève le filtre', async () => {
    const { compagnies } = await monter('/companies?tag=vip');
    const champ = await screen.findByRole('combobox', { name: 'Étiquette' });
    await waitFor(() => expect(champ).toHaveValue('VIP'));
    await userEvent.clear(champ);
    await waitFor(() => expect(new URL(compagnies.urls.at(-1)!).searchParams.has('filter[tag]')).toBe(false));
  });

  it('le code n’a pas les accents du nom : le nom est retrouvé quand même', async () => {
    const parNom = http.get(apiUrl('/tags'), ({ request }) => HttpResponse.json(new URL(request.url).searchParams.get('q') === 'rappeler' ? { data: [{ id: 3, slug: 'a-rappeler', name: 'À rappeler' }] } : { data: [] }));
    await monter('/companies?tag=a-rappeler', [parNom]);
    const champ = await screen.findByRole('combobox', { name: 'Étiquette' });
    await waitFor(() => expect(champ).toHaveValue('À rappeler'));
  });

  it('étiquette que la recherche ne retrouve pas : son code reste écrit, le filtre reste visible', async () => {
    await monter('/companies?tag=inconnue');
    expect(await screen.findByRole('combobox', { name: 'Étiquette' })).toHaveValue('inconnue');
  });

  it('sélection : « Poser l’étiquette » attend un choix, puis envoie le code', async () => {
    const pose = recordPost('/companies/tags/bulk', { modifiees: 1, ignorees: 0 });
    await monter('/companies', [pose.handler]);
    await userEvent.click(await screen.findByRole('checkbox', { name: 'Sélectionner toutes les fiches affichées' }));
    const champ = await screen.findByRole('combobox', { name: 'Étiquette à poser ou retirer' });
    await userEvent.type(champ, 'VIP');
    expect(screen.getByRole('button', { name: 'Poser l’étiquette' })).toBeDisabled();
    await userEvent.click(await screen.findByRole('option', { name: 'VIP' }));
    await userEvent.click(screen.getByRole('button', { name: 'Poser l’étiquette' }));
    await waitFor(() => expect(pose.bodies).toEqual([{ ids: [5], tag: 'vip', action: 'add' }]));
  });
});

describe('39, 40. fiche entreprise', () => {
  const ouvrir = (plus: object) => renderScreen(<CompanyDetailPage />, { path: '/companies/$companyId', url: '/companies/5', landingRoutes: ['/companies', '/console/personnes/$personKey'],
    handlers: [MOI, getJson('/companies/5', { ...LIGNE, contacts: [], ...plus })] });

  it('« Enrichir maintenant » une seule fois, et plus de « Workflow »', async () => {
    await ouvrir({});
    expect(await screen.findAllByRole('button', { name: 'Enrichir maintenant' })).toHaveLength(1);
    expect(screen.queryByText('Workflow')).toBeNull();
  });

  it('des mots français, jamais les codes', async () => {
    await ouvrir({ priority: 'gelee', department_code: '67', contacts: [{ id: 1, first_name: 'Zoé', last_name: 'ZZ', role: 'influencer', email: 'zoe@zz.example.invalid', email_status: 'catchall' }] });
    expect(await screen.findByText('Priorité gelée')).toBeVisible();
    expect(screen.getByText('Département 67')).toBeVisible();
    expect(screen.getByText('Prescripteur')).toBeVisible();
    expect(screen.getByText('Non vérifiable')).toBeVisible();
    expect(document.body.textContent).not.toMatch(/gelee|Dept|influencer|Catch-all/);
  });

  it('sans SIREN ni département : ni « SIREN » suivi de rien, ni « Département — »', async () => {
    await ouvrir({ siren: null });
    expect(await screen.findByRole('heading', { level: 1, name: 'ZZ GARAGE' })).toBeVisible();
    expect(screen.queryByText(/SIREN/)).toBeNull();
    expect(screen.queryByText(/Département/)).toBeNull();
  });
});

// ── Contacts ───────────────────────────────────────────────────────────────
const gens = (n: number) => Array.from({ length: n }, (_x, i) => ({ id: i + 1, first_name: 'Zoé', last_name: `ZZ${i + 1}`, email: null, phone: null, person_key: `k${i + 1}` }));
const FICHE_HUB = { id: 5, siren: null, denomination: 'ZZ GARAGE', relation_type: 'newsletter', lifecycle_stage: 'qualifie', legal_basis: null, city_name: null, department_code: null,
  size_category: null, email_generic: null, updated_at: null, tags: ['a-rappeler', 'sect:btp'], etiquettes: [{ slug: 'a-rappeler', name: 'À rappeler' }, { slug: 'sect:btp', name: 'sect:btp' }], contacts: gens(5) };

describe('5, 9, 30, 31, 41, 46. écran Contacts', () => {
  const ouvrir = async (data: object[], url = '/console/contacts') => {
    const hub = recordGet('/crm/contacts-hub', { data, meta: CURSEUR });
    const vue = await renderScreen(<ContactsHubPage />, { path: '/console/contacts', url, consoleFeatures: 'open', landingRoutes: ['/console/personnes/$personKey', '/companies/$companyId'],
      handlers: [MOI, getJson('/companies/pays', { data: [{ code: 'BE', total: 3 }] }), getJson('/crm/contacts-hub/counts', { total: 1, by_relation_type: { newsletter: 1 }, by_lifecycle_stage: {} }), hub.handler] });
    return { hub, vue };
  };

  it('le nom de l’organisation et « +2 autres » ouvrent la fiche entreprise', async () => {
    await ouvrir([FICHE_HUB]);
    expect(await screen.findByRole('link', { name: 'ZZ GARAGE' })).toHaveAttribute('href', '/companies/5');
    expect(screen.getByRole('link', { name: /^\+2 autres/ })).toHaveAttribute('href', '/companies/5');
  });

  it('une étiquette porte son nom ; une étiquette de classement garde son libellé', async () => {
    await ouvrir([FICHE_HUB]);
    expect(await screen.findByText('À rappeler')).toBeVisible();
    expect(screen.getByText('Secteur · btp')).toBeVisible();
    expect(screen.queryByText('a-rappeler')).toBeNull();
  });

  it('ancienne réponse sans les noms : le code reste affiché', async () => {
    await ouvrir([{ ...FICHE_HUB, etiquettes: undefined }]);
    expect(await screen.findByText('a-rappeler')).toBeVisible();
  });

  it('les cases ont une zone à toucher de 24 px', async () => {
    await ouvrir([FICHE_HUB]);
    for (const nom of ['Cocher l’organisation ZZ GARAGE', 'Cocher Zoé ZZ1']) {
      expect((await screen.findByRole('checkbox', { name: nom })).closest('label')).toHaveClass('h-6', 'w-6');
    }
  });

  it('le type « newsletter » ne se confond plus avec les abonnés', async () => {
    await ouvrir([FICHE_HUB]);
    expect(await screen.findByRole('tab', { name: /^Venus par la newsletter/ })).toBeVisible();
    expect(screen.queryByRole('tab', { name: /^Newsletter/ })).toBeNull();
  });

  it('liste vide avec un filtre : « Montrer toute la base » reste là, et garde le filtre', async () => {
    const { hub } = await ouvrir([], '/console/contacts?pays=BE');
    await userEvent.click(await screen.findByRole('button', { name: 'Montrer toute la base' }));
    await waitFor(() => {
      const p = new URL(hub.urls.at(-1)!).searchParams;
      expect([p.get('temperature'), p.get('filter[country_code]')]).toEqual(['tous', 'BE']);
    });
    // Toute la base est montrée : le bouton n'a plus de raison d'être.
    await waitFor(() => expect(screen.queryByRole('button', { name: 'Montrer toute la base' })).toBeNull());
    expect(screen.getByRole('button', { name: 'Effacer les filtres' })).toBeVisible();
  });
});

describe('4. fiche d’une personne : l’étape se change sur l’entreprise', () => {
  it('le champ a disparu, un lien mène à l’entreprise, et la fonction s’enregistre', async () => {
    const recus: unknown[] = [];
    const fiche = { contact_id: 7, first_name: 'Zoé', last_name: 'ZZ', email: 'zoe@zz.example.invalid', fonction: 'influencer', organisation: 'ZZ GARAGE', etape: 'nouveau', provenance: 'console', retire_le: null,
      droit_ecrire: { verdict: 'oui', raison: '' }, envois: [], rappel_le: null, rappel_note: null };
    await renderScreen(<PersonTimelinePage />, { path: '/console/personnes/$personKey', url: '/console/personnes/k1', consoleFeatures: 'open', landingRoutes: ['/companies/$companyId'], handlers: [MOI,
      getJson('/crm/persons/k1/timeline', { person_key: 'k1', universes: { business: { accessible: true, exists: true }, vivier: { accessible: true, exists: false } }, data: [], fiche,
        subjects: [{ universe: 'business', type: 'contact', id: 7, first_name: 'Zoé', last_name: 'ZZ', email: null, company: { id: 5, denomination: 'ZZ GARAGE', siren: null } }] }),
      getJson('/crm/persons/k1/chronologie', { data: [], suivant: null }),
      http.patch(apiUrl('/crm/contacts/7'), async ({ request }) => { recus.push(await request.json()); return HttpResponse.json({ data: { person_key: 'k1' } }); })] });
    // 40 : provenance et fonction en français.
    expect(await screen.findByText('Provenance : Ajout à la main')).toBeVisible();
    expect(screen.getByText('Prescripteur')).toBeVisible();

    await userEvent.click(screen.getByRole('button', { name: 'Modifier' }));
    const fenetre = within(await screen.findByRole('dialog'));
    expect(fenetre.queryByLabelText('Étape')).toBeNull();
    expect(fenetre.getByRole('link', { name: 'ZZ GARAGE' })).toHaveAttribute('href', '/companies/5');
    await userEvent.clear(fenetre.getByLabelText('Fonction'));
    await userEvent.type(fenetre.getByLabelText('Fonction'), 'Gérante');
    await userEvent.click(fenetre.getByRole('button', { name: 'Enregistrer' }));
    await waitFor(() => expect(recus).toHaveLength(1));
    expect(recus[0]).toMatchObject({ fonction: 'Gérante' });
    expect(recus[0]).not.toHaveProperty('lifecycle_stage');
  });
});

describe('11. ajouter un contact : l’organisation se choisit dans une liste', () => {
  const ouvrir = async () => {
    const post = recordPost<Record<string, unknown>>('/crm/contacts', { resultat: 'cree', fiche: {} }, 201);
    const fermer = vi.fn();
    await renderScreen(<AjoutRapideContact open onClose={fermer} />, { path: '/x', handlers: [post.handler, getJson('/crm/contacts/doublons', { data: [] }),
      getJson('/crm/entreprises/choix', { data: [{ id: 49, denomination: 'ZZ IMPRIMERIE 49', siren: '900000049', siret: null, code_postal: '69003', ville: 'Lyon' }], indice: null })] });
    const fenetre = within(await screen.findByRole('dialog'));
    await userEvent.type(fenetre.getByLabelText(/^Nom/), 'ZZ');
    await userEvent.type(fenetre.getByLabelText(/^E-mail/), 'zz@example.invalid');
    await userEvent.selectOptions(fenetre.getByLabelText(/^Provenance/), 'salon');
    return { post, fermer, fenetre, champ: fenetre.getByRole('combobox', { name: /^Organisation/ }) };
  };

  it('un nom tapé sans choix est refusé ; le choix envoie l’identifiant', async () => {
    const { post, fenetre, champ } = await ouvrir();
    await userEvent.type(champ, 'imprimerie');
    await userEvent.click(fenetre.getByRole('button', { name: 'Ajouter ce contact' }));
    expect(await fenetre.findByRole('alert')).toHaveTextContent(/choisissez-la dans la liste/);
    expect(post.bodies).toHaveLength(0);
    await userEvent.click(champ);
    await userEvent.click(await fenetre.findByRole('option', { name: /ZZ IMPRIMERIE 49/ }));
    await userEvent.click(fenetre.getByRole('button', { name: 'Ajouter ce contact' }));
    await waitFor(() => expect(post.bodies).toHaveLength(1));
    expect(post.bodies[0]).toMatchObject({ company_id: 49, last_name: 'ZZ', provenance: 'salon' });
  });

  it('Échap ferme la liste, pas la fenêtre', async () => {
    const { fermer, fenetre, champ } = await ouvrir();
    await userEvent.type(champ, 'imprimerie');
    await fenetre.findByRole('option', { name: /ZZ IMPRIMERIE 49/ });
    await userEvent.keyboard('{Escape}');
    expect(fenetre.queryByRole('option', { name: /ZZ IMPRIMERIE 49/ })).toBeNull();
    expect(fermer).not.toHaveBeenCalled();
    expect(screen.queryByText(/saisie/i)).toBeNull();
  });
});

describe('6. une liste au téléphone', () => {
  it('le tableau défile dans son cadre, au clavier aussi', async () => {
    await renderScreen(<ListeManuelleDetailPage />, { path: '/listes/$listeId', url: '/listes/7', landingRoutes: ['/listes', '/companies', '/companies/$companyId'], handlers: [MOI,
      getJson('/listes-manuelles/7', { data: { id: 7, nom: 'ZZ', description: null, organisations: 1, personnes: 0, created_at: null, updated_at: null, deleted_at: null } }),
      getJson('/listes-manuelles/7/membres', { data: [{ id: 101, type: 'organisation', origine: 'coche', ajoute_le: '2026-12-01', company_id: 5, contact_id: null, organisation_id: 5, denomination: 'ZZ GARAGE', siren: null, email_generic: null, first_name: null, last_name: null, role: null, email: null }], meta: { total: 1, page: 1, per_page: 50 } })] });
    const cadre = (await screen.findByRole('table')).parentElement;
    expect(cadre).toHaveClass('overflow-x-auto');
    expect(cadre).toHaveAttribute('tabindex', '0');
  });
});

// ── Newsletter et guide ────────────────────────────────────────────────────
const personne = (id: number, plus: object = {}) => ({ id, person_key: 'a'.repeat(64), email: `zz${id}@example.invalid`, first_name: null, last_name: null, email_nature: 'pro', locale: 'fr', premiere_source: 'guide-ia',
  premiere_source_at: null, derniere_interaction_at: null, legal_basis: 'legitimate_interest_b2b', statut_lettre: null, base_lettre: null, prospection_autorisee: true, placement: null, rattachee: false, contact_id: null,
  company_id: null, entreprise: null, purge_prevue_le: null, ...plus });
const COMPTES = getJson('/crm/personnes/counts', { total: 2, by_statut_lettre: { abonne: 1, desabonne: 0, aucun: 1 }, by_nature: { pro: 1, perso: 0, inconnue: 1 }, by_source: { 'guide-ia': 2 }, rattachees: 0, non_rattachees: 2 });

describe('3, 13, 22, 24. Newsletter et guide', () => {
  const ouvrir = async (url = '/console/lettre-et-guide', plus: HttpHandler[] = []) => {
    const urls: string[] = [];
    const vue = await renderScreen(<PersonnesPage />, { path: '/console/lettre-et-guide', url, consoleFeatures: 'open', landingRoutes: ['/console/lettre-et-guide/$personneId'], handlers: [...plus, MOI, COMPTES,
      http.get(apiUrl('/crm/personnes'), ({ request }) => {
        urls.push(request.url);
        const suite = new URL(request.url).searchParams.get('cursor') === 'c2';
        return HttpResponse.json(suite ? { data: [personne(2, { email_nature: 'inconnue', prospection_autorisee: false })], meta: CURSEUR } : { data: [personne(1)], meta: { ...CURSEUR, next_cursor: 'c2', has_more: true } });
      })] });
    await screen.findByText('zz1@example.invalid');
    return { urls, vue };
  };

  it('« Afficher la suite » montre les personnes suivantes', async () => {
    await ouvrir();
    await userEvent.click(screen.getByRole('button', { name: 'Afficher la suite' }));
    expect(await screen.findByText('zz2@example.invalid')).toBeVisible();
    expect(screen.getByText('zz1@example.invalid')).toBeVisible();
    expect(screen.queryByRole('button', { name: 'Afficher la suite' })).toBeNull();
  });

  it('« À rattacher » seulement si le rattachement est ouvert ; sinon « Sans entreprise »', async () => {
    await ouvrir();
    await userEvent.click(screen.getByRole('button', { name: 'Afficher la suite' }));
    const ligne = (texte: string) => within(screen.getByText(texte).closest('li')!);
    await screen.findByText('zz2@example.invalid');
    expect(ligne('zz1@example.invalid').getByText('À rattacher')).toBeVisible();
    expect(ligne('zz2@example.invalid').getByText('Sans entreprise')).toBeVisible();
    // Le compteur et le filtre comptent les deux : ils ne réclament pas un travail impossible.
    expect(screen.getAllByText('À rattacher')).toHaveLength(1);
  });

  it('les filtres vivent dans l’adresse et en reviennent ; un nom cherché n’y va jamais', async () => {
    const { urls, vue } = await ouvrir('/console/lettre-et-guide?nature=pro');
    expect(new URL(urls[0]!).searchParams.get('nature')).toBe('pro');
    expect(screen.getByLabelText('Type d’adresse')).toHaveValue('pro');
    await userEvent.selectOptions(screen.getByLabelText('Newsletter'), 'abonne');
    await waitFor(() => expect(vue.router.state.location.search).toMatchObject({ nature: 'pro', statut_lettre: 'abonne' }));
    await userEvent.type(screen.getByLabelText('Rechercher une personne'), 'zoe');
    await waitFor(() => expect(new URL(urls.at(-1)!).searchParams.get('q')).toBe('zoe'));
    expect(JSON.stringify(vue.router.state.location.search)).not.toContain('zoe');
  });

  it('une valeur inconnue dans l’adresse est ignorée', async () => {
    const { urls } = await ouvrir('/console/lettre-et-guide?nature=nimporte');
    expect(new URL(urls[0]!).searchParams.has('nature')).toBe(false);
  });

  it('l’export dit qui il contient, et combien de personnes n’y sont pas', async () => {
    const csv = (entetes: Record<string, string>) => http.get(apiUrl('/crm/personnes/export'), () => new HttpResponse('Adresse\nzz1@example.invalid\n', { headers: { 'Content-Type': 'text/csv', ...entetes } }));
    URL.createObjectURL = vi.fn(() => 'blob:zz');
    URL.revokeObjectURL = vi.fn();
    await ouvrir(undefined, [csv({ 'X-Personnes-Ecartees': '34' })]);
    expect(screen.getByText(/personnes prospectables seulement/i)).toBeVisible();
    await userEvent.click(screen.getByRole('button', { name: 'Exporter le segment (CSV)' }));
    await waitFor(() => expect(notes.succes).toHaveBeenCalledWith(expect.stringMatching(/34 personnes écartées/)));
  });
});

describe('23. fiche d’une personne : la vraie raison', () => {
  it.each([
    [{ email_nature: 'inconnue' }, /ne sait pas si cette adresse est professionnelle ou personnelle/],
    [{ email_nature: 'inconnue', email: null }, /^Aucune adresse connue/],
    [{ email_nature: 'pro', legal_basis: 'precontractual' }, /a fait une demande, sans s’abonner/],
    [{ email_nature: 'perso' }, /^Adresse personnelle sans consentement/],
  ])('%j', async (plus, attendu) => {
    await renderScreen(<PersonneDetailPage />, { path: '/console/lettre-et-guide/$personneId', url: '/console/lettre-et-guide/3', consoleFeatures: 'open', landingRoutes: ['/console/personnes/$personKey'],
      handlers: [MOI, getJson('/crm/personnes/3', { personne: personne(3, { prospection_autorisee: false, ...plus }), abonnement: null, entreprise: null, taches: [], timeline: [] })] });
    expect(await screen.findByRole('note')).toHaveTextContent(attendu);
  });
});
