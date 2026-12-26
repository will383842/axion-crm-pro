/**
 * Étape 3 de l'assistant : une campagne part d'un seul domaine. Aucune boîte n'est cochée d'office ; on choisit un domaine,
 * puis ses boîtes. Faux serveur local, adresses en `example.test`.
 */
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse } from 'msw';
import { useState } from 'react';
import { EtapeDepart } from '@/features/envoi/creation/EtapeDepart';
import { SAISIE_INITIALE, type Saisie } from '@/features/envoi/creation/saisie';
import { renderScreen } from '../../helpers/renderScreen';

const BOITES = [
  { id: 'a1', adresse: 'contact@un.example.test', statut: 'prete', quota_jour: 10 },
  { id: 'a2', adresse: 'second@un.example.test', statut: 'prete', quota_jour: 10 },
  { id: 'b1', adresse: 'contact@deux.example.test', statut: 'prete', quota_jour: 10 },
];

let derniere: Saisie;
const suite = vi.fn();

function Etape({ initiale }: { initiale: Saisie }) {
  const [saisie, setSaisie] = useState(initiale);
  derniere = saisie;
  return <EtapeDepart saisie={saisie} modifier={(patch) => { setSaisie((s) => ({ ...s, ...patch })); }} restant={20} suite={suite} retour={() => {}} />;
}

async function ouvrir(initiale: Saisie = SAISIE_INITIALE) {
  await renderScreen(<Etape initiale={initiale} />, {
    path: '/e', url: '/e',
    handlers: [
      http.get('*/envoi/creation/boites', () => HttpResponse.json({ data: BOITES })),
      http.get('*/envoi/creation/contexte', () => HttpResponse.json({ maintenant: '2027-01-12T09:00:00.000Z', fuseau: 'Europe/Paris', capacites: { ab: false, boites: true, plafond: false } })),
    ],
  });
  await screen.findByRole('combobox', { name: 'Domaine d’envoi' });
}

const cases = (): HTMLInputElement[] => screen.queryAllByRole<HTMLInputElement>('checkbox');

describe('Étape 3 — un seul domaine par campagne', () => {
  beforeEach(() => { derniere = SAISIE_INITIALE; suite.mockClear(); });

  it('aucune_boite_preselectionnee', async () => {
    await ouvrir();
    await waitFor(() => { expect(derniere.capacites.boites).toBe(true); });
    expect(derniere.boites).toEqual([]);
    expect(cases()).toHaveLength(0);
    expect(screen.getByRole('combobox', { name: 'Domaine d’envoi' })).toHaveValue('');
  });

  it('un_seul_domaine_selectionnable', async () => {
    const user = userEvent.setup();
    await ouvrir();
    const domaine = screen.getByRole('combobox', { name: 'Domaine d’envoi' });
    await waitFor(() => { expect(domaine).toBeEnabled(); });
    await user.selectOptions(domaine, 'un.example.test');
    expect(cases()).toHaveLength(2);
    expect(cases().filter((c) => c.checked)).toHaveLength(0);
    await user.click(screen.getByRole('checkbox', { name: /contact@un\.example\.test/ }));
    expect(derniere.boites).toEqual(['a1']);

    await user.selectOptions(domaine, 'deux.example.test');
    expect(derniere.boites).toEqual([]);
    expect(cases()).toHaveLength(1);
    await user.click(screen.getByRole('checkbox', { name: /contact@deux\.example\.test/ }));
    expect(derniere.boites).toEqual(['b1']);
  });

  it('un ancien brouillon à deux domaines est signalé, et choisir un domaine efface le mélange', async () => {
    const user = userEvent.setup();
    await ouvrir({ ...SAISIE_INITIALE, boites: ['a1', 'b1'], boitesChoisies: true });
    expect(await screen.findByText(/plusieurs domaines/)).toBeInTheDocument();
    const domaine = screen.getByRole('combobox', { name: 'Domaine d’envoi' });
    await waitFor(() => { expect(domaine).toBeEnabled(); });
    await user.selectOptions(domaine, 'un.example.test');
    expect(derniere.boites).toEqual([]);
  });

  it('un domaine choisi sans boîte cochée bloque la suite, avec un message', async () => {
    const user = userEvent.setup();
    await ouvrir({ ...SAISIE_INITIALE, depart: 'immediat' });
    const domaine = screen.getByRole('combobox', { name: 'Domaine d’envoi' });
    await waitFor(() => { expect(domaine).toBeEnabled(); });
    await user.selectOptions(domaine, 'un.example.test');

    expect(screen.getByText(/Cochez au moins une boîte de ce domaine, ou revenez à « Aucun choix »/)).toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: /Continuer : vérification/ }));
    expect(suite).not.toHaveBeenCalled();

    await user.click(screen.getByRole('checkbox', { name: /contact@un\.example\.test/ }));
    await user.click(screen.getByRole('button', { name: /Continuer : vérification/ }));
    expect(suite).toHaveBeenCalledTimes(1);
  });

  it('« Aucun choix » laisse continuer sans boîte', async () => {
    const user = userEvent.setup();
    await ouvrir({ ...SAISIE_INITIALE, depart: 'immediat' });
    const domaine = screen.getByRole('combobox', { name: 'Domaine d’envoi' });
    await waitFor(() => { expect(domaine).toBeEnabled(); });
    await user.selectOptions(domaine, 'un.example.test');
    await user.selectOptions(domaine, '');
    await user.click(screen.getByRole('button', { name: /Continuer : vérification/ }));
    expect(suite).toHaveBeenCalledTimes(1);
  });
});
