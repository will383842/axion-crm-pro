/**
 * « Mes relations LinkedIn », les gestes : rattacher, « c'est la même personne », ne plus garder, télécharger, et la
 * notice affichée avant le dépôt. Personnes fictives.
 */
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse } from 'msw';
import { describe, expect, it } from 'vitest';
import { RelationsLinkedinPage } from '@/features/relations-linkedin/RelationsLinkedinPage';
import { apiUrl, getJson } from '../msw/handlers';
import { renderScreen } from '../helpers/renderScreen';

const PRETE = { pret: true, manques: [], responsable: 'Société Fictive', contact: 'contact@example.test', page: 'https://crm.example.test/notice-collecte' };
const RELATION = { id: 1, etat: 'a_rattacher', prenom: 'Ada', nom: 'Exemple', lien: 'https://profil.example.test/in/ada', relation_le: '2025-12-30', contact_id: null, company_id: null, organisation: null };
const page = (etat: string, plus: object = {}, notice: object = PRETE) => ({
  data: [{ ...RELATION, etat, ...plus }], total: 1, page: 1, per_page: 50, compteurs: { a_rattacher: 1, a_trancher: 1, rattachee: 1 }, import_ouvert: true, notice,
});
const ENTREPRISES = { data: [{ id: 9, denomination: 'ZZ ATELIER', siren: null, siret: null, code_postal: null, ville: null }], indice: null };
const FICHE = { id: 7, prenom: 'Ada', nom: 'Exemple', fonction: 'Gérante', organisation: 'ZZ ATELIER', profil: 'aucun' };

type Handlers = NonNullable<NonNullable<Parameters<typeof renderScreen>[1]>['handlers']>;

const monter = (handlers: Handlers) => renderScreen(<RelationsLinkedinPage />, { path: '/console/relations-linkedin', consoleFeatures: 'open', handlers });

const liste = (plus: object = {}, notice: object = PRETE) =>
  http.get(apiUrl('/crm/relations-linkedin'), ({ request }) => HttpResponse.json(page(new URL(request.url).searchParams.get('etat') ?? 'a_rattacher', plus, notice)));

function ecritures() {
  const recu: Array<{ chemin: string; corps: unknown }> = [];
  const poser = (chemin: string, reponses: Array<[number, object]>) =>
    http.post(apiUrl(chemin), async ({ request }) => {
      recu.push({ chemin, corps: await request.json().catch(() => null) });
      const [status, corps] = reponses.length > 1 ? reponses.shift()! : reponses[0]!;
      return HttpResponse.json(corps, { status });
    });
  return { recu, poser };
}

async function choisirEntreprise(u: ReturnType<typeof userEvent.setup>) {
  await u.type(screen.getByRole('combobox', { name: 'Entreprise' }), 'atelier');
  await u.click(await screen.findByRole('option', { name: /ZZ ATELIER/ }));
}

