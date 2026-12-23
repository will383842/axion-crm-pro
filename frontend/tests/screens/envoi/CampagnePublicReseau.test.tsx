/** V2-36e / V2-14b — public de la campagne et critères apporteurs, contre le faux serveur de démo. Données fictives. */
import { beforeEach, describe, expect, it } from 'vitest';
import { screen, waitFor } from '@testing-library/react';
import { http, HttpResponse, type HttpHandler } from 'msw';
import userEvent from '@testing-library/user-event';
import { NouvelleCampagnePage } from '@/features/envoi/campagnes/NouvelleCampagnePage';
import { ApporteursSegmentCarte } from '@/features/audiences/apporteurs/ApporteursSegmentCarte';
import { SAISIE_INITIALE, contenuEtape, saisieDepuis } from '@/features/envoi/creation/saisie';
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
    for (const nom of ['Tout le monde', 'Tous les contacts du CRM', 'Un segment']) expect(screen.getByRole('button', { name: nom })).toBeInTheDocument();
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
    await waitFor(() => { expect(valider()).toBeEnabled(); });
    await user.click(valider());
    expect(await screen.findByText(/Validation journalisée \(n° \d+\)/)).toHaveTextContent('Aucun message n’est parti');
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

  it('traduction vers le contrat et reprise d’un brouillon', () => {
    const s = { ...SAISIE_INITIALE, nom: 'n', public: 'segment' as const, criteres: { cooptations: { min: 2 } }, texte: 't' };
    const corps = contenuEtape(1, s);
    expect(corps).toEqual({ nom: 'n', reseau: { public: 'apporteurs', criteres: { cooptations: { min: 2 } }, periode: null, texte: 't' } });
    const repris = saisieDepuis({ id: 'x', nom: 'n', etape_courante: 1, etapes_faites: [], contenu: corps, mis_a_jour_le: '2026-01-01T00:00:00Z' });
    expect([repris.public, repris.criteres, repris.texte]).toEqual(['segment', { cooptations: { min: 2 } }, 't']);
    expect(contenuEtape(1, { ...SAISIE_INITIALE, nom: 'n', public: 'tout' })).toMatchObject({ reseau: { public: 'tout_le_monde', criteres: {} } });
  });
});

describe('segments : critères apporteurs', () => {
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
