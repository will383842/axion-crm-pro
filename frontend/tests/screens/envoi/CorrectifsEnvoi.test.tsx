/** Correctifs du module Envoi : aucun bouton toujours refusé, un geste sans retour se confirme, un écran vide garde ses onglets. Données fictives. */
import { beforeEach, describe, expect, it } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse, type HttpHandler } from 'msw';

import { api } from '@/demo/outils';
import { demoDb } from '@/demo/base';
import { handlers as campagnes } from '@/demo/handlers/envoi/campagnes.handlers';
import { handlers as creation } from '@/demo/handlers/envoi/creation.handlers';
import { handlers as infra } from '@/demo/handlers/envoi/infrastructure.handlers';
import { handlers as conformite } from '@/demo/handlers/envoi/conformite.handlers';
import { CalendrierEnvoisPage } from '@/features/envoi/campagnes/CalendrierEnvoisPage';
import { CampagnesPage } from '@/features/envoi/campagnes/CampagnesPage';
import { CampagneSuiviPage } from '@/features/envoi/campagnes/CampagneSuiviPage';
import { NouvelleCampagnePage } from '@/features/envoi/campagnes/NouvelleCampagnePage';
import { gestesPermis } from '@/features/envoi/campagnes/composants/GestesCampagne';
import { RegistreOpposition } from '@/features/envoi/conformite/composants/RegistreOpposition';
import { DestinatairesPage } from '@/features/envoi/conformite/DestinatairesPage';
import { useMotsOrigine } from '@/features/envoi/creation/api';
import { ConfigurationPage } from '@/features/envoi/infrastructure/ConfigurationPage';
import { DomainesPage } from '@/features/envoi/infrastructure/DomainesPage';
import { MessagesTypesPage } from '@/features/envoi/messages/MessagesTypesPage';
import { ChercherEnvoiPage } from '@/features/envoi/pilotage/ChercherEnvoiPage';
import { ResultatsPage } from '@/features/envoi/pilotage/ResultatsPage';
import { HotesSurveilles } from '@/features/envoi/pilotage/composants/HotesSurveilles';
import { ReglagesAlertesPage } from '@/features/envoi/reglages/ReglagesAlertesPage';
import { SequencePage } from '@/features/envoi/sequences/SequencePage';
import { renderScreen } from '../../helpers/renderScreen';

const json = (chemin: string, corps: object) => http.get(api(chemin), () => HttpResponse.json(corps));
const moi = (...permissions: string[]): HttpHandler => json('/auth/me', { roles: [], permissions });
const ADMIN = moi('users.manage', 'companies.view');
const PROPRIO = moi('users.manage', 'companies.view', 'workspaces.manage', 'data.export');

beforeEach(() => demoDb.reinitialiser());

