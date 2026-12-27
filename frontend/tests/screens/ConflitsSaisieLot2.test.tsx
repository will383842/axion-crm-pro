/**
 * Bilan des réserves (t3 bis, lot 2) : site de collecte, événement, fédération — la version LUE à l'ouverture de la saisie part avec
 * l'enregistrement ; au 409 la saisie reste, puis « Recharger » relit. Côté serveur : `ConflitsSaisieCollecteEvenementTest.php`.
 */
import type { ReactElement } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

import { EvenementDetailPage } from '@/features/evenements/EvenementDetailPage';
import { FederationDetailPage } from '@/features/federations/FederationDetailPage';
import { SiteDetailPage } from '@/features/collecte/sites/SiteDetailPage';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, getJson, http, HttpResponse } from '../msw/handlers';

const toasts = vi.hoisted(() => ({ success: vi.fn(), error: vi.fn(), warning: vi.fn() }));
vi.mock('sonner', () => ({ toast: toasts }));
beforeEach(() => { vi.clearAllMocks(); });

const MOI = getJson('/auth/me', { user: { id: 'u-moi', name: 'Moi' }, roles: ['owner'], permissions: ['companies.view', 'companies.update', 'contacts.view_pii', 'scraping.config'] });
const CONFLIT = () => HttpResponse.json({ error: 'version_conflict', message: 'x' }, { status: 409 });
const MODIFIEE = /Cette fiche a été modifiée par quelqu’un d’autre/;

type Scenario = {
  champ: RegExp;
  /** Ce que sert la fiche : d'abord « v1 » et la valeur d'avant, puis « v2 » et la saisie du collègue. */
  fiche: (version: string, texte: string) => object;
  url: string;
  ecrire: string;
  methode: 'patch' | 'put';
  /** La réponse du serveur à un enregistrement accepté. */
  accepte: (fiche: object) => object;
};

async function jouer(s: Scenario, ecran: ReactElement, path: string, route: string) {
  const user = userEvent.setup();
  const versions: (string | null)[] = [];
  let servie = s.fiche('"v1"', 'avant');
  const { queryClient } = await renderScreen(ecran, {
    path, url: route,
    handlers: [
      MOI,
      http.get(apiUrl(s.url), () => HttpResponse.json(servie)),
      http[s.methode](apiUrl(s.ecrire), ({ request }) => {
        versions.push(request.headers.get('If-Match'));
        return versions.length === 1 ? CONFLIT() : HttpResponse.json(s.accepte(s.fiche('"v3"', 'la mienne')));
      }),
    ],
  });
  if (s.methode === 'put') await user.click(await screen.findByRole('tab', { name: 'Réglages' }));
  const champ = await screen.findByLabelText(s.champ);
  await user.clear(champ);
  await user.type(champ, 'la mienne');
  // Une relecture pendant la saisie ne doit ni l'effacer ni rajeunir sa version.
  servie = s.fiche('"v2"', 'celle du collègue');
  await queryClient.invalidateQueries();
  await user.click(screen.getByRole('button', { name: 'Enregistrer' }));

  expect(await screen.findByText(MODIFIEE)).toBeInTheDocument();
  expect(versions).toEqual(['"v1"']);
  expect(screen.getByLabelText(s.champ)).toHaveValue('la mienne');
  expect(toasts.success).not.toHaveBeenCalled();
  expect(toasts.error).not.toHaveBeenCalled();

  await user.click(screen.getByRole('button', { name: 'Recharger la fiche' }));
  await waitFor(() => expect(screen.getByLabelText(s.champ)).toHaveValue('celle du collègue'));
  expect(screen.queryByText(MODIFIEE)).not.toBeInTheDocument();
  await user.click(screen.getByRole('button', { name: 'Enregistrer' }));
  await waitFor(() => expect(versions).toEqual(['"v1"', '"v2"']));
}

const EVENEMENT = {
  id: 7, nom: 'ZZ Salon fictif', type: 'salon', date_debut: '2026-11-20', date_fin: null, recurrence: null, heure: null, ville: null,
  departement_code: null, region: null, appel_intervenants: 'inconnu', verifie: false, participation: 'repere', intervention: 'aucune',
  prochaine_relance_at: null, lieu: null, public_vise: null, taille: null, prix: null, lien_evenement: null, lien_inscription: null,
  appel_intervenants_limite: null, source_url: null, notes: null, organisateurs: [], historique: [],
};

const FEDERATION = {
  id: 9, denomination: 'ZZ Fédération', sigle: null, entity_nature: 'federation', city: null, department_code: null, region_code: null,
  famille: 'ordre', niveau: 'national', secteurs: [], tailles_adherents: [], pertinence: 'haute', contactabilite: 'aucun_contact',
  certitude: null, partenariat: 'aucun', partenariat_relance_at: null, tete: null, nb_antennes: 0, evenement_a_venir: false,
  siren: null, identifiant: null, naf: null, legal_form: null, effectif_range: null, address: null, postcode: null, sector_main: null,
  website: null, linkedin_url: null, phone: null, email_generic: null, contact_form_url: null, nom_developpe: null, date_creation: null,
  nb_etablissements: null, origine_classement: null, email_generic_verification: null,
  canaux: { emails: [], telephones: [], sites: [], linkedin: [] }, ascendants: [], antennes: [], contacts: [], evenements: [], historique: [],
};

const ID = '11111111-1111-4111-8111-111111111111';
const SITE = {
  id: ID, domaine: 'exemple.test', nom: 'avant', reseau: null, statut: 'brouillon', cree_le: '2027-01-10T10:00:00Z', modifie_le: '2027-01-10T10:00:00Z',
  clic_autorise: false, respect_robots: true, plafond_jour: null, plafond_passage: 2000, delai_ms: 3000, concurrence: 1, plage_horaire: '09:00-19:00',
};

describe('t3 bis — la saisie d’un collègue n’est plus écrasée', () => {
  it('événement : la note', async () => {
    await jouer({
      champ: /^Note/, url: '/evenements/7', ecrire: '/evenements/7/demarche', methode: 'patch', accepte: (f) => f,
      fiche: (version, demarche_note) => ({ ...EVENEMENT, version, demarche_note }),
    }, <EvenementDetailPage />, '/evenements/$eventId', '/evenements/7');
  });

  it('fédération : la note de partenariat', async () => {
    await jouer({
      champ: /^Note/, url: '/federations/9', ecrire: '/federations/9/demarche', methode: 'patch', accepte: (f) => f,
      fiche: (version, partenariat_note) => ({ ...FEDERATION, version, partenariat_note }),
    }, <FederationDetailPage />, '/federations/$companyId', '/federations/9');
  });

  it('site de collecte : les réglages', async () => {
    await jouer({
      champ: /^Nom affiché/, url: `/collecte/sites/${ID}`, ecrire: `/collecte/sites/${ID}/reglages`, methode: 'put',
      accepte: (f) => ({ statut: 'modifie', ...f }),
      fiche: (version, nom) => ({ data: { ...SITE, version, nom } }),
    }, <SiteDetailPage />, '/collecte/sites/$siteId', `/collecte/sites/${ID}`);
  });
});
