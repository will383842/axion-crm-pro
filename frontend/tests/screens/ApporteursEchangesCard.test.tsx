/** V4-13 — carte « Historique des apporteurs » de la fiche entreprise : propriétaire seul. Données fictives. */
import { describe, expect, it } from 'vitest';
import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { HttpHandler } from 'msw';

import { ApporteursEchangesCard } from '@/features/companies/components/ApporteursEchangesCard';
import { CompanyDetailPage } from '@/features/companies/CompanyDetailPage';
import { renderScreen } from '../helpers/renderScreen';
import { getJson, getPending, getStatus, recordGet } from '../msw/handlers';

const PATH = '/companies/$companyId';
const API = '/companies/42/historique-apporteurs';
const TITRE = 'Historique des apporteurs';
const OWNER = getJson('/auth/me', { roles: ['owner'] });

const INCONNUE = 'site:apporteur:00000000-0000-4000-8000-00000000000b';

const PERIODES = {
  data: [
    { etat: 'declaree', du: '2026-12-01T09:00:00Z', au: '2026-12-09T23:30:00Z', siret: null, apporteur: { id: 'ap-1', nom: 'Apporteur REF-FICTIVE-1', reference: 'REF-FICTIVE-1' } },
    { etat: 'reservee', du: '2026-12-09T23:30:00Z', au: null, siret: '12345678200010', apporteur: { id: null, nom: 'apporteur inconnu', reference: INCONNUE } },
    { etat: 'echue', du: '2026-12-12T09:00:00Z', au: null, siret: null, apporteur: { id: 'ap-1', nom: 'Apporteur REF-FICTIVE-1', reference: 'REF-FICTIVE-1' } },
  ],
};

function monter(handlers: HttpHandler[]) {
  return renderScreen(<ApporteursEchangesCard companyId={42} />, {
    path: PATH,
    url: '/companies/42',
    landingRoutes: ['/apporteurs/$apporteurId'],
    handlers,
  });
}

