/** Listes : la colonne « Dernier message » avec et sans envoi, envoi fermé, lecture en panne. Données FICTIVES. */
import { describe, expect, it } from 'vitest';
import { screen } from '@testing-library/react';
import { ContactsListPage } from '@/features/contacts/ContactsListPage';
import { CompanyRow } from '@/features/companies/components/CompanyRow';
import { TableContacts } from '@/features/contacts/TableContacts';
import type { HubCompany } from '@/features/crm-console/types';
import { renderScreen } from '../helpers/renderScreen';
import { FEATURES_LES_DEUX_PRODUITS, getJson } from '../msw/handlers';

const MESSAGE = { date: '2026-11-05T10:00:00+00:00', campagne: 'Campagne ZZ', resultat: 'repondu' } as const;
const PANNE = /Les envois n’ont pas pu être lus/;

const liste = (meta: object, ...messages: unknown[]) =>
  getJson('/contacts', {
    data: messages.map((dernier_message, i) => ({ id: i + 1, last_name: `ZZ ${i + 1}`, dernier_message })),
    meta: { total: messages.length, per_page: 50, current_page: 1, last_page: 1, ...meta },
  });
const monter = (...handlers: ReturnType<typeof getJson>[]) =>
  renderScreen(<ContactsListPage />, { path: '/contacts', handlers });

describe('liste Contacts : « Dernier message »', () => {
  it('date, résultat et campagne ; « Aucun envoi » sinon', async () => {
    await monter(getJson('/config/features', FEATURES_LES_DEUX_PRODUITS), liste({}, MESSAGE, null));
    expect(await screen.findByText('5 nov. 2026 · A répondu')).toBeInTheDocument();
    expect(screen.getByText('Campagne ZZ')).toBeInTheDocument();
    expect(screen.getByText('Aucun envoi')).toBeInTheDocument();
    expect(screen.getByText('Dernier message', { selector: 'div' })).toBeInTheDocument();
  });

  it('lecture en panne : dite, jamais « Aucun envoi »', async () => {
    await monter(getJson('/config/features', FEATURES_LES_DEUX_PRODUITS), liste({ sollicitations_illisibles: true }, null));
    expect(await screen.findByRole('alert')).toHaveTextContent(PANNE);
    expect(screen.getByText('Non lu')).toBeInTheDocument();
    expect(screen.queryByText('Aucun envoi')).toBeNull();
  });

  it('envoi absent de l’espace : pas de colonne', async () => {
    await monter(liste({}, null));
    expect(await screen.findByText('ZZ 1')).toBeInTheDocument();
    expect(screen.queryByText('Dernier message')).toBeNull();
    expect(screen.queryByText('Aucun envoi')).toBeNull();
  });
});

describe('lignes des listes Entreprises et Contacts de la console', () => {
  const fiche: HubCompany = {
    id: 1, siren: null, denomination: 'ZZ Atelier', relation_type: 'prospect', lifecycle_stage: 'nouveau', legal_basis: null,
    city_name: null, department_code: null, size_category: null, email_generic: null, updated_at: null, tags: [], contacts: [], dernier_message: MESSAGE,
  };
  const table = (props: object) => (
    <TableContacts lignes={[fiche]} orgsCochees={new Set()} personnesCochees={new Set()} onBasculerOrg={() => {}} onBasculerPersonne={() => {}} {...props} />
  );

  it('Contacts (console) : colonne montrée seulement quand elle est demandée', async () => {
    await renderScreen(table({ avecDernierMessage: true }), { path: '/console/contacts', landingRoutes: ['/companies/$companyId'] });
    expect(screen.getByRole('columnheader', { name: 'Dernier message' })).toBeInTheDocument();
    expect(screen.getByText('5 nov. 2026 · A répondu')).toBeInTheDocument();
  });

  it('Entreprises : la cellule suit la même règle', async () => {
    await renderScreen(<CompanyRow company={{ id: 1, siren: '', denomination: 'ZZ Atelier', dernier_message: MESSAGE }} avecDernierMessage />, {
      path: '/companies', landingRoutes: ['/companies/$companyId'],
    });
    expect(screen.getByText('5 nov. 2026 · A répondu')).toBeInTheDocument();
  });
});
