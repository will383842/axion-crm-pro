/**
 * N13 — « PROPOSITIONS À VALIDER » (owner seul).
 *
 * Une ligne = la fiche, l'information concernée, la valeur actuelle → la
 * valeur proposée, qui la propose, et deux boutons. Ce fichier garde :
 *  - ce que montre une ligne, en mots simples (aucun code technique comme
 *    « apporteur » ou « city ») ;
 *  - que les boutons postent bien sur la bonne route ;
 *  - qu'un échec n'est pas présenté comme une file vide ;
 *  - que l'entrée du menu n'existe QUE pour le rôle owner.
 *
 * Fixtures FICTIVES (dépôt public).
 */
import { afterEach, describe, expect, it } from 'vitest';
import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

import { PropositionsPage } from '@/features/propositions/PropositionsPage';
import { estOwner } from '@/features/propositions/useEstOwner';
import { sectionsDeNavigation } from '@/components/layout/navigationSections';
import { normaliserCompteurs, LIBELLES_COMPTEUR } from '@/features/a-traiter/compteurs';
import { demoDb } from '@/demo/base';
import { handlers as handlersDemo } from '@/demo/handlers/crm/a-traiter.handlers';
import type { PropositionDemo } from '@/demo/donnees/crm/a-traiter';
import { renderScreen } from '../helpers/renderScreen';
import { dynamicGet, getJson, getStatus, recordPost } from '../msw/handlers';

const LIGNE = {
  id: 7,
  entite: 'entreprise',
  entite_id: 12,
  entreprise_id: 12,
  fiche: 'ZZ Boulangerie',
  champ: 'city',
  libelle_champ: 'Ville',
  valeur_actuelle: 'Lyon',
  valeur_proposee: 'Villeurbanne',
  origine: 'apporteur',
  recue_le: '2026-10-03T09:00:00Z',
  empreinte: 'zz-empreinte-7',
  fiche_supprimee: false,
  fiche_modifiee_depuis: false,
  champ_declare: false,
};

const FILE = { data: [LIGNE], meta: { total: 1, per_page: 25, page: 1 } };

function texte(): string {
  return document.body.textContent ?? '';
}

