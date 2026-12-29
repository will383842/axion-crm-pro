/**
 * Finitions entreprises, étiquettes et listes : chaque geste dit ce qu'il a fait, ou pourquoi il est refusé.
 * Fixtures FICTIVES (dépôt public).
 */
import { afterEach, describe, expect, it, vi } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

const notes = vi.hoisted(() => ({ success: vi.fn(), error: vi.fn() }));
vi.mock('sonner', () => ({ toast: notes, Toaster: () => null }));

import { EtiquettesCard } from '@/features/companies/components/EtiquettesCard';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, getJson, http, HttpResponse, recordPost, type HttpHandler } from '../msw/handlers';
import { ListeManuelleDetailPage } from '@/features/listes/ListeManuelleDetailPage';
import { TagsManagerPage } from '@/features/tags/TagsManagerPage';
import { CompaniesListPage } from '@/features/companies/CompaniesListPage';

const moi = (permissions: string[]) => getJson('/auth/me', { user: { id: 'u-1', name: 'Test', email: 'u@example.invalid', current_workspace_id: 'ws-1' }, roles: [], permissions });
const TOUS = moi(['companies.view', 'companies.update', 'companies.delete', 'data.export']);

afterEach(() => {
  notes.success.mockReset();
  notes.error.mockReset();
});

describe('étiquettes de la fiche entreprise', () => {
  async function monter(extra: HttpHandler[]) {
    await renderScreen(<EtiquettesCard companyId={11} etiquettes={[{ id: 1, slug: 'zz-salon', name: 'ZZ salon' }]} />, { handlers: [TOUS, ...extra] });
  }

  it('retrait : le dit', async () => {
    const envoi = recordPost('/companies/tags/bulk', { modifiees: 1, ignorees: 0 });
    await monter([envoi.handler]);
    await userEvent.click(await screen.findByRole('button', { name: 'Retirer l\'étiquette ZZ salon' }));
    await waitFor(() => expect(notes.success).toHaveBeenCalledWith('Étiquette retirée.'));
  });

  it('rien changé : ne dit pas « retirée »', async () => {
    await monter([recordPost('/companies/tags/bulk', { modifiees: 0, ignorees: 1 }).handler]);
    await userEvent.click(await screen.findByRole('button', { name: 'Retirer l\'étiquette ZZ salon' }));
    await waitFor(() => expect(notes.error).toHaveBeenCalledWith('Rien n’a changé. Rechargez la fiche.'));
    expect(notes.success).not.toHaveBeenCalled();
  });

  it('ajout : le dit', async () => {
    const envoi = recordPost('/companies/tags/bulk', { modifiees: 1, ignorees: 0 });
    await monter([envoi.handler, getJson('/tags', { data: [{ id: 2, slug: 'zz-foire', name: 'ZZ foire', kind: 'manual', is_locked: false }] })]);
    await userEvent.type(await screen.findByRole('combobox'), 'ZZ');
    await userEvent.click(await screen.findByRole('option', { name: /ZZ foire/ }));
    await userEvent.click(screen.getByRole('button', { name: 'Ajouter' }));
    await waitFor(() => expect(notes.success).toHaveBeenCalledWith('Étiquette ajoutée.'));
  });

  it('refus : le motif du serveur', async () => {
    await monter([recordPost('/companies/tags/bulk', { message: 'Cette étiquette est verrouillée.' }, 422).handler]);
    await userEvent.click(await screen.findByRole('button', { name: 'Retirer l\'étiquette ZZ salon' }));
    await waitFor(() => expect(notes.error).toHaveBeenCalledWith('Cette étiquette est verrouillée.'));
    expect(notes.success).not.toHaveBeenCalled();
  });
});

const FICHES = { data: [1, 2].map((id) => ({ id, siren: '900000400', denomination: `ZZ ${id}` })), meta: { total: 2, last_page: 1 } };

async function monterListe(droits: HttpHandler = TOUS, extra: HttpHandler[] = [], consoleFeatures: 'open' | 'closed' = 'open') {
  await renderScreen(<CompaniesListPage />, {
    path: '/companies',
    landingRoutes: ['/companies/$companyId', '/coverage'],
    consoleFeatures,
    handlers: [
      ...extra, droits, getJson('/companies', FICHES), getJson('/companies/stats', {}), getJson('/companies/pays', { data: [] }),
      getJson('/referentiels/geo', { regions: [], departments: [] }), getJson('/saved-views', { data: [] }),
    ],
  });
}

