/** « Envoyer aux nouveaux » : une copie en brouillon de la même campagne, une seule même en cas de second essai ; le compte arrêté à zéro ne ferme pas la porte. */
import { beforeEach, describe, expect, it } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse, type HttpHandler } from 'msw';
import { CampagneSuiviPage } from '@/features/envoi/campagnes/CampagneSuiviPage';
import { nomDuPassage } from '@/features/envoi/campagnes/composants/TableauDeBord';
import { handlers } from '@/demo/handlers/envoi/campagnes.handlers';
import { demoDb } from '@/demo/base';
import { renderScreen } from '../../helpers/renderScreen';

beforeEach(() => { demoDb.reinitialiser(); });

async function ouvrir(plus: HttpHandler[]) {
  await renderScreen(<CampagneSuiviPage />, {
    path: '/envoi/campagnes/$campagneId', url: '/envoi/campagnes/cmp-11', handlers: [...plus, ...handlers], landingRoutes: ['/envoi/campagnes/nouvelle'],
  });
  await userEvent.click(await screen.findByRole('button', { name: 'Compter les nouvelles entreprises' }));
}

describe('« Envoyer aux nouveaux »', () => {
  it('un second essai après une réponse perdue porte la même clé : le serveur rend la même copie', async () => {
    const cles: Array<string | null> = [];
    const corps: unknown[] = [];
    await ouvrir([http.post('*/envoi/campagnes/:id/dupliquer', async ({ request }) => {
      cles.push(request.headers.get('Idempotency-Key'));
      corps.push(await request.json());
      return HttpResponse.json({ error: 'panne' }, { status: 500 });
    })]);
    await userEvent.click(await screen.findByRole('button', { name: 'Envoyer aux nouveaux' }));
    const dialogue = await screen.findByRole('dialog');
    await userEvent.dblClick(within(dialogue).getByRole('button', { name: 'Préparer la copie' }));
    await within(dialogue).findByRole('alert');
    await userEvent.click(within(dialogue).getByRole('button', { name: 'Préparer la copie' }));
    await waitFor(() => { expect(cles.length).toBeGreaterThanOrEqual(2); });
    expect(cles[0]).toMatch(/^[A-Za-z0-9._-]{8,100}$/);
    expect(new Set(cles).size).toBe(1);
    expect(corps[0]).toMatchObject({ meme_campagne: true, garder_cible: true, garder_messages: true, exclure_deja_recus: true });
  });

  it('un compte arrêté avant la fin sans rien trouver le dit, et laisse préparer la copie', async () => {
    await ouvrir([http.get('*/envoi/campagnes/:id/nouveaux', () => HttpResponse.json({ nombre: 0, complet: false, depuis: '2026-11-16T07:00:00Z' }))]);
    expect(await screen.findByTestId('compte-nouveaux')).toHaveTextContent('Le compte s’est arrêté avant la fin');
    expect(screen.getByRole('button', { name: 'Envoyer aux nouveaux' })).toBeInTheDocument();
  });

  it('la date abrégée n’est pas suivie d’un second point', async () => {
    await ouvrir([http.get('*/envoi/campagnes/:id/nouveaux', () => HttpResponse.json({ nombre: 0, complet: true, depuis: '2026-01-02T07:00:00Z' }))]);
    const phrase = (await screen.findByTestId('compte-nouveaux')).textContent;
    expect(phrase).toBe('0 nouvelle entreprise depuis le 2 janv.');
  });

  it('le numéro du passage se remplace dans le nom, et tient dans 200 caractères', () => {
    expect(nomDuPassage('Relance PME', 2)).toBe('Relance PME (passage 2)');
    expect(nomDuPassage('Relance PME (passage 2)', 3)).toBe('Relance PME (passage 3)');
    expect(nomDuPassage('x'.repeat(200), 12)).toHaveLength(200);
    expect(nomDuPassage('x'.repeat(200), 12)).toMatch(/ \(passage 12\)$/);
  });
});