describe('Propositions à valider', () => {
  it('une ligne dit la fiche, l’information, l’actuelle → la proposée, et qui propose', async () => {
    await renderScreen(<PropositionsPage />, {
      path: '/console/propositions',
      consoleFeatures: 'open',
      handlers: [getJson('/crm/propositions', FILE)],
    });

    await waitFor(() => expect(texte()).toContain('ZZ Boulangerie'));
    expect(texte()).toContain('Ville');
    expect(texte()).toContain('Lyon');
    expect(texte()).toContain('Villeurbanne');
    expect(texte()).toContain('Un apporteur d’affaires');
    expect(texte()).toContain('1 proposition à valider');
    // Pas de jargon technique à l'écran.
    // (« Proposé par un apporteur » est l'étiquette voulue par V3-07 : seule occurrence autorisée.)
    expect(texte()).not.toMatch(/\bcity\b|(?<!Proposé par un )\bapporteur\b(?! d)/);
    expect(texte()).toContain('Proposé par un apporteur');
    expect(screen.getByRole('button', { name: /Accepter : Ville de ZZ Boulangerie/ })).toBeTruthy();
    expect(screen.getByRole('button', { name: /Refuser : Ville de ZZ Boulangerie/ })).toBeTruthy();
  });

  it('numéro opposé : jamais montré, et seul « Refuser » reste si c’est la valeur proposée', async () => {
    const tel = { ...LIGNE, champ: 'phone', libelle_champ: 'Téléphone' };
    await renderScreen(<PropositionsPage />, {
      path: '/console/propositions',
      consoleFeatures: 'open',
      handlers: [getJson('/crm/propositions', { data: [
        { ...tel, id: 8, fiche: 'ZZ Un', valeur_actuelle: '+33100000099', valeur_proposee: null, numeros_opposes: ['proposee'] },
        { ...tel, id: 9, fiche: 'ZZ Deux', valeur_actuelle: null, valeur_proposee: '+33100000099', numeros_opposes: ['actuelle'] },
      ], meta: { total: 2, per_page: 25, page: 1 } })],
    });
    expect(await screen.findAllByText(/numéro opposé, non montré/)).toHaveLength(2);
    expect(texte()).not.toContain('(vide)');
    expect(texte()).toContain('vous pouvez seulement refuser la proposition');
    expect(screen.queryByRole('button', { name: /Accepter : Téléphone de ZZ Un/ })).toBeNull();
    expect(screen.getByRole('button', { name: /Refuser : Téléphone de ZZ Un/ })).toBeTruthy();
    expect(screen.getByRole('button', { name: /Accepter : Téléphone de ZZ Deux/ })).toBeTruthy();
  });

  it('Accepter et Refuser postent sur la route de la proposition', async () => {
    const accepter = recordPost('/crm/propositions/7/accepter', { id: 7, statut: 'acceptee' });
    const refuser = recordPost('/crm/propositions/7/refuser', { id: 7, statut: 'refusee' });
    await renderScreen(<PropositionsPage />, {
      path: '/console/propositions',
      consoleFeatures: 'open',
      handlers: [getJson('/crm/propositions', FILE), accepter.handler, refuser.handler],
    });

    const user = userEvent.setup();
    await user.click(await screen.findByRole('button', { name: /Accepter :/ }));
    await waitFor(() => expect(accepter.bodies).toHaveLength(1));
    // L'empreinte de ce qui est affiché part avec l'acceptation : le serveur
    // refuse d'écrire si la fiche a changé depuis.
    expect(accepter.bodies[0]).toEqual({ empreinte: 'zz-empreinte-7' });
    await user.click(await screen.findByRole('button', { name: /Refuser :/ }));
    await waitFor(() => expect(refuser.bodies).toHaveLength(1));
  });

  it('une fiche à la corbeille : dit pourquoi, et ne propose que Refuser', async () => {
    const ligne = { ...LIGNE, fiche: null, empreinte: null, fiche_supprimee: true };
    await renderScreen(<PropositionsPage />, {
      path: '/console/propositions',
      consoleFeatures: 'open',
      handlers: [getJson('/crm/propositions', { ...FILE, data: [ligne] })],
    });

    await waitFor(() => expect(texte()).toContain('Cette fiche est à la corbeille'));
    expect(screen.queryByRole('button', { name: /Accepter :/ })).toBeNull();
    expect(screen.getByRole('button', { name: /Refuser :/ })).toBeTruthy();
  });

  it('signale une fiche modifiée depuis la proposition, et un champ déclaré par la personne', async () => {
    const ligne = { ...LIGNE, fiche_modifiee_depuis: true, champ_declare: true };
    await renderScreen(<PropositionsPage />, {
      path: '/console/propositions',
      consoleFeatures: 'open',
      handlers: [getJson('/crm/propositions', { ...FILE, data: [ligne] })],
    });

    await waitFor(() => expect(texte()).toContain('ZZ Boulangerie'));
    expect(texte()).toContain('La fiche a changé depuis cette proposition');
    expect(texte()).toContain('Information déclarée par la personne elle-même');
  });

  it('une page devenue vide après des décisions revient à la dernière page existante', async () => {
    const lignes = Array.from({ length: 25 }, (_, i) => ({ ...LIGNE, id: 100 + i, fiche: `ZZ Fiche ${i}` }));
    const file = dynamicGet('/crm/propositions', (_appel, url) =>
      url.searchParams.get('page') === '2'
        ? { data: [], meta: { total: 25, per_page: 25, page: 2 } }
        : { data: lignes, meta: { total: 26, per_page: 25, page: 1 } },
    );
    await renderScreen(<PropositionsPage />, {
      path: '/console/propositions',
      consoleFeatures: 'open',
      handlers: [file.handler],
    });

    const user = userEvent.setup();
    await user.click(await screen.findByRole('button', { name: 'Page suivante' }));
    await waitFor(() => expect(file.urls.some((u) => u.includes('page=2'))).toBe(true));
    await waitFor(() => expect(texte()).toContain('ZZ Fiche 0'));
    expect(texte()).not.toContain('Aucune proposition à valider');
  });

  it('un refus du serveur n’est pas présenté comme une file vide', async () => {
    await renderScreen(<PropositionsPage />, {
      path: '/console/propositions',
      consoleFeatures: 'open',
      handlers: [getStatus('/crm/propositions', 403)],
    });

    await waitFor(() => expect(texte()).not.toContain('Chargement'));
    await waitFor(() => expect(texte()).not.toContain('Aucune proposition à valider'));
  });

  // V1-30 : plus d'entrée de menu « Propositions à valider » ; elles sont un onglet de « À traiter », réservé au rôle
  // owner (refus de droit testé dans `ATraiterPage.test.tsx`). Le menu garde UNE entrée « À traiter » pour tous.
  it('le menu n’a plus d’entrée propre aux propositions ; l’onglet reste réservé au rôle owner', () => {
    const features = { console_v2: true, universes: { business: true, vivier: false } };
    const entrees = (owner: boolean) =>
      sectionsDeNavigation(features, owner)
        .flatMap((s) => s.items)
        .map((i) => i.label);

    expect(entrees(true)).not.toContain('Propositions à valider');
    expect(entrees(true)).toContain('À traiter');
    expect(entrees(false)).toContain('À traiter');
    expect(estOwner({ roles: ['owner'] })).toBe(true);
    expect(estOwner({ roles: ['admin'] })).toBe(false);
    expect(estOwner(undefined)).toBe(false);
  });

  it('le compteur : absent si le serveur ne l’envoie pas, null pour un autre rôle', () => {
    expect(normaliserCompteurs({ doublons: 1, a_rattacher: 2 })).toEqual({ doublons: 1, a_rattacher: 2 });
    expect(normaliserCompteurs({ doublons: 1, a_rattacher: 2, propositions: null })).toEqual({
      doublons: 1,
      a_rattacher: 2,
      propositions: null,
    });
    expect(normaliserCompteurs({ doublons: 0, a_rattacher: 0, propositions: 3 }).propositions).toBe(3);
    expect(LIBELLES_COMPTEUR.propositions(1)).toBe('1 proposition à valider');
  });
});

