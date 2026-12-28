/**
 * LOT 4 — ACCUEIL (maquette « MAQUETTES VALIDEES » de la PR #960) : trois compteurs, « Ma journée »,
 * « Campagnes en cours », « Réponses sur 30 jours ». Aucun montant. Routes existantes seulement.
 */
import { describe, it, expect } from 'vitest';
import { screen, within } from '@testing-library/react';

import { MaJournee } from '@/features/dashboard/components/MaJournee';
import { CampagnesEnCours } from '@/features/dashboard/components/CampagnesEnCours';
import { renderScreen } from '../helpers/renderScreen';
import { DashboardPage } from '@/features/dashboard/DashboardPage';
import { CONSOLE_FEATURES_OPEN, COMPTEURS_ENVOI, FEATURES_LES_DEUX_PRODUITS, ME_FIXTURE, getJson, getStatus, handlersEnvoi } from '../msw/handlers';

const TACHES = {
  aujourdhui: '2027-01-12',
  compteurs: { a_faire: 2, aujourdhui: 2, en_retard: 0 },
  rappel_matin: false,
  data: [
    { id: 't2', titre: 'Envoyer la proposition', contexte: 'Garage Fictif', origine: 'manuelle', genre: 'tache', echeance: '2027-01-12', heure: '14:00', faite: false, faite_le: null },
    { id: 't1', titre: 'Appeler', contexte: 'Menuiserie Exemple', origine: 'manuelle', genre: 'tache', echeance: '2027-01-12', heure: '09:30', faite: false, faite_le: null },
    { id: 't3', titre: 'Déjà fait', contexte: 'Autre', origine: 'manuelle', genre: 'tache', echeance: '2027-01-12', heure: null, faite: true, faite_le: null },
    { id: 't4', titre: 'Demain', contexte: 'Autre', origine: 'manuelle', genre: 'tache', echeance: '2027-01-13', heure: null, faite: false, faite_le: null },
  ],
};
const AFFAIRES = {
  aujourdhui: '2027-01-12',
  data: [
    { id: 'a1', entreprise: 'X', entreprise_id: 1, montant: 5000, etape: 'devis', chance: 50, signature_prevue: '2027-01-05', raison_perte: null },
    { id: 'a2', entreprise: 'Y', entreprise_id: 2, montant: 900, etape: 'contacte', chance: 20, signature_prevue: '2027-02-01', raison_perte: null },
    { id: 'a3', entreprise: 'Z', entreprise_id: 3, montant: 100, etape: 'perdu', chance: 0, signature_prevue: '2026-12-01', raison_perte: 'Autre raison' },
  ],
};
const CAMPAGNE = (id: string, nom: string, statut: string, envoyes: number, total: number, reponses: number, interessees: number) => ({
  id, nom, statut, envoyes, touches: envoyes, total, reponses, reponses_interessees: interessees, etapes: 1, boites: [], version: 1, envoi_ferme: true, prochain_envoi_le: null, cree_le: '2027-01-01T00:00:00Z',
  cible: { libelle: 'L', reference: 'r', total, type: 'liste' },
});
const CAMPAGNES = {
  data: [
    CAMPAGNE('c1', 'Artisans du bâtiment', 'en_cours', 600, 1000, 12, 4),
    CAMPAGNE('c2', 'Brouillon', 'brouillon', 0, 10, 0, 0),
  ],
  meta: { total: 2, page: 1, par_page: 200, pages: 1 },
};
const COURBE = { data: [{ jour: '2027-01-10', rebonds: 0, remis: 5, reponses: 2 }, { jour: '2027-01-11', rebonds: 0, remis: 5, reponses: 3 }] };

