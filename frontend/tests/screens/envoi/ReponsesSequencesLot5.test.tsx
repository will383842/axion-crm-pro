/**
 * CRM2 lot 5 — Réponses et Relances automatiques, mots de la maquette validée :
 * états de l'écran Réponses, phrase d'en-tête des relances. Aucun envoi réel.
 */
import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import { screen } from '@testing-library/react';
import { ReponsesPage } from '@/features/envoi/reponses/ReponsesPage';
import { SequencesPage } from '@/features/envoi/sequences/SequencesPage';
import { handlers as handlersReponses } from '@/demo/handlers/envoi/reponses.handlers';
import { handlers as handlersSequences } from '@/demo/handlers/envoi/sequences.handlers';
import { demoDb } from '@/demo/base';
import { definirEtatForce } from '@/demo/outils';
import { renderScreen } from '../../helpers/renderScreen';

const reponses = () => renderScreen(<ReponsesPage />, { path: '/envoi/reponses', url: '/envoi/reponses', handlers: handlersReponses });

beforeEach(() => {
  demoDb.reinitialiser();
  definirEtatForce(null);
});
afterEach(() => definirEtatForce(null));

describe('Réponses (lot 5) — états', () => {
  it('chargement : « Chargement des réponses… »', async () => {
    await reponses();
    expect(screen.getByRole('status', { name: 'Chargement des réponses…' })).toHaveTextContent('Chargement des réponses…');
  });

  it('erreur : une seule alerte (un seul message, via le contexte) et Réessayer', async () => {
    definirEtatForce('erreur');
    await reponses();
    expect(await screen.findByRole('alert')).toHaveTextContent(/les réponses/);
    expect(screen.getAllByRole('alert')).toHaveLength(1);
    expect(screen.queryByText(/Erreur : les réponses n’ont pas pu être relevées/)).toBeNull();
    expect(screen.getByRole('button', { name: /Réessayer/ })).toBeInTheDocument();
  });

  it('vide : « Aucune réponse à traiter. »', async () => {
    definirEtatForce('vide');
    await reponses();
    expect(await screen.findByRole('heading', { name: 'Aucune réponse à traiter' })).toBeInTheDocument();
  });
});

describe('Relances automatiques (lot 5)', () => {
  it('dit qu’elles sont créées à la programmation d’une campagne (1 à 3 messages)', async () => {
    await renderScreen(<SequencesPage />, { path: '/envoi/sequences', url: '/envoi/sequences', handlers: handlersSequences, landingRoutes: ['/envoi/sequences/$sequenceId'] });
    expect(await screen.findByText(/Créées à la programmation d’une campagne \(1 à 3 messages\)\./)).toBeInTheDocument();
  });
});