describe('Propositions à valider avec le faux serveur de démo (DM1-ATR)', () => {
  afterEach(() => demoDb.reinitialiser());

  it('accepter écrit dans la fiche, refuser la laisse telle quelle, et la file se vide d’autant', async () => {
    await renderScreen(<PropositionsPage />, {
      path: '/console/propositions',
      consoleFeatures: 'open',
      handlers: handlersDemo,
    });
    const user = userEvent.setup();
    const boutons = await screen.findAllByRole('button', { name: /^Accepter :/ });
    expect(boutons).toHaveLength(4);
    await waitFor(() => expect(texte()).toContain('4 propositions à valider'));

    // Les deux premières propositions de la démo : la ville des Tilleuls, puis un téléphone.
    const propositions = demoDb.zone<PropositionDemo>('a-traiter', 'propositions').tous();
    const [acceptee, refusee] = propositions;
    expect(acceptee?.champ).toBe('city');
    expect(refusee?.champ).toBe('phone');
    const villeAvant = demoDb.entreprises.trouver(acceptee!.entite_id)?.city;
    const ficheRefuseeAvant = { ...demoDb.entreprises.trouver(refusee!.entite_id)! };
    expect(villeAvant).not.toBe('Villeurbanne');

    await user.click(boutons[0]!);
    await waitFor(() => expect(texte()).toContain('3 propositions à valider'));
    // Accepter ÉCRIT la valeur proposée dans la fiche.
    expect(demoDb.entreprises.trouver(acceptee!.entite_id)?.city).toBe('Villeurbanne');

    await user.click((await screen.findAllByRole('button', { name: /^Refuser :/ }))[0]!);
    await waitFor(() => expect(texte()).toContain('2 propositions à valider'));
    // Refuser laisse la fiche TELLE QUELLE (le téléphone proposé n'y est pas écrit).
    expect(demoDb.entreprises.trouver(refusee!.entite_id)).toEqual(ficheRefuseeAvant);
    expect(demoDb.entreprises.trouver(refusee!.entite_id)?.phone).not.toBe(refusee!.valeur_proposee);
    expect(demoDb.zone<PropositionDemo>('a-traiter', 'propositions').trouver(refusee!.id)?.statut).toBe('refusee');
  });
});
