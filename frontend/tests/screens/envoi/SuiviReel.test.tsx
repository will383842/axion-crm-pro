/** Recette par l'écran, section 6 (U2, U3, m2, m3, m5) : les écrans disent ce que le serveur a lu, ni plus, ni moins. */
import { beforeEach, describe, expect, it } from 'vitest';
import { fireEvent, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse, type HttpHandler } from 'msw';
import { CampagneSuiviPage } from '@/features/envoi/campagnes/CampagneSuiviPage';
import { DomainePage } from '@/features/envoi/infrastructure/DomainePage';
import { ChercherEnvoiPage } from '@/features/envoi/pilotage/ChercherEnvoiPage';
import { ConnexionCrmPage } from '@/features/envoi/reglages/ConnexionCrmPage';
import { ficheDemo, handlers as campagnes } from '@/demo/handlers/envoi/campagnes.handlers';
import { handlers as conformite } from '@/demo/handlers/envoi/conformite.handlers';
import { handlers as pilotage } from '@/demo/handlers/envoi/pilotage.handlers';
import { demoDb } from '@/demo/base';
import { renderScreen } from '../../helpers/renderScreen';

beforeEach(() => demoDb.reinitialiser());

const suivi = (h: HttpHandler[] = []) =>
  renderScreen(<CampagneSuiviPage />, { path: '/envoi/campagnes/$campagneId', url: '/envoi/campagnes/cmp-01', handlers: [...h, ...campagnes] });
const personne = { id: 'i1', campagne_id: 'cmp-01', contact_id: 1, adresse: 'p***@exemple.test', prenom: 'Paul', nom: 'Fictif', organisation: 'Société fictive', etape: 0, etat: 'desinscrit', dernier_evenement_le: null, code_serveur: null, motif: 'Opposition connue avant le départ : rien ne lui a été envoyé' };

async function chercher(corps: unknown) {
  const user = userEvent.setup();
  await renderScreen(<ChercherEnvoiPage />, { path: '/envoi/sante/chercher', handlers: [http.get('*/envoi/envois/chercher', () => HttpResponse.json(corps as object)), ...pilotage] });
  await user.type(await screen.findByRole('searchbox', { name: 'Adresse e-mail' }), 'personne@exemple.test');
  await user.click(screen.getByRole('button', { name: 'Chercher' }));
}

describe('U2 — onglet Destinataires', () => {
  it('les nombres des filtres viennent de la liste ; adresse masquée telle quelle ; fiches effacées comptées, jamais nommées', async () => {
    await suivi([http.get('*/envoi/campagnes/cmp-01/destinataires', () => HttpResponse.json({
      data: [personne], meta: { page: 1, par_page: 25, total: 1, pages: 1 }, groupes: { en_file: 0, partis: 0, refuses: 0, ont_repondu: 0, arretes: 0, exclus: 1 }, non_affichees: 2,
    }))]);
    await userEvent.click(await screen.findByRole('tab', { name: /^Destinataires/ }));
    const ligne = await screen.findByRole('row', { name: /Paul Fictif/ });
    expect(within(ligne).getByText('p***@exemple.test')).toBeVisible();
    expect(within(ligne).getByText('Opposé')).toBeVisible();
    expect(within(ligne).getByText(/rien ne lui a été envoyé/)).toBeVisible();
    expect(screen.getByRole('button', { name: 'Tous · 1' })).toBeVisible();
    expect(screen.getByRole('button', { name: 'Exclus ou opposés · 1' })).toBeVisible();
    expect(screen.getByText(/2 personnes ne sont pas affichées/)).toBeVisible();
  });
});

describe('U3 — Chercher un envoi', () => {
  it('un départ sans retour est montré, avec sa campagne ; un essai est nommé', async () => {
    await chercher({ data: [
      { recu_le: '2026-11-09T07:00:00Z', classe: 'depart', boite: 'contact@exemple.test', campagne: 'Rentrée', etape: 2 },
      { recu_le: '2026-11-08T07:00:00Z', classe: 'essai_temoin', boite: '' },
    ] });
    expect(await screen.findByText('Message parti : campagne « Rentrée », relance 1')).toBeVisible();
    expect(screen.getByText(/Essai vers une boîte témoin/)).toBeVisible();
    expect(screen.queryByRole('alert')).toBeNull();
  });

  it('une lecture en échec est dite : jamais « aucun message »', async () => {
    await chercher({ data: [], echecs: ['departs'] });
    expect(await screen.findByRole('alert')).toHaveTextContent('les messages partis n’ont pas pu être lus');
    expect(screen.queryByText('Aucun message pour cette adresse')).toBeNull();
  });
});

