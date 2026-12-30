/**
 * « Mes relations LinkedIn » : déposer, lire le contrôle à blanc, dire oui, puis la liste à trois onglets en lecture.
 * Personnes fictives, profils sur un domaine réservé.
 */
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse } from 'msw';
import { describe, expect, it } from 'vitest';
import { RelationsLinkedinPage } from '@/features/relations-linkedin/RelationsLinkedinPage';
import { apiUrl, getJson } from '../msw/handlers';
import { server } from '../msw/server';
import { renderScreen } from '../helpers/renderScreen';

const NOTICE = { pret: true, manques: [], responsable: 'Société Fictive', contact: 'contact@example.test', page: 'https://crm.example.test/notice-collecte' };
const COMPTES = { total: 1570, nouvelles: 1240, a_verifier: 18, deja_crm: 300, deja_presse: 10, deja_la: 2, repetees: 1, refusees: 1, illisibles: 1, homonymes: 0, plusieurs_fiches: 0 };
const CONTROLE = { empreinte: 'e'.repeat(64), comptes: COMPTES, refusees: [7], illisibles: [8], repetees: [4], a_verifier: [2], dates_illisibles: [] };
const LISTE_VIDE = { data: [], total: 0, page: 1, per_page: 50, compteurs: { a_rattacher: 0, a_trancher: 0, rattachee: 0 }, import_ouvert: true, notice: NOTICE };
const RELATION = { id: 1, etat: 'a_rattacher', prenom: 'Ada', nom: 'Exemple', lien: 'https://profil.example.test/in/ada', relation_le: '2025-12-30', contact_id: null, company_id: null, organisation: null };
const PLEINE = { data: [RELATION], total: 1, page: 1, per_page: 50, compteurs: { a_rattacher: 1, a_trancher: 2, rattachee: 3 }, import_ouvert: true, notice: NOTICE };
const FICHIER = new File(['First Name,Last Name,URL,Email Address,Company,Connected On\nAda,Exemple,u,secret@example.test,Société,30 Dec 2025\n'], 'Connections.csv', { type: 'text/csv' });
const PHRASE = 'Elles ne recevront aucun e-mail : elles n’ont ni entreprise ni adresse.';

const monter = (handlers: Parameters<typeof renderScreen>[1] extends infer O ? NonNullable<O> extends { handlers?: infer H } ? NonNullable<H> : never : never) =>
  renderScreen(<RelationsLinkedinPage />, { path: '/console/relations-linkedin', consoleFeatures: 'open', handlers });

function ecritures() {
  const recu: Array<{ chemin: string; corps: unknown; cle: string | null }> = [];
  const poser = (chemin: string, reponses: Array<[number, object]>) =>
    http.post(apiUrl(chemin), async ({ request }) => {
      recu.push({ chemin, corps: await request.json(), cle: request.headers.get('Idempotency-Key') });
      const [status, corps] = reponses.length > 1 ? reponses.shift()! : reponses[0]!;
      return HttpResponse.json(corps, { status });
    });
  return { recu, poser };
}

async function deposer(u: ReturnType<typeof userEvent.setup>) {
  await u.upload(await screen.findByLabelText('Fichier des relations'), FICHIER);
  await screen.findByText(/1 personne lue dans le fichier/);
}

