/**
 * DM2-CNF — « Désinscriptions » : le registre « ne plus écrire », la question
 * « Puis-je écrire à… ? » et l'export de preuve.
 *
 * Règle n° 2 : rien ne se supprime. L'écran ne propose donc AUCUN bouton
 * « Retirer de la liste ». Données fictives (dépôt public).
 */
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

import { DesinscriptionsPage } from '@/features/envoi/conformite/DesinscriptionsPage';
import { handlers } from '@/demo/handlers/envoi/conformite.handlers';
import { demoDb } from '@/demo/base';
import { definirEtatForce } from '@/demo/outils';
import { renderScreen } from '../../helpers/renderScreen';

/** jsdom n'a pas `Blob.text()` : on lit le fichier comme le ferait un navigateur. */
function lireBlob(blob: Blob): Promise<string> {
  return new Promise((resolve, reject) => {
    const lecteur = new FileReader();
    lecteur.onload = () => resolve(typeof lecteur.result === 'string' ? lecteur.result : '');
    lecteur.onerror = () => reject(new Error('lecture impossible'));
    lecteur.readAsText(blob);
  });
}

async function ouvrir(url = '/envoi/desinscriptions') {
  return renderScreen(<DesinscriptionsPage />, { path: '/envoi/desinscriptions', url, handlers });
}

