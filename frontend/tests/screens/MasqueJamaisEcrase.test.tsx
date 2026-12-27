/**
 * Un compte qui peut modifier sans voir les coordonnées : l'écran dit qu'une note existe mais n'est pas visible, et ne renvoie ni le vide
 * d'une note masquée ni une adresse masquée. Côté serveur : `backend/tests/Feature/MasqueJamaisEcraseTest.php`.
 */
import type { ReactElement } from 'react';
import { describe, expect, it, vi } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

import { PersonTimelinePage } from '@/features/crm-console/PersonTimelinePage';
import { EvenementDetailPage } from '@/features/evenements/EvenementDetailPage';
import { FederationDetailPage } from '@/features/federations/FederationDetailPage';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, getJson, http, HttpResponse } from '../msw/handlers';

vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn(), info: vi.fn(), warning: vi.fn() } }));

const moi = (...permissions: string[]) => getJson('/auth/me', { user: { id: 'u', name: 'Moi' }, roles: ['viewer'], permissions });
const INVISIBLE = /Une note existe, mais votre compte ne peut pas la voir/;

const EVENEMENT = {
  id: 7, nom: 'ZZ Salon fictif', type: 'salon', date_debut: '2026-11-20', date_fin: null, recurrence: null, heure: null, ville: null,
  departement_code: null, region: null, appel_intervenants: 'inconnu', verifie: false, participation: 'repere', intervention: 'aucune',
  prochaine_relance_at: null, lieu: null, public_vise: null, taille: null, prix: null, lien_evenement: null, lien_inscription: null,
  appel_intervenants_limite: null, source_url: null, notes: null, organisateurs: [], historique: [],
  demarche_note: null, demarche_note_masquee: true, demarche_note_presente: true,
};
const FEDERATION = {
  id: 9, denomination: 'ZZ Fédération', sigle: null, entity_nature: 'federation', city: null, department_code: null, region_code: null,
  famille: 'ordre', niveau: 'national', secteurs: [], tailles_adherents: [], pertinence: 'haute', contactabilite: 'aucun_contact',
  certitude: null, partenariat: 'aucun', partenariat_relance_at: null, tete: null, nb_antennes: 0, evenement_a_venir: false,
  siren: null, identifiant: null, naf: null, legal_form: null, effectif_range: null, address: null, postcode: null, sector_main: null,
  website: null, linkedin_url: null, phone: null, email_generic: null, contact_form_url: null, nom_developpe: null, date_creation: null,
  nb_etablissements: null, origine_classement: null, email_generic_verification: null,
  canaux: { emails: [], telephones: [], sites: [], linkedin: [] }, ascendants: [], antennes: [], contacts: [], evenements: [], historique: [],
  partenariat_note: null, partenariat_note_masquee: true, partenariat_note_presente: true,
};

const CAS: [string, ReactElement, string, string, string, object, string][] = [
  ['événement', <EvenementDetailPage />, '/evenements/$eventId', '/evenements/7', '/evenements/7', EVENEMENT, 'demarche_note'],
  ['fédération', <FederationDetailPage />, '/federations/$companyId', '/federations/9', '/federations/9', FEDERATION, 'partenariat_note'],
];

describe.each(CAS)('note masquée : %s', (_nom, ecran, path, url, api, fiche, champ) => {
  it('dit que la note existe, et ne l’envoie pas', async () => {
    const user = userEvent.setup();
    const corps: Record<string, unknown>[] = [];
    await renderScreen(ecran, {
      path, url,
      handlers: [moi('companies.view', 'companies.update'), getJson(api, fiche), http.patch(apiUrl(`${api}/demarche`), async ({ request }) => {
        corps.push((await request.json()) as Record<string, unknown>);
        return HttpResponse.json(fiche);
      })],
    });
    expect(await screen.findByText(INVISIBLE)).toBeInTheDocument();
    expect(screen.queryByLabelText(/^Note/)).not.toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: 'Enregistrer' }));
    await waitFor(() => expect(corps).toHaveLength(1));
    expect(corps[0]).not.toHaveProperty(champ);
  });

  it('en lecture seule, la note masquée n’est pas prise pour absente', async () => {
    await renderScreen(ecran, { path, url, handlers: [moi('companies.view'), getJson(api, fiche)] });
    expect(await screen.findByText(INVISIBLE)).toBeInTheDocument();
  });
});

describe('adresse masquée : fiche personne', () => {
  async function modifier(saisie: string | null) {
    const user = userEvent.setup();
    const cle = 'a'.repeat(64);
    const corps: Record<string, unknown>[] = [];
    await renderScreen(<PersonTimelinePage />, {
      path: '/console/personnes/$personKey', url: `/console/personnes/${cle}`, consoleFeatures: 'open',
      handlers: [moi('companies.view', 'companies.update'), getJson(`/crm/persons/${cle}/timeline`, {
        person_key: cle, data: [], subjects: [], universes: { business: { accessible: true, exists: true }, vivier: { accessible: false, exists: false } },
        fiche: { contact_id: 7, first_name: 'Alice', last_name: 'Durandal', email: 'a***@example.test', email_masque: true, fonction: '', etape: 'nouveau', provenance: 'site', retire_le: null, droit_ecrire: { verdict: 'prudence', raison: 'x' }, envois: [], rappel_le: null, rappel_note: null },
      }), http.patch(apiUrl('/crm/contacts/7'), async ({ request }) => {
        corps.push((await request.json()) as Record<string, unknown>);
        return HttpResponse.json({ data: {} });
      })],
    });
    await user.click(await screen.findByRole('button', { name: 'Modifier' }));
    const fenetre = screen.getByRole('dialog');
    expect(within(fenetre).getByText(/Adresse masquée/)).toBeInTheDocument();
    if (saisie !== null) {
      await user.clear(within(fenetre).getByLabelText('E-mail'));
      await user.type(within(fenetre).getByLabelText('E-mail'), saisie);
    }
    await user.click(within(fenetre).getByRole('button', { name: 'Enregistrer' }));
    await waitFor(() => expect(corps).toHaveLength(1));
    return corps[0]!;
  }

  it('laissée telle quelle, elle n’est pas envoyée', async () => {
    expect(await modifier(null)).not.toHaveProperty('email');
  });

  it('retapée en entier, elle est envoyée', async () => {
    expect(await modifier('nouvelle@example.test')).toHaveProperty('email', 'nouvelle@example.test');
  });
});
