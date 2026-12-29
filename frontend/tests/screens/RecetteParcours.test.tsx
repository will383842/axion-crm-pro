/** Recette « parcours non testés » : défauts vus sur le vrai serveur. Données FICTIVES (dépôt public). */
import { afterEach, describe, expect, it, vi } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

const notes = vi.hoisted(() => ({ success: vi.fn(), error: vi.fn() }));
vi.mock('sonner', () => ({ toast: notes, Toaster: () => null }));

import { ApporteursPage } from '@/features/apporteurs/ApporteursPage';
import { CompaniesListPage } from '@/features/companies/CompaniesListPage';
import { exporterSelection } from '@/features/contacts/ajout-rapide/exporter';
import { ImportContacts } from '@/features/contacts/import/ImportContacts';
import { lireTexte } from '@/features/contacts/import/lireFichier';
import { ContactsHubPage } from '@/features/crm-console/ContactsHubPage';
import { ListeManuelleDetailPage } from '@/features/listes/ListeManuelleDetailPage';
import { MediaDetailPage } from '@/features/media/MediaDetailPage';
import { ProspectFichePage } from '@/features/prospects-apporteurs/ProspectFichePage';
import { api, messageApiLisible } from '@/lib/api';
import { renderScreen } from '../helpers/renderScreen';
import { repondreDansLaFenetre } from '../helpers/questions';
import { apiUrl, getJson, http, HttpResponse } from '../msw/handlers';
import { server } from '../msw/server';

afterEach(() => {
  vi.restoreAllMocks();
  notes.success.mockReset();
  notes.error.mockReset();
});

const csv = (lignes: number) => ['Prénom;Nom;E-mail;Organisation;Provenance', ...Array.from({ length: lignes }, (_, i) => `Zoé;Essai${i};e${i}@example.test;Atelier ZZ;salon`)].join('\n');
const monterImport = (bilan: object) =>
  renderScreen(<ImportContacts open onClose={() => undefined} />, { path: '/console/contacts', consoleFeatures: 'open', handlers: [http.post(apiUrl('/crm/contacts/import/controle'), () => HttpResponse.json(bilan))] });

describe('messages du serveur', () => {
  it.each([
    [404, 'No query results for model [App\\Models\\Company] 42', null],
    [500, 'Server Error', null], // null : l'écran affiche son propre message, en français
    [429, 'Too Many Attempts.', 'Trop de demandes à la suite. Patientez une minute, puis réessayez.'],
  ])('%i « %s » n’atteint jamais l’écran en anglais', async (status, phrase, attendu) => {
    server.use(http.post(apiUrl('/geste'), () => HttpResponse.json({ message: phrase }, { status })));
    expect(messageApiLisible(await api.post('/geste').catch((e: unknown) => e))).toBe(attendu);
  });
});

describe('import de contacts', () => {
  it('lit un CSV d’Excel (Windows-1252) comme un CSV UTF-8 : les accents restent justes', async () => {
    const excel = new Uint8Array([...'Zoé;Lefèvre'].map((c) => c.charCodeAt(0)));
    expect(await lireTexte(new File([excel], 'excel.csv'))).toBe('Zoé;Lefèvre');
    expect(await lireTexte(new File(['Zoé;Lefèvre'], 'utf8.csv'))).toBe('Zoé;Lefèvre');
  });

  it('plus de 1 000 lignes : dit tout de suite de découper le fichier', async () => {
    await monterImport({});
    await userEvent.upload(await screen.findByLabelText(/Fichier à importer/), new File([csv(1001)], 'gros.csv'));
    expect(await screen.findByRole('alert')).toHaveTextContent(/1\s001 lignes.*1\s000 au plus/);
    expect(screen.getByRole('button', { name: 'Contrôler le fichier' })).toBeDisabled();
  });

  it('dès le contrôle, chaque ligne écartée porte sa raison en français', async () => {
    await monterImport({ total: 3, a_creer: 0, sans_provenance: [], refusees: [{ ligne: 2, raison: 'opposition' }, { ligne: 3, raison: 'organisation_introuvable' }], doublons: [{ ligne: 4, existant: '158' }] });
    await userEvent.upload(await screen.findByLabelText(/Fichier à importer/), new File([csv(3)], 'essai.csv'));
    await userEvent.click(screen.getByRole('button', { name: 'Contrôler le fichier' }));
    const liste = await screen.findByRole('list', { name: 'Lignes écartées', hidden: true });
    expect(liste).toHaveTextContent('Ligne 2 : personne opposée');
    expect(liste).toHaveTextContent('Ligne 3 : entreprise introuvable');
    expect(liste).toHaveTextContent('Ligne 4 : existe déjà (fiche n° 158)');
  });
});

