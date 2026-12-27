/** Reprise de la recette V3-V4 : rebonds durs seuls face à la limite, lectures trop longues, gestes sans droit, « possibles ». Données FICTIVES. */
import { beforeEach, describe, expect, it } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse, type HttpHandler } from 'msw';

import { demoDb } from '@/demo/base';
import { ficheDemo, handlers as campagnes } from '@/demo/handlers/envoi/campagnes.handlers';
import { handlers as infrastructure } from '@/demo/handlers/envoi/infrastructure.handlers';
import { handlers as reponses } from '@/demo/handlers/envoi/reponses.handlers';
import { api } from '@/demo/outils';
import { CampagneSuiviPage } from '@/features/envoi/campagnes/CampagneSuiviPage';
import { BoitesPage } from '@/features/envoi/infrastructure/BoitesPage';
import { ResultatsPage } from '@/features/envoi/pilotage/ResultatsPage';
import { ReponsesARattacherPage } from '@/features/envoi/reponses/ReponsesARattacherPage';
import { ReponsesPage } from '@/features/envoi/reponses/ReponsesPage';
import { renderScreen } from '../helpers/renderScreen';
import { getJson } from '../msw/handlers';

beforeEach(() => demoDb.reinitialiser());

const moi = (permissions: string[]) => getJson('/auth/me', { user: { id: 'u', totp_enabled_at: '2026-12-01' }, roles: [], permissions });
const PROPRIETAIRE = ['companies.view', 'users.manage', 'workspaces.manage'];
const ADMINISTRATEUR = ['companies.view', 'users.manage'];
const REFUS = { message: 'This action is unauthorized.' };

const ligne = { cle: 'total', libelle: 'Total', envoyes: 200, remis: 188, rebonds_durs: 2, rebonds_mous: 10, plaintes: 0, desinscriptions: 0, reponses: 4, reponses_interessees: 1 };
const resultats = () => renderScreen(<ResultatsPage />, {
  path: '/envoi/campagnes/resultats',
  handlers: [getJson('/envoi/resultats', { data: [ligne], totaux: ligne, precedent: null, periode: { du: '2026-11-01', au: '2026-11-30' }, entonnoir: null })],
});

describe('Résultats', () => {
  it('la limite de 2 % ne compare que les rebonds durs, les temporaires se disent à part', async () => {
    await resultats();
    const tuile = (await screen.findByText('Rebonds durs')).closest('div')!.parentElement!;
    expect(tuile).toHaveTextContent('1 %');
    expect(tuile).toHaveTextContent('limite 2 %');
    expect(tuile).toHaveTextContent(/temporaires, à part : 5 %/);
    expect(tuile.innerHTML).not.toContain('rose');
  });

  it('une lecture trop longue a sa phrase propre', async () => {
    await renderScreen(<ResultatsPage />, {
      path: '/envoi/campagnes/resultats',
      handlers: [http.get(api('/envoi/resultats'), () => HttpResponse.json({ error: 'requete_trop_longue' }, { status: 503 }))],
    });
    expect(await screen.findByRole('alert', {}, { timeout: 5000 })).toHaveTextContent(/La lecture a pris trop de temps/);
  });
});

async function lesReponses(permissions: string[], h: HttpHandler[] = []) {
  await renderScreen(<ReponsesPage />, { path: '/envoi/reponses', url: '/envoi/reponses', handlers: [...h, ...reponses, moi(permissions)] });
  const liste = await screen.findByRole('list', { name: 'Réponses à traiter' });
  const user = userEvent.setup();
  await user.click(await within(liste).findByRole('button', { name: /Paul Morin/ }));
  await screen.findByRole('article', { name: /Réponse de Paul Morin/ });
  return user;
}

describe('Réponses : au clavier comme à la souris', () => {
  it('l’avis « sans droit » reste affiché', async () => {
    const user = await lesReponses(ADMINISTRATEUR);
    await waitFor(() => expect(screen.getByRole('button', { name: 'Intéressé' })).toBeDisabled());
    await user.keyboard('1');
    expect(await screen.findByRole('alert')).toHaveTextContent(/Réservé au propriétaire/);
  });

  it('un 403 au clavier dit la même chose qu’à la souris', async () => {
    const user = await lesReponses(PROPRIETAIRE, [http.post(api('/envoi/reponses/:id/classer'), () => HttpResponse.json(REFUS, { status: 403 }))]);
    await user.keyboard('1');
    await waitFor(() => expect(document.body).toHaveTextContent(/Réservé au propriétaire de l’espace/));
    expect(document.body).not.toHaveTextContent(/Le classement n’a pas pu être enregistré/);
  });

  it('un 403 « produit suspendu » sur un STOP garde sa raison', async () => {
    const message = 'Le produit Envoi est suspendu pour cet espace. Contactez l’administrateur de votre espace.';
    const user = await lesReponses(PROPRIETAIRE, [http.post(api('/envoi/reponses/:id/classer'), () => HttpResponse.json({ error: 'produit_suspendu', message }, { status: 403 }))]);
    await user.click(within(screen.getByRole('article', { name: /Réponse de Paul Morin/ })).getByRole('button', { name: /STOP/ }));
    await user.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Confirmer le STOP' }));
    await waitFor(() => expect(document.body).toHaveTextContent(/suspendu pour cet espace.*STOP n’est pas enregistré/));
    expect(document.body).not.toHaveTextContent(/Vous n’avez pas le droit/);
  });
});

