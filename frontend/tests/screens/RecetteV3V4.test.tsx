/** Recette V3-V4 : taux d'une campagne, zones défilantes au clavier, personne opposée sur la fiche entreprise, libellé du SIREN, file LinkedIn. Données FICTIVES (dépôt public). */
import type { ReactElement } from 'react';
import { beforeEach, describe, expect, it } from 'vitest';
import { cleanup, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

import { demoDb } from '@/demo/base';
import { ficheDemo, handlers as campagnes } from '@/demo/handlers/envoi/campagnes.handlers';
import { handlers as conformite } from '@/demo/handlers/envoi/conformite.handlers';
import { handlers as pilotage } from '@/demo/handlers/envoi/pilotage.handlers';
import { ContactsCard, type ContactItem } from '@/features/companies/components/ContactsCard';
import { CampagneSuiviPage } from '@/features/envoi/campagnes/CampagneSuiviPage';
import { DesinscriptionsPage } from '@/features/envoi/conformite/DesinscriptionsPage';
import { ReputationPage } from '@/features/envoi/pilotage/ReputationPage';
import { ResultatsPage } from '@/features/envoi/pilotage/ResultatsPage';
import { SantePage } from '@/features/envoi/pilotage/SantePage';
import { FileLinkedinPage } from '@/features/prospection-linkedin/FileLinkedinPage';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, getJson, http, HttpResponse } from '../msw/handlers';

beforeEach(() => demoDb.reinitialiser());

const OWNER = getJson('/auth/me', { user: { id: 'u', totp_enabled_at: '2026-12-01' }, roles: ['owner'], permissions: ['companies.view', 'users.manage', 'workspaces.manage', 'contacts.view_pii'] });

describe('taux d’une campagne : le serveur rend une part de 0 à 1', () => {
  const ouvrir = async (limite: number, valeurs: Record<string, number> = {}) => {
    const fiche = ficheDemo(demoDb.campagnes.trouver('cmp-01')!);
    await renderScreen(<CampagneSuiviPage />, {
      path: '/envoi/campagnes/$campagneId', url: '/envoi/campagnes/cmp-01', landingRoutes: ['/envoi/campagnes'],
      handlers: [getJson('/envoi/campagnes/cmp-01', { ...fiche, compteurs: { ...fiche.compteurs, refuses: 4, taux_refus: 0.2857, limite_refus: limite, desinscrits: 1, taux_desinscription: 0.125, ...valeurs } }), ...campagnes, OWNER],
    });
    return screen.findByTestId('tuile-refus');
  };

  it('4 refus sur 14 se lisent 28,6 %, et une limite absente ne se lit pas « 0 % »', async () => {
    const tuile = await ouvrir(0);
    expect(tuile).toHaveTextContent('28,6 %');
    expect(tuile).not.toHaveTextContent('limite');
    expect(screen.getByTestId('tuile-desinscriptions')).toHaveTextContent('12,5 %');
  });

  it('rien n’est parti : « — », jamais « 0 % »', async () => {
    const tuile = await ouvrir(0, { envoyes: 0, refuses: 0, taux_refus: 0, touches: 0, desinscrits: 0, taux_desinscription: 0 });
    for (const t of [tuile, screen.getByTestId('tuile-desinscriptions')]) {
      expect(t).toHaveTextContent('—');
      expect(t).not.toHaveTextContent('%');
    }
  });

  it('sans limite connue, aucune couleur d’alerte ; au-dessus d’une limite, si', async () => {
    expect((await ouvrir(0)).innerHTML).not.toContain('rose');
    cleanup();
    expect((await ouvrir(0.02)).innerHTML).toContain('rose');
  });

  it('une limite connue est affichée', async () => {
    expect(await ouvrir(0.02)).toHaveTextContent('28,6 % · limite 2 %');
  });
});

const CONSTATS = getJson('/envoi/reputation', { data: [{ id: 1, source: 'google_postmaster', ressource_type: 'domaine', ressource: 'envoi.example.test', jour: '2026-12-20', reputation: 'mauvaise', taux_plaintes: null, erreurs_auth: null, pause_ouverte: true }] });