describe('Mes relations LinkedIn : les gestes', () => {
  it('rattacher : entreprise choisie, fonction facultative, le devenir de la fiche est dit', async () => {
    const u = userEvent.setup();
    const e = ecritures();
    await monter([liste(), getJson('/crm/entreprises/choix', ENTREPRISES), e.poser('/crm/relations-linkedin/1/rattacher', [[200, { etat: 'rattachee' }]])]);
    await u.click(await screen.findByRole('button', { name: 'Rattacher Ada Exemple' }));
    expect(screen.getByText(/devient un contact comme les autres/)).toBeVisible();
    expect(screen.getByRole('button', { name: 'Rattacher à cette entreprise' })).toBeDisabled();
    await choisirEntreprise(u);
    await u.type(screen.getByLabelText('Fonction (facultative)'), 'Gérante');
    await u.click(screen.getByRole('button', { name: 'Rattacher à cette entreprise' }));
    await waitFor(() => expect(e.recu).toEqual([{ chemin: '/crm/relations-linkedin/1/rattacher', corps: { company_id: 9, fonction: 'Gérante' } }]));
  });

  it('rattacher : une fiche qui ressemble est proposée, rien n’est fusionné sans le clic', async () => {
    const u = userEvent.setup();
    const e = ecritures();
    await monter([liste(), getJson('/crm/entreprises/choix', ENTREPRISES),
      e.poser('/crm/relations-linkedin/1/rattacher', [[409, { error: 'doublons', message: 'Une fiche du CRM ressemble à cette personne : est-ce la même ?', doublons: [FICHE] }], [200, { etat: 'rattachee' }]])]);
    await u.click(await screen.findByRole('button', { name: 'Rattacher Ada Exemple' }));
    await choisirEntreprise(u);
    await u.click(screen.getByRole('button', { name: 'Rattacher à cette entreprise' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('est-ce la même ?');
    expect(e.recu).toHaveLength(1);
    await u.click(screen.getByRole('button', { name: 'C’est la même personne (fiche Ada Exemple)' }));
    await waitFor(() => expect(e.recu[1]?.corps).toEqual({ company_id: 9, fusionner_avec: 7 }));
  });

  it('à vérifier : les fiches sont montrées côte à côte, et l’on tranche', async () => {
    const u = userEvent.setup();
    const e = ecritures();
    await monter([liste(), getJson('/crm/relations-linkedin/1/fiches', { fiches: [FICHE], presse: false }),
      e.poser('/crm/relations-linkedin/1/meme-personne', [[200, { etat: 'rattachee' }]]),
      e.poser('/crm/relations-linkedin/1/autre-personne', [[200, { etat: 'a_rattacher' }]])]);
    await u.click(await screen.findByRole('tab', { name: /À vérifier/ }));
    await u.click(await screen.findByRole('button', { name: 'Comparer Ada Exemple' }));
    expect(await screen.findByText('Gérante')).toBeVisible();
    expect(screen.getByText('ZZ ATELIER')).toBeVisible();
    await u.click(screen.getByRole('button', { name: 'C’est la même personne (fiche Ada Exemple)' }));
    await waitFor(() => expect(e.recu[0]?.corps).toEqual({ contact_id: 7 }));
    await u.click(await screen.findByRole('button', { name: 'Comparer Ada Exemple' }));
    await u.click(await screen.findByRole('button', { name: 'Ce n’est pas elle' }));
    await waitFor(() => expect(e.recu[1]?.chemin).toBe('/crm/relations-linkedin/1/autre-personne'));
  });

  it('ne plus garder : confirmé, avec ou sans opposition de la personne', async () => {
    const u = userEvent.setup();
    const e = ecritures();
    await monter([liste(), e.poser('/crm/relations-linkedin/1/retirer', [[200, { etat: 'retiree' }]])]);
    await u.click(await screen.findByRole('button', { name: 'Ne plus garder Ada Exemple' }));
    let fenetre = screen.getByRole('dialog');
    expect(fenetre).toHaveTextContent('ne reviendra pas');
    expect(e.recu).toHaveLength(0);
    await u.click(within(fenetre).getByRole('button', { name: 'Ne plus garder' }));
    await waitFor(() => expect(e.recu[0]?.corps).toEqual({ motif: 'ne_plus_garder' }));
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());

    await u.click(screen.getByRole('button', { name: 'Ne plus garder Ada Exemple' }));
    fenetre = screen.getByRole('dialog');
    await u.click(within(fenetre).getByLabelText('Cette personne s’y est opposée'));
    expect(fenetre).toHaveTextContent('Une fiche sans adresse ni profil est retirée de vos contacts.');
    await u.click(within(fenetre).getByRole('button', { name: 'Ne plus garder' }));
    await waitFor(() => expect(e.recu[1]?.corps).toEqual({ motif: 'opposition' }));
  });

  it('rattachées : l’entreprise mène à sa fiche, et l’on peut télécharger ses relations', async () => {
    const u = userEvent.setup();
    let lu = 0;
    await monter([liste({ company_id: 9, organisation: 'ZZ ATELIER', contact_id: 7 }),
      http.get(apiUrl('/crm/relations-linkedin/export'), () => { lu += 1; return new HttpResponse('Prénom;Nom\n', { headers: { 'Content-Type': 'text/csv' } }); })]);
    await u.click(await screen.findByRole('tab', { name: /Rattachées/ }));
    expect(await screen.findByRole('link', { name: 'ZZ ATELIER' })).toHaveAttribute('href', '/companies/9');
    await u.click(screen.getByRole('button', { name: 'Télécharger mes relations' }));
    await waitFor(() => expect(lu).toBe(1));
  });

  it('la notice est affichée avant le dépôt ; incomplète, l’ajout est fermé et c’est dit', async () => {
    const u = userEvent.setup();
    const e = ecritures();
    const fermee = { pret: false, manques: ['votre validation du texte de la notice', 'votre validation du paragraphe sur vos relations LinkedIn'], responsable: null, contact: null, page: PRETE.page, paragraphe: ['Texte fictif à relire.'] };
    const controle = { empreinte: 'e'.repeat(64), comptes: { total: 1, nouvelles: 1, a_verifier: 0, deja_crm: 0, deja_presse: 0, deja_la: 0, repetees: 0, refusees: 0, illisibles: 0, homonymes: 0, plusieurs_fiches: 0 }, refusees: [], illisibles: [], repetees: [], a_verifier: [], dates_illisibles: [] };
    await monter([liste({}, fermee), e.poser('/crm/relations-linkedin/controle', [[200, controle]])]);
    await u.click(await screen.findByRole('button', { name: 'Déposer un fichier' }));
    expect(screen.getByRole('heading', { name: 'Avant de déposer : informer ces personnes' })).toBeVisible();
    expect(screen.getByRole('link', { name: 'Lire la notice publique' })).toHaveAttribute('href', PRETE.page);
    expect(screen.getByRole('note')).toHaveTextContent('L’ajout est fermé');
    expect(screen.getByRole('note')).toHaveTextContent('votre validation du texte de la notice, votre validation du paragraphe sur vos relations LinkedIn');
    // Le texte à valider se lit ici, puisqu'il n'est pas encore publié ; et l'écran ne prétend pas qu'il l'est.
    expect(screen.getByText(/Une fois validée, la notice publique le leur expliquera/)).toBeVisible();
    expect(screen.getByText('Texte fictif à relire.')).not.toBeVisible();
    await u.click(screen.getByText('Lire le texte qui les informe'));
    expect(screen.getByText('Texte fictif à relire.')).toBeVisible();

    await u.upload(screen.getByLabelText('Fichier des relations'), new File(['First Name,Last Name,URL,Connected On\nAda,Exemple,u,30 Dec 2025\n'], 'Connections.csv', { type: 'text/csv' }));
    await u.click(await screen.findByRole('button', { name: 'Contrôler' }));
    expect(await screen.findByText('Ce qui va se passer')).toBeVisible();
    expect(screen.getByRole('button', { name: /Ajouter/ })).toBeDisabled();
    expect(screen.getByRole('note')).toHaveTextContent('L’ajout est fermé');
  });
});
