/** V2-36e / V2-14b — public de la campagne et critères apporteurs, contre le faux serveur de démo. Données fictives. */
import { beforeEach, describe, expect, it } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import { http, HttpResponse, type HttpHandler } from 'msw';
import userEvent from '@testing-library/user-event';
import { NouvelleCampagnePage } from '@/features/envoi/campagnes/NouvelleCampagnePage';
import { ApporteursSegmentCarte } from '@/features/audiences/apporteurs/ApporteursSegmentCarte';
import { SAISIE_INITIALE, appliquer, contenuEtape, saisieDepuis, type Saisie } from '@/features/envoi/creation/saisie';
import type { ContenuEtape } from '@/features/envoi/creation/api';
import { handlers as creation } from '@/demo/handlers/envoi/creation.handlers';
import { handlers as reseau } from '@/demo/handlers/crm/reseau-segments.handlers';
import { demoDb } from '@/demo/base';
import { renderScreen } from '../../helpers/renderScreen';
import { apiUrl } from '../../msw/handlers';

const CHEMIN = '/envoi/campagnes/nouvelle';
const handlers = [...creation, ...reseau];

async function ouvrir(plus: HttpHandler[] = []) {
  await renderScreen(<NouvelleCampagnePage />, { path: CHEMIN, url: CHEMIN, handlers: [...plus, ...handlers] });
  await screen.findByRole('button', { name: 'Tous les apporteurs' });
  return userEvent.setup();
}

const valider = () => screen.getByRole('button', { name: 'Valider (journalisé, sans envoi)' });