describe('exports', () => {
  it('contacts : annonce le vrai nombre de fiches et les personnes opposées écartées', async () => {
    server.use(http.post(apiUrl('/crm/contacts/export'), () => new HttpResponse('prenom;nom\nZoé;A\nLéa;B\n', { headers: { 'X-Lignes-Exclues': '1' } })));
    await exporterSelection([], [1, 2, 3]);
    expect(notes.success).toHaveBeenCalledWith('2 fiches exportées. 1 personne opposée écartée.');
  });

  it.each([
    ['1', '0', '2 fiches exportées. 1 adresse retenue : site non vérifié.'],
    ['2', '1', '2 fiches exportées. 1 personne opposée écartée. 2 adresses retenues : site non vérifié.'],
    ['0', '0', '2 fiches exportées'],
  ])('contacts : %s adresse(s) retenue(s) pour site non vérifié', async (retenues, exclues, message) => {
    server.use(http.post(apiUrl('/crm/contacts/export'), () => new HttpResponse('prenom;nom\nZoé;A\nLéa;B\n', { headers: { 'X-Lignes-Exclues': exclues, 'X-Adresses-Non-Verifiees': retenues } })));
    await exporterSelection([], [1, 2]);
    expect(notes.success).toHaveBeenLastCalledWith(message);
  });

  it('entreprises : l’export suit le réglage « Uniquement les fermées » de la liste', async () => {
    let demande: URLSearchParams | null = null;
    await renderScreen(<CompaniesListPage />, {
      path: '/companies', url: '/companies?fermees=seules',
      handlers: [
        http.get(apiUrl('/companies/export'), ({ request }) => { demande = new URL(request.url).searchParams; return new HttpResponse('x'); }),
        getJson('/companies', { data: [], meta: { total: 0, last_page: 1 } }), getJson('/companies/stats', {}), getJson('/companies/pays', { data: [] }),
        getJson('/referentiels/geo', { regions: [], departments: [] }), getJson('/saved-views', { data: [] }), getJson('/auth/me', { roles: ['owner'] }),
      ],
    });
    await userEvent.click(await screen.findByRole('button', { name: 'Exporter' }));
    await waitFor(() => expect(demande?.get('fermees')).toBe('seules'));
  });
});

