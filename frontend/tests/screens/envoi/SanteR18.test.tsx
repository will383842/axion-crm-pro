import { describe, it, expect } from 'vitest';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse } from 'msw';
import { SantePage } from '@/features/envoi/pilotage/SantePage';
import { ReputationPage } from '@/features/envoi/pilotage/ReputationPage';
import { api } from '@/demo/outils';
import { renderScreen } from '../../helpers/renderScreen';

const FOURNISSEURS = ['gmail', 'microsoft', 'yahoo', 'orange', 'ovh', 'autre'];
const JOURS = Array.from({ length: 14 }, (_, i) => `2026-11-${String(i + 1).padStart(2, '0')}`);

const SANTE = {
  feu: 'ambre', boites: [{ id: 'b1', adresse: 'a@prospection.example', domaine_id: '1', nom_affiche: 'a', etat: 'vert', statut: 'prete', quota_jour: 20, envoyes_aujourdhui: 0, taux_refus: null, reponses_7j: 0 }],
  domaines: [{ id: '1', nom: 'prospection.example', etat: 'vert', boites: 1, dmarc: 'reject', dmarc_prochaine_etape: null, listes_noires: 0, ajoute_le: '2026-11-01T00:00:00Z', chauffe: null }],
  serveurs: [], test_du_matin: { le: '2026-11-14T07:00:00Z', temoins_ok: 5, temoins_total: 6, etat: 'ambre' },
  alertes: 0, verifie_le: '2026-11-14T07:05:00Z', volume_jour: { possibles: 20, envoyes: 0 }, rythme_messageries: [],
  envoyes_14_jours: JOURS.map((jour) => ({ jour, envoyes: 0 })),
  pauses: [{ motif: 'indesirable_chez_un_temoin', portee: 'fournisseur', fournisseur: 'yahoo', fin: '2026-11-15T10:00:00Z' }],
  temoins_par_fournisseur: FOURNISSEURS.map((fournisseur) => ({ fournisseur, jours: JOURS.map((jour, i) => ({ jour, etat: i === 13 && fournisseur === 'yahoo' ? 'indesirable' : i < 10 ? 'ok' : 'non_teste' })) })),
};

const sante = (corps: Record<string, unknown> = SANTE) => http.get(api('/envoi/sante'), () => HttpResponse.json(corps));

describe('Santé — témoins par fournisseur (R18)', () => {
  it('dit que le serveur est en pause, même sans pause du CRM, et la commande qui le reprend', async () => {
    await renderScreen(<SantePage />, { path: '/envoi/sante', handlers: [sante({ ...SANTE, pauses: [], serveur_en_pause: 'oui' })] });
    expect(await screen.findByText(/Le serveur d’envoi est en pause/)).toBeInTheDocument();
    expect(screen.getByText('envoi:reprendre')).toBeInTheDocument();
  });

  it('avertit que la commande lève aussi « Tout arrêter »', async () => {
    await renderScreen(<SantePage />, { path: '/envoi/sante', handlers: [sante({ ...SANTE, pauses: [], serveur_en_pause: 'oui' })] });
    expect(await screen.findByText(/elle lève aussi « Tout arrêter »/)).toBeInTheDocument();
  });

  it('pause de tout l’espace encore active : la commande de reprise n’est pas donnée', async () => {
    const pauses = [{ motif: 'plaintes_arret', portee: 'global', fournisseur: null, fin: null }];
    await renderScreen(<SantePage />, { path: '/envoi/sante', handlers: [sante({ ...SANTE, pauses, serveur_en_pause: 'oui' })] });
    expect(await screen.findByText(/Ne pas le reprendre tant qu’une pause retient tout l’espace/)).toBeInTheDocument();
    expect(screen.queryByText('envoi:reprendre')).toBeNull();
  });

  it('un domaine arrêté : la page dit lequel, pourquoi, et que les autres continuent', async () => {
    const envoie = { nom: 'prospection.example', situation: 'envoie', raisons: [] };
    const departs_domaines = [envoie, { nom: 'deux.example', situation: 'en_defaut', raisons: ['il est sur une liste noire'] }, { nom: 'trois.example', situation: 'a_l_ecart', raisons: ['vous l’avez mis à l’écart'] }];
    await renderScreen(<SantePage />, { path: '/envoi/sante', handlers: [sante({ ...SANTE, departs_domaines })] });
    expect(await screen.findByText(/^1 domaine sur 3 prêt\..*les autres domaines continuent\.$/)).toBeInTheDocument();
    const lignes = within(screen.getByRole('list', { name: 'Domaines arrêtés' })).getAllByRole('listitem').map((l) => l.textContent);
    expect(lignes).toEqual(['deux.example · Arrêté : il est sur une liste noire.', 'trois.example · À l’écart : vous l’avez mis à l’écart.']);
  });

  it('aucun domaine arrêté : rien à dire ; tous arrêtés : rien ne part', async () => {
    const un = (situation: string) => [{ nom: 'prospection.example', situation, raisons: situation === 'envoie' ? [] : ['ses réglages DNS ne sont pas prêts'] }];
    const { unmount } = await renderScreen(<SantePage />, { path: '/envoi/sante', handlers: [sante({ ...SANTE, departs_domaines: un('envoie') })] });
    await screen.findByRole('table', { name: /Témoins par fournisseur/ });
    expect(screen.queryByText('Domaines arrêtés')).toBeNull();
    unmount();
    await renderScreen(<SantePage />, { path: '/envoi/sante', handlers: [sante({ ...SANTE, departs_domaines: un('en_defaut') })] });
    expect(await screen.findByText(/Aucun domaine n’est prêt/)).toBeInTheDocument();
  });

  it('serveur non mis en pause : aucune mention', async () => {
    await renderScreen(<SantePage />, { path: '/envoi/sante', handlers: [sante({ ...SANTE, serveur_en_pause: 'non' })] });
    await screen.findByRole('table', { name: /Témoins par fournisseur/ });
    expect(screen.queryByText('envoi:reprendre')).toBeNull();
  });

  it('affiche 6 fournisseurs × 14 jours, la pause avec son motif et sa fin, sans bouton de saisie', async () => {
    await renderScreen(<SantePage />, { path: '/envoi/sante', handlers: [sante()] });
    const tableau = await screen.findByRole('table', { name: /Témoins par fournisseur/ });
    expect(within(tableau).getAllByRole('row')).toHaveLength(7);
    expect(within(tableau).getAllByRole('columnheader')).toHaveLength(15);
    expect(within(tableau).getAllByText('Yahoo').length).toBeGreaterThan(0);
    expect(screen.getByRole('list', { name: 'Pauses d’envoi actives' })).toHaveTextContent(/indésirables chez un témoin.*yahoo.*jusqu’à/);
    expect(screen.queryByRole('button', { name: /ajouter un témoin|saisir une journée/i })).toBeNull();
    expect(screen.queryByRole('link', { name: /ajouter un témoin|saisir une journée/i })).toBeNull();
  });

  it('sans donnée de témoins : dit « non mesuré », pas de vert inventé', async () => {
    const sansTemoins: Record<string, unknown> = { ...SANTE };
    delete sansTemoins['temoins_par_fournisseur'];
    await renderScreen(<SantePage />, { path: '/envoi/sante', handlers: [sante(sansTemoins)] });
    expect(await screen.findByText(/Témoins par fournisseur non mesurés/)).toBeVisible();
  });
});

