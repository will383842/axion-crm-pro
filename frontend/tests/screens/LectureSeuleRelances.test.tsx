/** Relecture de #1047 — en lecture seule, le formulaire disparaît mais ce qu'il AFFICHAIT (date de relance, note) reste. */
import { describe, expect, it } from 'vitest';
import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { EvenementDetailPage } from '@/features/evenements/EvenementDetailPage';
import { FederationDetailPage } from '@/features/federations/FederationDetailPage';
import { SettingsPage } from '@/features/settings/SettingsPage';
import { AudienceDetailPage } from '@/features/audiences/AudienceDetailPage';
import { MesTachesPage } from '@/features/crm/taches/MesTachesPage';
import { ProspectFichePage } from '@/features/prospects-apporteurs/ProspectFichePage';
import { TableContacts } from '@/features/contacts/TableContacts';
import { getJson, getStatus } from '../msw/handlers';
import { renderScreen } from '../helpers/renderScreen';

const LECTEUR = getJson('/auth/me', { user: { id: 'u' }, permissions: ['companies.view'] });
const EVENEMENT = { id: 7, nom: 'Salon fictif', type: 'salon', participation: 'repere', intervention: 'aucune', appel_intervenants: 'inconnu', organisateurs: [], historique: [], prochaine_relance_at: '2027-02-03T00:00:00+01:00', demarche_note: 'Rappeler le stand' };
const FEDERATION = { id: 7, denomination: 'Fédération fictive', partenariat: 'aucun', secteurs: [], tailles_adherents: [], partenariat_relance_at: '2027-02-03', partenariat_note: 'Rappeler le stand', canaux: { emails: [], telephones: [], sites: [], linkedin: [] }, email_generic_verification: null, ascendants: [], antennes: [], contacts: [], evenements: [], historique: [] };

describe('lecture seule : les informations restent', () => {
  it.each([
    ['événement', <EvenementDetailPage key="e" />, '/evenements/$eventId', '/evenements/7', EVENEMENT],
    ['fédération', <FederationDetailPage key="f" />, '/federations/$companyId', '/federations/7', FEDERATION],
  ] as const)('%s : date de relance et note visibles, sans formulaire', async (_nom, ecran, path, url, fiche) => {
    await renderScreen(ecran, { path, url, handlers: [LECTEUR, getJson(url, fiche)] });
    expect(await screen.findByText('03/02/2027')).toBeVisible();
    expect(screen.getByText('Rappeler le stand')).toBeVisible();
    expect(screen.queryByRole('button', { name: 'Enregistrer' })).toBeNull();
  });

  it('paramètres : champs grisés, avec la raison', async () => {
    await renderScreen(<SettingsPage />, { handlers: [LECTEUR, getJson('/workspace', { name: 'Espace fictif', cost_cap_eur: 10 })] });
    await waitFor(() => expect(screen.getByLabelText('Nom')).toBeDisabled());
    expect(screen.getByText('Réservé au propriétaire')).toBeVisible();
  });

  it('contacts : rien à cocher quand aucune action n’est possible', async () => {
    const ligne = { id: 1, denomination: 'Atelier Exemple', relation_type: 'prospect', lifecycle_stage: 'new', city_name: null, contacts: [], tags: [] };
    await renderScreen(<TableContacts lignes={[ligne as never]} orgsCochees={new Set()} personnesCochees={new Set()} onBasculerOrg={() => undefined} onBasculerPersonne={() => undefined} cochable={false} />);
    expect(screen.getByRole('checkbox')).toBeDisabled();
  });

  it.each([
    ['+33100000000', '+33100000000'],
    [null, '—'],
  ])('prospect apporteur : téléphone %s visible sans le formulaire « Corriger »', async (telephone, attendu) => {
    const fiche = { id: 'p1', site_id: 's1', url: 'https://exemple.test/a', nom: 'Agent Test', telephone, vu_sur_sites: 1, oppositions: [], updated_at: null, sources: [] };
    await renderScreen(<ProspectFichePage />, { path: '/prospects-apporteurs/$prospectId', url: '/prospects-apporteurs/p1', handlers: [LECTEUR, getJson('/prospects-apporteurs/p1', { data: fiche })] });
    expect(await screen.findByTestId('telephone-en-lecture')).toHaveTextContent(attendu);
    expect(screen.queryByRole('textbox')).toBeNull();
  });

  it.each([
    [true, 'Activé'],
    [false, 'Désactivé'],
  ])('mes tâches : rappel du matin %s, état lisible sans interrupteur', async (rappel_matin, attendu) => {
    await renderScreen(<MesTachesPage />, { handlers: [LECTEUR, getJson('/crm/taches', { aujourdhui: '2027-01-12', data: [], rappel_matin })] });
    expect(await screen.findByText(attendu)).toBeVisible();
    expect(screen.queryByRole('switch')).toBeNull();
  });

  it('segment, destinataires : réglage visible mais grisé, avec la raison', async () => {
    const audience = { id: 7, name: 'Segment fictif', description: null, criteria: { all: [] }, auto_refresh: false, is_active: true, member_count: 0, refreshed_at: null, created_at: '2026-09-30T10:00:00Z' };
    await renderScreen(<AudienceDetailPage />, { path: '/audiences/$audienceId', url: '/audiences/7', handlers: [LECTEUR, getStatus('/audiences/7/destinataires', 500), getJson('/audiences/7/members', { data: [] }), getJson('/audiences/7', { data: audience })] });
    await userEvent.click(await screen.findByRole('tab', { name: /Destinataires/ }));
    await waitFor(() => { for (const choix of screen.getAllByRole('radio')) expect(choix).toBeDisabled(); });
    expect(screen.getByText(/lecture seule/)).toBeVisible();
    expect(screen.queryByRole('button', { name: 'Enregistrer le réglage' })).toBeNull();
  });
});