describe('m2 — double clic sur « Mettre en pause »', () => {
  it('le second clic, tombé sur le fond ou sur « Annuler », ne ferme rien ; un vrai clic ferme', async () => {
    await suivi();
    await userEvent.click(await screen.findByRole('button', { name: 'Mettre en pause' }));
    const dialogue = await screen.findByRole('dialog');
    fireEvent.click(dialogue.firstElementChild!, { detail: 2 });
    fireEvent.click(within(dialogue).getByRole('button', { name: 'Annuler' }), { detail: 2 });
    expect(screen.getByRole('dialog')).toBeVisible();
    fireEvent.click(within(dialogue).getByRole('button', { name: 'Annuler' }), { detail: 1 });
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    expect(demoDb.campagnes.trouver('cmp-01')?.statut).toBe('en_cours');
  });
});

describe('m3 — désinscriptions', () => {
  it('la tuile compte les personnes contactées, pas toutes les oppositions', async () => {
    const f = ficheDemo(demoDb.campagnes.trouver('cmp-01')!);
    await suivi([http.get('*/envoi/campagnes/cmp-01', () => HttpResponse.json({ ...f, compteurs: { ...f.compteurs, touches: 4, oppositions: 9, desinscrits: 9, desinscriptions: 1, taux_desinscription: 0.25 } }))]);
    const tuile = await screen.findByTestId('tuile-desinscriptions');
    expect(tuile).toHaveTextContent(/1/);
    expect(tuile).toHaveTextContent('25 %');
    expect(tuile).not.toHaveTextContent('9');
  });
});

describe('m5 — DMARC et connexion au CRM', () => {
  it.each([[null, 'DMARC inconnu', /Politique inconnue/], ['none', 'DMARC : aucune', /Elle peut être durcie/], ['reject', 'DMARC au plus strict', /la plus stricte atteinte/]] as const)('politique %s', async (dmarc, pastille, phrase) => {
    await renderScreen(<DomainePage />, { path: '/envoi/domaines/$domaineId', url: '/envoi/domaines/d1', handlers: [http.get('*/envoi/domaines/d1', () => HttpResponse.json({
      domaine: { id: 'd1', nom: 'exemple.test', etat: 'gris', boites: 0, dmarc, dmarc_prochaine_etape: null, listes_noires: 0, ajoute_le: '2026-01-01T00:00:00Z', chauffe: null }, dns: [], jours: [], listes_noires: [], expire_le: null,
    }))] });
    expect(await screen.findByText(pastille)).toBeVisible();
    expect(screen.getByText(phrase)).toBeVisible();
    if (dmarc !== 'reject') expect(screen.queryByText(/la plus stricte atteinte/)).toBeNull();
  });

  it.each([['vert', 1234, 'status', /Test réussi : le CRM répond, 1.234 contacts lus/], ['rouge', 0, 'alert', /Test raté/]] as const)('« Tester la connexion » rend un résultat clair (%s)', async (etat, contacts_vus, role, phrase) => {
    await renderScreen(<ConnexionCrmPage />, { path: '/envoi/reglages/connexion-crm', handlers: [
      http.post('*/envoi/reglages/connexion-crm/tester', () => HttpResponse.json({ adaptateur: 'interne', etat, derniere_synchro_le: null, contacts_vus, ce_qui_passe: [], ce_qui_ne_passe_pas: [] })), ...conformite] });
    await userEvent.click(await screen.findByRole('button', { name: 'Tester la connexion' }));
    await waitFor(() => expect(screen.getAllByRole(role).some((e) => phrase.test(e.textContent ?? ''))).toBe(true));
  });
});