describe('public de la campagne', () => {
  beforeEach(() => { demoDb.reinitialiser(); });

  it('propose les quatre publics ; « apporteurs » passe au flux réseau, sans étape de message', async () => {
    const user = await ouvrir();
    for (const nom of ['Tout le monde', 'Tous les contacts du CRM', 'Une partie de mes contacts']) expect(screen.getByRole('button', { name: nom })).toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: 'Tous les apporteurs' }));
    expect(screen.getByText(/Flux « réseau » : choisi automatiquement/)).toBeVisible();
    expect(await screen.findByText(/apporteur\(s\) au contrat/)).toBeVisible();
    expect(screen.queryByRole('button', { name: /Continuer : message/ })).not.toBeInTheDocument();
  });

  it('refus affiché en clair pendant la saisie, puis validation journalisée sans envoi', async () => {
    const user = await ouvrir();
    await user.click(screen.getByRole('button', { name: 'Tous les apporteurs' }));
    await user.type(screen.getByRole('textbox', { name: 'Nom de la campagne' }), 'Lettre de mars');
    const texte = screen.getByRole('textbox', { name: 'Texte de la lettre du réseau' });
    await user.type(texte, 'Vous devez vendre');
    expect(await screen.findByText(/Contenu refusé \(« Vous devez »\)/)).toBeVisible();
    expect(valider()).toBeDisabled();
    await user.clear(texte);
    await user.type(texte, 'Des nouvelles du réseau.');
    expect(valider()).toBeDisabled();
    expect(screen.getByText('Écrivez l’objet de l’e-mail.')).toBeVisible();
    const objet = screen.getByRole('textbox', { name: 'Objet de l’e-mail' });
    await user.type(objet, 'Votre objectif : 500 €');
    expect(await screen.findByText(/Objet refusé \(« objectif »\)/)).toBeVisible();
    expect(valider()).toBeDisabled();
    await user.clear(objet);
    await user.type(objet, 'Le réseau en mars');
    await waitFor(() => { expect(valider()).toBeEnabled(); });
    await user.click(valider());
    expect(await screen.findByText(/Validation journalisée \(n° \d+\)/)).toHaveTextContent('Aucun message n’est parti');
  });

  it('objet : le retour en direct demande la règle « objet » du serveur et dit son motif', async () => {
    const MOTIF = 'L’objet tient sur une seule ligne, sans tabulation ni autre caractère de contrôle.';
    // Comme le serveur : seule la règle « objet » lit les chevrons et refuse les séparateurs de ligne.
    const controle = http.post(apiUrl('/crm/reseau-segments/controle-contenu'), async ({ request }) => {
      const { champ, texte } = (await request.json()) as { champ?: string; texte: string };
      if (champ !== 'objet') return HttpResponse.json({ data: { refus: null } });
      if (texte.includes('\u2028')) return HttpResponse.json({ data: { refus: 'caractère de contrôle', motif: MOTIF } });
      return HttpResponse.json({ data: { refus: texte.includes('<') ? 'prime' : null, motif: null } });
    });
    const user = await ouvrir([controle]);
    await user.click(screen.getByRole('button', { name: 'Tous les apporteurs' }));
    await user.type(screen.getByRole('textbox', { name: 'Nom de la campagne' }), 'Lettre de mars');
    await user.type(screen.getByRole('textbox', { name: 'Texte de la lettre du réseau' }), 'Des nouvelles.');
    const objet = screen.getByRole('textbox', { name: 'Objet de l’e-mail' });
    await user.type(objet, 'Mars <une prime>');
    expect(await screen.findByText(/Objet refusé \(« prime »\)/)).toBeVisible();
    expect(valider()).toBeDisabled();
    await user.clear(objet);
    await user.click(objet);
    await user.paste('Des\u2028nouvelles');
    expect(await screen.findByText(MOTIF)).toBeVisible();
    expect(objet).toHaveAttribute('aria-invalid', 'true');
    expect(valider()).toBeDisabled();
  });

  it('démo : un objet avec un séparateur de ligne est refusé, comme par le vrai serveur', async () => {
    const user = await ouvrir();
    await user.click(screen.getByRole('button', { name: 'Tous les apporteurs' }));
    await user.click(screen.getByRole('textbox', { name: 'Objet de l’e-mail' }));
    await user.paste('Des\u2029nouvelles');
    expect(await screen.findByText(/sans tabulation ni autre caractère de contrôle/)).toBeVisible();
  });

  it('« Tout le monde » : les deux comptes, et le motif pour lequel on ne valide pas', async () => {
    const user = await ouvrir();
    await user.click(screen.getByRole('button', { name: 'Tout le monde' }));
    expect(await screen.findByText(/n’est pas encore branché/)).toBeVisible();
    expect(screen.getByTestId('compte-contacts')).toHaveTextContent('flux « prospection »');
    expect(screen.queryByRole('button', { name: /Valider/ })).not.toBeInTheDocument();
  });

  it('serveur fermé (503) : dit tel quel, rien ne se valide', async () => {
    const user = await ouvrir([http.post(apiUrl('/crm/reseau-segments/apercu'), () => HttpResponse.json({}, { status: 503 }))]);
    await user.click(screen.getByRole('button', { name: 'Tous les apporteurs' }));
    expect(await screen.findByText(/n’est pas ouvert sur ce serveur/)).toBeVisible();
    expect(valider()).toBeDisabled();
  });

  it('un segment « + critère » vise les apporteurs, et le brouillon s’enregistre seul', async () => {
    const user = await ouvrir();
    await user.click(screen.getByRole('button', { name: '+ Ajouter un critère apporteur' }));
    await user.selectOptions(await screen.findByRole('combobox', { name: 'Ajouter un critère' }), 'cooptations');
    await user.type(await screen.findByRole('spinbutton', { name: 'Nombre de cooptations : au moins' }), '2');
    expect(screen.getByText(/Flux « réseau »/)).toBeVisible();
    expect(await screen.findByText(/Brouillon enregistré à/)).toBeVisible();
  });

  it('l’objet suit le brouillon ; un ancien brouillon sans objet reste lisible', () => {
    const corps = contenuEtape(1, { ...SAISIE_INITIALE, nom: 'n', public: 'apporteurs', objet: 'o', texte: 't' });
    expect(corps.reseau).toMatchObject({ objet: 'o', texte: 't' });
    const brouillon = { id: 'x', nom: 'n', etape_courante: 1, etapes_faites: [], mis_a_jour_le: '2026-01-01T00:00:00Z' };
    expect(saisieDepuis({ ...brouillon, contenu: corps }).objet).toBe('o');
    const ancien = saisieDepuis({ ...brouillon, contenu: { reseau: { public: 'apporteurs', criteres: {}, periode: null, texte: 't' } } });
    expect([ancien.objet, ancien.texte]).toEqual(['', 't']);
  });

  it('traduction vers le contrat et reprise d’un brouillon', () => {
    const s = { ...SAISIE_INITIALE, nom: 'n', public: 'segment' as const, criteres: { cooptations: { min: 2 } }, texte: 't' };
    const corps = contenuEtape(1, s);
    expect(corps).toEqual({ nom: 'n', reseau: { public: 'apporteurs', criteres: { cooptations: { min: 2 } }, periode: null, texte: 't' } });
    const repris = saisieDepuis({ id: 'x', nom: 'n', etape_courante: 1, etapes_faites: [], contenu: corps, mis_a_jour_le: '2026-01-01T00:00:00Z' });
    expect([repris.public, repris.criteres, repris.texte]).toEqual(['segment', { cooptations: { min: 2 } }, 't']);
    expect(contenuEtape(1, { ...SAISIE_INITIALE, nom: 'n', public: 'tout' })).toMatchObject({ reseau: { public: 'tout_le_monde', criteres: {} } });
  });
});

