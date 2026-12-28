/**
 * Recette V3-V4 : R1 (étape 4 sans boîte), R6 (liste : envoi fermé, plus de « 125 % »), R9 (un bouton gris dit pourquoi).
 * Réponses à la forme du VRAI serveur (réglages fermés, contrôles « à surveiller ») ; données fictives.
 */
import { beforeEach, describe, expect, it } from 'vitest';
import { fireEvent, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse, type HttpHandler } from 'msw';
import { CampagnesPage } from '@/features/envoi/campagnes/CampagnesPage';
import { CampagneSuiviPage } from '@/features/envoi/campagnes/CampagneSuiviPage';
import { NouvelleCampagnePage } from '@/features/envoi/campagnes/NouvelleCampagnePage';
import { ficheDemo, handlers as handlersCampagnes } from '@/demo/handlers/envoi/campagnes.handlers';
import { handlers as handlersCreation } from '@/demo/handlers/envoi/creation.handlers';
import { demoDb } from '@/demo/base';
import { renderScreen } from '../../helpers/renderScreen';
import { getJson } from '../../msw/handlers';

const LISTE = '/envoi/campagnes';
const NOUVELLE = '/envoi/campagnes/nouvelle';

/** 8 personnes, 2 relances déjà parties : 10 messages. L'ancien calcul affichait « 10 envoyés sur 8 · 125 % ». */
const DIX_SUR_HUIT = {
  id: 'c1', nom: 'Avec relances', statut: 'en_cours', envoyes: 10, touches: 8, total: 8, reponses: 1, reponses_interessees: 0, etapes: 2, boites: [], version: 1, blocage: null,
  envoi_ferme: true, prochain_envoi_le: null, cree_le: '2027-01-10T00:00:00Z', cible: { libelle: 'L', reference: '1', total: 8, type: 'liste' },
};

const page = (campagne: object) => getJson(LISTE, { data: [campagne], par_statut: { en_cours: 1 }, maintenant: '2027-01-12T00:00:00Z', meta: { total: 1, page: 1, par_page: 200, pages: 1 } });

async function ouvrirListe(campagne: object) {
  await renderScreen(<CampagnesPage />, { path: LISTE, url: LISTE, handlers: [page(campagne)], landingRoutes: [NOUVELLE, '/envoi/campagnes/$campagneId'] });
  await screen.findByTestId('tuiles-campagnes');
}

async function ouvrirAssistant(plus: HttpHandler[] = [], url = `${NOUVELLE}?etiquette=salon-artisans-2026`) {
  const contexte = http.get('*/envoi/creation/contexte', () => HttpResponse.json({ maintenant: '2027-01-12T09:00:00.000Z', fuseau: 'Europe/Paris', capacites: { ab: false, boites: false, plafond: false } }));
  await renderScreen(<NouvelleCampagnePage />, { path: NOUVELLE, url, handlers: [...plus, contexte, ...handlersCreation], landingRoutes: [LISTE] });
  await screen.findByRole('list', { name: 'Étapes' });
  return userEvent.setup();
}

/** Le bouton est gris ET sa raison, visible, lui est reliée. */
async function grisParce(nom: RegExp | string, raison: RegExp) {
  const bouton = await screen.findByRole('button', { name: nom });
  await waitFor(() => { expect(bouton).toHaveAccessibleDescription(raison); });
  expect(bouton).toBeDisabled();
  expect(screen.getByText(raison)).toBeVisible();
}

async function suite(user: ReturnType<typeof userEvent.setup>, nom: RegExp) {
  const b = await screen.findByRole('button', { name: nom });
  await waitFor(() => { expect(b).toBeEnabled(); });
  expect(b).not.toHaveAccessibleDescription();
  await user.click(b);
}

beforeEach(() => { demoDb.reinitialiser(); });

describe('R6 — la liste dit que l’envoi est fermé, et compare des personnes à des personnes', () => {
  it('envoi fermé : le même bandeau que la fiche ; ouvert : aucun bandeau', async () => {
    await ouvrirListe(DIX_SUR_HUIT);
    expect(screen.getByTestId('bandeau-envoi-ferme')).toHaveTextContent('Envoi réel fermé : rien ne part.');
  });

  it('envoi ouvert : aucun bandeau', async () => {
    await ouvrirListe({ ...DIX_SUR_HUIT, envoi_ferme: false });
    expect(screen.queryByTestId('bandeau-envoi-ferme')).toBeNull();
  });

  it('liste : 8 personnes sur 8, les 10 messages à part', async () => {
    await ouvrirListe(DIX_SUR_HUIT);
    const barre = screen.getByRole('progressbar');
    expect(barre).toHaveAttribute('aria-valuenow', '100');
    const ligne = screen.getByRole('row', { name: /Avec relances/ });
    expect(ligne).toHaveTextContent('8 / 8 personnes');
    expect(ligne).toHaveTextContent('10 messages');
    expect(screen.getByTestId('tuiles-campagnes')).toHaveTextContent('8 / 8 personnes');
    expect(document.body.textContent).not.toMatch(/10 (\/|sur) 8/);
  });

  it('fiche : jamais plus de 100 %, ni des messages rapportés à des personnes', async () => {
    const modele = demoDb.campagnes.trouver('cmp-01')!;
    const fiche = { ...ficheDemo(modele), campagne: DIX_SUR_HUIT };
    await renderScreen(<CampagneSuiviPage />, { path: '/envoi/campagnes/$campagneId', url: '/envoi/campagnes/c1', handlers: [getJson('/envoi/campagnes/c1', fiche), ...handlersCampagnes], landingRoutes: [LISTE, NOUVELLE] });
    expect(await screen.findByText(/8 personnes touchées sur 8 · 10 messages envoyés/)).toBeVisible();
    expect(screen.getByTestId('tuile-envoyes')).toHaveTextContent(/8 personnes touchées sur 8 · 100 %/);
    expect(document.body.textContent).not.toMatch(/125|10 envoyés sur 8/);
  });
});