describe('Accueil — Ma journée', () => {
  it('trois compteurs : réponses à lire, tâches du jour, affaires à relancer (échéance passée, ouvertes)', async () => {
    await renderScreen(<MaJournee envoiActif />, {
      handlers: [getJson('/crm/taches', TACHES), getJson('/crm/affaires', AFFAIRES), getJson('/envoi/compteurs', COMPTEURS_ENVOI)],
    });
    expect(await screen.findByText('7 réponses à lire')).toBeVisible();
    expect(screen.getByText('2 tâches à faire aujourd’hui')).toBeVisible();
    expect(screen.getByText('1 affaire à relancer')).toBeVisible();
    // Décision : l'en-tête reste la porte unique de « Nouvelle campagne » (#960), pas de second bouton ici.
    expect(screen.queryByRole('link', { name: 'Nouvelle campagne' })).toBeNull();
  });

  it('liste du jour triée par heure, sans tâche faite ni montant', async () => {
    const { container } = await renderScreen(<MaJournee envoiActif={false} />, {
      handlers: [getJson('/crm/taches', TACHES), getJson('/crm/affaires', AFFAIRES)],
    });
    const liste = await screen.findByRole('list', { name: 'Ma journée' });
    const lignes = within(liste).getAllByRole('listitem');
    expect(lignes).toHaveLength(2);
    expect(lignes[0]).toHaveTextContent('09:30 · Appeler · Menuiserie Exemple');
    expect(lignes[1]).toHaveTextContent('14:00 · Envoyer la proposition · Garage Fictif');
    expect(screen.queryByText(/réponses? à lire/)).toBeNull();
    expect(container.textContent).not.toMatch(/€|5\s?000/);
  });

  it('vide et erreur', async () => {
    await renderScreen(<MaJournee envoiActif={false} />, {
      handlers: [getJson('/crm/taches', { ...TACHES, data: [] }), getJson('/crm/affaires', { ...AFFAIRES, data: [] })],
    });
    expect(await screen.findByText('Rien de prévu aujourd’hui.')).toBeVisible();
  });

  it('erreur de chargement : message et bouton Réessayer', async () => {
    await renderScreen(<MaJournee envoiActif={false} />, { handlers: [getStatus('/crm/taches', 500), getJson('/crm/affaires', AFFAIRES)] });
    expect(await screen.findByRole('button', { name: /Réessayer/ })).toBeVisible();
  });
});

describe('Accueil — Campagnes en cours', () => {
  it('seulement les campagnes en cours, avec leurs chiffres, et la courbe 30 jours', async () => {
    await renderScreen(<CampagnesEnCours />, {
      handlers: [getJson('/envoi/campagnes', CAMPAGNES), getJson('/envoi/resultats/courbe', COURBE)],
    });
    const carte = await screen.findByRole('link', { name: /Artisans du bâtiment/ });
    expect(carte).toHaveAttribute('href', '/envoi/campagnes/c1');
    expect(carte).toHaveTextContent('600 / 1 000 personnes · 12 réponses · 4 intéressés');
    expect(screen.queryByText('Brouillon')).toBeNull();
    expect(await screen.findByRole('img', { name: 'Réponses sur 30 jours : 5 au total' })).toBeVisible();
  });

  it('aucune campagne en cours : état vide', async () => {
    await renderScreen(<CampagnesEnCours />, {
      handlers: [getJson('/envoi/campagnes', { ...CAMPAGNES, data: [] }), getJson('/envoi/resultats/courbe', { data: [] })],
    });
    expect(await screen.findByText('Aucune campagne en cours.')).toBeVisible();
  });

  it('courbe en erreur : message « Courbe indisponible », sans faux graphique', async () => {
    await renderScreen(<CampagnesEnCours />, {
      handlers: [getJson('/envoi/campagnes', CAMPAGNES), getStatus('/envoi/resultats/courbe', 500)],
    });
    expect(await screen.findByText('Courbe indisponible pour le moment.')).toBeVisible();
    expect(screen.queryByRole('img', { name: /Réponses sur 30 jours/ })).toBeNull();
  });
});

describe('Accueil — état d’erreur par compteur', () => {
  it('tâches en échec : le compteur le dit, jamais « 0 tâche »', async () => {
    await renderScreen(<MaJournee envoiActif={false} />, { handlers: [getStatus('/crm/taches', 500), getJson('/crm/affaires', AFFAIRES)] });
    const c = await screen.findByTestId('compteur-taches');
    expect(c).toHaveTextContent(/indisponible/i);
    expect(c).not.toHaveTextContent(/^0 /);
    expect(screen.queryByText(/0 tâche/)).toBeNull();
  });

  it('affaires en échec : le compteur le dit, pas de squelette éternel', async () => {
    await renderScreen(<MaJournee envoiActif={false} />, { handlers: [getJson('/crm/taches', TACHES), getStatus('/crm/affaires', 500)] });
    expect(await screen.findByTestId('compteur-affaires')).toHaveTextContent(/indisponible/i);
    expect(screen.getByTestId('compteur-taches')).toHaveTextContent('2 tâches à faire aujourd’hui');
  });

  it('réponses en échec : le compteur le dit', async () => {
    await renderScreen(<MaJournee envoiActif />, {
      handlers: [getJson('/crm/taches', TACHES), getJson('/crm/affaires', AFFAIRES), getStatus('/envoi/compteurs', 500)],
    });
    expect(await screen.findByTestId('compteur-reponses')).toHaveTextContent(/indisponible/i);
  });

  it('réponses : compteur masqué quand la page les montre déjà ailleurs', async () => {
    await renderScreen(<MaJournee envoiActif afficherReponses={false} />, {
      handlers: [getJson('/crm/taches', TACHES), getJson('/crm/affaires', AFFAIRES), getJson('/envoi/compteurs', COMPTEURS_ENVOI)],
    });
    await screen.findByText('2 tâches à faire aujourd’hui');
    expect(screen.queryByTestId('compteur-reponses')).toBeNull();
  });
});

