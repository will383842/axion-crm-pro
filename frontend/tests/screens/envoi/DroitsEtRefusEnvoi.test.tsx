/** Envoi : le menu reflète les droits ; un refus et un « introuvable » se disent pour ce qu'ils sont. */
import { describe, expect, it } from 'vitest';
import { screen } from '@testing-library/react';
import { http, HttpResponse } from 'msw';
import { sectionsEnvoi } from '@/components/layout/navigationEnvoi';
import { pagesEnvoi } from '@/components/layout/recherchePages';
import { BoitePage } from '@/features/envoi/infrastructure/BoitePage';
import { ResultatsPage } from '@/features/envoi/pilotage/ResultatsPage';
import { SantePage } from '@/features/envoi/pilotage/SantePage';
import { renderScreen } from '../../helpers/renderScreen';
import { TOUS_LES_DROITS } from '../../helpers/droits-menu';

const AVEC_CRM = { produits: { crm: 'actif', envoi: 'actif' } } as never;
const SANS_CRM = { produits: { crm: 'absent', envoi: 'actif' } } as never;
const adresses = (s: ReturnType<typeof sectionsEnvoi>) => s.flatMap((x) => x.items.map((i) => i.to));

describe('menu Envoi selon les droits', () => {
  it('un lecteur n’a aucune des dix entrées, ni de section vide', () => {
    expect(sectionsEnvoi(AVEC_CRM, new Set(['companies.view']))).toEqual([]);
  });

  it('avec les droits, les dix entrées sont là', () => {
    expect(adresses(sectionsEnvoi(AVEC_CRM, new Set(TOUS_LES_DROITS)))).toHaveLength(10);
  });

  it('offre sans CRM : chaque réglage commun suit son droit', () => {
    expect(adresses(sectionsEnvoi(SANS_CRM, new Set(['audit.view'])))).toEqual(['/audit-logs']);
    // Le droit que demande la route `GET /rgpd/requests` : le lecteur l'a, il garde l'entrée.
    expect(adresses(sectionsEnvoi(SANS_CRM, new Set(['rgpd.view'])))).toEqual(['/rgpd/requests']);
    expect(adresses(sectionsEnvoi(SANS_CRM, new Set(['contacts.view_pii'])))).toEqual([]);
  });

  it('droits pas encore lus : rien n’est proposé, et la recherche fait de même', () => {
    expect(sectionsEnvoi(AVEC_CRM, new Set())).toEqual([]);
    expect(pagesEnvoi(SANS_CRM, new Set())).toEqual([]);
  });
});

const refus = (chemin: string) => http.get(chemin, () => HttpResponse.json({ message: 'User does not have the right permissions.' }, { status: 403 }));

describe('refus et introuvable', () => {
  it.each([
    ['Résultats', <ResultatsPage key="r" />, '/envoi/campagnes/resultats', '*/envoi/resultats'],
    ['Santé', <SantePage key="s" />, '/envoi/sante', '*/envoi/sante'],
  ])('%s : un refus se dit, sans « Réessayer »', async (_, ecran, path, api) => {
    await renderScreen(ecran, { path, handlers: [refus(api)] });
    expect(await screen.findByText(/pas les droits/)).toBeVisible();
    expect(screen.queryByRole('button', { name: 'Réessayer' })).toBeNull();
  });

  it('une panne reste une panne, avec « Réessayer »', async () => {
    await renderScreen(<ResultatsPage />, { path: '/envoi/campagnes/resultats', handlers: [http.get('*/envoi/resultats', () => HttpResponse.json({}, { status: 500 }))] });
    expect(await screen.findByRole('button', { name: 'Réessayer' })).toBeVisible();
    expect(screen.queryByText(/pas les droits/)).toBeNull();
  });

  it('une boîte introuvable se dit « introuvable », pas « rien à afficher »', async () => {
    await renderScreen(<BoitePage />, {
      path: '/envoi/boites/$boiteId',
      url: '/envoi/boites/00000000-0000-4000-8000-000000000000',
      handlers: [http.get('*/envoi/boites/:id', () => HttpResponse.json({ message: 'Introuvable' }, { status: 404 }))],
    });
    expect(await screen.findByText('Ressource introuvable')).toBeVisible();
    expect(screen.queryByText('Rien à afficher pour le moment')).toBeNull();
  });
});