describe('« À rattacher » : une fiche porte peut-être déjà l’adresse', () => {
  it('l’organisation n’est pas exigée, et le serveur tranche', async () => {
    let envoye: { organisation?: unknown } | null = null;
    await renderScreen(<ReponsesARattacherPage />, {
      path: '/envoi/reponses/a-rattacher', url: '/envoi/reponses/a-rattacher',
      handlers: [http.post(api('/envoi/reponses/:id/creer-fiche'), async ({ request }) => {
        envoye = (await request.json()) as { organisation?: unknown };
        return HttpResponse.json({ error: 'validation', message: 'Indiquez une organisation déjà connue.' }, { status: 422 });
      }), ...reponses, moi(PROPRIETAIRE)],
    });
    const user = userEvent.setup();
    await user.click(within(await screen.findByRole('article', { name: /p\.morin@boulangerie/ })).getByRole('button', { name: 'Créer une nouvelle fiche dans le CRM' }));
    const dialogue = await screen.findByRole('dialog');
    const champ = within(dialogue).getByRole('textbox', { name: 'Organisation' });
    expect(champ).not.toBeRequired();
    expect(champ).toHaveAccessibleDescription(/sauf si une fiche porte déjà cette adresse/);
    await user.clear(champ);
    await user.click(within(dialogue).getByRole('button', { name: 'Créer la fiche' }));
    await waitFor(() => expect(envoye).not.toBeNull());
    expect(envoye!.organisation).toBeNull();
  });
});

const boite = (id: string, statut: string, quota_jour: number) => ({
  id, adresse: `${id}@envoi.example.test`, domaine_id: 'd', nom_affiche: id, statut, etat: 'vert', quota_jour, envoyes_aujourdhui: 1, reponses_7j: 0, taux_refus: null,
});
const BOITES = getJson('/envoi/boites', { data: [boite('a', 'prete', 30), boite('b', 'suspendue', 100)] });
const boites = (...h: HttpHandler[]) => renderScreen(<BoitesPage />, { path: '/envoi/boites', handlers: [...h, BOITES, ...infrastructure] });

describe('Boîtes : « possibles »', () => {
  it('les boîtes suspendues ne comptent pas', async () => {
    await boites(getJson('/envoi/compteurs', { plafond_jour: 500 }), getJson('/envoi/chauffe', { ressources: [] }));
    await waitFor(() => expect(document.body).toHaveTextContent(/envoyés sur 30 possibles/));
  });

  it('le budget du jour rendu par la chauffe borne aussi', async () => {
    await boites(getJson('/envoi/compteurs', { plafond_jour: 500 }), getJson('/envoi/chauffe', { ressources: [], budget_du_jour: 12 }));
    await waitFor(() => expect(document.body).toHaveTextContent(/envoyés sur 12 possibles \(budget du jour\)/));
  });

  it('compteurs illisibles : « — », jamais le total des boîtes', async () => {
    await boites(http.get(api('/envoi/compteurs'), () => new HttpResponse(null, { status: 500 })), getJson('/envoi/chauffe', { ressources: [] }));
    await waitFor(() => expect(document.body).toHaveTextContent(/envoyés sur — possibles/));
  });
});

describe('Fiche de campagne : tableaux non lus', () => {
  it('disent « non lus », jamais zéro, et « Arrêter » reste là', async () => {
    const base = ficheDemo(demoDb.campagnes.trouver('cmp-01')!);
    const fiche = { ...base, campagne: { ...base.campagne, statut: 'en_cours' }, tableaux_lus: false, sequence: [], par_boite: [], par_jour: [] };
    await renderScreen(<CampagneSuiviPage />, {
      path: '/envoi/campagnes/$campagneId', url: '/envoi/campagnes/cmp-01', landingRoutes: ['/envoi/campagnes'],
      handlers: [getJson('/envoi/campagnes/cmp-01', fiche), ...campagnes, moi(PROPRIETAIRE)],
    });
    const user = userEvent.setup();
    expect(await screen.findByRole('button', { name: 'Arrêter' })).toBeEnabled();
    expect(screen.getByRole('button', { name: /pause/i })).toBeEnabled();
    expect(document.body).toHaveTextContent('Envoyés par jour : non lus');
    await user.click(screen.getByRole('tab', { name: /Par boîte/ }));
    expect(document.body).toHaveTextContent('Résultats par boîte : non lus');
    expect(document.body).not.toHaveTextContent('Aucune boîte choisie');
    await user.click(screen.getByRole('tab', { name: /Par message/ }));
    expect(document.body).toHaveTextContent('Résultats par message : non lus');
  });
});