describe('liste des entreprises', () => {
  it('le bouton qui ouvre la carte le dit', async () => {
    await monterListe();
    expect(await screen.findByRole('link', { name: 'Choisir sur la carte' })).toHaveAttribute('href', '/coverage');
    expect(screen.queryByRole('link', { name: 'Récupérer des entreprises' })).toBeNull();
  });
});

describe('étiquettes : boutons Renommer et Supprimer', () => {
  const tag = { id: 3, slug: 'vip', name: 'ZZ VIP', color: 'slate', category: 'custom', kind: 'manual', description: null, companies_count: 2 };

  it.each(['Renommer', 'Supprimer'])('« %s » : 24 px au moins, 44 au téléphone', async (geste) => {
    await renderScreen(<TagsManagerPage />, { path: '/tags', handlers: [TOUS, getJson('/tags', { data: [tag], meta: {} })] });
    const bouton = await screen.findByRole('button', { name: `${geste} l’étiquette ZZ VIP` });
    for (const classe of ['min-h-6', 'min-w-6', 'max-sm:min-h-11', 'max-sm:min-w-11']) expect(bouton.className.split(' ')).toContain(classe);
  });
});

describe('liste manuelle : corbeille refusée', () => {
  const liste = { id: 7, nom: 'ZZ salon', description: null, organisations: 0, personnes: 0, contient: false, deleted_at: null };

  async function tenter(reponse: object, status: number) {
    await renderScreen(<ListeManuelleDetailPage />, {
      path: '/listes/$listeId', url: '/listes/7', landingRoutes: ['/listes', '/audiences/$audienceId'],
      handlers: [
        TOUS, getJson('/listes-manuelles/7', { data: liste }), getJson('/listes-manuelles/7/membres', { data: [], meta: { total: 0 } }),
        http.delete(apiUrl('/listes-manuelles/7'), () => HttpResponse.json(reponse, { status })),
      ],
    });
    await userEvent.click(await screen.findByRole('button', { name: 'Corbeille' }));
    await userEvent.click(screen.getByRole('button', { name: 'Mettre à la corbeille' }));
  }

  it('nomme les segments en cause, avec un lien vers chacun', async () => {
    await tenter({ message: 'Cette liste sert au ciblage de 2 segment(s) : la retirer de leurs critères d’abord.', audiences: [{ id: 4, nom: 'ZZ hôtels' }, { id: 9, nom: 'ZZ salons' }] }, 409);
    const alerte = await screen.findByRole('alert');
    expect(within(alerte).getByRole('link', { name: 'ZZ hôtels' })).toHaveAttribute('href', '/audiences/4');
    expect(within(alerte).getByRole('link', { name: 'ZZ salons' })).toHaveAttribute('href', '/audiences/9');
    expect(notes.success).not.toHaveBeenCalled();
  });

  it('autre refus : le motif du serveur, sans liste de segments', async () => {
    await tenter({ message: 'Refus ZZ.' }, 403);
    await waitFor(() => expect(notes.error).toHaveBeenCalledWith('Refus ZZ.'));
    expect(screen.queryByRole('alert')).toBeNull();
  });

  it('réussite : le dit', async () => {
    await tenter({ ok: true }, 200);
    await waitFor(() => expect(notes.success).toHaveBeenCalledWith('Liste mise à la corbeille (elle peut en sortir).'));
  });
});

