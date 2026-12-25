/**
 * LOT 2 — écran Contacts : tableau de la maquette validée (PR #960).
 * Colonnes : Nom, Type, Étape, Joignable, Étiquettes, Mis à jour.
 * Données fictives uniquement.
 */
import type { ReactNode } from 'react';
import { describe, it, expect, vi } from 'vitest';
import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

// Le lien garde sa destination : le test vérifie la fiche visée, pas un simple texte.
vi.mock('@tanstack/react-router', () => ({
  Link: ({ children, params }: { children: ReactNode; params?: { personKey: string } }) => (
    <a href={`/console/personnes/${params?.personKey ?? ''}`}>{children}</a>
  ),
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

const personne = (id: number, prenom: string, cle: string | null) => ({
  id,
  first_name: prenom,
  last_name: 'Exemple',
  email: null,
  phone: null,
  person_key: cle,
});

function monter(lignes: HubCompany[], surOrg = vi.fn(), surPersonne = vi.fn(), orgs = new Set<number>(), personnes = new Set<number>()) {
  render(
    <TableContacts lignes={lignes} orgsCochees={orgs} personnesCochees={personnes} onBasculerOrg={surOrg} onBasculerPersonne={surPersonne} />,
  );
}

describe('TableContacts — information conservée', () => {
  it('la ville de l’entreprise reste affichée dans la ligne', () => {
    monter([{ ...base, city_name: 'Grenoble' }]);
    expect(within(screen.getByRole('row', { name: /Menuiserie Exemple/ })).getByText('Grenoble')).toBeInTheDocument();
  });

  it('sans ville : rien d’inventé', () => {
    monter([base]);
    expect(screen.queryByText('null')).toBeNull();
    expect(screen.queryByText('—', { selector: '[data-ville]' })).toBeNull();
  });
});

describe('TableContacts — cases à cocher et fiche personne', () => {
  it('cocher l’organisation appelle onBasculerOrg(id)', async () => {
    const surOrg = vi.fn();
    monter([base], surOrg);
    await userEvent.click(screen.getByRole('checkbox', { name: 'Cocher l’organisation Menuiserie Exemple' }));
    expect(surOrg).toHaveBeenCalledWith(1);
  });

  it('cocher une personne appelle onBasculerPersonne(id) ; l’état coché est reflété', async () => {
    const surPersonne = vi.fn();
    monter([{ ...base, contacts: [personne(7, 'Alice', 'k-alice')] }], vi.fn(), surPersonne, new Set(), new Set([7]));
    const case_ = screen.getByRole('checkbox', { name: 'Cocher Alice Exemple' });
    expect(case_).toBeChecked();
    await userEvent.click(case_);
    expect(surPersonne).toHaveBeenCalledWith(7);
  });

  it('lien vers la fiche personne quand person_key existe, texte seul sinon', () => {
    monter([{ ...base, contacts: [personne(7, 'Alice', 'k-alice'), personne(8, 'Bruno', null)] }]);
    expect(screen.getByRole('link', { name: 'Alice Exemple' })).toHaveAttribute('href', '/console/personnes/k-alice');
    expect(screen.queryByRole('link', { name: 'Bruno Exemple' })).toBeNull();
    expect(screen.getByText('Bruno Exemple')).toBeInTheDocument();
  });

  it('au-delà de 3 personnes : 3 affichées et « +N autre(s) » dit le reste', () => {
    monter([{ ...base, contacts: [1, 2, 3, 4, 5].map((i) => personne(i, `P${i}`, null)) }]);
    expect(screen.getAllByRole('checkbox', { name: /^Cocher P/ })).toHaveLength(3);
    expect(screen.getByText('+2 autres')).toBeInTheDocument();
  });

  it('exactement 4 personnes : « +1 autre » au singulier', () => {
    monter([{ ...base, contacts: [1, 2, 3, 4].map((i) => personne(i, `P${i}`, null)) }]);
    expect(screen.getByText('+1 autre')).toBeInTheDocument();
  });
});

describe('TableContacts — accessibilité', () => {
  it('la ligne n’a pas d’aria-label (il écraserait son contenu) : son nom vient de son contenu', () => {
    monter([{ ...base, contacts: [personne(7, 'Alice', 'k-alice')] }]);
    const ligne = screen.getByRole('row', { name: /Menuiserie Exemple/ });
    expect(ligne).not.toHaveAttribute('aria-label');
    expect(ligne).toHaveAccessibleName(/Alice Exemple/);
  });

  it('la case d’une personne a un vrai <label>, hors du lien', () => {
    monter([{ ...base, contacts: [personne(7, 'Alice', 'k-alice')] }]);
    const case_ = screen.getByRole('checkbox', { name: 'Cocher Alice Exemple' });
    expect((case_ as HTMLInputElement).labels).toHaveLength(1);
    expect(screen.getByRole('link', { name: 'Alice Exemple' }).closest('label')).toBeNull();
  });
});