/**
 * Relecture du 23/12 — règle générale : la cible validée (enregistrée) est toujours exactement celle affichée.
 * Le faux serveur suit les mêmes règles que le vrai (`AssistantPublicReseauTest`) : public réseau ou cible vide = plus de cible ni de
 * filtre ; `origine` absente = filtre gardé.
 */
describe('la cible enregistrée est celle affichée', () => {
  beforeEach(() => { demoDb.reinitialiser(); });

  const frise = (nom: string) => within(screen.getByRole('list', { name: 'Étapes' })).getByRole('button', { name: new RegExp(nom) });
  const recap = () => screen.getByRole('complementary', { name: 'Récapitulatif' });
  const enregistre = () => demoDb.zone<{ id: string; contenu: ContenuEtape }>('creation', 'brouillons').tous().at(-1)?.contenu;
  const origines = http.get('*/crm/origines/par-reseau', () =>
    HttpResponse.json({ actif: true, data: [{ reseau: 'linkedin', canal: null, compte: null, demandes: 9, personnes: 9 }] }));

  it('relecteur 1 : « Tous les contacts », Continuer, retour, « Une partie de mes contacts » : plus de cible, frise limitée à l’étape 1', async () => {
    const user = await ouvrir();
    await user.type(screen.getByRole('textbox', { name: 'Nom de la campagne' }), 'Essai');
    await user.click(screen.getByRole('button', { name: 'Tous les contacts du CRM' }));
    await user.click(screen.getByRole('button', { name: /Continuer : message/ }));
    await screen.findByRole('heading', { name: /message/i, level: 2 });
    expect(enregistre()?.cible?.type).toBe('tous');
    await user.click(frise('Cible'));
    await user.click(await screen.findByRole('button', { name: 'Une partie de mes contacts' }));
    expect(recap()).toHaveTextContent('Pas encore choisie');
    for (const etape of ['Message', 'Quand', 'Contrôle', 'Envoi']) expect(frise(etape)).toBeDisabled();
    await waitFor(() => { expect(enregistre()?.cible).toBeUndefined(); }, { timeout: 3000 });
  });

  it('relecteur 2 : après un passage au réseau, le filtre d’origine affiché est renvoyé avec la même cible', async () => {
    const user = await ouvrir([origines]);
    await user.click(await screen.findByRole('radio', { name: /salon-artisans-2026/ }));
    await user.click(screen.getByText('Restreindre par réseau d’origine'));
    await user.click(screen.getByRole('checkbox', { name: 'LinkedIn' }));
    await waitFor(() => { expect(enregistre()?.cible?.origine).toEqual({ reseaux: ['linkedin'] }); }, { timeout: 3000 });
    await user.click(screen.getByRole('button', { name: 'Tous les apporteurs' }));
    expect(recap()).not.toHaveTextContent('Réseau d’origine');
    await waitFor(() => { expect(enregistre()?.cible).toBeUndefined(); }, { timeout: 3000 });
    await user.click(screen.getByRole('button', { name: 'Une partie de mes contacts' }));
    await user.click(await screen.findByRole('radio', { name: /salon-artisans-2026/ }));
    expect(recap()).toHaveTextContent('Uniquement les personnes venues de : LinkedIn');
    await user.click(screen.getByRole('button', { name: /Continuer : message/ }));
    await waitFor(() => { expect(enregistre()?.cible).toMatchObject({ reference: 'salon-artisans-2026', origine: { reseaux: ['linkedin'] } }); });
  });

  it('cible changée puis étape ouverte aussitôt par la frise : la nouvelle cible est enregistrée d’abord', async () => {
    const user = await ouvrir();
    await user.click(await screen.findByRole('radio', { name: /salon-artisans-2026/ }));
    await user.click(screen.getByRole('button', { name: /Continuer : message/ }));
    await waitFor(() => { expect(frise('Message')).toHaveAttribute('aria-current', 'step'); });
    await user.click(frise('Cible'));
    await user.click(await screen.findByRole('button', { name: 'Tous les contacts du CRM' }));
    await user.click(frise('Message'));
    await waitFor(() => { expect(frise('Message')).toHaveAttribute('aria-current', 'step'); });
    expect(enregistre()?.cible?.type).toBe('tous');
  });

  it('enregistrement refusé : la frise ne quitte pas l’étape 1 et le motif est dit', async () => {
    let refuser = false;
    const user = await ouvrir([http.put('*/envoi/brouillons/*/etapes/1', () => (refuser ? HttpResponse.json({ message: 'Refus fictif.' }, { status: 409 }) : undefined))]);
    await user.click(await screen.findByRole('radio', { name: /salon-artisans-2026/ }));
    await user.click(screen.getByRole('button', { name: /Continuer : message/ }));
    await waitFor(() => { expect(frise('Message')).toHaveAttribute('aria-current', 'step'); });
    await user.click(frise('Cible'));
    refuser = true;
    await user.click(await screen.findByRole('button', { name: 'Tous les contacts du CRM' }));
    await user.click(frise('Message'));
    expect(await screen.findByRole('alert')).toHaveTextContent('Refus fictif.');
    expect(frise('Cible')).toHaveAttribute('aria-current', 'step');
  });

  it('brouillon rouvert sans cible, déjà avancé : étape 1 seulement', async () => {
    const sansCible = http.get('*/envoi/brouillons/bro-9', () =>
      HttpResponse.json({ id: 'bro-9', nom: 'Sans cible', etape_courante: 4, etapes_faites: [1, 2, 3], contenu: {}, mis_a_jour_le: '2027-01-12T09:00:00.000Z', campagne_id: null, annulable_jusqua: null }));
    await renderScreen(<NouvelleCampagnePage />, { path: CHEMIN, url: `${CHEMIN}?brouillon=bro-9`, handlers: [sansCible, ...handlers] });
    await screen.findByRole('button', { name: 'Tous les apporteurs' });
    expect(frise('Cible')).toHaveAttribute('aria-current', 'step');
    expect(frise('Message')).toBeDisabled();
  });

  it('toute suite de choix : le corps envoyé porte la cible et le filtre affichés, ou aucune cible', () => {
    const cible = { type: 'etiquette' as const, reference: 'x', libelle: 'x' };
    const depart: Saisie = { ...SAISIE_INITIALE, nom: 'n', cible, reseaux: ['linkedin'], mots: ['m'] };
    const passages: Partial<Saisie>[] = [
      { public: 'apporteurs', cible: null }, { public: 'tout', cible: null }, { public: 'segment', cible: null },
      { public: 'segment', criteres: { cooptations: { min: 1 } }, cible: null },
    ];
    for (const passage of passages) {
      const ailleurs = appliquer(depart, passage);
      expect(contenuEtape(1, ailleurs)).not.toHaveProperty('cible');
      expect(contenuEtape(1, ailleurs)).toHaveProperty('reseau');
      const retour = appliquer(ailleurs, { public: 'segment', criteres: {}, cible });
      expect(contenuEtape(1, retour).cible).toMatchObject({ reference: 'x', origine: { reseaux: retour.reseaux, mots: retour.mots } });
    }
  });
});