describe('Hôtes surveillés (A1)', () => {
  const hote = (x: object) => ({ id: '7', hote: 'suspendu.example', liste_statut: 'non_liste', liste_detail: null, liste_controle_le: '2026-12-28T09:00:00Z', suspendu_le: '2026-12-27T09:00:00Z',
    suspension_motif: 'x', sonde_statut: 'joignable', sonde_detail: null, sonde_controle_le: null, repris_le: null, reprise_possible: true, ...x });
  const lecture = (...data: object[]) => json('/envoi/liens/hotes', { surveillance_active: true, sonde_active: true, data });

  it('le propriétaire reprend un hôte suspendu, après confirmation et motif', async () => {
    const recus: unknown[] = [];
    await renderScreen(<HotesSurveilles />, { path: '/x', handlers: [PROPRIO, lecture(hote({})), http.post(api('/envoi/liens/hotes/7/reprise'), async ({ request }) => { recus.push(await request.json()); return HttpResponse.json(hote({ suspendu_le: null })); })] });
    const u = userEvent.setup();
    await u.click(await screen.findByRole('button', { name: 'Reprendre suspendu.example' }));
    const f = within(await screen.findByRole('dialog'));
    expect(recus).toEqual([]);
    expect(f.getByRole('button', { name: 'Reprendre cet hôte' })).toBeDisabled();
    await u.type(f.getByRole('textbox'), 'Retiré de la liste, contrôlé ce matin');
    await u.click(f.getByRole('button', { name: 'Reprendre cet hôte' }));
    await waitFor(() => { expect(recus).toEqual([{ motif: 'Retiré de la liste, contrôlé ce matin' }]); });
    await waitFor(() => { expect(screen.queryByRole('dialog')).toBeNull(); });
  });

  it('pas de reprise sans contrôle favorable, ni pour un administrateur', async () => {
    const { unmount } = await renderScreen(<HotesSurveilles />, { path: '/x', handlers: [PROPRIO, lecture(hote({ reprise_possible: false }))] });
    expect(await screen.findByRole('button', { name: 'Reprendre suspendu.example' })).toBeDisabled();
    expect(screen.getByText(/après un contrôle favorable récent/)).toBeVisible();
    unmount();
    await renderScreen(<HotesSurveilles />, { path: '/x', handlers: [ADMIN, lecture(hote({}))] });
    expect(await screen.findByText('Seul le propriétaire de l’espace peut reprendre un hôte suspendu.')).toBeVisible();
    expect(screen.queryByRole('button', { name: /Reprendre/ })).toBeNull();
  });

  it('double authentification absente : le lien pour l’activer est à côté du refus', async () => {
    await renderScreen(<HotesSurveilles />, { path: '/x', handlers: [PROPRIO, lecture(hote({})), http.post(api('/envoi/liens/hotes/7/reprise'), () => HttpResponse.json({ error: 'double_auth_requise', message: 'Activez la double authentification.' }, { status: 403 }))] });
    const u = userEvent.setup();
    await u.click(await screen.findByRole('button', { name: 'Reprendre suspendu.example' }));
    await u.type(screen.getByRole('textbox'), 'Motif assez long');
    await u.click(screen.getByRole('button', { name: 'Reprendre cet hôte' }));
    expect(await screen.findByRole('link', { name: 'Activer la double authentification' })).toHaveAttribute('href', '/2fa');
  });
});

describe('Droits : un administrateur lit, le propriétaire agit (E1 à E8)', () => {
  it('nouvelle campagne : le refus est dit à l’entrée, sans assistant', async () => {
    await renderScreen(<NouvelleCampagnePage />, { path: '/envoi/campagnes/nouvelle', handlers: [ADMIN, ...creation] });
    expect(await screen.findByText('Seul le propriétaire de l’espace peut créer une campagne.')).toBeVisible();
    expect(screen.queryByRole('list', { name: 'Étapes' })).toBeNull();
  });

  it('réglages d’alerte : ni « Enregistrer » ni alerte de test, et la raison ; la seconde adresse est grisée pour tous', async () => {
    const { unmount } = await renderScreen(<ReglagesAlertesPage />, { path: '/envoi/reglages/alertes', handlers: [ADMIN, ...conformite] });
    expect(await screen.findByText(/seul le propriétaire de l’espace peut les changer/)).toBeVisible();
    expect(screen.queryByRole('button', { name: 'Enregistrer' })).toBeNull();
    expect(screen.queryByRole('button', { name: /alerte de test/ })).toBeNull();
    unmount();
    await renderScreen(<ReglagesAlertesPage />, { path: '/envoi/reglages/alertes', handlers: [PROPRIO, ...conformite] });
    expect(await screen.findByRole('button', { name: 'Enregistrer' })).toBeEnabled();
    expect(screen.getByLabelText('Seconde adresse')).toBeDisabled();
    expect(screen.getByLabelText('Seconde adresse')).toHaveAccessibleDescription(/Bientôt/);
  });

  it('messages types : pas d’archivage pour un administrateur, et plus de « Brouillon par l’IA »', async () => {
    await renderScreen(<MessagesTypesPage />, { path: '/envoi/campagnes/messages', handlers: [ADMIN, ...creation], landingRoutes: ['/envoi/campagnes/messages/$messageId'] });
    await screen.findByRole('list', { name: 'Messages types' });
    await waitFor(() => { expect(screen.queryByRole('button', { name: /^Archiver/ })).toBeNull(); });
    expect(screen.queryByRole('button', { name: /IA/ })).toBeNull();
  });
});