describe('listes de plus de 50 lignes', () => {
  it('Contacts : « Afficher la suite » charge la page suivante et garde la première', async () => {
    const fiche = (id: number, nom: string) => ({ id, siren: null, denomination: nom, relation_type: 'client', lifecycle_stage: 'client', city_name: null, email_generic: null, updated_at: null, tags: [], contacts: [] });
    await renderScreen(<ContactsHubPage />, {
      path: '/console/contacts', consoleFeatures: 'open',
      handlers: [
        getJson('/crm/contacts-hub/counts', { total: 2, by_relation_type: {}, by_lifecycle_stage: {} }), getJson('/companies/pays', { data: [] }),
        http.get(apiUrl('/crm/contacts-hub'), ({ request }) => {
          const suite = new URL(request.url).searchParams.get('cursor') === 'suite';
          return HttpResponse.json({ data: [suite ? fiche(2, 'ZZ SECONDE') : fiche(1, 'ZZ PREMIERE')], meta: { per_page: 50, next_cursor: suite ? null : 'suite', prev_cursor: null, has_more: !suite } });
        }),
      ],
    });
    await userEvent.click(await screen.findByRole('button', { name: 'Afficher la suite' }));
    expect(await screen.findByText('ZZ SECONDE')).toBeInTheDocument();
    expect(screen.getByText('ZZ PREMIERE')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Afficher la suite' })).toBeNull();
  });

  it('Apporteurs : la page 2 est atteignable', async () => {
    await renderScreen(<ApporteursPage />, {
      path: '/apporteurs', consoleFeatures: 'open',
      handlers: [http.get(apiUrl('/crm/reseau-apporteurs'), ({ request }) => {
        const page = new URL(request.url).searchParams.get('page') ?? '1';
        return HttpResponse.json({ data: [{ id: page, reference_externe: `zz-ref-page-${page}`, nom: `zz-ref-page-${page}`, type: 'societe', statut: 'actif', contrat_signe_le: null, contrat_fin_le: null, emis_le: null, derniere_synchro_le: null }], meta: { total: 60 } });
      })],
    });
    await screen.findByText('zz-ref-page-1');
    await userEvent.click(screen.getByRole('button', { name: 'Page suivante' }));
    expect(await screen.findByText('zz-ref-page-2')).toBeInTheDocument();
  });

  it('Liste manuelle : changer de page vide la sélection, retirer toute la dernière page ramène à la précédente', async () => {
    let total = 51;
    await renderScreen(<ListeManuelleDetailPage />, {
      path: '/listes/$listeId', url: '/listes/7', landingRoutes: ['/companies', '/companies/$companyId'],
      handlers: [
        getJson('/listes-manuelles/7', { data: { id: 7, nom: 'ZZ', description: null, organisations: 51, personnes: 0 } }), getJson('/auth/me', { roles: ['owner'] }),
        http.get(apiUrl('/listes-manuelles/7/membres'), ({ request }) => {
          const page = Number(new URL(request.url).searchParams.get('page'));
          return HttpResponse.json({ data: page === 2 && total === 50 ? [] : [{ id: page, type: 'organisation', origine: 'coche', ajoute_le: '2026-12-01', company_id: page, contact_id: null, organisation_id: page, denomination: `ZZ PAGE ${page}`, email_generic: null, role: null }], meta: { total } });
        }),
        http.post(apiUrl('/listes-manuelles/7/membres/retirer'), () => { total = 50; return HttpResponse.json({ data: { retires: 1, absents: 0 } }); }),
      ],
    });
    await userEvent.click(await screen.findByLabelText('Cocher ZZ PAGE 1'));
    await userEvent.click(screen.getByRole('button', { name: 'Suivante' }));
    await userEvent.click(await screen.findByLabelText('Cocher ZZ PAGE 2'));
    expect(screen.getByText('1 fiche cochée')).toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: 'Retirer de la liste' }));
    await repondreDansLaFenetre('Retirer');
    expect(await screen.findByText('ZZ PAGE 1')).toBeInTheDocument();
    expect(screen.queryByText(/Aucune fiche dans cette liste/)).toBeNull();
  });
});

describe('fiches', () => {
  it('prospect : un rattachement refusé se dit sous le bouton, sans parler du numéro de téléphone', async () => {
    const url = '/prospects-apporteurs/p1';
    await renderScreen(<ProspectFichePage />, {
      path: '/prospects-apporteurs/$prospectId', url,
      handlers: [getJson('/auth/me', { roles: ['owner'] }), getJson(url, { data: { id: 'p1', url: 'https://exemple.test/a', nom: 'ZZ', telephone: null, vu_sur_sites: 1, oppositions: [], updated_at: null, sources: [] } }),
        http.get(apiUrl('/prospects-apporteurs'), () => HttpResponse.json({ data: [{ id: 'p2', site_id: 's', url: 'u', nom: 'ZZ autre', telephone: null, code_postal: null, departement: null, region: null }], sites: [], page: 1, limite: 9, total: 1 })),
        http.post(apiUrl(`${url}/rattacher`), () => HttpResponse.json({ message: 'Données invalides.' }, { status: 422 }))],
    });
    await userEvent.type(await screen.findByLabelText('Nom de l’autre fiche'), 'autre');
    await userEvent.click(await screen.findByRole('button', { name: /^ZZ autre/ }));
    await userEvent.click(screen.getByRole('button', { name: 'Rattacher' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('Rattachement refusé');
    expect(screen.getByRole('button', { name: 'Rattacher' }).nextElementSibling).toBe(screen.getByRole('alert'));
    expect(screen.getByRole('alert')).not.toHaveTextContent('numéro');
  });

  it('média : le type et l’état de recherche sont dits en français', async () => {
    await renderScreen(<MediaDetailPage />, {
      path: '/media/$mediaId', url: '/media/1', landingRoutes: ['/media'],
      handlers: [getJson('/media/1', { data: { id: 1, name: 'Gazette ZZ', media_type: 'presse_quotidien', enrich_status: 'pending', journalists: [] }, timeline: [] })],
    });
    const entete = (await screen.findByRole('heading', { name: 'Gazette ZZ' })).parentElement!;
    expect(within(entete).getAllByText('Presse quotidienne').length).toBeGreaterThan(0);
    expect(entete).not.toHaveTextContent(/presse_quotidien|pending/);
  });
});