describe('segments : critères apporteurs', () => {
  it('clavier : le focus suit le critère ajouté, puis retiré, dans la campagne', async () => {
    demoDb.reinitialiser();
    const user = await ouvrir();
    screen.getByRole('button', { name: '+ Ajouter un critère apporteur' }).focus();
    await user.keyboard('{Enter}');
    const choix = await screen.findByRole('combobox', { name: 'Ajouter un critère' });
    await waitFor(() => { expect(choix).toHaveFocus(); });
    await user.selectOptions(choix, 'cooptations');
    await waitFor(() => { expect(screen.getByRole('spinbutton', { name: 'Nombre de cooptations : au moins' })).toHaveFocus(); });
    await user.click(screen.getByRole('button', { name: 'Retirer le critère Nombre de cooptations' }));
    await waitFor(() => { expect(screen.getByRole('combobox', { name: 'Ajouter un critère' })).toHaveFocus(); });
  });

  it('démo : « CA HT sur la période » sans période est refusé, comme par le vrai serveur', async () => {
    demoDb.reinitialiser();
    const user = await ouvrir();
    await user.click(screen.getByRole('button', { name: '+ Ajouter un critère apporteur' }));
    await user.selectOptions(await screen.findByRole('combobox', { name: 'Ajouter un critère' }), 'ca_periode');
    await waitFor(() => { expect(screen.getByTestId('compte-apporteurs')).toHaveTextContent(/période/i); });
    expect(screen.getByTestId('compte-apporteurs')).not.toHaveTextContent('au contrat');
  });

  it('ne lit le registre qu’à la demande, puis compte', async () => {
    await renderScreen(<ApporteursSegmentCarte />, { path: '/audiences/nouvelle', handlers: reseau, landingRoutes: ['/envoi/campagnes/nouvelle'] });
    const user = userEvent.setup();
    await user.click(screen.getByRole('button', { name: '+ Ajouter un critère apporteur' }));
    await user.selectOptions(await screen.findByRole('combobox', { name: 'Ajouter un critère' }), 'departement');
    await user.type(screen.getByRole('textbox', { name: /Département/ }), '38, 69');
    expect(await screen.findByText(/apporteur\(s\) au contrat/)).toBeVisible();
    await user.click(screen.getByRole('button', { name: 'Retirer le critère Département' }));
    expect(screen.queryByTestId('compte-apporteurs')).not.toBeInTheDocument();
  });

  it('registre en panne : motif et « Réessayer »', async () => {
    await renderScreen(<ApporteursSegmentCarte />, {
      path: '/audiences/nouvelle',
      handlers: [http.get(apiUrl('/crm/reseau-segments/criteres'), () => HttpResponse.json({}, { status: 503 }))],
      landingRoutes: ['/envoi/campagnes/nouvelle'],
    });
    await userEvent.click(screen.getByRole('button', { name: '+ Ajouter un critère apporteur' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('n’est pas ouvert');
    expect(screen.getByRole('button', { name: 'Réessayer' })).toBeVisible();
  });
});
