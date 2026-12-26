/**
 * Étape 3 de l'assistant : une campagne part d'un seul domaine. Aucune boîte n'est cochée d'office ; on choisit un domaine,
 * puis ses boîtes. Faux serveur local, adresses en `example.test`.
 */
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse } from 'msw';
import { useState } from 'react';
import { EtapeDepart } from '@/features/envoi/creation/EtapeDepart';
import { SAISIE_INITIALE, type Saisie } from '@/features/envoi/creation/saisie';
import { NouvelleCampagnePage } from '@/features/envoi/campagnes/NouvelleCampagnePage';
import { handlers } from '@/demo/handlers/envoi/creation.handlers';
import { demoDb } from '@/demo/base';
import { renderScreen } from '../../helpers/renderScreen';

const BOITES = [
  { id: 'a1', adresse: 'contact@un.example.test', statut: 'prete', quota_jour: 10 },
  { id: 'a2', adresse: 'second@un.example.test', statut: 'prete', quota_jour: 10 },
  { id: 'b1', adresse: 'contact@deux.example.test', statut: 'prete', quota_jour: 10 },
];

let derniere: Saisie;
const suite = vi.fn();

function Etape({ initiale }: { initiale: Saisie }) {
  const [saisie, setSaisie] = useState(initiale);
  derniere = saisie;
  return <EtapeDepart saisie={saisie} modifier={(patch) => { setSaisie((s) => ({ ...s, ...patch })); }} restant={20} suite={suite} retour={() => {}} />;
}

async function ouvrir(initiale: Saisie = SAISIE_INITIALE) {
  await renderScreen(<Etape initiale={initiale} />, {
    path: '/e', url: '/e',
    handlers: [
      http.get('*/envoi/creation/boites', () => HttpResponse.json({ data: BOITES })),
      http.get('*/envoi/creation/contexte', () => HttpResponse.json({ maintenant: '2027-01-12T09:00:00.000Z', fuseau: 'Europe/Paris', capacites: { ab: false, boites: true, plafond: false } })),
    ],
  });
  await screen.findByRole('combobox', { name: 'Domaine d’envoi' });
}

const cases = (): HTMLInputElement[] => screen.queryAllByRole<HTMLInputElement>('checkbox');

describe('Étape 3 — un seul domaine par campagne', () => {
  beforeEach(() => { derniere = SAISIE_INITIALE; suite.mockClear(); });

  it('aucune_boite_preselectionnee', async () => {
    await ouvrir();
    await waitFor(() => { expect(derniere.capacites.boites).toBe(true); });
    expect(derniere.boites).toEqual([]);
    expect(cases()).toHaveLength(0);
    expect(screen.getByRole('combobox', { name: 'Domaine d’envoi' })).toHaveValue('');
  });

  it('un_seul_domaine_selectionnable', async () => {
    const user = userEvent.setup();
    await ouvrir();
    const domaine = screen.getByRole('combobox', { name: 'Domaine d’envoi' });
    await waitFor(() => { expect(domaine).toBeEnabled(); });
    await user.selectOptions(domaine, 'un.example.test');
    expect(cases()).toHaveLength(2);
    expect(cases().filter((c) => c.checked)).toHaveLength(0);
    await user.click(screen.getByRole('checkbox', { name: /contact@un\.example\.test/ }));
    expect(derniere.boites).toEqual(['a1']);

    await user.selectOptions(domaine, 'deux.example.test');
    expect(derniere.boites).toEqual([]);
    expect(cases()).toHaveLength(1);
    await user.click(screen.getByRole('checkbox', { name: /contact@deux\.example\.test/ }));
    expect(derniere.boites).toEqual(['b1']);
  });

  it('un ancien brouillon à deux domaines est signalé, et choisir un domaine efface le mélange', async () => {
    const user = userEvent.setup();
    await ouvrir({ ...SAISIE_INITIALE, boites: ['a1', 'b1'], boitesChoisies: true });
    expect(await screen.findByText(/plusieurs domaines/)).toBeInTheDocument();
    const domaine = screen.getByRole('combobox', { name: 'Domaine d’envoi' });
    await waitFor(() => { expect(domaine).toBeEnabled(); });
    await user.selectOptions(domaine, 'un.example.test');
    expect(derniere.boites).toEqual([]);
  });

  it('un domaine choisi sans boîte cochée bloque la suite, avec un message', async () => {
    const user = userEvent.setup();
    await ouvrir({ ...SAISIE_INITIALE, depart: 'immediat' });
    const domaine = screen.getByRole('combobox', { name: 'Domaine d’envoi' });
    await waitFor(() => { expect(domaine).toBeEnabled(); });
    await user.selectOptions(domaine, 'un.example.test');

    expect(screen.getByText(/Cochez au moins une boîte de ce domaine, ou revenez à « Aucun choix »/)).toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: /Continuer : vérification/ }));
    expect(suite).not.toHaveBeenCalled();

    await user.click(screen.getByRole('checkbox', { name: /contact@un\.example\.test/ }));
    await user.click(screen.getByRole('button', { name: /Continuer : vérification/ }));
    expect(suite).toHaveBeenCalledTimes(1);
  });

  it('« Aucun choix » laisse continuer sans boîte', async () => {
    const user = userEvent.setup();
    await ouvrir({ ...SAISIE_INITIALE, depart: 'immediat' });
    const domaine = screen.getByRole('combobox', { name: 'Domaine d’envoi' });
    await waitFor(() => { expect(domaine).toBeEnabled(); });
    await user.selectOptions(domaine, 'un.example.test');
    await user.selectOptions(domaine, '');
    await user.click(screen.getByRole('button', { name: /Continuer : vérification/ }));
    expect(suite).toHaveBeenCalledTimes(1);
  });
});

