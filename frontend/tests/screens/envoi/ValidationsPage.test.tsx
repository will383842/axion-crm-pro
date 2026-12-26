/** « À valider à la main » : lien montré et jamais ouvert par l'écran, deux gestes, droits. Données FICTIVES (jeu de démo). */
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse, type HttpHandler } from 'msw';

import { lienSur, ValidationsPage, type Validation } from '@/features/envoi/reponses/ValidationsPage';
import { demoDb } from '@/demo/base';
import { handlers } from '@/demo/handlers/envoi/validations.handlers';
import { api } from '@/demo/outils';
import { renderScreen } from '../../helpers/renderScreen';

const droits = (...permissions: string[]) => http.get(api('/auth/me'), () => HttpResponse.json({ id: 'u1', permissions }));
const monter = (plus: HttpHandler[] = [droits('users.manage', 'workspaces.manage')]) =>
  renderScreen(<ValidationsPage />, { path: '/envoi/reponses/a-valider', url: '/envoi/reponses/a-valider', handlers: [...plus, ...handlers] });
const ligne = (nom: string) => screen.findByRole('article', { name: nom });

describe('ValidationsPage', () => {
  beforeEach(() => { demoDb.reinitialiser(); });

  it('montre entreprise, adresse, boîte, filtre, et le lien avec son domaine, dans un nouvel onglet sans référent', async () => {
    const ouvrir = vi.spyOn(window, 'open');
    await monter();
    const carte = await ligne('Menuiserie fictive');
    for (const texte of [/contact@menuiserie\.example\.test/, /claire@envoi\.example\.test/, /Mailinblack/, /Pour que votre message soit remis à son destinataire/]) expect(carte).toHaveTextContent(texte);
    const lien = within(carte).getByRole('link', { name: /Ouvrir le lien de validation/ });
    expect(lien).toHaveAttribute('href', 'https://filtre-a.example.test/validation/jeton-fictif');
    expect(lien).toHaveAttribute('target', '_blank');
    expect(lien).toHaveAttribute('rel', 'noopener noreferrer');
    expect(within(carte).getByText('filtre-a.example.test')).toBeVisible();
    expect(ouvrir).not.toHaveBeenCalled();
    expect(within(await ligne('Imprimerie fictive')).queryByRole('link')).toBeNull();
  });

  it('« C’est validé » puis « Abandonner » : chaque ligne quitte la liste, l’effet est dit', async () => {
    const user = userEvent.setup();
    await monter();
    await user.click(within(await ligne('Menuiserie fictive')).getByRole('button', { name: 'C’est validé' }));
    expect(await screen.findByText(/les relances reprennent/)).toBeInTheDocument();
    await waitFor(() => expect(screen.queryByRole('article', { name: 'Menuiserie fictive' })).toBeNull());
    await user.click(within(await ligne('Imprimerie fictive')).getByRole('button', { name: 'Abandonner' }));
    expect(await screen.findByText(/sort de la séquence\. Rien n’est effacé/)).toBeInTheDocument();
    expect(await screen.findByText('Rien à valider')).toBeInTheDocument();
  });

  it('« C’est validé » sur une personne arrêtée entre-temps : l’écran ne dit pas que les relances reprennent', async () => {
    const user = userEvent.setup();
    await monter([droits('workspaces.manage'), http.post(api('/envoi/validations/:id/valider'), () => HttpResponse.json({ decision: 'valide', relances_reprises: false }))]);
    await user.click(within(await ligne('Menuiserie fictive')).getByRole('button', { name: 'C’est validé' }));
    expect(await screen.findByText(/Aucune relance ne repart/)).toBeInTheDocument();
  });

  it('« C’est une réponse de la personne » : l’écran dit où la retrouver, la ligne part', async () => {
    const user = userEvent.setup();
    await monter();
    await user.click(within(await ligne('Menuiserie fictive')).getByRole('button', { name: 'C’est une réponse de la personne' }));
    expect(await screen.findByText(/séquence est arrêtée.*« À traiter »/)).toBeInTheDocument();
    await waitFor(() => expect(screen.queryByRole('article', { name: 'Menuiserie fictive' })).toBeNull());
  });

  it('refus du serveur : la phrase est dite, la ligne reste', async () => {
    const user = userEvent.setup();
    await monter([droits('workspaces.manage'), http.post(api('/envoi/validations/:id/valider'), () => HttpResponse.json({ error: 'deja_tranchee', message: 'Cette demande a déjà été traitée autrement.' }, { status: 409 }))]);
    await user.click(within(await ligne('Menuiserie fictive')).getByRole('button', { name: 'C’est validé' }));
    expect(await screen.findByText('Cette demande a déjà été traitée autrement.')).toBeInTheDocument();
    expect(await ligne('Menuiserie fictive')).toBeInTheDocument();
  });

  it('sans le droit d’agir sur une campagne : la liste se lit, aucun geste', async () => {
    await monter([droits('users.manage')]);
    const carte = await ligne('Menuiserie fictive');
    await waitFor(() => expect(within(carte).queryByRole('button', { name: 'C’est validé' })).toBeNull());
    expect(within(carte).queryByRole('button', { name: 'Abandonner' })).toBeNull();
  });

  it('un lien non https rendu par le serveur n’est jamais cliquable ; aucun HTML n’est interprété', async () => {
    const piege: Validation = { id: 9, entreprise: '<img src=x onerror=alert(1)>', adresse: null, boite: 'b@envoi.example.test', recue_le: '2026-12-01T10:00:00Z', filtre: 'F', lien: 'http://filtre-a.example.test/v', domaine: 'filtre-a.example.test', texte: '<script>alert(1)</script><b>STOP</b>' };
    await monter([droits('workspaces.manage'), http.get(api('/envoi/validations'), () => HttpResponse.json({ data: [piege] }))]);
    const carte = await ligne('<img src=x onerror=alert(1)>');
    expect(within(carte).queryByRole('link')).toBeNull();
    expect(carte.querySelector('img, script, b')).toBeNull();
    expect(carte).toHaveTextContent('<b>STOP</b>');
    for (const l of [null, 'http://a.example.test/', 'javascript:alert(1)', 'https://a.example.test@b.example.test/', 'x']) expect(lienSur(l)).toBeNull();
    expect(lienSur('https://a.example.test/v')?.domaine).toBe('a.example.test');
  });
});