describe('tableaux qui débordent sur téléphone : la zone se défile au clavier', () => {
  const ecrans: [string, ReactElement, string, string][] = [
    ['santé, boîtes', <SantePage key="1" />, '/envoi/sante', 'Boîtes d’envoi'],
    ['santé, messageries', <SantePage key="2" />, '/envoi/sante', 'Rythme par messagerie destinataire'],
    ['réputation', <ReputationPage key="3" />, '/envoi/sante/reputation', 'Constats de réputation'],
    ['résultats', <ResultatsPage key="4" />, '/envoi/campagnes/resultats', 'Par boîte'],
    ['registre', <DesinscriptionsPage key="5" />, '/envoi/desinscriptions', 'Registre des oppositions, de la plus récente à la plus ancienne'],
  ];

  it.each(ecrans)('%s', async (_nom, ecran, path, titre) => {
    await renderScreen(ecran, { path, handlers: [CONSTATS, ...pilotage, ...conformite, OWNER], landingRoutes: ['/envoi/campagnes', '/envoi/sante', '/envoi/desinscriptions'].filter((d) => d !== path) });
    const zone = (await screen.findByRole('table', { name: titre })).closest('.overflow-x-auto');
    expect(zone).toHaveAttribute('tabindex', '0');
    expect(zone).toHaveAccessibleName();
  });
});

describe('fiche entreprise : personne opposée', () => {
  const contact = (id: number, opposee: boolean): ContactItem => ({ id, last_name: `Fictif ${id}`, email: `c${id}@societe.example.test`, opposition: { opposee, motifs: opposee ? ['ne_pas_demarcher'] : [] } });

  it('le mot « opposée » est écrit et l’adresse n’ouvre plus de message', () => {
    render(<ContactsCard contacts={[contact(1, true), contact(2, false)]} />);
    const [opposee, libre] = screen.getAllByRole('listitem');
    expect(within(opposee!).getByText('opposée')).toHaveAttribute('title', expect.stringContaining('entreprise à ne pas démarcher'));
    expect(within(opposee!).queryByRole('link')).toBeNull();
    expect(within(opposee!).getByText('c1@societe.example.test')).toBeVisible();
    expect(within(libre!).getByRole('link', { name: 'c2@societe.example.test' })).toBeVisible();
    expect(within(libre!).queryByText('opposée')).toBeNull();
  });
});

it('fiche entreprise : un lien LinkedIn illisible est masqué par une mention neutre, l’adresse reste utilisable', () => {
  render(<ContactsCard contacts={[{ id: 1, last_name: 'Fictif', email: 'c1@societe.example.test', linkedin_url: 'https://www.linkedin.com/company/x/', linkedin_illisible: true, opposition: { opposee: false, motifs: [] } }]} />);
  expect(screen.getByText('Lien LinkedIn non vérifiable')).toBeVisible();
  expect(screen.queryByText('opposée')).toBeNull();
  expect(screen.getAllByRole('link').map((l) => l.getAttribute('href'))).toEqual(['mailto:c1@societe.example.test']);
});

it('registre : pour toute l’organisation, le champ demande un SIREN', async () => {
  await renderScreen(<DesinscriptionsPage />, { path: '/envoi/desinscriptions', handlers: [...conformite, OWNER] });
  await userEvent.click(await screen.findByRole('button', { name: 'Ajouter au registre' }));
  const fenetre = within(screen.getByRole('dialog'));
  await userEvent.selectOptions(fenetre.getByRole('combobox', { name: 'Portée' }), 'organisation');
  expect(fenetre.getByRole('textbox', { name: 'SIREN de l’organisation (9 chiffres)' })).toBeVisible();
});

it('file LinkedIn : une entreprise devenue « à ne pas démarcher » sort de la file, et l’écran le dit', async () => {
  await renderScreen(<FileLinkedinPage />, { path: '/prospection-linkedin', consoleFeatures: 'open', handlers: [
    getJson('/prospection-linkedin/file', { prospects: [{ id: 'p1', profil: 'https://www.linkedin.com/in/exemple/', entreprise: 'Societe Fictive', score: 80, texte: '[ESSAI] Bonjour' }], raison: null, arret: false, restants: { jour: 10, semaine: 50 } }),
    http.post(apiUrl('/prospection-linkedin/prospects/p1/gestes'), () => HttpResponse.json({ refus: 'ne_pas_demarcher' }, { status: 409 })), OWNER,
  ] });
  await userEvent.click(await screen.findByRole('button', { name: /Invitation faite/ }));
  expect(await screen.findByText(/à ne pas démarcher/)).toBeVisible();
  expect(screen.queryByText('Societe Fictive')).toBeNull();
});