describe('Campagnes', () => {
  it('« Changer la date » n’est proposé que pour une campagne programmée', () => {
    expect(gestesPermis('programmee').date).toBe(true);
    expect(gestesPermis('en_pause').date).toBe(false);
  });

  it('liste : « Lancer » est grisé sur une campagne bloquée, décrit par sa raison ; le filtre reste dans l’adresse', async () => {
    const c = { ...demoDb.campagnes.tous().find((x) => x.statut === 'programmee')!, touches: 0, total: 0, reponses: 0, reponses_interessees: 0, envoyes: 0, blocage: { code: 'domaine_non_regle', message: 'Domaine à régler.' } };
    const { router } = await renderScreen(<CampagnesPage />, { path: '/envoi/campagnes', url: '/envoi/campagnes?statut=programmee', handlers: [PROPRIO, json('/envoi/campagnes', {
      maintenant: '2027-01-12T08:00:00Z', data: [c], meta: { page: 1, par_page: 200, total: 1, pages: 1 }, par_statut: { programmee: 1 } }), ...campagnes], landingRoutes: ['/envoi/campagnes/$campagneId'] });
    const lancer = await screen.findByRole('button', { name: /^Lancer/ });
    expect(lancer).toBeDisabled();
    expect(lancer).toHaveAccessibleDescription(/Bloquée/);
    await userEvent.setup().click(screen.getByRole('tab', { name: /^En pause/ }));
    await waitFor(() => { expect(router.state.location.search).toEqual({ statut: 'en_pause' }); });
  });

  it('calendrier : un départ sans personne inscrite n’a pas de nombre, jamais « 0 message »', async () => {
    await renderScreen(<CalendrierEnvoisPage />, { path: '/envoi/campagnes/calendrier', handlers: [json('/envoi/campagnes/calendrier', { maintenant: '2027-01-12T08:00:00Z', du: '2027-01-11', au: '2027-01-17',
      data: [{ jour: '2027-01-13', campagne_id: 'c1', nom: 'Sans personne', statut: 'programmee', prevus: null, envoyes: 0 }, { jour: '2027-01-14', campagne_id: 'c2', nom: 'Relances', statut: 'en_cours', prevus: 5, envoyes: 2 }] })], landingRoutes: ['/envoi/campagnes/$campagneId'] });
    expect(await screen.findByRole('listitem', { name: /^mercredi 13 janvier/ })).toHaveTextContent('nombre pas encore connu · à lancer');
    expect(screen.getByRole('listitem', { name: /^jeudi 14 janvier/ })).toHaveTextContent('5 messages · 2 partis');
    expect(document.body.textContent).not.toMatch(/\b0 message/);
  });

  it('suivi : le tableau « Par message » défile, il n’est plus coupé (L1)', async () => {
    await renderScreen(<CampagneSuiviPage />, { path: '/envoi/campagnes/$campagneId', url: '/envoi/campagnes/cmp-01', handlers: campagnes });
    await userEvent.setup().click(await screen.findByRole('tab', { name: 'Par message' }));
    expect((await screen.findByRole('table', { name: 'Résultats par message de la séquence' })).closest('[data-tableau-defilable]')).not.toBeNull();
  });

  it('séquence d’une campagne : lien vers la campagne, pas de « Reprendre »', async () => {
    await renderScreen(<SequencePage />, { path: '/envoi/sequences/$sequenceId', url: '/envoi/sequences/s1', handlers: [PROPRIO, json('/envoi/sequences/s1', {
      id: 's1', nom: 'Suite', campagne: { id: 'c9', nom: 'Alpha', statut: 'programmee' }, statut: 'en_pause', motif_pause: 'manuelle', reservee_aux_temoins: false, nb_etapes: 1, prochain_envoi: null, creee_le: '2026-12-01T08:00:00Z',
      inscriptions: { total: 1, en_cours: 1, terminees: 0, arretees: 0, reportees: 0 }, etapes: [], peut_reprendre: false, raison_refus_reprise: null })], landingRoutes: ['/envoi/campagnes/$campagneId'] });
    expect(await screen.findByRole('link', { name: 'Alpha' })).toHaveAttribute('href', '/envoi/campagnes/c9');
    expect(screen.queryByRole('button', { name: 'Reprendre' })).toBeNull();
  });
});

