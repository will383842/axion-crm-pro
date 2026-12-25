/** Lot 3 F9 — blocs de la fiche (état, entreprise, canaux) et gestes. Données fictives (*.example). */
import { describe, expect, it } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse, type HttpHandler } from 'msw';

import { PersonTimelinePage } from '@/features/crm-console/PersonTimelinePage';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, getJson } from '../msw/handlers';

const CLE = 'b'.repeat(64);
const TOUT = ['companies.view', 'companies.update', 'contacts.view_pii', 'workspaces.manage'];
const canal = (nom: string, valeur: string | null, ecartable: string | null, etat = 'ouvert', motifs: string[] = []) => ({ canal: nom, valeur, etat, motifs, ecartable });
const CANAUX = [
  canal('email', 'zoe@societe-a.example', 'email'),
  canal('appel', '+33100000042', 'telephone'),
  canal('sms', '+33100000042', 'telephone'),
  canal('lettre', 'zoe@societe-a.example', null, 'oppose', ['stop']),
  canal('reseau', 'zoe@societe-a.example', null, 'inconnu'),
];
const FICHE = {
  contact_id: 42, first_name: 'Zoe', last_name: 'Martin', email: 'zoe@societe-a.example', fonction: 'Gérante', organisation: 'ZZ Entreprise A',
  etape: 'client', provenance: 'manuel', retire_le: null, droit_ecrire: { verdict: 'prudence', raison: 'verifier_avant_envoi' },
  envois: [{ inscription_id: 'i-1', campagne: 'Campagne ZZ', etape: 2, etat: 'parti', date: '2026-03-01T09:00:00Z', dernier_recours: true }],
  canaux: CANAUX, rappel_le: null, rappel_note: null, ecart: null, efface: false, etat_prospection: 'cliente',
};
const SUJET = { universe: 'business', type: 'contact', id: 42, first_name: 'Zoe', last_name: 'Martin', email: 'zoe@societe-a.example', company: { id: 7, denomination: 'ZZ Entreprise A', siren: '000000000' } };

async function monter({ fiche = {}, subjects = [SUJET] as unknown[], permissions = TOUT, handlers = [] as HttpHandler[] } = {}) {
  await renderScreen(<PersonTimelinePage />, {
    path: '/console/personnes/$personKey', url: `/console/personnes/${CLE}`, consoleFeatures: 'open',
    handlers: [
      ...handlers,
      getJson('/auth/me', { permissions }),
      getJson(`/crm/persons/${CLE}/timeline`, {
        person_key: CLE, universes: { business: { accessible: true, exists: true }, vivier: { accessible: false, exists: false } },
        subjects, data: [], fiche: { ...FICHE, ...fiche },
      }),
      getJson(`/crm/persons/${CLE}/chronologie`, { data: [], suivant: null }),
      getJson(`/crm/persons/${CLE}/canaux`, { canaux: { ...FICHE, ...fiche }.canaux, generique: { valeur: 'contact@societe-a.example', dernier_recours: true } }),
    ],
  });
  await screen.findByText('Identité');
}
const bloc = (nom: string) => screen.getByRole('region', { name: nom });
const GESTES = /^(Modifier|Planifier un rappel|Retirer|Noter un appel|Ajouter une note|Restaurer|Mettre .* à l’écart.*)$/;
const TELEPHONE = 'Mettre le téléphone à l’écart (appel et SMS)';

describe('Fiche : blocs', () => {
  it('état, entreprise liée, envois du serveur ; aucun montant', async () => {
    await monter();
    expect(screen.getByLabelText('État de prospection')).toHaveTextContent('Cliente');
    expect(within(bloc('Entreprise')).getByRole('link', { name: 'ZZ Entreprise A' })).toHaveAttribute('href', '/companies/7');
    expect(bloc('Entreprise')).toHaveTextContent('000000000');
    const envois = bloc('État de ses messages (Envoi)');
    expect(envois).toHaveTextContent('Campagne ZZ · message 2');
    expect(envois).toHaveTextContent('01/03/2026');
    expect(envois).toHaveTextContent(/dernier recours/);
    expect(bloc('Peut-on lui écrire ?')).not.toHaveTextContent('verifier_avant_envoi');
    expect(document.body.textContent).not.toMatch(/€|montant/i);
  });

  it('téléphone opposé et e-mail à vérifier : l’absence d’opposition n’est dite que pour l’e-mail', async () => {
    await monter({ fiche: { canaux: CANAUX.map((c) => (c.ecartable === 'telephone' ? { ...c, etat: 'oppose', motifs: ['registre'] } : c)) } });
    expect(bloc('Coordonnées et oppositions')).toHaveTextContent('Opposé');
    expect(bloc('Peut-on lui écrire ?')).toHaveTextContent('Aucune opposition connue par e-mail : à vérifier avant tout envoi.');
    expect(bloc('Peut-on lui écrire ?')).not.toHaveTextContent(/Aucune opposition connue(?! par e-mail)/);
  });

  it('adresse en rebond : on parle de l’adresse, jamais d’une opposition de la personne', async () => {
    await monter({ fiche: { droit_ecrire: { verdict: 'non', raison: 'adresse_fermee' } } });
    expect(bloc('Peut-on lui écrire ?')).toHaveTextContent('Son adresse e-mail ne fonctionne pas');
    expect(bloc('Peut-on lui écrire ?')).not.toHaveTextContent(/opposée|adresse_fermee/);
  });

  it('canaux : une ligne par canal, inconnu vaut opposé, adresse générique à part', async () => {
    await monter();
    const canaux = bloc('Coordonnées et oppositions');
    expect(within(canaux).getAllByRole('listitem')).toHaveLength(5);
    expect(canaux).toHaveTextContent('Opposé');
    expect(canaux).toHaveTextContent('Inconnu, traité comme opposé');
    expect(await within(canaux).findByText(/contact@societe-a\.example/)).toHaveTextContent(/dernier recours, avec désinscription/i);
  });

  it('mis à l’écart : bandeau, identité visible, toutes les actions fermées (même Restaurer)', async () => {
    await monter({ subjects: [], fiche: { ecart: { le: '2026-11-02', motif: 'opposition_telephone' }, retire_le: '2026-11-02T10:00:00', etat_prospection: 'ecarte', droit_ecrire: { verdict: 'non', raison: 'ecarte' } } });
    expect(screen.getByRole('status', { name: 'Personne mise à l’écart' })).toHaveTextContent('Mis à l’écart le 02/11/2026');
    expect(screen.getByRole('heading', { name: 'Zoe Martin' })).toBeVisible();
    expect(screen.queryAllByRole('button', { name: GESTES })).toHaveLength(0);
  });

  it('« Personne effacée » : ni identité ni action', async () => {
    await monter({ subjects: [], fiche: { efface: true, first_name: '', last_name: 'Personne effacée', email: '', organisation: '', etape: '', canaux: [], envois: [], etat_prospection: 'efface', droit_ecrire: { verdict: 'non', raison: 'efface' } } });
    expect(screen.getByRole('heading', { name: 'Personne effacée' })).toBeVisible();
    expect(screen.queryByRole('region', { name: 'Coordonnées et oppositions' })).toBeNull();
    expect(screen.queryByRole('region', { name: 'Entreprise' })).toBeNull();
    expect(screen.queryAllByRole('button', { name: GESTES })).toHaveLength(0);
  });
});