describe('ApporteursEchangesCard', () => {
  it.each([['admin'], ['operator'], ['viewer']])('%s : absente du DOM, et aucune lecture n’est demandée', async (role) => {
    const me = recordGet('/auth/me', { roles: [role] });
    const lecture = recordGet(API, PERIODES);
    await monter([me.handler, lecture.handler]);

    await waitFor(() => expect(me.urls.length).toBeGreaterThan(0));
    await new Promise((r) => setTimeout(r, 50));
    expect(screen.queryByText(TITRE)).not.toBeInTheDocument();
    expect(lecture.urls).toHaveLength(0);
  });

  it('propriétaire : les périodes datées, dans l’ordre reçu, avec l’état en clair', async () => {
    await monter([OWNER, getJson(API, PERIODES)]);

    const lignes = await screen.findAllByRole('listitem');
    expect(lignes.map((l) => l.textContent)).toEqual([
      expect.stringMatching(/Déclarée.*Du 1 décembre 2026 au 10 décembre 2026.*Apporteur REF-FICTIVE-1/),
      expect.stringMatching(/Réservée.*Depuis le 10 décembre 2026.*apporteur inconnu.*SIRET 12345678200010/),
      // Un état final n'est pas « en cours » : une date seule.
      expect.stringMatching(/Échue.*Le 12 décembre 2026/),
    ]);
  });

  it.each([
    ['site:apporteur:<uuid>', INCONNUE],
    ['texte libre', 'ref-fixture-0001'],
    ['UUID nu', '00000000-0000-4000-8000-00000000000b'],
  ])('apporteur inconnu, référence « %s » : lisible en entier, sans lien ni erreur', async (_forme, reference) => {
    const ligne = { ...PERIODES.data[1], apporteur: { id: null, nom: 'apporteur inconnu', reference } };
    await monter([OWNER, getJson(API, { data: [ligne] })]);

    expect(await screen.findByText('apporteur inconnu')).toBeVisible();
    expect(screen.getByText(reference)).toBeVisible();
    expect(screen.queryByRole('link')).not.toBeInTheDocument();
    expect(screen.queryByRole('alert')).not.toBeInTheDocument();
  });

  it('apporteur connu : la référence est déjà dans le nom, elle n’est pas répétée', async () => {
    await monter([OWNER, getJson(API, { data: [PERIODES.data[0]] })]);

    expect(await screen.findByRole('link', { name: 'Apporteur REF-FICTIVE-1' })).toBeVisible();
    expect(screen.queryByText('REF-FICTIVE-1')).not.toBeInTheDocument();
  });

  it('clavier : la fiche de l’apporteur connu s’ouvre avec Entrée ; un inconnu n’a pas de lien', async () => {
    const { router } = await monter([OWNER, getJson(API, PERIODES)]);

    const liens = await screen.findAllByRole('link', { name: 'Apporteur REF-FICTIVE-1' });
    expect(liens).toHaveLength(2);
    expect(screen.queryByRole('link', { name: 'apporteur inconnu' })).not.toBeInTheDocument();
    await userEvent.tab();
    expect(liens[0]).toHaveFocus();
    await userEvent.keyboard('{Enter}');
    await waitFor(() => expect(router.state.location.pathname).toBe('/apporteurs/ap-1'));
  });

  describe('V3-09 — lien vers la console du site', () => {
    const LIEN = 'https://console.example.invalid/apporteurs/entreprises?siren=123456782';
    const NOM = /^Voir l’historique des apporteurs/;

    it.each([['avec des périodes', PERIODES.data], ['sans période', []]])('%s : ouvert dans un nouvel onglet, sans référent', async (_cas, data) => {
      await monter([OWNER, getJson(API, { data, lien_console: LIEN })]);

      const lien = await screen.findByRole('link', { name: 'Voir l’historique des apporteurs (console du site, nouvel onglet)' });
      expect(lien).toBeVisible();
      expect(lien).toHaveAttribute('href', LIEN);
      expect(lien).toHaveAttribute('target', '_blank');
      expect(lien).toHaveAttribute('rel', 'noopener noreferrer');
    });

    it('clavier : atteint par Tab', async () => {
      await monter([OWNER, getJson(API, { data: [], lien_console: LIEN })]);

      const lien = await screen.findByRole('link', { name: NOM });
      await userEvent.tab();
      expect(lien).toHaveFocus();
    });

    it('le serveur n’envoie pas d’adresse : aucun lien, la carte reste', async () => {
      await monter([OWNER, getJson(API, { data: [] })]);

      expect(await screen.findByText('Aucun apporteur connu pour cette entreprise.')).toBeVisible();
      expect(screen.queryByRole('link', { name: NOM })).not.toBeInTheDocument();
      expect(screen.queryByRole('alert')).not.toBeInTheDocument();
    });
  });

  it('chargement, puis état vide', async () => {
    const attente = getPending(API, { data: [] });
    await monter([OWNER, attente.handler]);

    expect(await screen.findByRole('status')).toHaveTextContent('Chargement');
    expect(screen.queryByText(/Aucun apporteur/)).not.toBeInTheDocument();
    attente.release();
    expect(await screen.findByText('Aucun apporteur connu pour cette entreprise.')).toBeVisible();
  });

  it('erreur 500 : alerte et « Réessayer », jamais « Aucun apporteur »', async () => {
    await monter([OWNER, getStatus(API, 500)]);

    expect(await screen.findByRole('alert')).toBeVisible();
    expect(screen.getByRole('button', { name: 'Réessayer' })).toBeVisible();
    expect(screen.queryByText(/Aucun apporteur/)).not.toBeInTheDocument();
  });

  it.each([['owner', 1], ['viewer', 0]])('fiche entreprise ouverte par « %s » : %i carte', async (role, nombre) => {
    await renderScreen(<CompanyDetailPage />, {
      path: PATH,
      url: '/companies/42',
      landingRoutes: ['/companies', '/apporteurs/$apporteurId'],
      handlers: [
        getJson('/auth/me', { roles: [role] }),
        getJson('/companies/42', { id: 42, siren: '123456782', denomination: 'ENTREPRISE FICTIVE', contacts: [] }),
        getJson(API, PERIODES),
      ],
    });

    await screen.findByRole('heading', { name: 'ENTREPRISE FICTIVE' });
    if (nombre === 1) await screen.findByText(TITRE);
    else await new Promise((r) => setTimeout(r, 50));
    expect(screen.queryAllByText(TITRE)).toHaveLength(nombre);
  });
});