describe('Mes relations LinkedIn', () => {
  it('rien ne part avant « Contrôler », rien n’est ajouté avant le oui', async () => {
    const u = userEvent.setup();
    const e = ecritures();
    await monter([
      getJson('/crm/relations-linkedin', LISTE_VIDE),
      e.poser('/crm/relations-linkedin/controle', [[200, CONTROLE]]),
      e.poser('/crm/relations-linkedin/importer', [[200, { lot: 'x', ajoutees: 1258, reliees: 300 }]]),
    ]);
    await deposer(u);
    expect(e.recu).toHaveLength(0);

    await u.click(screen.getByRole('button', { name: 'Contrôler' }));
    expect(await screen.findByText(/312 déjà dans le CRM, 1\s240 nouvelles, 18 à vérifier\./)).toBeVisible();
    expect(screen.getByText(PHRASE)).toBeVisible();
    // Ni l'e-mail ni l'entreprise ne quittent le poste.
    expect(e.recu).toHaveLength(1);
    expect(e.recu[0]!.corps).toEqual({ lignes: [{ ligne: 2, prenom: 'Ada', nom: 'Exemple', url: 'u', date: '30 Dec 2025' }] });
    expect(screen.getByText(/1 personne refusée.*ligne 7/)).toBeVisible();
    expect(screen.getByText(/1 ligne illisible.*ligne 8/)).toBeVisible();

    await u.click(screen.getByRole('button', { name: /Ajouter ces 1\s258 personnes/ }));
    expect(await screen.findByText(/1\s258 personnes ajoutées/)).toBeVisible();
    expect(e.recu[1]!.corps).toMatchObject({ empreinte: CONTROLE.empreinte, comptes: COMPTES });
    expect(e.recu[1]!.cle).toBeTruthy();
  });

  it('aucune requête, quelle qu’elle soit, ne porte le contenu du fichier avant « Contrôler » ; ensuite, quatre champs seulement', async () => {
    const u = userEvent.setup();
    const e = ecritures();
    const vues: Array<{ methode: string; url: string; corps: string }> = [];
    const noter = ({ request }: { request: Request }) => {
      const copie = request.clone();
      void copie.text().then((corps) => vues.push({ methode: copie.method, url: decodeURIComponent(copie.url), corps }));
    };
    server.events.on('request:start', noter);
    try {
      await monter([getJson('/crm/relations-linkedin', LISTE_VIDE), e.poser('/crm/relations-linkedin/controle', [[200, CONTROLE]])]);
      await deposer(u);
      await waitFor(() => expect(vues.length).toBeGreaterThan(0));
      expect(vues.filter((v) => v.methode !== 'GET')).toEqual([]);
      expect(JSON.stringify(vues)).not.toMatch(/Ada|Exemple|Connections/);

      await u.click(screen.getByRole('button', { name: 'Contrôler' }));
      await screen.findByText('Ce qui va se passer');
      const envois = vues.filter((v) => v.methode === 'POST');
      expect(envois).toHaveLength(1);
      expect(JSON.parse(envois[0]!.corps)).toEqual({ lignes: [{ ligne: 2, prenom: 'Ada', nom: 'Exemple', url: 'u', date: '30 Dec 2025' }] });
      expect(JSON.stringify(vues)).not.toMatch(/secret@|Société|Connections/);
    } finally {
      server.events.removeListener('request:start', noter);
    }
  });

  it.each([['fermé', { import_ouvert: false }], ['absent', { import_ouvert: undefined }]])('ajout %s par le serveur : le contrôle se lit, le bouton est inactif et l’écran dit pourquoi', async (_cas, ouverture) => {
    const u = userEvent.setup();
    const e = ecritures();
    await monter([
      getJson('/crm/relations-linkedin', { ...LISTE_VIDE, ...ouverture }),
      e.poser('/crm/relations-linkedin/controle', [[200, CONTROLE]]),
      e.poser('/crm/relations-linkedin/importer', [[200, { lot: 'x', ajoutees: 1, reliees: 0 }]]),
    ]);
    expect(await screen.findByText(/L’ajout n’est pas encore ouvert/)).toBeVisible();
    await deposer(u);
    await u.click(screen.getByRole('button', { name: 'Contrôler' }));
    const bouton = await screen.findByRole('button', { name: /Ajouter ces 1\s258 personnes/ });
    expect(bouton).toBeDisabled();
    expect(screen.getByText(/L’ajout n’est pas encore ouvert/)).toBeVisible();
    await u.click(bouton);
    expect(e.recu.map((r) => r.chemin)).toEqual(['/crm/relations-linkedin/controle']);
  });

  it('un nom qui contient une balise est affiché tel quel, jamais interprété', async () => {
    const piege = '<img src=x onerror=alert(1)>';
    const { container } = await monter([getJson('/crm/relations-linkedin', { ...PLEINE, data: [{ ...RELATION, nom: piege }] })]);
    expect(await screen.findByText(`Ada ${piege}`)).toBeVisible();
    expect(container.querySelector('img[src="x"]')).toBeNull();
  });

  it('les accords suivent les nombres', async () => {
    const u = userEvent.setup();
    const e = ecritures();
    const plusieurs = { ...CONTROLE, refusees: [7, 9], illisibles: [8, 10], dates_illisibles: [2, 3], comptes: { ...COMPTES, refusees: 2, illisibles: 2 } };
    await monter([getJson('/crm/relations-linkedin', LISTE_VIDE), e.poser('/crm/relations-linkedin/controle', [[200, plusieurs]])]);
    await deposer(u);
    await u.click(screen.getByRole('button', { name: 'Contrôler' }));
    expect(await screen.findByText(/2 lignes illisibles, jamais gardées/)).toBeVisible();
    expect(screen.getByText(/2 personnes refusées, jamais ajoutées/)).toBeVisible();
    expect(screen.getByText(/2 dates non lues : personnes ajoutées sans date/)).toBeVisible();
    expect(screen.getByText(/300 personnes ont déjà leur fiche : elles y seront reliées, sans la modifier/)).toBeVisible();
  });

  it('si le CRM a changé, le contrôle est réaffiché avant tout ajout', async () => {
    const u = userEvent.setup();
    const e = ecritures();
    const neuf = { ...CONTROLE, comptes: { ...COMPTES, nouvelles: 1239, deja_crm: 301 } };
    await monter([
      getJson('/crm/relations-linkedin', LISTE_VIDE),
      e.poser('/crm/relations-linkedin/controle', [[200, CONTROLE]]),
      e.poser('/crm/relations-linkedin/importer', [[409, { error: 'comptes_changes', message: 'x', controle: neuf }], [200, { lot: 'x', ajoutees: 1257, reliees: 301 }]]),
    ]);
    await deposer(u);
    await u.click(screen.getByRole('button', { name: 'Contrôler' }));
    await u.click(await screen.findByRole('button', { name: /Ajouter ces 1\s258 personnes/ }));
    expect(await screen.findByRole('alert')).toHaveTextContent('Le CRM a changé depuis le contrôle');
    await u.click(screen.getByRole('button', { name: /Ajouter ces 1\s257 personnes/ }));
    expect(await screen.findByText(/1\s257 personnes ajoutées/)).toBeVisible();
    expect(e.recu[2]!.cle).not.toBe(e.recu[1]!.cle);
  });

  it('un refus du contrôle est dit, et « Annuler » revient sans rien ajouter', async () => {
    const u = userEvent.setup();
    const e = ecritures();
    await monter([getJson('/crm/relations-linkedin', LISTE_VIDE), e.poser('/crm/relations-linkedin/controle', [[429, { message: 'Too Many Attempts.' }], [200, CONTROLE]])]);
    await deposer(u);
    await u.click(screen.getByRole('button', { name: 'Contrôler' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('patientez une minute');
    await u.click(screen.getByRole('button', { name: 'Contrôler' }));
    await u.click(await screen.findByRole('button', { name: 'Annuler' }));
    expect(await screen.findByLabelText('Fichier des relations')).toBeVisible();
    expect(e.recu.map((r) => r.chemin)).toEqual(['/crm/relations-linkedin/controle', '/crm/relations-linkedin/controle']);
  });

  it('montre les trois onglets et leurs lignes, chacun avec ses seuls gestes', async () => {
    const u = userEvent.setup();
    const demandes: string[] = [];
    await monter([
      http.get(apiUrl('/crm/relations-linkedin'), ({ request }) => {
        demandes.push(new URL(request.url).search);
        const etat = new URL(request.url).searchParams.get('etat');
        return HttpResponse.json(etat === 'rattachee' ? { ...PLEINE, data: [{ ...RELATION, id: 2, etat, prenom: 'Bob', lien: null, contact_id: 5 }] } : PLEINE);
      }),
    ]);
    const onglets = await screen.findByRole('tablist');
    await waitFor(() => expect(within(onglets).getAllByRole('tab').map((t) => t.textContent)).toEqual(['À rattacher1', 'À vérifier2', 'Rattachées3']));
    expect(await screen.findByText('Ada Exemple')).toBeVisible();
    expect(screen.getByText(/30\/12\/2025/)).toBeVisible();
    expect(screen.getByRole('link', { name: 'Voir le profil de Ada Exemple' })).toHaveAttribute('rel', 'noopener noreferrer');
    expect(screen.getByRole('button', { name: 'Rattacher Ada Exemple' })).toBeVisible();
    expect(screen.queryByRole('button', { name: /Comparer|même personne/i })).toBeNull();

    await u.click(within(onglets).getByRole('tab', { name: /Rattachées/ }));
    expect(await screen.findByText('Bob Exemple')).toBeVisible();
    await u.type(screen.getByLabelText('Chercher une relation par son nom'), 'bo');
    await u.selectOptions(screen.getByLabelText('Trier'), 'ancien');
    await waitFor(() => expect(demandes.at(-1)).toContain('etat=rattachee&tri=ancien&page=1&per_page=50&q=bo'));
  });

  it('une liste illisible est dite, jamais « aucune relation »', async () => {
    await monter([http.get(apiUrl('/crm/relations-linkedin'), () => HttpResponse.json({}, { status: 500 }))]);
    expect(await screen.findByRole('alert')).toBeVisible();
    expect(screen.queryByText(/aucune/i)).toBeNull();
  });

  it('sans le droit du propriétaire : accès refusé, et aucune lecture', async () => {
    let lectures = 0;
    await monter([
      getJson('/auth/me', { user: { id: 'u', current_workspace_id: 'w' }, roles: ['operator'], permissions: ['companies.view'] }),
      http.get(apiUrl('/crm/relations-linkedin'), () => { lectures += 1; return HttpResponse.json(PLEINE); }),
    ]);
    expect(await screen.findByText('Accès refusé')).toBeVisible();
    expect(lectures).toBe(0);
    expect(screen.queryByLabelText('Fichier des relations')).toBeNull();
  });
});
