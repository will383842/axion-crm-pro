/** U4 (recette du 25/12/2026) : le lien du dossier d'une demande d'accès se voit, se copie, se refait ; un échec laisse la demande ouverte. */
import { afterEach, describe, expect, it, vi } from 'vitest';
import { fireEvent, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

import { RgpdRequestsPage } from '@/features/rgpd/RgpdRequestsPage';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, getJson, http, HttpResponse, ME_FIXTURE } from '../msw/handlers';

const ADRESSE = 'zz.acces@zz-rgpd.example.invalid';
const DANS_7_JOURS = new Date(Date.now() + 7 * 86_400_000).toISOString();

async function monter(initial: 'pending' | 'done', type = 'access', permissions = ['rgpd.view', 'rgpd.handle'], expire = DANS_7_JOURS) {
  const etat = { status: initial as string, traiter: 0, lien: 0, enPanne: false, fiches: [] as object[], designees: [] as string[], lectureEnPanne: false, recu: [] as unknown[], refuse: false, version: 1 };
  const demande = () => ({ id: 5, type, status: etat.status, subject_email: ADRESSE, requested_at: '2026-12-20T08:00:00Z', processed_at: null, metadata: {}, export_expires_at: etat.status === 'done' ? expire : null });
  const panne = (message: string) => HttpResponse.json({ error: 'dossier_non_fabrique', message }, { status: 503 });
  await renderScreen(<RgpdRequestsPage />, {
    path: '/rgpd/requests',
    handlers: [
      getJson('/auth/me', { ...ME_FIXTURE, roles: [], permissions }),
      http.get(apiUrl('/rgpd/requests'), () => HttpResponse.json({ data: [demande()] })),
      http.get(apiUrl('/rgpd/requests/5/fiches'), () => (etat.lectureEnPanne ? new HttpResponse(null, { status: 403 }) : HttpResponse.json({ partagee: etat.fiches.length > 0, fiches: etat.fiches, designees: etat.designees, empreinte: `lu-${etat.fiches.length}-${etat.version}` }))),
      http.post(apiUrl('/rgpd/requests/5/process'), async ({ request }) => {
        etat.traiter++;
        etat.recu.push(await request.json());
        if (etat.refuse) return HttpResponse.json({ error: 'fiche_hors_demande', message: 'Les fiches de cette adresse ont changé.' }, { status: 422 });
        if (etat.enPanne) return panne('Le dossier n’a pas pu être fabriqué. La demande reste ouverte.');
        etat.status = 'done';
        return HttpResponse.json({ request: demande(), result: { token: 'v1.premier', expires_at: DANS_7_JOURS, size: 10, a_verifier: { fiches: etat.fiches.length > 0 ? 1 : 0, elements: 0 } } });
      }),
      http.post(apiUrl('/rgpd/requests/5/lien'), async ({ request }) => {
        etat.lien++;
        etat.recu.push(await request.json());
        if (etat.refuse) return HttpResponse.json({ error: 'fiche_hors_demande', message: 'Les fiches de cette adresse ont changé.' }, { status: 422 });
        if (etat.enPanne) return panne('Le nouveau lien n’a pas pu être fabriqué. L’ancien n’a pas changé.');
        return HttpResponse.json({ request: demande(), result: { token: 'v1.second', expires_at: DANS_7_JOURS, size: 10 } });
      }),
    ],
  });
  return etat;
}

async function traiter(user: ReturnType<typeof userEvent.setup>) {
  const bouton = await screen.findByRole('button', { name: 'Traiter' });
  await waitFor(() => expect(bouton).toBeEnabled());
  await user.click(bouton);
  await marquer(user);
}

async function marquer(user: ReturnType<typeof userEvent.setup>) {
  const bouton = screen.getByRole('button', { name: 'Marquer comme traitée' });
  await waitFor(() => expect(bouton).toBeEnabled());
  await user.click(bouton);
}

afterEach(() => vi.restoreAllMocks());

