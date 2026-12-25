/** EM-14 — signature DKIM d'un domaine : enregistrement DNS à copier, création par code, indisponible par défaut. Données fictives. */
import { beforeEach, describe, expect, it } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse } from 'msw';

import { DomainePage } from '@/features/envoi/infrastructure/DomainePage';
import { demoDb } from '@/demo/base';
import { handlers } from '@/demo/handlers/envoi/infrastructure.handlers';
import type { components } from '@/features/envoi/api/infrastructure';
import { renderScreen } from '../../helpers/renderScreen';
import { apiUrl } from '../../msw/handlers';

type Etat = components['schemas']['ClesDkim'];
const CHEMIN = '/envoi/domaines/dom-a/dkim';
const VALEUR = `v=DKIM1; k=rsa; p=${'A'.repeat(300)}`;
const vide: Etat = { disponible: true, raison: null, message: '', cles: [] };
const creee: Etat = {
  ...vide,
  cles: [{ role: 'principal', selecteur: 'axion', etat: 'creee', demandee_le: '2026-12-25T10:00:00+00:00', enregistrement: { type: 'TXT', nom: 'axion._domainkey.prospection-a.example', valeur: VALEUR, chaines: [VALEUR.slice(0, 255), VALEUR.slice(255)] } }],
};

async function monter(etat: Etat | null, permissions = ['users.manage', 'workspaces.manage'], creation?: () => Response, code?: () => Response) {
  const recus: Array<{ chemin: string; corps: unknown; code: string | null }> = [];
  let courant = etat;
  let lectures = 0;
  const noter = async (request: Request) => recus.push({ chemin: new URL(request.url).pathname.replace(/^.*\/dkim/, 'dkim'), corps: await request.json(), code: request.headers.get('X-Code-Confirmation') });
  await renderScreen(<DomainePage />, {
    path: '/envoi/domaines/$domaineId',
    url: '/envoi/domaines/dom-a',
    handlers: [
      http.get(apiUrl('/auth/me'), () => HttpResponse.json({ permissions })),
      ...(courant ? [http.get(apiUrl(CHEMIN), () => { lectures += 1; return HttpResponse.json(courant); })] : []),
      http.post(apiUrl(`${CHEMIN}/code`), async ({ request }) => { await noter(request); return code ? code() : HttpResponse.json({ envoye: true }, { status: 202 }); }),
      http.post(apiUrl(CHEMIN), async ({ request }) => {
        await noter(request);
        if (creation) return creation();
        courant = creee;
        return HttpResponse.json(creee, { status: 201 });
      }),
      ...handlers,
    ],
  });
  return { recus, lectures: () => lectures, bloc: within(await screen.findByRole('region', { name: 'Signature des e-mails (DKIM)' })) };
}

describe('Signature DKIM', () => {
  beforeEach(() => demoDb.reinitialiser());

  it('sans serveur (état livré) : dit que ce n’est pas disponible, aucun bouton de création', async () => {
    const { bloc } = await monter(null);
    expect(await bloc.findByText(/n’est pas disponible/)).toBeInTheDocument();
    expect(bloc.queryByRole('button')).toBeNull();
  });

  it('crée la clé avec le code reçu, puis montre l’enregistrement à copier', async () => {
    const u = userEvent.setup();
    const { bloc, recus } = await monter(vide);
    await u.click(await bloc.findByRole('button', { name: 'Créer la clé principale' }));
    await u.click(await screen.findByRole('button', { name: 'Recevoir le code' }));
    await u.type(await screen.findByLabelText('Code reçu par e-mail'), '123456');
    await u.click(screen.getByRole('button', { name: 'Créer la clé' }));
    expect(await bloc.findByText('axion._domainkey.prospection-a.example')).toBeInTheDocument();
    expect(bloc.getByText(VALEUR)).toBeInTheDocument();
    expect(bloc.getByText('Sélecteur').nextElementSibling).toHaveTextContent(/^axion$/);
    expect(bloc.getAllByRole('listitem').map((l) => l.textContent)).toEqual([expect.stringMatching(/enregistrements/), expect.stringMatching(/en service/), expect.stringMatching(/« Clés DKIM »/), expect.stringMatching(/essai fait avant ne compte pas/)]);
    expect(bloc.getByText(/nouvel essai à blanc/)).toBeInTheDocument();
    // Le code voyage dans l'en-tête, jamais dans le corps.
    expect(recus).toEqual([{ chemin: 'dkim/code', corps: { role: 'principal' }, code: null }, { chemin: 'dkim', corps: { role: 'principal' }, code: '123456' }]);
    expect(screen.queryByLabelText('Code reçu par e-mail')).toBeNull();
    expect(bloc.getByRole('button', { name: 'Créer la clé de secours' })).toBeInTheDocument();
  });

  it('copie la valeur exacte', async () => {
    const u = userEvent.setup();
    const { bloc } = await monter(creee);
    await u.click(await bloc.findByRole('button', { name: 'Copier la valeur (clé principale)' }));
    expect(await navigator.clipboard.readText()).toBe(VALEUR);
    expect(await bloc.findByText('Copié.')).toBeInTheDocument();
  });

  it('serveur sans réponse : dit de refaire la demande, sans prétendre que rien n’a changé', async () => {
    const u = userEvent.setup();
    const message = 'Refaites la demande : si la clé a été créée, elle sera retrouvée.';
    const { bloc, lectures } = await monter(vide, undefined, () => HttpResponse.json({ error: 'serveur_injoignable', message }, { status: 503 }));
    await u.click(await bloc.findByRole('button', { name: 'Créer la clé principale' }));
    await u.click(await screen.findByRole('button', { name: 'Recevoir le code' }));
    const champ = await screen.findByLabelText('Code reçu par e-mail');
    await u.type(champ, '123456');
    await u.click(screen.getByRole('button', { name: 'Créer la clé' }));
    expect(await screen.findByRole('alert')).toHaveTextContent(message);
    expect(champ).toHaveValue(''); // un code ne sert qu'une fois
    await waitFor(() => expect(lectures()).toBe(2)); // l'état est relu : le feu vert a été retiré
  });

  it('trop de codes demandés : la phrase du serveur est montrée, aucun champ de code', async () => {
    const u = userEvent.setup();
    const { bloc } = await monter(vide, undefined, undefined, () => HttpResponse.json({ error: 'code_trop_frequent', message: 'Trois codes ont déjà été envoyés ces 15 dernières minutes.' }, { status: 429 }));
    await u.click(await bloc.findByRole('button', { name: 'Créer la clé principale' }));
    await u.click(await screen.findByRole('button', { name: 'Recevoir le code' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('Trois codes ont déjà été envoyés');
    expect(screen.queryByLabelText('Code reçu par e-mail')).toBeNull();
  });

  it('sans le droit du propriétaire : l’enregistrement se lit, rien ne se crée', async () => {
    const { bloc } = await monter(creee, ['users.manage']);
    expect(await bloc.findByText('axion._domainkey.prospection-a.example')).toBeInTheDocument();
    expect(await bloc.findByText(/Seul le propriétaire/)).toBeInTheDocument();
    expect(bloc.queryByRole('button', { name: /Créer/ })).toBeNull();
  });
});