describe('Réputation (R18)', () => {
  const CONSTAT = { id: 1, source: 'google_postmaster', ressource_type: 'domaine', ressource: 'prospection.example', jour: '2026-11-14', reputation: 'bonne', taux_plaintes: null, erreurs_auth: null, pieges: null, saisie: 'manuelle', preuve: 'Lu dans la console, tout est vert', auteur: 'responsable', cree_le: '2026-11-14T06:00:00Z', pause_ouverte: false };
  const lire = (data: unknown[]) => http.get(api('/envoi/reputation'), () => HttpResponse.json({ data }));

  it('chargement puis lecture : une réputation bonne n’ouvre aucune pause', async () => {
    await renderScreen(<ReputationPage />, { path: '/envoi/sante/reputation', handlers: [lire([CONSTAT])] });
    expect(screen.getByRole('status', { name: /Chargement/ })).toBeVisible();
    const tableau = await screen.findByRole('table', { name: /Constats de réputation/ });
    expect(within(tableau).getAllByRole('row')).toHaveLength(2);
    expect(within(tableau).getByText('Bonne')).toBeVisible();
    expect(screen.getByText(/ne lève jamais une pause/)).toBeVisible();
  });

  it('vide : message sans tableau', async () => {
    await renderScreen(<ReputationPage />, { path: '/envoi/sante/reputation', handlers: [lire([])] });
    expect(await screen.findByText('Aucune réputation relevée')).toBeVisible();
    expect(screen.queryByRole('table')).toBeNull();
  });

  it('panne de lecture : message de panne et pas de tableau', async () => {
    await renderScreen(<ReputationPage />, { path: '/envoi/sante/reputation', handlers: [http.get(api('/envoi/reputation'), () => HttpResponse.json({ error: 'x', message: 'x' }, { status: 500 }))] });
    expect(await screen.findByText('Réputation inconnue')).toBeVisible();
    expect(screen.queryByRole('table')).toBeNull();
  });

  it('saisie : envoie le constat au contrat R17', async () => {
    let recu: unknown = null;
    const handlers = [lire([]), http.post(api('/envoi/reputation/constats'), async ({ request }) => { recu = await request.json(); return HttpResponse.json({ ...CONSTAT, reputation: 'mauvaise', pause_ouverte: true }, { status: 201 }); })];
    await renderScreen(<ReputationPage />, { path: '/envoi/sante/reputation', handlers });
    await userEvent.selectOptions(await screen.findByLabelText('Source'), 'orange');
    await userEvent.type(screen.getByLabelText('Ressource'), 'prospection.example');
    await userEvent.selectOptions(screen.getByLabelText('Niveau constaté'), 'mauvaise');
    await userEvent.type(screen.getByLabelText(/Ce qui a été lu/), 'Réputation mauvaise lue ce matin');
    await userEvent.click(screen.getByRole('button', { name: 'Enregistrer la réputation' }));
    await screen.findByText(/Réputation enregistrée/);
    expect(recu).toMatchObject({ source: 'orange', ressource_type: 'domaine', ressource: 'prospection.example', reputation: 'mauvaise' });
  });

  it('saisie refusée (403) : message pour le propriétaire seul', async () => {
    const handlers = [lire([]), http.post(api('/envoi/reputation/constats'), () => HttpResponse.json({ error: 'interdit', message: 'x' }, { status: 403 }))];
    await renderScreen(<ReputationPage />, { path: '/envoi/sante/reputation', handlers });
    await userEvent.selectOptions(await screen.findByLabelText('Source'), 'orange');
    await userEvent.type(screen.getByLabelText('Ressource'), 'prospection.example');
    await userEvent.type(screen.getByLabelText(/Ce qui a été lu/), 'Réputation lue ce matin ok');
    await userEvent.click(screen.getByRole('button', { name: 'Enregistrer la réputation' }));
    expect(await screen.findByRole('alert')).toHaveTextContent(/Seul le propriétaire/);
  });
});