describe('sélection d’entreprises : changer l’étape et enrichir', () => {
  const toutCocher = async () => userEvent.click(await screen.findByLabelText('Sélectionner toutes les fiches affichées'));
  const fenetre = () => within(screen.getByRole('dialog'));

  it('changer l’étape : confirme avec le nombre de fiches, puis dit les refus', async () => {
    const envoi = recordPost('/crm/bulk', { updated: 0, matched: 2, unchanged: [1], refused_regressions: [{ id: 2 }] });
    await monterListe(TOUS, [envoi.handler]);
    await toutCocher();
    await userEvent.selectOptions(await screen.findByLabelText('Nouvelle étape'), 'qualifie');
    await userEvent.click(screen.getByRole('button', { name: 'Changer l’étape' }));
    expect(fenetre().getByText(/2 fiches passeront à « Qualifié »/)).toBeInTheDocument();
    expect(envoi.bodies).toHaveLength(0);
    await userEvent.click(fenetre().getByRole('button', { name: 'Changer l’étape' }));
    expect(await screen.findByText('Aucune fiche modifiée. 1 déjà à cette étape. 1 gardée : en groupe, une étape ne recule pas.')).toBeInTheDocument();
    expect(envoi.bodies).toEqual([{ entity: 'company', ids: [1, 2], action: 'set_lifecycle', params: { stage: 'qualifie' } }]);
  });

  it('enrichir : confirme avec le nombre de fiches ; annuler n’envoie rien', async () => {
    const envoi = recordPost('/companies/bulk-enrich', { queued: 2 });
    await monterListe(TOUS, [envoi.handler]);
    await toutCocher();
    await userEvent.click(screen.getByRole('button', { name: 'Enrichir' }));
    expect(fenetre().getByText(/2 fiches/)).toBeInTheDocument();
    await userEvent.click(fenetre().getByRole('button', { name: 'Annuler' }));
    expect(envoi.bodies).toHaveLength(0);
    await userEvent.click(screen.getByRole('button', { name: 'Enrichir' }));
    await userEvent.click(fenetre().getByRole('button', { name: 'Enrichir' }));
    expect(await screen.findByText('Enrichissement demandé pour 2 fiches.')).toBeInTheDocument();
    expect(envoi.bodies).toEqual([{ ids: [1, 2] }]);
  });

  it('enrichir : une fiche écartée par le serveur est dite', async () => {
    await monterListe(TOUS, [recordPost('/companies/bulk-enrich', { queued: 1 }).handler]);
    await toutCocher();
    await userEvent.click(screen.getByRole('button', { name: 'Enrichir' }));
    await userEvent.click(fenetre().getByRole('button', { name: 'Enrichir' }));
    expect(await screen.findByText('Enrichissement demandé pour 1 fiche. 1 écartée : introuvable ou protégée.')).toBeInTheDocument();
  });

  it('enrichir : une fiche enrichie il y a moins d’une heure est dite à part', async () => {
    await monterListe(TOUS, [recordPost('/companies/bulk-enrich', { queued: 1, recentes: 1 }).handler]);
    await toutCocher();
    await userEvent.click(screen.getByRole('button', { name: 'Enrichir' }));
    await userEvent.click(fenetre().getByRole('button', { name: 'Enrichir' }));
    expect(await screen.findByText('Enrichissement demandé pour 1 fiche. 1 non relancée : enrichie il y a moins d’une heure.')).toBeInTheDocument();
  });

  it('refus du serveur : dit, la sélection reste', async () => {
    await monterListe(TOUS, [recordPost('/companies/bulk-enrich', { message: 'Refus ZZ.' }, 403).handler]);
    await toutCocher();
    await userEvent.click(screen.getByRole('button', { name: 'Enrichir' }));
    await userEvent.click(fenetre().getByRole('button', { name: 'Enrichir' }));
    expect(await screen.findByText('Refus ZZ.')).toBeInTheDocument();
    expect(screen.getByText('2 sélectionnées')).toBeInTheDocument();
  });

  it('sans le droit de modifier : ni l’un ni l’autre', async () => {
    await monterListe(moi(['companies.view', 'data.export']));
    await toutCocher();
    expect(screen.getByText('2 sélectionnées')).toBeInTheDocument();
    await waitFor(() => expect(screen.queryByRole('button', { name: 'Enrichir' })).toBeNull());
    expect(screen.queryByRole('button', { name: 'Changer l’étape' })).toBeNull();
  });

  it('console fermée : pas de changement d’étape en groupe (la route n’existe pas)', async () => {
    await monterListe(TOUS, [], 'closed');
    await toutCocher();
    expect(screen.getByRole('button', { name: 'Enrichir' })).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Changer l’étape' })).toBeNull();
  });
});