describe('R9 — un bouton gris dit pourquoi', () => {
  it('étape 1 sans cible', async () => {
    await ouvrirAssistant([], NOUVELLE);
    await grisParce(/Continuer : message/, /Choisissez d’abord qui reçoit/);
  });

  it('étape 3 sans jour de départ, puis la raison disparaît', async () => {
    const user = await ouvrirAssistant();
    await suite(user, /Continuer : message/);
    await waitFor(() => { expect(screen.getByLabelText('Message 1')).not.toHaveValue(''); });
    await suite(user, /Continuer : quand/);
    await grisParce(/Continuer : vérification/, /Choisissez d’abord le jour de départ, ou le départ au clic sur « Lancer »/);
    fireEvent.change(screen.getByLabelText('Jour'), { target: { value: '2027-01-20' } });
    await waitFor(() => { expect(screen.getByRole('button', { name: /Continuer : vérification/ })).toBeEnabled(); });
    expect(screen.queryByText(/Choisissez d’abord le jour de départ/)).toBeNull();
  });

  it('étape 3, heure du serveur illisible : « Demain 9:00 » dit pourquoi', async () => {
    const user = await ouvrirAssistant([http.get('*/envoi/creation/contexte', () => HttpResponse.json({}, { status: 500 }))]);
    await suite(user, /Continuer : message/);
    await waitFor(() => { expect(screen.getByLabelText('Message 1')).not.toHaveValue(''); });
    await suite(user, /Continuer : quand/);
    await grisParce('Demain 9:00', /L’heure du serveur n’a pas pu être lue/);
  });

  it('étape 4 : bloquée, elle dit quoi corriger ; étape 5 : le code d’abord', async () => {
    let bloquant = true;
    const controle = (etat: string) => ({ code: 'boites_pretes', libelle: 'Boîtes d’envoi prêtes', etat, detail: 'Détail du serveur.' });
    const user = await ouvrirAssistant([http.get('*/envoi/brouillons/*/controles', () => HttpResponse.json(bloquant ? { controles: [controle('bloquant')], bloquants: 1 } : { controles: [controle('attention')], bloquants: 0 })),
      http.post('*/envoi/brouillons/*/validation/code', () => HttpResponse.json({ envoye_a: 'v***@exemple.test', expire_le: '2027-01-12T09:10:00.000Z' }))]);
    await suite(user, /Continuer : message/);
    await waitFor(() => { expect(screen.getByLabelText('Message 1')).not.toHaveValue(''); });
    await suite(user, /Continuer : quand/);
    await user.click(await screen.findByRole('button', { name: 'Au clic sur « Lancer »' }));
    await suite(user, /Continuer : vérification/);
    await grisParce(/Continuer : lancement/, /Corrigez d’abord/);
    const lancement = () => within(screen.getByRole('list', { name: 'Étapes' })).getByRole('button', { name: /Lancement/ });
    expect(lancement()).toBeDisabled();
    expect(lancement()).toHaveAccessibleDescription('Étapes grisées : corrigez d’abord ce qui est marqué « Bloquant » à l’étape 4, Vérification.');

    bloquant = false;
    await user.click(screen.getByRole('button', { name: 'Revérifier' }));
    // R1 : « à surveiller » ne bloque pas, et l'écran ne prétend pas que tout est au vert.
    expect(await screen.findByText('Rien ne bloque · 1 point à surveiller')).toBeVisible();
    expect(screen.queryByText(/au vert/)).toBeNull();
    expect(lancement()).toBeEnabled();
    expect(screen.queryByText(/Étapes grisées/)).toBeNull();
    expect(within(screen.getByRole('list', { name: 'Contrôles avant lancement' })).getByText('À surveiller')).toBeVisible();
    await suite(user, /Continuer : lancement/);

    await grisParce('Valider et programmer', /Demandez d’abord le code/);
    await user.click(screen.getByRole('button', { name: 'Envoyer le code par e-mail' }));
    await grisParce('Valider et programmer', /Saisissez les 6 chiffres/);
  });

  it('frise : la raison des étapes grisées est écrite et reliée à chacune, puis disparaît', async () => {
    const user = await ouvrirAssistant([], NOUVELLE);
    const frise = () => within(screen.getByRole('list', { name: 'Étapes' }));
    for (const nom of [/Message/, /Quand/, /Vérification/, /Lancement/]) {
      expect(frise().getByRole('button', { name: nom })).toBeDisabled();
      expect(frise().getByRole('button', { name: nom })).toHaveAccessibleDescription('Étapes grisées : elles s’ouvrent quand la cible est choisie.');
    }
    expect(frise().getByRole('button', { name: /Cible/ })).not.toHaveAccessibleDescription();
    expect(screen.getByText('Étapes grisées : elles s’ouvrent quand la cible est choisie.')).toBeVisible();
    await user.click((await screen.findAllByRole('radio'))[0]!);
    await waitFor(() => { expect(screen.getByText('Étapes grisées : terminez d’abord les étapes qui précèdent.')).toBeVisible(); });
  });
});