describe('Accueil — montage dans DashboardPage', () => {
  const STATS = { companies_total: 10, size_distribution: {}, quality_avg: 10, quality_a_recalculer_pct: 0, period_label: '30 derniers jours' };
  const base = () => [
    getJson('/config/features', { ...FEATURES_LES_DEUX_PRODUITS, ...CONSOLE_FEATURES_OPEN }),
    getJson('/dashboard/stats', STATS),
    getJson('/audiences', { data: [], meta: { total: 0 } }),
    getJson('/crm/taches', TACHES),
    getJson('/crm/affaires', AFFAIRES),
    getJson('/envoi/campagnes', CAMPAGNES),
    getJson('/envoi/resultats/courbe', COURBE),
    ...handlersEnvoi(),
  ];

  it('avec le droit users.manage : campagnes en cours montrées', async () => {
    await renderScreen(<DashboardPage />, {
      path: '/',
      handlers: [getJson('/auth/me', { ...ME_FIXTURE, permissions: ['users.manage'] }), ...base()],
    });
    expect(await screen.findByRole('heading', { name: 'Campagnes en cours' })).toBeVisible();
  });

  it('sans le droit : ni bloc campagnes ni courbe, et aucun appel qui rendrait 403', async () => {
    let appels = 0;
    const { http, HttpResponse } = await import('msw');
    const { apiUrl } = await import('../msw/handlers');
    await renderScreen(<DashboardPage />, {
      path: '/',
      handlers: [
        getJson('/auth/me', { ...ME_FIXTURE, permissions: ['companies.view'] }),
        http.get(apiUrl('/envoi/campagnes'), () => { appels += 1; return HttpResponse.json({}, { status: 403 }); }),
        http.get(apiUrl('/envoi/resultats/courbe'), () => { appels += 1; return HttpResponse.json({}, { status: 403 }); }),
        ...base().filter((h) => !String(h.info.path).includes('/envoi/campagnes') && !String(h.info.path).includes('/envoi/resultats')),
      ],
    });
    await screen.findByRole('heading', { name: 'Ma journée' });
    await screen.findByTestId('carte-envoi-aujourdhui');
    expect(screen.queryByRole('heading', { name: 'Campagnes en cours' })).toBeNull();
    expect(screen.queryByText(/Courbe indisponible/)).toBeNull();
    expect(appels).toBe(0);
  });

  it('sans companies.view : Ma journée non montée et aucun appel à /crm/taches ni /crm/affaires', async () => {
    let appels = 0;
    const { http, HttpResponse } = await import('msw');
    const { apiUrl } = await import('../msw/handlers');
    await renderScreen(<DashboardPage />, {
      path: '/',
      handlers: [
        getJson('/auth/me', { ...ME_FIXTURE, permissions: ['users.manage'] }),
        http.get(apiUrl('/crm/taches'), () => { appels += 1; return HttpResponse.json({}, { status: 403 }); }),
        http.get(apiUrl('/crm/affaires'), () => { appels += 1; return HttpResponse.json({}, { status: 403 }); }),
        ...base().filter((h) => !String(h.info.path).includes('/crm/')),
      ],
    });
    await screen.findByTestId('carte-envoi-aujourdhui');
    await screen.findByRole('heading', { name: 'Campagnes en cours' });
    expect(screen.queryByRole('heading', { name: 'Ma journée' })).toBeNull();
    expect(screen.queryByText(/Tâches du jour : indisponible|Affaires à relancer : indisponible/)).toBeNull();
    expect(screen.queryByRole('alert')).toBeNull();
    expect(appels).toBe(0);
  });

  it('le nombre de réponses à lire n’apparaît qu’une fois, et un seul « Nouvelle campagne » au plus', async () => {
    await renderScreen(<DashboardPage />, { path: '/', handlers: [getJson('/auth/me', { ...ME_FIXTURE, permissions: ['users.manage'] }), ...base()] });
    await screen.findByText('7 réponses à traiter');
    expect(screen.queryByText('7 réponses à lire')).toBeNull();
    expect(screen.queryByRole('link', { name: 'Nouvelle campagne' })).toBeNull();
  });
});