const CHEMIN = '/envoi/campagnes/nouvelle';
const boutonFrise = (nom: RegExp) => within(screen.getByRole('list', { name: 'Étapes' })).getByRole('button', { name: nom });
const BLOCAGE_FRISE = /Étapes grisées : cochez au moins une boîte de ce domaine, ou revenez à « Aucun choix »/;

/** L'assistant entier jusqu'à l'étape 4 (sans choix de domaine), puis « Retour » à l'étape 3. */
async function retourDepuisVerification() {
  await renderScreen(<NouvelleCampagnePage />, { path: CHEMIN, url: `${CHEMIN}?etiquette=salon-artisans-2026`, handlers, landingRoutes: ['/envoi/campagnes/$campagneId'] });
  const user = userEvent.setup();
  const cliquer = async (nom: RegExp) => {
    const bouton = await screen.findByRole('button', { name: nom });
    await waitFor(() => { expect(bouton).toBeEnabled(); });
    await user.click(bouton);
  };
  await cliquer(/Continuer : message/);
  await cliquer(/Continuer : quand/);
  await cliquer(/Demain 9:00/);
  await cliquer(/Continuer : vérification/);
  await screen.findByRole('list', { name: 'Contrôles avant lancement' });
  await cliquer(/^Retour/);
  const domaine = await screen.findByRole('combobox', { name: 'Domaine d’envoi' });
  await screen.findByRole('option', { name: 'prospection-d.example' });
  await waitFor(() => { expect(domaine).toBeEnabled(); });
  return { user, domaine };
}

describe('Assistant entier — la frise ne contourne pas le domaine sans boîte', () => {
  beforeEach(() => { demoDb.reinitialiser(); });

  it('domaine choisi sans boîte : « 4 » est désactivé dans la frise, à l’étape 3 comme depuis l’étape 2', async () => {
    const { user, domaine } = await retourDepuisVerification();
    expect(boutonFrise(/Vérification/)).toBeEnabled();
    await user.selectOptions(domaine, 'prospection-d.example');

    expect(boutonFrise(/Vérification/)).toBeDisabled();
    expect(screen.getByText(BLOCAGE_FRISE)).toBeVisible();

    await user.click(boutonFrise(/Message/));
    await screen.findByLabelText('Message 1');
    expect(boutonFrise(/Vérification/)).toBeDisabled();
    expect(screen.getByText(BLOCAGE_FRISE)).toBeVisible();

    // Le domaine voulu est gardé au retour à l'étape 3.
    await user.click(boutonFrise(/Quand/));
    expect(await screen.findByRole('combobox', { name: 'Domaine d’envoi' })).toHaveValue('prospection-d.example');
  });

  it('témoin : avec une boîte cochée, ou avec « Aucun choix », la frise reste ouverte', async () => {
    const { user, domaine } = await retourDepuisVerification();
    await user.selectOptions(domaine, 'prospection-d.example');
    await user.click(screen.getByRole('checkbox', { name: /marc@prospection-d/ }));
    expect(boutonFrise(/Vérification/)).toBeEnabled();

    await user.selectOptions(domaine, '');
    expect(boutonFrise(/Vérification/)).toBeEnabled();
    expect(screen.queryByText(BLOCAGE_FRISE)).toBeNull();
  });

  it('brouillon rouvert à l’étape 4 : retour à l’étape 3, domaine sans boîte, « 4 » désactivé ; le domaine voulu ne part pas au serveur', async () => {
    const brouillon = {
      id: 'bro-rouvert', nom: 'Brouillon rouvert', etape_courante: 4, etapes_faites: [1, 2, 3],
      contenu: { nom: 'Brouillon rouvert', cible: { type: 'etiquette', reference: 'salon-artisans-2026', libelle: 'salon-artisans-2026' }, sequence: [{ etape: 1, message_id: 'msg-1', delai_jours: 0 }], depart_immediat: true, boites: [] },
      mis_a_jour_le: '2027-01-12T08:00:00Z', version: 1, campagne_id: null, annulable_jusqua: null,
    };
    const envoyes: string[] = [];
    await renderScreen(<NouvelleCampagnePage />, {
      path: CHEMIN, url: `${CHEMIN}?brouillon=bro-rouvert`, landingRoutes: ['/envoi/campagnes/$campagneId'],
      handlers: [
        http.get('*/envoi/brouillons/bro-rouvert', () => HttpResponse.json(brouillon)),
        http.put('*/envoi/brouillons/bro-rouvert/etapes/*', async ({ request }) => { envoyes.push(await request.text()); return HttpResponse.json(brouillon); }),
        ...handlers,
      ],
    });
    const user = userEvent.setup();
    await screen.findByRole('list', { name: 'Étapes' });
    await user.click(boutonFrise(/Quand/));
    const domaine = await screen.findByRole('combobox', { name: 'Domaine d’envoi' });
    await screen.findByRole('option', { name: 'prospection-d.example' });
    await waitFor(() => { expect(domaine).toBeEnabled(); });
    await user.selectOptions(domaine, 'prospection-d.example');

    expect(boutonFrise(/Vérification/)).toBeDisabled();
    await waitFor(() => { expect(envoyes.length).toBeGreaterThan(0); }, { timeout: 4000 });
    expect(envoyes.join('')).not.toMatch(/domaineVoulu|prospection-d\.example/);
  });
});
