/**
 * DM2-ASS — l'éditeur de message : contrôleur de contenu, versions A/B de
 * l'objet, enregistrement d'une nouvelle version, aperçu.
 */
import { beforeEach, describe, expect, it } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse } from 'msw';
import { MessageEditeurPage } from '@/features/envoi/messages/MessageEditeurPage';
import { handlers } from '@/demo/handlers/envoi/creation.handlers';
import { demoDb } from '@/demo/base';
import { renderScreen } from '../../helpers/renderScreen';

const CHEMIN = '/envoi/campagnes/messages/$messageId';

async function ouvrir(id: string) {
  const view = await renderScreen(<MessageEditeurPage />, {
    path: CHEMIN,
    url: `/envoi/campagnes/messages/${id}`,
    handlers,
    landingRoutes: ['/envoi/campagnes/messages'],
  });
  await screen.findByRole('textbox', { name: 'Texte' });
  return { ...view, user: userEvent.setup() };
}

describe('MessageEditeurPage', () => {
  beforeEach(() => {
    demoDb.reinitialiser();
  });

  it('un message sain affiche des contrôles au vert', async () => {
    await ouvrir('msg-1');
    const region = await screen.findByRole('region', { name: 'Contrôles' });
    expect(await within(region).findByText('Aucun mot interdit')).toBeVisible();
    expect(within(region).getByText(/Bloc d’information/)).toBeVisible();
  });

  it('un mot interdit apparaît dans les contrôles', async () => {
    const { user } = await ouvrir('msg-1');
    await user.type(screen.getByRole('textbox', { name: 'Texte' }), ' Offre gratuite.');
    const region = screen.getByRole('region', { name: 'Contrôles' });
    expect(await within(region).findByText(/Mot interdit : « gratuit »/)).toBeVisible();
  });

  it('le bloc d’information (art. 14) ne peut pas être coupé, et aucun objet B n’est proposé', async () => {
    await ouvrir('msg-1');
    expect(screen.queryByRole('switch')).toBeNull();
    expect(screen.getByText(/Toujours ajoutés sous le message, sans exception/)).toBeVisible();
    expect(screen.queryByRole('button', { name: /Ajouter une version/ })).toBeNull();
    expect(screen.getByRole('button', { name: 'M’envoyer un test' })).toBeDisabled();
    expect(screen.getByRole('button', { name: 'M’envoyer un test' })).toHaveAccessibleDescription(/Fermé pour l’instant/);
  });

  it('le nom d’un message existant ne se modifie pas, et l’écran le dit', async () => {
    await ouvrir('msg-1');
    const nom = screen.getByRole('textbox', { name: 'Nom du message type' });
    expect(nom).toHaveAttribute('readonly');
    expect(nom).toHaveAccessibleDescription(/ne change plus/);
  });

  it('enregistrer ajoute une version et garde la première', async () => {
    const { user } = await ouvrir('msg-3');
    await user.type(screen.getByRole('textbox', { name: 'Objet' }), ' bis');
    await user.click(screen.getByRole('button', { name: 'Enregistrer la version' }));
    expect(await screen.findByText(/Version 2 enregistrée/)).toBeVisible();
    await waitFor(() => { expect(demoDb.messagesTypes.trouver('msg-3')?.versions).toHaveLength(2); });
    // On n'écrase jamais.
    expect(demoDb.messagesTypes.trouver('msg-3')!.versions[0]?.numero).toBe(1);
  });

  it('« Archiver » demande confirmation ; archivé, ni « Désarchiver » ni « Valider », mais une copie', async () => {
    const { user } = await ouvrir('msg-1');
    await user.click(screen.getByRole('button', { name: 'Archiver' }));
    expect(await screen.findByRole('dialog')).toHaveTextContent('ne peut pas être annulé');
    expect(screen.queryByText(/Ce message est archivé/)).toBeNull();
    await user.click(await screen.findByRole('button', { name: 'Archiver le message' }));
    const copier = await screen.findByRole('button', { name: 'Créer une copie' });
    expect(screen.queryByRole('button', { name: /Désarchiver|Valider|Enregistrer/ })).toBeNull();
    const avant = demoDb.messagesTypes.compter();
    await user.click(copier);
    await waitFor(() => { expect(demoDb.messagesTypes.compter()).toBe(avant + 1); });
  });

  it('l’aperçu montre le bloc d’information et le lien de désinscription, tels qu’ils partiront', async () => {
    await ouvrir('msg-1');
    const apercu = await screen.findByRole('region', { name: 'Aperçu réel' });
    const pied = await within(apercu).findByTestId('apercu-pied');
    expect(pied).toHaveTextContent('Se désinscrire : (lien propre à chaque personne, créé au départ)');
    expect(pied).toHaveTextContent('Vous pouvez vous y opposer');
    expect(within(apercu).queryByText(/s’ajoutent à la fin/)).not.toBeInTheDocument();
  });

  it('identité incomplète : l’aperçu dit que rien ne partira', async () => {
    await renderScreen(<MessageEditeurPage />, {
      path: CHEMIN,
      url: '/envoi/campagnes/messages/msg-1',
      handlers: [http.post('*/envoi/messages/apercu', () => HttpResponse.json({ objet: 'O', corps: 'C', de: 'Nom', pied: null })), ...handlers],
      landingRoutes: ['/envoi/campagnes/messages'],
    });
    const apercu = await screen.findByRole('region', { name: 'Aperçu réel' });
    expect(await within(apercu).findByRole('alert')).toHaveTextContent('rien ne partira');
  });

  it('l’aperçu réel remplace les champs pour le destinataire choisi, et bascule en téléphone', async () => {
    const { user } = await ouvrir('msg-1');
    const apercu = await screen.findByRole('region', { name: 'Aperçu réel' });
    expect(await within(apercu).findByText(/Bonjour Paul/)).toBeVisible();
    await user.click(within(apercu).getByRole('button', { name: 'Téléphone' }));
    expect(within(apercu).getByTestId('apercu-mail')).toHaveAttribute('data-format', 'telephone');
  });
});

describe('MessageEditeurPage, formulaire vierge', () => {
  it('sans objet : aucun appel d’aperçu ni de contrôle, aucune fausse panne', async () => {
    const appels: string[] = [];
    const refus = (chemin: string) =>
      http.post(`*/envoi/messages/${chemin}`, () => {
        appels.push(chemin);
        return HttpResponse.json({ message: 'L’objet et le texte sont obligatoires.' }, { status: 422 });
      });
    await renderScreen(<MessageEditeurPage />, {
      path: CHEMIN,
      url: '/envoi/campagnes/messages/nouveau',
      handlers: [refus('apercu'), refus('controler'), ...handlers],
      landingRoutes: ['/envoi/campagnes/messages'],
    });
    await screen.findByRole('textbox', { name: 'Texte' });
    await new Promise((r) => setTimeout(r, 700));
    expect(appels).toEqual([]);
    expect(screen.queryByRole('alert')).not.toBeInTheDocument();
    expect(screen.getByText('Écrivez l’objet et le texte pour voir l’aperçu.')).toBeVisible();
  });
});