describe('Listes entières', () => {
  it('registre des oppositions : la page suivante se lit', async () => {
    const ligne = (n: number) => ({ id: String(n), portee: 'adresse', valeur: `zz${n}@example.test`, inscrite_le: '2026-12-01T08:00:00Z', source: 'manuel', motif: 'm' });
    await renderScreen(<RegistreOpposition recherche="" onRecherche={() => undefined} />, { path: '/x', handlers: [http.get(api('/envoi/opposition'), ({ request }) => {
      const page = Number(new URL(request.url).searchParams.get('page'));
      return HttpResponse.json({ data: [ligne(page)], meta: { page, par_page: 50, total: 132, pages: 3 }, resume: {} });
    })] });
    expect(await screen.findByText('zz1@example.test')).toBeVisible();
    expect(screen.getByText('Page 1 sur 3 · 132 oppositions')).toBeVisible();
    await userEvent.setup().click(screen.getByRole('button', { name: 'Page suivante' }));
    expect(await screen.findByText('zz2@example.test')).toBeVisible();
  });

  it('messages types : les pages suivantes sont lues', async () => {
    const m = (n: number) => ({ id: `m${n}`, nom: `Message ${n}`, statut: 'valide', version_validee: 1, version_courante: 1, utilise_par: 0, bloc_information: true, a_corriger: [], versions: [{ numero: 1, objet: 'o', corps: 'c', objet_b: null, modifie_le: '2026-12-01T08:00:00Z' }] });
    await renderScreen(<MessagesTypesPage />, { path: '/envoi/campagnes/messages', handlers: [http.get(api('/envoi/messages'), ({ request }) => {
      const page = Number(new URL(request.url).searchParams.get('page') ?? 1);
      return HttpResponse.json({ data: [m(page)], blocs: [], meta: { page, par_page: 1, total: 2, pages: 2 } });
    })], landingRoutes: ['/envoi/campagnes/messages/$messageId'] });
    expect(await screen.findByText('2 messages')).toBeVisible();
    expect(screen.getByText('Message 2')).toBeVisible();
  });

  it('mots d’origine : au-delà de la première page', async () => {
    const Mots = () => { const r = useMotsOrigine().data; return <p>{r?.etat === 'actif' ? r.valeurs.map((v) => v.valeur).join(',') : '…'}</p>; };
    await renderScreen(<Mots />, { path: '/x', handlers: [json('/crm/console/features', { lectures: { origines: true } }), http.get(api('/crm/origines/par-mot'), ({ request }) => {
      const page = Number(new URL(request.url).searchParams.get('page') ?? 1);
      return HttpResponse.json({ actif: true, data: [{ mot: `mot${page}`, personnes: 10 - page }], meta: { has_more: page < 3 } });
    })] });
    expect(await screen.findByText('mot1,mot2,mot3')).toBeVisible();
  });
});

