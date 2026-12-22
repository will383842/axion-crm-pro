import { describe, it, expect } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse } from 'msw';
import { MiseEnRoutePage } from '@/features/envoi/pilotage/MiseEnRoutePage';
import { renderScreen } from '../../helpers/renderScreen';

const etape = (code: string, titre: string, etat: string, detail: string, lien: { libelle: string; vers: string } | null = null) => ({ code, titre, etat, detail, que_faire: null, lien });
const reponse = (reels = false) => ({
  domaines: [{ id: '1', nom: 'prospection-a.example' }, { id: '2', nom: 'prospection-b.example' }],
  domaine_id: '1',
  envois_reels_actifs: reels,
  resume: { prets: 2, a_faire: 2, a_verifier: 3 },
  etapes: [
    etape('domaine', 'Domaine', 'pret', 'prospection-a.example enregistré'),
    etape('dns', 'Réglages DNS', 'a_verifier', 'Aucun contrôle DNS récent.', { libelle: 'Voir le domaine', vers: '/envoi/domaines/1' }),
    etape('signature', 'Signature', 'a_faire', 'La signature DKIM n’est pas vérifiée.', { libelle: 'Créer la signature', vers: '/envoi/domaines/1' }),
    etape('boite', 'Boîte', 'pret', 'Une boîte active a son accès de lecture.'),
    etape('serveur', 'Serveur', 'a_faire', 'Ce domaine passe encore par le faux serveur.', { libelle: 'Saisir le code', vers: '/envoi/serveurs' }),
    etape('chauffe', 'Chauffe', 'a_verifier', 'Aucun envoi ces 14 derniers jours.', { libelle: 'Voir la chauffe', vers: '/envoi/chauffe' }),
    etape('test', 'Test', 'a_verifier', 'Aucun essai à blanc réussi.', { libelle: 'Préparer l’essai', vers: '/envoi/sante/feu-vert' }),
  ],
});

function monter(requetes: string[] = [], posts: string[] = [], reels = false) {
  return renderScreen(<MiseEnRoutePage />, {
    path: '/envoi/sante/mise-en-route',
    handlers: [
      http.get('*/envoi/mise-en-route', ({ request }) => { requetes.push(new URL(request.url).search); return HttpResponse.json(reponse(reels)); }),
      http.post('*', ({ request }) => { posts.push(request.url); return HttpResponse.json({}); }),
    ],
  });
}

describe('MiseEnRoutePage', () => {
  it('titre, résumé et badge « Envois fermés »', async () => {
    await monter();
    expect(await screen.findByRole('heading', { level: 1, name: 'Mise en route' })).toBeVisible();
    expect(await screen.findByText('2 prêts · 2 à faire · 3 à vérifier')).toBeVisible();
    expect(screen.getByText('Envois fermés')).toBeVisible();
  });

  it('pas de badge quand les envois réels sont actifs', async () => {
    await monter([], [], true);
    await screen.findByText('2 prêts · 2 à faire · 3 à vérifier');
    expect(screen.queryByText('Envois fermés')).toBeNull();
  });

  it('sept lignes dans l’ordre, état écrit + symbole, explication et lien', async () => {
    await monter();
    await screen.findByText('2 prêts · 2 à faire · 3 à vérifier');
    const lignes = screen.getAllByRole('listitem').filter((l) => l.hasAttribute('data-etape')) as [HTMLElement, HTMLElement, HTMLElement, HTMLElement, HTMLElement, HTMLElement, HTMLElement];
    expect(lignes.map((l) => l.getAttribute('data-etape'))).toEqual(['domaine', 'dns', 'signature', 'boite', 'serveur', 'chauffe', 'test']);
    expect(lignes.map((l) => within(l).getByRole('heading').textContent)).toEqual(['Domaine', 'Réglages DNS', 'Signature', 'Boîte', 'Serveur', 'Chauffe', 'Test']);
    expect(lignes[0].textContent).toContain('✓');
    expect(lignes[0].textContent).toContain('Prêt');
    expect(lignes[2].textContent).toContain('✕');
    expect(lignes[2].textContent).toContain('À faire');
    expect(lignes[1].textContent).toContain('?');
    expect(lignes[1].textContent).toContain('À vérifier');
    expect(within(lignes[2]).getByText('La signature DKIM n’est pas vérifiée.')).toBeVisible();
    expect(within(lignes[0]).queryByRole('link')).toBeNull();
    for (const [i, nom, href] of [[2, 'Créer la signature', '/envoi/domaines/1'], [4, 'Saisir le code', '/envoi/serveurs'], [5, 'Voir la chauffe', '/envoi/chauffe'], [6, 'Préparer l’essai', '/envoi/sante/feu-vert']] as const) {
      expect(within(lignes[i]).getByRole('link', { name: nom })).toHaveAttribute('href', href);
    }
  });

  it('le sélecteur Domaine relance la requête avec domaine_id', async () => {
    const requetes: string[] = [];
    await monter(requetes);
    const choix = await screen.findByLabelText('Domaine');
    await userEvent.selectOptions(choix, '2');
    await waitFor(() => expect(requetes.some((r) => r.includes('domaine_id=2'))).toBe(true));
  });

  it('« Vérifier » relit la requête, sans aucun POST', async () => {
    const requetes: string[] = [];
    const posts: string[] = [];
    await monter(requetes, posts);
    await screen.findByText('2 prêts · 2 à faire · 3 à vérifier');
    const avant = requetes.length;
    await userEvent.click(screen.getByRole('button', { name: 'Vérifier' }));
    await waitFor(() => expect(requetes.length).toBeGreaterThan(avant));
    expect(posts).toEqual([]);
  });
});
