/**
 * Recette U1 — les boutons de l'éditeur écrivent la syntaxe de l'envoi. La saisie envoyée par l'écran est comparée à
 * `backend/tests/fixtures/envoi/champs-ecran.json`, que `ChampsMessagesU1Test.php` rejoue sur les vraies routes jusqu'au faux serveur.
 */
import { readFileSync } from 'node:fs';
import path from 'node:path';
import { beforeEach, describe, expect, it } from 'vitest';
import { fireEvent, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse, type HttpHandler } from 'msw';
import { MessageEditeurPage } from '@/features/envoi/messages/MessageEditeurPage';
import { MessagesTypesPage } from '@/features/envoi/messages/MessagesTypesPage';
import { CHAMPS_DEMO, CORPS_PROPOSE_DEMO, handlers } from '@/demo/handlers/envoi/creation.handlers';
import { demoDb } from '@/demo/base';
import { renderScreen } from '../../helpers/renderScreen';

const JEU = JSON.parse(readFileSync(path.resolve(__dirname, '../../../../backend/tests/fixtures/envoi/champs-ecran.json'), 'utf8')) as {
  champs: Array<{ champ: string; libelle: string; insertion: string }>;
  corps_propose: string;
  message: { titre_message: string; objet: string; corps: string } & Record<string, unknown>;
};

async function ouvrir(id: string, plus: HttpHandler[] = []) {
  await renderScreen(<MessageEditeurPage />, { path: '/envoi/campagnes/messages/$messageId', url: `/envoi/campagnes/messages/${id}`, handlers: [...plus, ...handlers], landingRoutes: ['/envoi/campagnes/messages'] });
  return { user: userEvent.setup(), texte: await screen.findByRole('textbox', { name: 'Texte' }) };
}
const ancien = (corps: string) => {
  demoDb.messagesTypes.ajouter({ id: 'msg-ancien', nom: 'Message ancien', version_courante: 1, utilise_par: 0, versions: [{ numero: 1, objet: 'Objet', objet_b: null, corps, modifie_le: '2027-01-11T10:00:00.000Z' }] });
};

beforeEach(() => { demoDb.reinitialiser(); });

describe('champs de fusion (U1)', () => {
  it('la démo propose exactement les champs du serveur', () => {
    expect(CHAMPS_DEMO.map((c) => ({ champ: c.nom, libelle: c.libelle, insertion: c.insertion }))).toEqual(JEU.champs);
    expect(CORPS_PROPOSE_DEMO).toBe(JEU.corps_propose);
  });

  it('chaque bouton insère la syntaxe de l’envoi, au clavier ; ce qui est enregistré est ce que le serveur rejoue', async () => {
    let envoye: unknown = null;
    const releve = http.post('*/envoi/messages', async ({ request }) => { envoye = await request.clone().json(); return undefined; });
    const { user, texte } = await ouvrir('nouveau', [releve]);
    expect(texte).toHaveValue(JEU.corps_propose);
    (texte as HTMLTextAreaElement).setSelectionRange(0, 0);
    for (const c of JEU.champs) {
      const avant = (texte as HTMLTextAreaElement).value;
      const place = (texte as HTMLTextAreaElement).selectionStart;
      screen.getByRole('button', { name: `Insérer le champ ${c.libelle}` }).focus();
      await user.keyboard('{Enter}');
      expect(texte).toHaveValue(avant.slice(0, place) + c.insertion + avant.slice(place));
      expect(texte).toHaveFocus();
      expect((texte as HTMLTextAreaElement).selectionStart).toBe(place + c.insertion.length);
    }
    await user.type(screen.getByRole('textbox', { name: 'Objet' }), JEU.message.objet);
    const { titre_message, ...reste } = JEU.message;
    await user.click(screen.getByRole('button', { name: 'Enregistrer la version' }));
    await waitFor(() => { expect(envoye).toEqual({ nom: titre_message, ...reste }); });
  });

  it('un champ mal écrit : le contrôle est rouge, l’aperçu dit que le message ne part pas, l’enregistrement est refusé avec la correction', async () => {
    const { user, texte } = await ouvrir('msg-1');
    fireEvent.change(texte, { target: { value: 'Bonjour {prénom},' } });
    const correction = /Écrivez \{\{prenom\|Madame, Monsieur\}\} à la place/;
    expect(await within(screen.getByRole('region', { name: 'Contrôles' })).findByText(correction)).toBeVisible();
    expect(await within(screen.getByRole('region', { name: 'Aperçu réel' })).findByRole('alert')).toHaveTextContent(/Ce message ne peut pas partir\. .*\{\{prenom\|Madame, Monsieur\}\}/);
    await user.click(screen.getByRole('button', { name: 'Enregistrer la version' }));
    await waitFor(() => { expect(screen.getAllByText(correction)).toHaveLength(3); });
    expect(demoDb.messagesTypes.trouver('msg-1')?.versions).toHaveLength(3);
  });

  it('l’aperçu est celui du destinataire montré, dès l’ouverture', async () => {
    let demande: unknown = null;
    await ouvrir('msg-1', [http.post('*/envoi/messages/apercu', async ({ request }) => { demande = ((await request.clone().json()) as Record<string, unknown>)['destinataire_exemple_id']; return undefined; })]);
    await waitFor(() => { expect(demande).toBe('ex-paul'); });
  });

  it('un ancien message mal écrit est signalé dans la liste et dans l’éditeur, sans être réécrit', async () => {
    ancien('Bonjour {prénom}');
    const { texte } = await ouvrir('msg-ancien');
    expect(texte).toHaveValue('Bonjour {prénom}');
    expect(screen.getByText(/La version 1 ne peut pas partir\. Elle n’a pas été changée/)).toBeVisible();
  });

  it('dans la liste, un ancien message mal écrit porte « Champ à corriger »', async () => {
    ancien('Bonjour {prénom}');
    await renderScreen(<MessagesTypesPage />, { path: '/envoi/campagnes/messages', url: '/envoi/campagnes/messages', handlers, landingRoutes: ['/envoi/campagnes/messages/$messageId'] });
    const ligne = (await screen.findByRole('link', { name: 'Message ancien' })).closest('li')!;
    expect(within(ligne).getByText('Champ à corriger')).toBeVisible();
    expect(screen.getAllByText('Champ à corriger')).toHaveLength(1);
  });

  it('champs illisibles : l’éditeur reste, le dit, et « Réessayer » les ramène', async () => {
    let panne = true;
    const { user } = await ouvrir('msg-1', [http.get('*/envoi/creation/contexte', () => (panne ? HttpResponse.json({}, { status: 500 }) : undefined))]);
    expect(await screen.findByText('Les champs n’ont pas pu être lus.', {}, { timeout: 5000 })).toBeVisible();
    panne = false;
    await user.click(screen.getByRole('button', { name: 'Réessayer' }));
    expect(await screen.findByRole('button', { name: 'Insérer le champ Prénom' })).toBeVisible();
  });
});