describe('Écrans qui se vidaient ou se taisaient', () => {
  it('résultats : une vue vide garde les onglets et les chiffres ; le taux vient du serveur', async () => {
    const l = { cle: 'total', libelle: 'Total', envoyes: 10, remis: 10, rebonds_durs: 0, rebonds_mous: 0, plaintes: 0, desinscriptions: 0, reponses: 17, reponses_interessees: 0, taux_reponse: 40 };
    await renderScreen(<ResultatsPage />, { path: '/envoi/campagnes/resultats', url: '/envoi/campagnes/resultats?par=domaine', handlers: [json('/envoi/resultats', { data: [], totaux: l, precedent: { ...l, taux_reponse: null }, entonnoir: null, periode: { du: '2026-12-01', au: '2026-12-28' } })] });
    expect(await screen.findByRole('tab', { name: 'Par domaine' })).toHaveAttribute('aria-selected', 'true');
    expect(screen.getByRole('tab', { name: 'Par boîte' })).toBeVisible();
    expect(screen.getByText('40 %')).toBeVisible();
    expect(screen.queryByText(/170/)).toBeNull();
    expect(screen.getByText(/Rien à détailler/)).toBeVisible();
  });

  it('configuration : une première version prête s’affiche, « Appliquer » grisé avec sa raison', async () => {
    const v = { numero: 1, par: null, resultat: 'prete', empreinte: 'a', creee_le: '2026-12-01T08:00:00Z', appliquee_le: null, changements: [] };
    await renderScreen(<ConfigurationPage />, { path: '/envoi/serveurs/configuration', handlers: [json('/envoi/configuration', { courante: null, prete: v, historique: [v] })] });
    const b = await screen.findByRole('button', { name: 'Appliquer la version 1' });
    expect(b).toBeDisabled();
    expect(b).toHaveAccessibleDescription(/Fermé pour l’instant/);
  });

  it('domaines : jamais contrôlé n’est pas « Propre », et le DMARC à durcir vient du serveur', async () => {
    const d = (id: string, x: object) => ({ id, nom: `${id}.example`, etat: 'gris', boites: 0, dmarc: null, dmarc_prochaine_etape: null, listes_noires: 0, ajoute_le: '2026-01-01T00:00:00Z', chauffe: null, ...x });
    await renderScreen(<DomainesPage />, { path: '/envoi/domaines', handlers: [json('/envoi/domaines', { data: [d('a', { listes_noires_controlees: false }), d('b', { listes_noires_controlees: true })], dmarc: { a_durcir: 3, inconnus: 2 }, garde_dispersion: { utilises: 2, limite: 3 }, expirations: {} }), ...infra], landingRoutes: ['/envoi/domaines/$domaineId'] });
    expect(await screen.findByRole('link', { name: /a\.example/ })).toHaveTextContent('Pas encore contrôlé');
    expect(screen.getByRole('link', { name: /b\.example/ })).toHaveTextContent('Propre');
    expect(screen.getByText('et 2 inconnues')).toBeVisible();
  });

  it('destinataires : carnet fermé par le serveur, aucun formulaire d’ajout', async () => {
    await renderScreen(<DestinatairesPage />, { path: '/envoi/campagnes/destinataires', handlers: [PROPRIO, http.get(api('/envoi/carnet'), () => HttpResponse.json({ error: 'ferme', message: 'Le carnet est fermé : un CRM est branché.' }, { status: 409 }))] });
    expect(await screen.findByText('Le carnet est fermé : un CRM est branché.')).toBeVisible();
    expect(screen.queryByRole('button', { name: 'Ajouter un destinataire' })).toBeNull();
  });

  it('registre d’une personne (A4) : exporté par qui en a le droit, l’adresse dans le corps', async () => {
    const recus: unknown[] = [];
    await renderScreen(<ChercherEnvoiPage />, { path: '/envoi/sante/chercher', handlers: [PROPRIO, json('/envoi/envois/chercher', { data: [], echecs: [] }), http.post(api('/envoi/registre/export'), async ({ request }) => { recus.push([new URL(request.url).search, await request.json()]); return HttpResponse.json({ data: [] }); })] });
    const u = userEvent.setup();
    await u.type(screen.getByRole('searchbox'), 'zz@example.test');
    await u.click(screen.getByRole('button', { name: 'Chercher' }));
    await u.click(await screen.findByRole('button', { name: /Exporter le registre/ }));
    expect(await screen.findByText(/Aucun message au registre/)).toBeVisible();
    expect(recus).toEqual([['', { personne: 'zz@example.test' }]]);
  });
});
