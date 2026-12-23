/** V4-15, suites — pas de lien d'appel ni de rappel proposé pour une personne qui refuse d'être appelée. Données fictives. */
import { describe, expect, it } from 'vitest';
import { screen, within } from '@testing-library/react';

import { ContactsListPage } from '@/features/contacts/ContactsListPage';
import { PersonTimelinePage } from '@/features/crm-console/PersonTimelinePage';
import { renderScreen } from '../helpers/renderScreen';
import { getJson } from '../msw/handlers';

const CLE = 'b'.repeat(64);
const contact = (id: number, etat_telephone?: string) => ({
  id, last_name: `ZZ ${id}`, email: `zz.${id}@example.invalid`, phone: `01 99 00 00 7${id}`, etat_telephone, opposition: { opposee: false, motifs: [] },
});
const canal = (nom: string, etat: string) => ({ canal: nom, valeur: null, etat, motifs: [], ecartable: null });

async function fiche(etat: string, etat_telephone?: string, motif_telephone?: string) {
  await renderScreen(<PersonTimelinePage />, {
    path: '/console/personnes/$personKey', url: `/console/personnes/${CLE}`, consoleFeatures: 'open',
    handlers: [
      getJson('/auth/me', { permissions: ['companies.view', 'companies.update', 'companies.delete'] }),
      getJson(`/crm/persons/${CLE}/timeline`, {
        person_key: CLE, universes: { business: { accessible: true, exists: true }, vivier: { accessible: false, exists: false } }, subjects: [], data: [],
        fiche: {
          contact_id: 42, first_name: 'Zoe', last_name: 'Fictif', email: '', fonction: '', organisation: '', etape: 'nouveau', provenance: 'manuel', retire_le: null,
          droit_ecrire: { verdict: 'prudence', raison: 'verifier_avant_envoi' }, envois: [], etat_telephone, motif_telephone, canaux: [canal('appel', etat), canal('sms', etat)], rappel_le: null, rappel_note: null, ecart: null, efface: false,
        },
      }),
      getJson(`/crm/persons/${CLE}/chronologie`, { data: [], suivant: null }),
      getJson(`/crm/persons/${CLE}/canaux`, { canaux: [canal('appel', etat), canal('sms', etat)], generique: null }),
    ],
  });
  await screen.findByRole('button', { name: 'Modifier' });
}

describe('Liste des contacts : lien d’appel', () => {
  it('présent seulement quand l’appel est ouvert ; sinon le numéro reste lisible, avec la raison', async () => {
    await renderScreen(<ContactsListPage />, {
      path: '/contacts',
      handlers: [getJson('/contacts', { data: [contact(1, 'ouvert'), contact(2, 'oppose'), contact(3, 'inconnu'), contact(4)], meta: { total: 4 } })],
    });
    const ligne = async (id: number) => within((await screen.findByText(`zz.${id}@example.invalid`)).closest('[role="row"]') as HTMLElement);

    expect((await ligne(1)).getByRole('link', { name: '01 99 00 00 71' })).toHaveAttribute('href', 'tel:01 99 00 00 71');
    expect((await ligne(1)).queryByText(/ne pas appeler/i)).toBeNull();
    for (const [id, raison] of [[2, 'Ne pas appeler : refus enregistré'], [3, 'Ne pas appeler : oppositions illisibles'], [4, 'Ne pas appeler : oppositions illisibles']] as const) {
      expect((await ligne(id)).getByText(`01 99 00 00 7${id}`)).toBeVisible();
      expect((await ligne(id)).getByText(raison)).toBeVisible();
      expect((await ligne(id)).queryByRole('link', { name: /01 99/ })).toBeNull();
      // L'e-mail, lui, reste proposé.
      expect((await ligne(id)).getByRole('link', { name: `zz.${id}@example.invalid` })).toBeVisible();
    }
  });
});

describe('Fiche : appel et rappel', () => {
  it('personne opposée au téléphone : ni appel ni rappel, la raison est dite, les autres gestes restent', async () => {
    await fiche('oppose');
    expect(screen.queryByRole('button', { name: 'Planifier un rappel' })).toBeNull();
    expect(screen.queryByRole('button', { name: 'Noter un appel' })).toBeNull();
    expect(screen.getByText('Cette personne refuse d’être appelée.')).toBeVisible();
    for (const nom of ['Modifier', 'Retirer', 'Ajouter une note']) expect(screen.getByRole('button', { name: nom })).toBeEnabled();
  });

  it.each([
    ['oppose', 'Cette personne refuse d’être appelée.'],
    ['inconnu', 'Oppositions au téléphone illisibles : aucun appel pour le moment.'],
  ])('le serveur répondra 409 (%s) : ni appel ni rappel, même si le canal semble ouvert ou inconnu', async (etat, raison) => {
    await fiche(etat === 'inconnu' ? 'inconnu' : 'ouvert', etat);
    expect(screen.queryByRole('button', { name: 'Planifier un rappel' })).toBeNull();
    expect(screen.queryByRole('button', { name: 'Noter un appel' })).toBeNull();
    expect(screen.getByText(raison)).toBeVisible();
  });

  it('seul le numéro est opposé (standard partagé) : on ne dit pas que la personne refuse', async () => {
    await fiche('oppose', 'oppose', 'numero');
    expect(screen.getByText('Ce numéro ne doit pas être appelé.')).toBeVisible();
    expect(screen.queryByText('Cette personne refuse d’être appelée.')).toBeNull();
    expect(screen.queryByRole('button', { name: 'Noter un appel' })).toBeNull();
  });

  it('numéro illisible sans refus : le serveur accepte, les deux boutons restent', async () => {
    await fiche('inconnu', 'ouvert');
    expect(screen.getByRole('button', { name: 'Planifier un rappel' })).toBeVisible();
    expect(screen.getByRole('button', { name: 'Noter un appel' })).toBeVisible();
  });

  it('témoin : canal ouvert, les deux boutons sont là', async () => {
    await fiche('ouvert');
    expect(screen.getByRole('button', { name: 'Planifier un rappel' })).toBeVisible();
    expect(screen.getByRole('button', { name: 'Noter un appel' })).toBeVisible();
    expect(screen.queryByText('Cette personne refuse d’être appelée.')).toBeNull();
  });
});
