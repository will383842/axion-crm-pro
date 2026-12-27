/**
 * Recette V1-V2 du 27/12 : F2 (« Joignable » suit les oppositions d'adresse) et F7 (consigne à qui ne peut pas enregistrer un refus).
 * Données fictives.
 */
import { describe, expect, it } from 'vitest';
import { screen } from '@testing-library/react';
import { ContactsListPage } from '@/features/contacts/ContactsListPage';
import { joignable } from '@/features/contacts/TableContacts';
import { CanauxFiche } from '@/features/crm-console/fiche/CanauxFiche';
import { libelleContactabilite } from '@/features/federations/libelles';
import type { CanalFiche } from '@/features/contacts/ajout-rapide/types';
import type { HubCompany } from '@/features/crm-console/types';
import { renderScreen } from '../helpers/renderScreen';
import { getJson } from '../msw/handlers';

const fiche = (etat_email: 'ouvert' | 'oppose' | 'inconnu', phone: string | null = null): HubCompany => ({
  id: 1, siren: null, denomination: 'ZZ', relation_type: 'prospect', lifecycle_stage: 'nouveau', legal_basis: null, city_name: null,
  department_code: null, size_category: null, email_generic: 'contact@example.test', etat_email, updated_at: null, tags: [],
  contacts: [{ id: 1, first_name: 'A', last_name: 'B', email: null, phone, person_key: null, etat_telephone: 'ouvert' }],
});

describe('F2 — colonne « Joignable »', () => {
  it('ne dit jamais « E-mail » d’une adresse opposée ou au refus illisible', () => {
    expect(joignable(fiche('ouvert'))).toBe('E-mail');
    expect(joignable(fiche('oppose'))).toBe('E-mail interdit');
    expect(joignable(fiche('inconnu'))).toBe('Oppositions illisibles');
    expect(joignable(fiche('oppose', '0199000000'))).toBe('Téléphone');
    expect(joignable(fiche('ouvert', '0199000000'))).toBe('E-mail et téléphone');
    expect(joignable(fiche('inconnu', '0199000000'))).toBe('Téléphone ; oppositions e-mail illisibles');
  });
});

it('F2 — liste des personnes : « e-mail interdit » coupe le lien « mailto: », même sans opposition d’adresse', async () => {
  const data = [
    { id: 1, last_name: 'ZZ INTERDIT', email: 'interdit@example.test', joignabilite: 'email_interdit' },
    { id: 2, last_name: 'ZZ LIBRE', email: 'libre@example.test', joignabilite: 'email_valide' },
  ];
  await renderScreen(<ContactsListPage />, { path: '/contacts', handlers: [getJson('/contacts', { data, meta: { total: 2 } })] });
  expect((await screen.findByText('libre@example.test')).closest('a')).toHaveAttribute('href', 'mailto:libre@example.test');
  expect(screen.getByText('interdit@example.test').closest('a')).not.toHaveAttribute('href');
});

it('F2 — fédération : « E-mail vérifié » cède au refus', () => {
  expect(libelleContactabilite({ contactabilite: 'email_verifie', etat_email: 'ouvert' })).toBe('E-mail vérifié');
  expect(libelleContactabilite({ contactabilite: 'email_verifie', etat_email: 'oppose' })).toBe('E-mail interdit');
  expect(libelleContactabilite({ contactabilite: 'aucun_contact', etat_email: 'oppose' })).toBe('Aucun contact');
});

const canal = (canalNom: CanalFiche['canal'], etat: CanalFiche['etat'], ecartable: CanalFiche['ecartable']): CanalFiche =>
  ({ canal: canalNom, valeur: 'x', etat, motifs: etat === 'oppose' ? ['registre'] : [], ecartable });
const CONSIGNE = /Votre compte ne peut pas enregistrer un refus.*transmettez-le tout de suite au propriétaire/;
const monter = async (canaux: CanalFiche[], peutEcarter: boolean) => {
  await renderScreen(<CanauxFiche personKey="p" canauxFiche={canaux} peutEcarter={peutEcarter} consigne={!peutEcarter} />, { path: '/x', handlers: [getJson('/crm/persons/p/canaux', { canaux, generique: null })] });
  await screen.findByText('Appel');
};

describe('F7 — « ne m’appelez plus » entendu par un collaborateur', () => {
  it('sans le droit : aucune mise à l’écart, mais la consigne', async () => {
    await monter([canal('email', 'ouvert', 'email'), canal('appel', 'ouvert', 'telephone')], false);
    expect(screen.getByText(CONSIGNE)).toBeVisible();
    expect(screen.queryByRole('button', { name: /à l’écart/ })).toBeNull();
  });
  it('avec le droit : les boutons, pas la consigne', async () => {
    await monter([canal('appel', 'ouvert', 'telephone')], true);
    expect(screen.getByRole('button', { name: /Mettre le téléphone à l’écart/ })).toBeVisible();
    expect(screen.queryByText(CONSIGNE)).toBeNull();
  });
  it('tout est déjà refusé : rien à transmettre', async () => {
    await monter([canal('appel', 'oppose', 'telephone')], false);
    expect(screen.queryByText(CONSIGNE)).toBeNull();
  });
});