describe('Désinscriptions (DM2-CNF)', () => {
  beforeEach(() => {
    demoDb.reinitialiser();
    definirEtatForce(null);
  });

  it('affiche le registre des oppositions avec le nombre de lignes', async () => {
    await ouvrir();
    expect(await screen.findByRole('heading', { level: 1, name: 'Désinscriptions' })).toBeVisible();
    const premiere = demoDb.opposition.tous()[0]!;
    expect(await screen.findByText(premiere.valeur)).toBeVisible();
    expect(screen.getAllByText(/jamais effacées/i).length).toBeGreaterThan(0);
  });

  it('un numéro opposé se lit : forme masquée et portée « Téléphone »', async () => {
    const { http, HttpResponse } = await import('msw');
    const ligne = { id: 'manuel-9', portee: 'telephone', valeur: '+336******78', motif: 'Mise à l’écart', inscrite_le: '2026-12-01T09:00:00Z', source: 'manuel' };
    await renderScreen(<DesinscriptionsPage />, {
      path: '/envoi/desinscriptions', url: '/envoi/desinscriptions',
      handlers: [http.get('*/envoi/opposition', () => HttpResponse.json({ data: [ligne], meta: { page: 1, par_page: 25, total: 1, pages: 1 }, resume: { total: 1, ce_mois: 1, ce_mois_par_lien: 0, domaines_entiers: 0, organisations: 0 } })), ...handlers],
    });
    const rangee = (await screen.findByText('+336******78')).closest('tr')!;
    expect(within(rangee).getByText('Téléphone')).toBeVisible();
  });

  it('démo : un numéro opposé figure au registre, masqué', async () => {
    const user = userEvent.setup();
    await ouvrir();
    const numero = demoDb.opposition.tous().find((o) => o.portee === 'telephone')!;
    expect(numero.valeur).toMatch(/\*{3}/);
    await user.type(await screen.findByLabelText('Rechercher dans le registre'), 'fiche');
    const rangee = (await screen.findByText(numero.valeur)).closest('tr')!;
    expect(within(rangee).getByText('Téléphone')).toBeVisible();
  });

  it('« Puis-je écrire à… ? » répond « non » avec le motif pour une adresse opposée', async () => {
    const user = userEvent.setup();
    await ouvrir();
    const opposee = demoDb.opposition.tous().find((o) => o.portee === 'adresse')!;
    await user.type(await screen.findByRole('textbox', { name: 'Adresse ou domaine' }), opposee.valeur);
    await user.click(screen.getByRole('button', { name: 'Vérifier' }));
    const reponse = await screen.findByRole('status');
    expect(within(reponse).getByText('Non')).toBeVisible();
    // Contrat R05 : le serveur ne rend qu'un motif codé regroupé (ici « opposition »), jamais le détail de la ligne du registre.
    expect(within(reponse).getByText(/s’est opposée/i)).toBeVisible();
    // Aucune mention d’ouverture ni de pixel, jamais.
    expect(within(reponse).getByText(/aucun message ne part/i)).toBeVisible();
    expect(within(reponse).queryByText(/ouverture|pixel/i)).toBeNull();
  });

  it('« Puis-je écrire à… ? » répond « Oui » pour une adresse inconnue du registre', async () => {
    const user = userEvent.setup();
    await ouvrir();
    await user.type(await screen.findByRole('textbox', { name: 'Adresse ou domaine' }), 'inconnu@nouveau-client.example');
    await user.click(screen.getByRole('button', { name: 'Vérifier' }));
    const reponse = await screen.findByRole('status');
    expect(within(reponse).getByText('Oui')).toBeVisible();
  });

  it('l’export produit un fichier CSV du registre', async () => {
    const user = userEvent.setup();
    const blobs: Blob[] = [];
    const creer = vi.fn((b: Blob) => {
      blobs.push(b);
      return 'blob:registre';
    });
    Object.defineProperty(URL, 'createObjectURL', { configurable: true, writable: true, value: creer });
    Object.defineProperty(URL, 'revokeObjectURL', { configurable: true, writable: true, value: vi.fn() });
    const clic = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {});
    await ouvrir();
    await user.click(await screen.findByRole('button', { name: /Exporter le registre/ }));
    await waitFor(() => expect(creer).toHaveBeenCalledTimes(1));
    expect(clic).toHaveBeenCalled();
    const texte = await lireBlob(blobs[0]!);
    expect(texte.split('\n')[0]).toContain('valeur');
    expect(texte).toContain(demoDb.opposition.tous()[0]!.valeur);
    clic.mockRestore();
  });

  it('ne propose aucun bouton « Retirer de la liste »', async () => {
    await ouvrir();
    await screen.findByText(demoDb.opposition.tous()[0]!.valeur);
    expect(screen.queryByRole('button', { name: /retirer|supprimer|effacer/i })).toBeNull();
  });

  it('inscrit une adresse « ne plus écrire » : elle apparaît dans le registre', async () => {
    const user = userEvent.setup();
    await ouvrir();
    await user.click(await screen.findByRole('button', { name: /Ajouter au registre/ }));
    const dialogue = await screen.findByRole('dialog');
    await user.type(within(dialogue).getByRole('textbox', { name: 'Adresse ou domaine à inscrire' }), 'refus@client-test.example');
    await user.click(within(dialogue).getByRole('button', { name: 'Inscrire' }));
    expect(await screen.findByText('refus@client-test.example')).toBeVisible();
    expect(demoDb.opposition.tous().some((o) => o.valeur === 'refus@client-test.example')).toBe(true);
  });

  /** Ouvre le formulaire sur « Téléphone » ; `apercu` remplace la réponse du serveur. Tout se fait au clavier. */
  async function saisirNumero(numero: string, apercu?: () => Response | Promise<Response>) {
    const { http, HttpResponse } = await import('msw');
    const inscrits: unknown[] = [];
    const user = userEvent.setup();
    await renderScreen(<DesinscriptionsPage />, {
      path: '/envoi/desinscriptions', url: '/envoi/desinscriptions',
      handlers: [
        ...(apercu ? [http.post('*/envoi/opposition/apercu-numero', apercu)] : []),
        http.post('*/envoi/opposition', async ({ request }) => {
          inscrits.push(await request.clone().json());
          return apercu ? HttpResponse.json({ id: 'manuel-1', portee: 'telephone', valeur: '+331******70', motif: 'Demande RGPD', inscrite_le: '2026-12-01T09:00:00Z', source: 'manuel' }, { status: 201 }) : undefined;
        }),
        ...handlers,
      ],
    });
    (await screen.findByRole('button', { name: /Ajouter au registre/ })).focus();
    await user.keyboard('{Enter}');
    const dialogue = within(await screen.findByRole('dialog'));
    await user.selectOptions(dialogue.getByLabelText('Portée'), 'telephone');
    const champ = dialogue.getByRole('textbox', { name: 'Numéro à inscrire' });
    await user.type(champ, numero);
    dialogue.getByRole('button', { name: 'Inscrire' }).focus();
    await user.keyboard('{Enter}');
    return { user, dialogue, champ, inscrits };
  }
  /** L'avertissement se lit d'abord : le bouton ne répond qu'ensuite. */
  async function boutonApresLecture(dialogue: Awaited<ReturnType<typeof saisirNumero>>['dialogue']) {
    const bouton = dialogue.getByRole('button', { name: 'Inscrire quand même' });
    await waitFor(() => expect(bouton).toBeEnabled(), { timeout: 3000 });
    return bouton;
  }
  /** Une vérification que le test termine quand il veut. */
  function verificationLente(corps: unknown) {
    let finir = () => {};
    const attente = new Promise<void>((r) => { finir = r; });
    return { finir: () => finir(), apercu: async () => { await attente; return reponse(corps)(); } };
  }
  const reponse = (corps: unknown, status = 200) => () => new Response(JSON.stringify(corps), { status, headers: { 'Content-Type': 'application/json' } });

  it('numéro partagé : l’écran prévient AVANT d’enregistrer, sans nom, et laisse inscrire', async () => {
    const { user, dialogue, inscrits } = await saisirNumero('01 99 00 00 70', reponse({ fiches: 3, partage: true, entreprise: true }));
    expect(await dialogue.findByRole('alert')).toHaveTextContent('3 fiches portent ce numéro, dont une entreprise. Il sera fermé aux appels et aux SMS, sans marquer ces personnes comme opposées.');
    expect(inscrits).toHaveLength(0);
    (await boutonApresLecture(dialogue)).focus();
    await user.keyboard('{Enter}');
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    expect(inscrits).toEqual([{ portee: 'telephone', valeur: '01 99 00 00 70', motif: 'Ajoutée à la main' }]);
  });

  it('numéro d’une seule personne : inscrit du premier coup', async () => {
    const { inscrits } = await saisirNumero('01 99 00 00 70', reponse({ fiches: 1, partage: false, entreprise: false }));
    await waitFor(() => expect(inscrits).toHaveLength(1));
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
  });

  it('corriger le numéro efface l’avertissement : le nouveau est vérifié à son tour', async () => {
    const { user, dialogue, champ, inscrits } = await saisirNumero('01 99 00 00 70', reponse({ fiches: 2, partage: true, entreprise: false }));
    await dialogue.findByRole('alert');
    await user.type(champ, '1');
    expect(dialogue.queryByRole('alert')).toBeNull();
    await user.click(dialogue.getByRole('button', { name: 'Inscrire' }));
    expect(await dialogue.findByRole('alert')).toBeVisible();
    expect(inscrits).toHaveLength(0);
  });

  it('double clic : « Inscrire quand même » ne part pas avant que l’avertissement ait pu être lu', async () => {
    const { user, dialogue, inscrits } = await saisirNumero('01 99 00 00 70', reponse({ fiches: 2, partage: true, entreprise: false }));
    await dialogue.findByRole('alert');
    await user.click(dialogue.getByRole('button', { name: 'Inscrire quand même' }));
    await new Promise((r) => setTimeout(r, 200));
    expect(inscrits).toHaveLength(0);
    await user.click(await boutonApresLecture(dialogue));
    await waitFor(() => expect(inscrits).toHaveLength(1));
  });

  it('« Annuler » pendant la vérification : rien n’est inscrit, et le formulaire rouvert ne porte aucun avertissement', async () => {
    for (const partage of [false, true]) {
      const lente = verificationLente({ fiches: 2, partage, entreprise: false });
      const { user, dialogue, inscrits } = await saisirNumero('01 99 00 00 70', lente.apercu);
      await user.click(dialogue.getByRole('button', { name: 'Annuler' }));
      lente.finir();
      await new Promise((r) => setTimeout(r, 200));
      expect(inscrits).toHaveLength(0);
      await user.click(screen.getByRole('button', { name: /Ajouter au registre/ }));
      const rouvert = within(await screen.findByRole('dialog'));
      expect(rouvert.queryByRole('alert')).toBeNull();
      expect(rouvert.getByRole('button', { name: 'Inscrire' })).toBeEnabled();
      cleanup();
    }
  });

  it.each(['numéro', 'portée', 'motif'])('%s corrigé pendant la vérification : rien n’est inscrit sans un nouveau clic', async (quoi) => {
    const lente = verificationLente({ fiches: 1, partage: false, entreprise: false });
    const { user, dialogue, champ, inscrits } = await saisirNumero('01 99 00 00 70', lente.apercu);
    if (quoi === 'numéro') await user.type(champ, '{Backspace}1');
    if (quoi === 'portée') await user.selectOptions(dialogue.getByLabelText('Portée'), 'adresse');
    if (quoi === 'motif') await user.type(dialogue.getByLabelText('Motif'), 'Appel');
    lente.finir();
    await new Promise((r) => setTimeout(r, 200));
    expect(inscrits).toHaveLength(0);
    if (quoi === 'portée') return;
    await user.click(dialogue.getByRole('button', { name: 'Inscrire' }));
    await waitFor(() => expect(inscrits).toEqual([{ portee: 'telephone', valeur: quoi === 'numéro' ? '01 99 00 00 71' : '01 99 00 00 70', motif: quoi === 'motif' ? 'Appel' : 'Ajoutée à la main' }]));
  });

  it.each([429, 500])('vérification en panne (%i) : l’opposition reste possible', async (status) => {
    const { user, dialogue, inscrits } = await saisirNumero('01 99 00 00 70', reponse({ message: 'Server Error' }, status));
    expect(await dialogue.findByRole('alert')).toHaveTextContent('Impossible de vérifier qui porte ce numéro. Vous pouvez l’inscrire quand même.');
    await user.click(await boutonApresLecture(dialogue));
    await waitFor(() => expect(inscrits).toHaveLength(1));
  });

  it('démo : numéro illisible refusé en clair, standard d’une entreprise annoncé, puis ligne masquée au registre', async () => {
    const { user, dialogue, champ } = await saisirNumero('12');
    expect(await dialogue.findByRole('alert')).toHaveTextContent('Numéro illisible. Exemple : 01 99 00 00 00.');
    await user.clear(champ);
    const standard = demoDb.entreprises.tous()[0]!.phone;
    await user.type(champ, standard);
    await user.click(dialogue.getByRole('button', { name: 'Inscrire' }));
    expect(await dialogue.findByText(/^1 fiche d’entreprise porte ce numéro/)).toBeVisible();
    await user.click(await boutonApresLecture(dialogue));
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    const ligne = demoDb.opposition.tous().at(-1)!;
    expect(ligne).toMatchObject({ portee: 'telephone', source: 'manuel' });
    expect(ligne.valeur).toMatch(/^\+33\d\*{6}\d{2}$/);
  });

  it('affiche l’état vide', async () => {
    definirEtatForce('vide');
    await ouvrir();
    expect(await screen.findByText('Rien à afficher pour le moment')).toBeVisible();
  });
});