describe('Demandes RGPD : remettre le dossier', () => {
  it.each(['access', 'portability'])('%s : l’écran montre le lien, à qui le donner, sa durée, et le copie au clavier', async (type) => {
    const user = userEvent.setup();
    await monter('pending', type);
    await traiter(user);

    const fenetre = within(await screen.findByRole('dialog', { name: 'Le dossier est prêt' }));
    const champ = fenetre.getByRole<HTMLInputElement>('textbox', { name: 'Lien du dossier' });
    expect(champ.value).toBe(apiUrl('/rgpd/export/v1.premier'));
    expect(fenetre.getByText(ADRESSE)).toBeVisible();
    expect(fenetre.getByText(/pendant 7 jours, jusqu’au/)).toBeVisible();
    expect(fenetre.getByText(/ne sera plus affiché/)).toBeVisible();
    expect(fenetre.getByText(/Le CRM n’envoie rien/)).toBeVisible();

    fenetre.getByRole('button', { name: 'Copier' }).focus();
    await user.keyboard('{Enter}');
    expect(await fenetre.findByText('Lien copié.')).toBeVisible();
    expect(await navigator.clipboard.readText()).toBe(champ.value);

    await user.click(fenetre.getByRole('button', { name: /fermer$/ }));
    expect(screen.queryByRole('dialog')).toBeNull();
    expect(document.body.innerHTML).not.toContain('v1.premier');
  });

  it('copie refusée par le navigateur : le lien est sélectionné et l’écran le dit', async () => {
    const user = userEvent.setup();
    await monter('pending');
    await traiter(user);
    const champ = await screen.findByRole<HTMLInputElement>('textbox', { name: 'Lien du dossier' });
    vi.spyOn(navigator.clipboard, 'writeText').mockRejectedValue(new Error('refusé'));
    await user.click(screen.getByRole('button', { name: 'Copier' }));
    expect(await screen.findByText(/Copie impossible/)).toBeVisible();
    expect(champ).toHaveFocus();
    expect(champ.selectionEnd).toBe(champ.value.length);
  });

  it('dossier non fabriqué : la fenêtre le dit, aucun lien, la demande reste à traiter', async () => {
    const user = userEvent.setup();
    const etat = await monter('pending');
    etat.enPanne = true;
    await traiter(user);
    expect(await screen.findByRole('alert')).toHaveTextContent('La demande reste ouverte');
    expect(screen.queryByRole('textbox', { name: 'Lien du dossier' })).toBeNull();
    expect(screen.getByText('En attente')).toBeInTheDocument();

    etat.enPanne = false;
    await marquer(user);
    expect(await screen.findByRole('textbox', { name: 'Lien du dossier' })).toBeVisible();
  });

  it('double clic : une seule demande part', async () => {
    const user = userEvent.setup();
    const etat = await monter('pending');
    const bouton = await screen.findByRole('button', { name: 'Traiter' });
    await waitFor(() => expect(bouton).toBeEnabled());
    await user.click(bouton);
    // Deux clics dans la même tâche : le bouton n'a pas encore eu le temps de se griser.
    const envoyer = screen.getByRole('button', { name: 'Marquer comme traitée' });
    await waitFor(() => expect(envoyer).toBeEnabled());
    fireEvent.click(envoyer);
    fireEvent.click(envoyer);
    await screen.findByRole('textbox', { name: 'Lien du dossier' });
    expect(etat.traiter).toBe(1);

    await user.click(screen.getByRole('button', { name: /fermer$/ }));
    await user.click(await screen.findByRole('button', { name: 'Refaire le lien' }));
    const refaire = screen.getByRole('button', { name: 'Fabriquer un nouveau lien' });
    await waitFor(() => expect(refaire).toBeEnabled());
    fireEvent.click(refaire);
    fireEvent.click(refaire);
    await screen.findByRole('textbox', { name: 'Lien du dossier' });
    expect(etat.lien).toBe(1);
  });

  it('lien perdu : « Refaire le lien » prévient que l’ancien s’arrête, puis montre le nouveau', async () => {
    const user = userEvent.setup();
    const etat = await monter('done');
    const bouton = await screen.findByRole('button', { name: 'Refaire le lien' });
    await waitFor(() => expect(bouton).toBeEnabled());
    expect(screen.getByText(/Lien valable jusqu’au/)).toBeInTheDocument();
    await user.click(bouton);
    expect(screen.getByText(/L’ancien lien cessera de marcher/)).toBeVisible();
    expect(etat.lien).toBe(0);

    etat.enPanne = true;
    const fabriquer = screen.getByRole('button', { name: 'Fabriquer un nouveau lien' });
    await waitFor(() => expect(fabriquer).toBeEnabled());
    await user.click(fabriquer);
    expect(await screen.findByRole('alert')).toHaveTextContent('L’ancien n’a pas changé');
    etat.enPanne = false;
    await user.click(screen.getByRole('button', { name: 'Fabriquer un nouveau lien' }));
    expect((await screen.findByRole<HTMLInputElement>('textbox', { name: 'Lien du dossier' })).value).toBe(apiUrl('/rgpd/export/v1.second'));
  });

  it('un lien expiré le dit ; un compte qui n’est pas propriétaire ne peut pas le refaire', async () => {
    await monter('done', 'access', ['rgpd.view'], '2026-01-01T00:00:00Z');
    expect(await screen.findByText('Lien expiré')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Refaire le lien' })).toBeDisabled();
  });

  it('un effacement traité ne propose aucun lien', async () => {
    await monter('done', 'erasure');
    await screen.findByText(ADRESSE);
    expect(screen.queryByRole('button', { name: 'Refaire le lien' })).toBeNull();
  });
});

const DEUX_NOMS = [
  { ref: 'contacts:1', table: 'contacts', nom: 'Marie Exemple', precision: 'Gérante', a_la_corbeille: false },
  { ref: 'personnes:2', table: 'personnes', nom: 'Paul Exemple', precision: null, a_la_corbeille: true },
];

describe('Demandes RGPD : une adresse que plusieurs noms partagent', () => {
  async function ouvrir(user: ReturnType<typeof userEvent.setup>) {
    const bouton = await screen.findByRole('button', { name: 'Traiter' });
    await waitFor(() => expect(bouton).toBeEnabled());
    await user.click(bouton);
  }

  it('dit combien de fiches sont à vérifier AVANT la remise, n’envoie que celles cochées, et dit ce qui est retenu', async () => {
    const user = userEvent.setup();
    const etat = await monter('pending');
    etat.fiches = DEUX_NOMS;
    await ouvrir(user);
    expect(await screen.findByText('2 fiches à vérifier : cette adresse porte plusieurs noms')).toBeVisible();
    expect(etat.traiter).toBe(0);
    for (const c of screen.getAllByRole('checkbox')) expect(c).not.toBeChecked();
    expect(screen.getByText('2 fiches ne partiront pas. Le dossier le dira.')).toBeVisible();
    screen.getByRole('checkbox', { name: /Marie Exemple · Contact · Gérante/ }).focus();
    await user.keyboard(' ');
    expect(screen.getByText('1 fiche ne partira pas. Le dossier le dira.')).toBeVisible();
    await marquer(user);
    expect(await screen.findByText(/Dossier incomplet, et il le dit : 1 fiche et 0 autre élément/)).toBeVisible();
    expect(screen.getByText(/Relisez-le avant de le donner/)).toBeVisible();
    expect(etat.recu).toEqual([{ note: '', fiches: ['contacts:1'], empreinte: 'lu-2-1' }]);
  });

  it('fiches illisibles : pas de remise, l’écran le dit', async () => {
    const user = userEvent.setup();
    const etat = await monter('pending');
    etat.lectureEnPanne = true;
    await ouvrir(user);
    expect(await screen.findByText(/Impossible de vérifier si cette adresse/)).toBeVisible();
    expect(screen.getByRole('button', { name: 'Marquer comme traitée' })).toBeDisabled();
    etat.lectureEnPanne = false;
    await user.click(screen.getByRole('button', { name: 'Vérifier à nouveau' }));
    await waitFor(() => expect(screen.getByRole('button', { name: 'Marquer comme traitée' })).toBeEnabled());
  });

  it('choix refusé par le serveur : la fenêtre le dit et relit les fiches', async () => {
    const user = userEvent.setup();
    const etat = await monter('pending');
    etat.fiches = DEUX_NOMS;
    etat.refuse = true;
    await ouvrir(user);
    await user.click(await screen.findByRole('checkbox', { name: /Paul Exemple.*à la corbeille/ }));
    etat.fiches = [DEUX_NOMS[0]!, { ...DEUX_NOMS[1]!, nom: 'Paul Renommé' }];
    etat.version = 2;
    await marquer(user);
    expect(await screen.findByText('Les fiches de cette adresse ont changé.')).toBeVisible();
    // Même référence, autre nom : la case ne reste pas cochée, tout est à relire.
    expect(await screen.findByRole('checkbox', { name: /Paul Renommé/ })).not.toBeChecked();
    etat.refuse = false;
    await user.click(screen.getByRole('checkbox', { name: /Marie/ }));
    await marquer(user);
    await screen.findByRole('textbox', { name: 'Lien du dossier' });
    expect(etat.recu.at(-1)).toEqual({ note: '', fiches: ['contacts:1'], empreinte: 'lu-2-2' });
  });

  it('une demande refusée reste ouverte à l’écran', async () => {
    const user = userEvent.setup();
    const etat = await monter('pending');
    etat.refuse = true;
    await ouvrir(user);
    await marquer(user);
    expect(await screen.findByRole('alert')).toHaveTextContent('Les fiches de cette adresse ont changé.');
    expect(screen.getByText('En attente')).toBeInTheDocument();
  });

  it('refaire le lien rappelle le dernier choix', async () => {
    const user = userEvent.setup();
    const etat = await monter('done');
    etat.fiches = DEUX_NOMS;
    etat.designees = ['contacts:1'];
    const bouton = await screen.findByRole('button', { name: 'Refaire le lien' });
    await waitFor(() => expect(bouton).toBeEnabled());
    await user.click(bouton);
    expect(await screen.findByRole('checkbox', { name: /Marie/ })).toBeChecked();
    const fabriquer = screen.getByRole('button', { name: 'Fabriquer un nouveau lien' });
    await waitFor(() => expect(fabriquer).toBeEnabled());
    await user.click(fabriquer);
    await screen.findByRole('textbox', { name: 'Lien du dossier' });
    expect(etat.recu).toEqual([{ fiches: ['contacts:1'], empreinte: 'lu-2-1' }]);
  });

  it('« Refaire le lien » refusé : la fenêtre le dit et relit les fiches ; le nouvel essai passe sans la fermer', async () => {
    const user = userEvent.setup();
    const etat = await monter('done');
    etat.fiches = DEUX_NOMS;
    etat.designees = ['contacts:1'];
    const bouton = await screen.findByRole('button', { name: 'Refaire le lien' });
    await waitFor(() => expect(bouton).toBeEnabled());
    await user.click(bouton);
    await user.click(await screen.findByRole('checkbox', { name: /Paul Exemple/ }));
    etat.fiches = [DEUX_NOMS[0]!, { ...DEUX_NOMS[1]!, nom: 'Paul Renommé' }];
    etat.version = 2;
    etat.refuse = true;
    const fabriquer = screen.getByRole('button', { name: 'Fabriquer un nouveau lien' });
    await user.click(fabriquer);
    expect(await screen.findByText('Les fiches de cette adresse ont changé.')).toBeVisible();
    expect(await screen.findByRole('checkbox', { name: /Paul Renommé/ })).not.toBeChecked();
    etat.refuse = false;
    await user.click(screen.getByRole('checkbox', { name: /Marie/ }));
    await waitFor(() => expect(fabriquer).toBeEnabled());
    await user.click(fabriquer);
    await screen.findByRole('textbox', { name: 'Lien du dossier' });
    expect(etat.recu.at(-1)).toEqual({ fiches: ['contacts:1'], empreinte: 'lu-2-2' });
  });

  it('un compte du CRM retenu se voit et se coche, seul ou avec des fiches ; rien n’est coché d’avance', async () => {
    const user = userEvent.setup();
    const compte = { ref: 'comptes:00000000-0000-4000-8000-000000000001', table: 'comptes', nom: 'M. Usage', precision: null, a_la_corbeille: false };
    const etat = await monter('pending');
    etat.fiches = [compte];
    await ouvrir(user);
    expect(await screen.findByText('1 compte à vérifier : cette adresse porte plusieurs noms')).toBeVisible();
    const caseCompte = screen.getByRole('checkbox', { name: /M\. Usage · Compte du CRM/ });
    expect(caseCompte).not.toBeChecked();
    expect(screen.getByText('1 compte ne partira pas. Le dossier le dira.')).toBeVisible();
    await user.click(caseCompte);
    expect(screen.getByText('Tout partira dans le dossier.')).toBeVisible();
    await marquer(user);
    await screen.findByRole('textbox', { name: 'Lien du dossier' });
    expect(etat.recu).toEqual([{ note: '', fiches: [compte.ref], empreinte: 'lu-1-1' }]);

    await user.click(screen.getByRole('button', { name: /fermer$/ }));
    etat.fiches = [...DEUX_NOMS, compte];
    await user.click(await screen.findByRole('button', { name: 'Refaire le lien' }));
    expect(await screen.findByText('2 fiches et 1 compte à vérifier : cette adresse porte plusieurs noms')).toBeVisible();
    await user.click(screen.getByRole('checkbox', { name: /Marie/ }));
    expect(screen.getByText('1 fiche et 1 compte ne partiront pas. Le dossier le dira.')).toBeVisible();
  });
});
