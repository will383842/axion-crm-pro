/**
 * LOT 2 — écran Contacts : tableau de la maquette validée (PR #960).
 * Colonnes : Nom, Type, Étape, Joignable, Étiquettes, Mis à jour.
 * Données fictives uniquement.
 */
import type { ReactNode } from 'react';
import { describe, it, expect, vi } from 'vitest';
import { render, screen, within } from '@testing-library/react';

vi.mock('@tanstack/react-router', () => ({
  Link: ({ children }: { children: ReactNode }) => <span>{children}</span>,
}));

const { TableContacts, joignable } = await import('@/features/contacts/TableContacts');
import type { HubCompany } from '@/features/crm-console/types';

const base: HubCompany = {
  id: 1,
  siren: null,
  denomination: 'Menuiserie Exemple',
  relation_type: 'prospect',
  lifecycle_stage: 'qualifie',
  legal_basis: null,
  city_name: null,
  department_code: null,
  size_category: null,
  email_generic: null,
  updated_at: '2026-12-11T10:00:00Z',
  tags: [],
  contacts: [],
};

describe('joignable()', () => {
  it('dit E-mail et téléphone, E-mail, Téléphone ou Aucune coordonnée', () => {
    const c = (email: string | null, phone: string | null) => ({
      ...base,
      contacts: [{ id: 1, first_name: 'A', last_name: 'B', email, phone, person_key: null }],
    });
    expect(joignable(c('a@exemple.test', '0100000000'))).toBe('E-mail et téléphone');
    expect(joignable(c('a@exemple.test', null))).toBe('E-mail');
    expect(joignable(c(null, '0100000000'))).toBe('Téléphone');
    expect(joignable(base)).toBe('Aucune coordonnée');
    expect(joignable({ ...base, email_generic: 'contact@exemple.test' })).toBe('E-mail');
  });
});

describe('TableContacts', () => {
  it('affiche les colonnes de la maquette et une ligne par fiche', () => {
    render(
      <TableContacts
        lignes={[{ ...base, tags: ['bati', 'tpe', 'x', 'y'] }]}
        orgsCochees={new Set()}
        personnesCochees={new Set()}
        onBasculerOrg={() => {}}
        onBasculerPersonne={() => {}}
      />,
    );
    for (const nom of ['Nom', 'Type', 'Étape', 'Joignable', 'Étiquettes', 'Mis à jour']) {
      expect(screen.getByRole('columnheader', { name: nom })).toBeInTheDocument();
    }
    const ligne = screen.getByRole('row', { name: /Menuiserie Exemple/ });
    expect(within(ligne).getByText('Prospects')).toBeInTheDocument();
    expect(within(ligne).getByText('Qualifié')).toBeInTheDocument();
    expect(within(ligne).getByText('Aucune coordonnée')).toBeInTheDocument();
    expect(within(ligne).getByText('+1')).toBeInTheDocument();
  });
});
