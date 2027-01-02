/** Un « contact pris » annulé est écrit « annulé », jamais montré comme valable. Données fictives. */
import { describe, expect, it } from 'vitest';
import { render, screen } from '@testing-library/react';

import { EvenementDetailPage } from '@/features/evenements/EvenementDetailPage';
import { FederationDetailPage } from '@/features/federations/FederationDetailPage';
import { HistoriqueEchanges } from '@/features/media/JournalPresse';
import { PersonneDetailPage } from '@/features/crm-console/PersonneDetailPage';
import { PersonTimelinePage } from '@/features/crm-console/PersonTimelinePage';
import { renderScreen } from '../helpers/renderScreen';
import { getJson } from '../msw/handlers';

const QUAND = '2027-01-02T10:00:00Z';
const ETAPES = [
  { id: 1, kind: 'contact_pris', occurred_at: QUAND, annule_le: QUAND },
  { id: 2, kind: 'contact_pris', occurred_at: QUAND, annule_le: null },
];
const LIGNES = ETAPES.map((e) => ({ ...e, title: 'Contact pris', content: null, created_at: QUAND }));

async function unSeulAnnule(valable: string, annule: string) {
  expect(await screen.findByText(annule)).toBeInTheDocument();
  expect(screen.getAllByText(annule)).toHaveLength(1);
  expect(screen.getAllByText(valable).length).toBeGreaterThan(0);
}

describe('contact pris annulé', () => {
  it('dans les échanges d’un média ou d’un journaliste', () => {
    render(<HistoriqueEchanges timeline={LIGNES.map((l) => ({ ...l, title: null }))} />);
    const textes = screen.getAllByRole('listitem').map((li) => li.textContent ?? '');
    expect(textes[0]).toContain('Contact pris · annulé');
    expect(textes[1]).toContain('Contact pris');
    expect(textes[1]).not.toContain('annulé');
  });

  it('dans l’historique d’un événement', async () => {
    const fiche = {
      id: 7, nom: 'ZZ Salon fictif', type: 'salon', date_debut: null, date_fin: null, recurrence: null, appel_intervenants: 'inconnu',
      participation: 'repere', intervention: 'aucune', prochaine_relance_at: null, demarche_note: null, organisateurs: [], historique: ETAPES,
    };
    await renderScreen(<EvenementDetailPage />, { path: '/evenements/$eventId', url: '/evenements/7', handlers: [getJson('/evenements/7', fiche)] });
    await unSeulAnnule('Contact pris', 'Contact pris · annulé');
  });

  it('dans l’historique d’une fédération', async () => {
    const fiche = {
      id: 7, denomination: 'ZZ Fédération', secteurs: [], tailles_adherents: [], ascendants: [], antennes: [], contacts: [], evenements: [],
      canaux: { emails: [], telephones: [], sites: [], linkedin: [] }, partenariat: 'aucun', partenariat_relance_at: null, partenariat_note: null, historique: ETAPES,
    };
    await renderScreen(<FederationDetailPage />, { path: '/federations/$companyId', url: '/federations/7', handlers: [getJson('/federations/7', fiche)] });
    await unSeulAnnule('Contact pris', 'Contact pris · annulé');
  });

  it('dans la fiche « Lettre et guide »', async () => {
    const fiche = {
      personne: { id: 12, person_key: 'a'.repeat(64), email: 'zz@example.invalid', rattachee: false },
      abonnement: null, entreprise: null, taches: [], timeline: LIGNES,
    };
    await renderScreen(<PersonneDetailPage />, {
      path: '/console/lettre-et-guide/$personneId', url: '/console/lettre-et-guide/12', consoleFeatures: 'open',
      handlers: [getJson('/crm/personnes/12', fiche)],
    });
    await unSeulAnnule('Contact pris', 'Contact pris · annulé');
  });

  it('dans l’historique d’une personne (sans chronologie)', async () => {
    const reponse = {
      person_key: 'p-42', universes: { business: { accessible: true, exists: true }, vivier: { accessible: false, exists: false } }, subjects: [],
      data: LIGNES.map((l) => ({ ...l, universe: 'business', external_ref: null, subject_type: 'company', subject_id: 3 })),
    };
    await renderScreen(<PersonTimelinePage />, {
      path: '/console/personnes/$personKey', url: '/console/personnes/p-42', consoleFeatures: 'open',
      handlers: [getJson('/crm/persons/p-42/timeline', reponse)],
    });
    await unSeulAnnule('Contact pris', 'Contact pris · annulé');
  });
});
