/** État d'un passage de collecte : une phrase simple, jamais « Arrêté à la main » quand personne n'a rien arrêté, jamais un code brut. Fixtures FICTIVES. */
import { describe, it, expect } from 'vitest';
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

import { PassagesPage } from '@/features/collecte/PassagesPage';
import { SiteDetailPage } from '@/features/collecte/sites/SiteDetailPage';
import { etatDuPassage, phraseMotif } from '@/features/collecte/motifs';
import { LIBELLE_ISSUE } from '@/features/collecte/types';
import { renderScreen } from '../helpers/renderScreen';
import { getJson } from '../msw/handlers';

const SITE = '11111111-1111-4111-8111-111111111111';
const passage = (issue: string, motif: string | null) => ({ id: `p-${issue}`, systeme: 'sites', recette_version: 1, mode: 'reel', moteur: 'http', declencheur: 'planifie', debut_le: '2027-01-10T10:00:00Z', fin_le: null, issue, compteurs: null, motif_arret: motif });
const OCCUPES = { data: [passage('arrete_manuel', 'lecture_en_cours'), passage('pause', 'lecture_en_cours')] };
const moi = getJson('/auth/me', { roles: ['owner'], permissions: ['scraping.view', 'scraping.run', 'scraping.config', 'companies.view'] });

function attendrePhrases(texte: string | null) {
  expect(texte).toContain('Pas lancé : une autre lecture de ce site était en cours');
  expect(texte).toContain('En pause : une autre lecture de ce site était en cours');
  expect(texte).not.toMatch(/lecture_en_cours|Arrêté à la main/);
}

describe('état d’un passage de collecte', () => {
  it('verrou occupé : dit en français dans la page des passages', async () => {
    await renderScreen(<PassagesPage siteId={SITE} reelOuvert />, { path: '/collecte/sites/x', handlers: [moi, getJson(`/collecte/sites/${SITE}/passages`, OCCUPES)] });
    await screen.findByTestId('passage-p-pause');
    attendrePhrases(screen.getByRole('table').textContent);
  });

  it('verrou occupé : dit en français dans l’onglet Passages du site', async () => {
    await renderScreen(<SiteDetailPage />, {
      path: '/collecte/sites/$siteId', url: `/collecte/sites/${SITE}`,
      handlers: [
        moi,
        getJson(`/collecte/sites/${SITE}/passages`, OCCUPES),
        getJson(`/collecte/sites/${SITE}`, { data: { id: SITE, domaine: 'exemple.test', nom: null, statut: 'actif', jours: [1], plage_horaire: '09:00-19:00' } }),
      ],
    });
    await userEvent.setup().click(await screen.findByRole('tab', { name: 'Passages' }));
    attendrePhrases((await screen.findByRole('table')).textContent);
  });

  it('un vrai arrêt à la main reste « Arrêté à la main » ; un refus avant lecture dit sa raison', () => {
    expect(etatDuPassage(LIBELLE_ISSUE, 'arrete_manuel', 'arret_demande')).toBe('Arrêté à la main');
    expect(etatDuPassage(LIBELLE_ISSUE, 'arrete_manuel', null)).toBe('Arrêté à la main');
    expect(etatDuPassage(LIBELLE_ISSUE, 'arrete_manuel', 'interrupteur_ferme')).toBe('Pas lancé : la collecte est éteinte par son interrupteur');
    expect(etatDuPassage(LIBELLE_ISSUE, 'pause', 'pause_demandee')).toBe('En pause');
    expect(etatDuPassage(LIBELLE_ISSUE, 'pause', 'arret_serveur')).toBe('En pause : le serveur s’est arrêté, la reprise lira la suite');
    expect(etatDuPassage(LIBELLE_ISSUE, 'pause', 'verrou_perdu')).toBe('En pause : une autre lecture de ce site a pris la suite');
  });

  it('un motif déjà dit par l’état n’est pas répété, un motif inconnu reste visible', () => {
    expect(etatDuPassage(LIBELLE_ISSUE, 'pause', 'plafond_jour')).toBe('En pause : nombre de pages du jour atteint, la reprise lira la suite un autre jour');
    expect(etatDuPassage(LIBELLE_ISSUE, 'arrete_plafond_jour', 'plafond_jour')).toBe('Arrêté : plafond du jour');
    expect(etatDuPassage(LIBELLE_ISSUE, 'arrete_refus_site', 'http_403')).toBe('Arrêté : site refusé (le site a refusé l’accès)');
    expect(etatDuPassage(LIBELLE_ISSUE, 'reussi', 'disparitions_non_marquees:robots')).toBe('Réussi (fiches disparues non signalées : lecture incomplète)');
    expect(phraseMotif('disparitions_non_marquees:chute_anormale')).toBe('fiches disparues non signalées : trop de fiches ont disparu d’un coup, à vérifier sur le site');
    expect(phraseMotif('disparitions_non_marquees:fiches_rejetees')).toBe('fiches disparues non signalées : des fiches lues n’ont pas pu être enregistrées');
    expect(phraseMotif('code de sortie 1')).toBe('code de sortie 1');
    expect(etatDuPassage(LIBELLE_ISSUE, 'nouvelle', null)).toBe('nouvelle');
  });
});
