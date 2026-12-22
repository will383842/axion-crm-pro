/**
 * LOT 4 — ACCUEIL (maquette « MAQUETTES VALIDEES » de la PR #960) : trois compteurs, « Ma journée »,
 * « Campagnes en cours », « Réponses sur 30 jours ». Aucun montant. Routes existantes seulement.
 */
import { describe, it, expect } from 'vitest';
import { screen, within } from '@testing-library/react';

import { MaJournee } from '@/features/dashboard/components/MaJournee';
import { CampagnesEnCours } from '@/features/dashboard/components/CampagnesEnCours';
import { renderScreen } from '../helpers/renderScreen';
import { COMPTEURS_ENVOI, getJson, getStatus } from '../msw/handlers';

const TACHES = {
  aujourdhui: '2027-01-12',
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
  id, nom, statut, envoyes, total, reponses, reponses_interessees: interessees, etapes: 1, boites: [], version: 1, envoi_ferme: true, prochain_envoi_le: null, cree_le: '2027-01-01T00:00:00Z',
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
    expect(screen.getByText('2 tâches aujourd’hui')).toBeVisible();
    expect(screen.getByText('1 affaire à relancer')).toBeVisible();
    expect(screen.getByRole('link', { name: 'Nouvelle campagne' })).toHaveAttribute('href', '/envoi/campagnes/nouvelle');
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
    expect(carte).toHaveTextContent('600 sur 1 000 · 12 réponses · 4 intéressés');
    expect(screen.queryByText('Brouillon')).toBeNull();
    expect(await screen.findByRole('img', { name: 'Réponses sur 30 jours : 5 au total' })).toBeVisible();
  });

  it('aucune campagne en cours : état vide', async () => {
    await renderScreen(<CampagnesEnCours />, {
      handlers: [getJson('/envoi/campagnes', { ...CAMPAGNES, data: [] }), getJson('/envoi/resultats/courbe', { data: [] })],
    });
    expect(await screen.findByText('Aucune campagne en cours.')).toBeVisible();
  });
});