describe('Fiche : mise à l’écart d’un canal', () => {
  it('téléphone : un seul bouton pour appel et SMS, confirmé, puis envoyé une fois', async () => {
    const vus: string[] = [];
    await monter({ handlers: [http.post(apiUrl(`/crm/persons/${CLE}/canaux/:cible/ecarter`), ({ params }) => {
      vus.push(String(params.cible));
      return HttpResponse.json({ cible: params.cible, canaux: CANAUX, etat: 'oppose' }, { status: 201 });
    })] });
    await userEvent.click(await screen.findByRole('button', { name: TELEPHONE }));
    expect(screen.getAllByRole('button', { name: /à l’écart/ }).filter((b) => /SMS/.test(b.textContent ?? ''))).toHaveLength(1);
    const dialogue = screen.getByRole('dialog');
    expect(dialogue).toHaveTextContent(/sans retour arrière/);
    expect(vus).toEqual([]);
    await userEvent.click(within(dialogue).getByRole('button', { name: 'Confirmer la mise à l’écart' }));
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    expect(vus).toEqual(['telephone']);
  });

  it('absent sans workspaces.manage, et pour un canal déjà opposé', async () => {
    await monter({ permissions: ['companies.view', 'companies.update'] });
    await screen.findByRole('button', { name: 'Ajouter une note' }); // droits chargés
    expect(screen.queryByRole('button', { name: /à l’écart/ })).toBeNull();
  });

  it('canal déjà opposé : pas de bouton', async () => {
    await monter({ fiche: { canaux: CANAUX.map((c) => (c.canal === 'email' ? { ...c, etat: 'oppose', motifs: ['registre'] } : c)) } });
    await screen.findByRole('button', { name: TELEPHONE });
    expect(screen.queryByRole('button', { name: /e-mail à l’écart/ })).toBeNull();
  });

  it('numéro illisible : « inconnu », le geste reste offert ; un refus déjà enregistré est dit', async () => {
    await monter({
      fiche: { canaux: CANAUX.map((c) => (c.ecartable === 'telephone' ? { ...c, valeur: '3949', etat: 'inconnu' } : c)) },
      handlers: [http.post(apiUrl(`/crm/persons/${CLE}/canaux/:cible/ecarter`), () => HttpResponse.json({ message: 'Déjà mis à l’écart.', raison: 'deja_oppose' }, { status: 409 }))],
    });
    await userEvent.click(await screen.findByRole('button', { name: TELEPHONE }));
    await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Confirmer la mise à l’écart' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('Déjà mis à l’écart.');
  });
});

describe('Fiche : note', () => {
  it('enregistre la note ; un refus 409 donne un message clair et garde le texte', async () => {
    const corps: unknown[] = [];
    await monter({ handlers: [http.post(apiUrl(`/crm/persons/${CLE}/notes`), async ({ request }) => {
      corps.push(await request.json());
      return corps.length === 1 ? HttpResponse.json({ error: 'ecarte' }, { status: 409 }) : HttpResponse.json({ id: 5 }, { status: 201 });
    })] });
    await userEvent.click(await screen.findByRole('button', { name: 'Ajouter une note' }));
    const dialogue = screen.getByRole('dialog');
    await userEvent.type(within(dialogue).getByLabelText('Note'), 'Note fictive');
    await userEvent.click(within(dialogue).getByRole('button', { name: 'Enregistrer' }));
    expect(await within(dialogue).findByRole('alert')).toHaveTextContent('Cette personne a été mise à l’écart : aucune note possible.');
    expect(within(dialogue).getByLabelText('Note')).toHaveValue('Note fictive');
    await userEvent.click(within(dialogue).getByRole('button', { name: 'Enregistrer' }));
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    expect(corps).toEqual([{ texte: 'Note fictive' }, { texte: 'Note fictive' }]);
  });
});
