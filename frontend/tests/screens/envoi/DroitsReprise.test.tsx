/**
 * Reprises : l'écran ne promet pas un geste que le compte n'a pas le droit de faire.
 *  - hôte suspendu : la reprise est réservée à l'opérateur de la plateforme ;
 *  - séquence mise en pause par qui ne peut pas la reprendre : on le dit avant.
 */
import { beforeEach, describe, expect, it } from 'vitest';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse, type HttpHandler } from 'msw';

import { demoDb } from '@/demo/base';
import { handlers } from '@/demo/handlers';
import { HotesSurveilles } from '@/features/envoi/pilotage/composants/HotesSurveilles';
import { SequencePage } from '@/features/envoi/sequences/SequencePage';
import { renderScreen } from '../../helpers/renderScreen';

const api = (chemin: string) => `https://api.localhost/api/v1${chemin}`;
const json = (chemin: string, corps: object) => http.get(api(chemin), () => HttpResponse.json(corps));
const moi = (...permissions: string[]): HttpHandler => json('/auth/me', { roles: [], permissions });
const ADMIN = moi('users.manage', 'companies.view');
const PROPRIO = moi('users.manage', 'companies.view', 'workspaces.manage');

beforeEach(() => demoDb.reinitialiser());

describe('Hôtes surveillés — droit d’opérateur', () => {
  const hote = { id: '7', hote: 'suspendu.example', liste_statut: 'non_liste', liste_detail: null, liste_controle_le: '2026-12-28T09:00:00Z', suspendu_le: '2026-12-27T09:00:00Z',
    suspension_motif: 'x', sonde_statut: 'joignable', sonde_detail: null, sonde_controle_le: null, repris_le: null, reprise_possible: true };

  it('propriétaire sans ce droit : pas de bouton « Reprendre », et la raison', async () => {
    await renderScreen(<HotesSurveilles />, { path: '/x', handlers: [PROPRIO, json('/envoi/liens/hotes', { surveillance_active: true, sonde_active: true, peut_reprendre: false, data: [hote] })] });
    expect(await screen.findByText('La reprise d’un hôte suspendu est réservée à l’opérateur de la plateforme.')).toBeVisible();
    expect(screen.queryByRole('button', { name: /Reprendre/ })).toBeNull();
  });
});

describe('Séquence — texte de la mise en pause', () => {
  const ouvrir = async (droits: HttpHandler) => {
    await renderScreen(<SequencePage />, { path: '/envoi/sequences/$sequenceId', url: '/envoi/sequences/seq-01', handlers: [droits, ...handlers] });
    await userEvent.setup().click(await screen.findByRole('button', { name: 'Mettre en pause' }));
    return within(await screen.findByRole('dialog'));
  };

  it('sans le droit de reprise : seul le propriétaire pourra reprendre', async () => {
    const dialogue = await ouvrir(ADMIN);
    expect(dialogue.getByText(/Rien n’est perdu : seul le propriétaire de l’espace pourra la reprendre\./)).toBeInTheDocument();
  });

  it('avec le droit de reprise : la reprise est possible ensuite', async () => {
    const dialogue = await ouvrir(PROPRIO);
    expect(dialogue.getByText(/Rien n’est perdu : la reprise est possible ensuite\./)).toBeInTheDocument();
  });
});
