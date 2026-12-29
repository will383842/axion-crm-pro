/** Sans nom reçu, le titre est court ; la référence entière reste sur la fiche. La date vient du site. Données fictives. */
import { describe, expect, it } from 'vitest';
import { screen } from '@testing-library/react';

import { ApporteurFichePage } from '@/features/apporteurs/ApporteurFichePage';
import { nomOuReference } from '@/features/apporteurs/nomApporteur';
import { renderScreen } from '../helpers/renderScreen';
import { getJson } from '../msw/handlers';

const REF = 'site:apporteur:00000000-0000-4000-8000-000000000001';

describe('apporteur sans nom reçu', () => {
  it('« Apporteur » et huit signes, jamais la référence entière en titre', () => {
    expect(nomOuReference({ reference_externe: REF })).toBe('Apporteur 00000000');
    expect(nomOuReference({ reference_externe: 'abcdefgh-ijkl' })).toBe('Apporteur abcdefgh');
    expect(nomOuReference({ reference_externe: REF, prenom: 'Zz', nom: 'TEST' })).toBe('Zz TEST');
  });

  it('la fiche : titre court, référence entière, « Envoyé par le site le »', async () => {
    const fiche = { id: '1', reference_externe: REF, type: 'societe', statut: 'actif', contrat_signe_le: '2026-01-10', contrat_fin_le: null, emis_le: '2026-12-01T10:00:00Z', derniere_synchro_le: '2026-12-01T10:00:05Z', cree_le: '2026-12-01T10:00:05Z' };
    await renderScreen(<ApporteurFichePage />, { path: '/apporteurs/$apporteurId', url: '/apporteurs/1', consoleFeatures: 'open', handlers: [getJson('/crm/reseau-apporteurs/1', { data: fiche })] });
    expect(await screen.findByRole('heading', { name: 'Apporteur 00000000' })).toBeVisible();
    expect(screen.getByText(REF)).toBeVisible();
    expect(screen.getByText('Envoyé par le site le')).toBeVisible();
    expect(document.body.textContent).not.toContain('Partners le');
  });
});
