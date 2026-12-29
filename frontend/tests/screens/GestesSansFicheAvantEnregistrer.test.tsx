/**
 * Avant d'enregistrer : la fenêtre d'une personne sans e-mail dit si l'adresse
 * donnée est opposée et montre les fiches proches ; à l'ajout rapide, elle dit
 * qu'un numéro saisi peut être ignoré à la fusion. Données fictives.
 */
import { describe, expect, it } from 'vitest';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

import { GestesSansFiche } from '@/features/companies/components/GestesSansFiche';
import type { ContactItem } from '@/features/companies/components/ContactsCard';
import { AjoutRapideContact } from '@/features/contacts/ajout-rapide/AjoutRapideContact';
import { renderScreen } from '../helpers/renderScreen';
import { getJson } from '../msw/handlers';

const MOI = getJson('/auth/me', { roles: [], permissions: ['companies.view', 'companies.update'] });
const PROCHE = { id: 12, person_key: 'k', nom_complet: 'Zoé Autre', email: 'zoe@example.test', organisation: 'ZZ', raison: 'meme_email' };
const SOI = { ...PROCHE, id: 5, nom_complet: 'Zoé Test', raison: 'meme_nom' };

describe('Personne sans e-mail : avant d’enregistrer', () => {
  it('dit que l’adresse est opposée et montre les autres fiches', async () => {
    const contact = { id: 5, first_name: 'Zoé', last_name: 'Test', email: null, phone: null, role: null } as unknown as ContactItem;
    await renderScreen(<GestesSansFiche contact={contact} companyId={3} />, { path: '/x', handlers: [MOI, getJson('/crm/contacts/doublons', { data: [SOI, PROCHE], adresse: 'opposee' })] });
    const u = userEvent.setup();
    await u.click(await screen.findByRole('button', { name: 'Modifier Zoé Test' }));
    const fenetre = within(await screen.findByRole('dialog'));
    await u.type(fenetre.getByLabelText(/^E-mail/), 'zoe@example.test');
    expect(await fenetre.findByText('Cette adresse a demandé à ne plus être contactée : aucun message ne doit lui être envoyé.')).toBeVisible();
    expect(fenetre.getByText(/Zoé Autre · zoe@example\.test · ZZ \(même adresse e-mail\)/)).toBeVisible();
    expect(fenetre.queryByText(/Zoé Test · /)).toBeNull();
  });
});

describe('Ajout rapide : fusion', () => {
  it('prévient qu’un numéro saisi est ignoré si la fiche en a déjà un', async () => {
    await renderScreen(<AjoutRapideContact open onClose={() => undefined} />, { path: '/x', handlers: [MOI, getJson('/crm/contacts/doublons', { data: [PROCHE] })] });
    const u = userEvent.setup();
    const fenetre = within(await screen.findByRole('dialog'));
    await u.type(fenetre.getByLabelText(/^E-mail/), 'zoe@example.test');
    await fenetre.findByRole('button', { name: 'Fusionner avec la fiche existante' });
    const avis = 'Si la fiche existante a déjà un numéro, celui que vous avez saisi est ignoré à la fusion.';
    expect(fenetre.queryByText(avis)).toBeNull();
    await u.type(fenetre.getByLabelText(/^Téléphone/), '+33199000010');
    expect(fenetre.getByText(avis)).toBeVisible();
  });
});
