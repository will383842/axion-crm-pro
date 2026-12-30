/** Étape 1 — bloc « Ne pas écrire à » : les règles en une phrase, et « exclure aussi ceux qui ont reçu ». Données fictives. */
import { describe, expect, it } from 'vitest';
import { useState } from 'react';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse } from 'msw';

import { NePasEcrireA, phraseDesRegles } from '@/features/envoi/creation/NePasEcrireA';
import { SAISIE_INITIALE, contenuEtape, saisieDepuis, type Saisie } from '@/features/envoi/creation/saisie';
import { renderScreen } from '../../helpers/renderScreen';

const CAMPAGNES = [
  { id: 'c-finie', nom: 'Rentrée fictive', statut: 'terminee' },
  { id: 'c-cours', nom: 'Salon fictif', statut: 'en_cours' },
  { id: 'c-brouillon', nom: 'Pas encore envoyée', statut: 'brouillon' },
  { id: 'bro-1', nom: 'Celle-ci', statut: 'programmee' },
];

function Hote({ vu, depart = SAISIE_INITIALE }: { vu: Saisie[]; depart?: Saisie | undefined }) {
  const [saisie, setSaisie] = useState<Saisie>(depart);
  vu.push(saisie);
  return <NePasEcrireA saisie={saisie} brouillonId="bro-1" modifier={(p) => { setSaisie((s) => ({ ...s, ...p })); }} />;
}

const ouvrir = (vu: Saisie[] = [], regles: Record<string, unknown> = { delai_entreprise_jours: 90, delai_recontact_jours: 30 }, depart?: Saisie) =>
  renderScreen(<Hote vu={vu} depart={depart} />, {
    path: '/envoi/campagnes/nouvelle',
    url: '/envoi/campagnes/nouvelle',
    handlers: [
      http.get('*/envoi/reglages/regles', () => HttpResponse.json(regles)),
      http.get('*/envoi/campagnes', () => HttpResponse.json({ data: CAMPAGNES, meta: { pages: 1 } })),
    ],
  });

describe('Ne pas écrire à', () => {
  it('dit les règles en une phrase, avec les délais appliqués', async () => {
    await ouvrir();
    expect(await screen.findByText('La même campagne n’écrit jamais deux fois à une entreprise. Entre deux campagnes différentes : au moins 90 jours pour une entreprise, 30 jours pour une personne.')).toBeVisible();
  });

  it('délais non reçus : aucun nombre inventé', async () => {
    await ouvrir([], {});
    const bloc = await screen.findByRole('group', { name: 'Ne pas écrire à' });
    expect(within(bloc).getByText(/n’écrit jamais deux fois/).textContent).not.toMatch(/\d/);
  });

  it('un délai à 0 se dit « aucun délai », jamais « 0 jour »', () => {
    expect(phraseDesRegles(0, 30)).toContain('aucun délai pour une entreprise, au moins 30 jours pour une personne');
    expect(phraseDesRegles(1, 0)).toContain('au moins 1 jour pour une entreprise, aucun délai pour une personne');
    expect(phraseDesRegles(0, 0)).toContain('Aucun délai');
  });

  it('une campagne déjà exclue mais absente de la liste reste visible, et se décoche', async () => {
    const user = userEvent.setup();
    const vu: Saisie[] = [];
    await ouvrir(vu, undefined, { ...SAISIE_INITIALE, exclureCampagnes: ['c-perdue', 'c-finie'] });
    const choix = await screen.findByRole('group', { name: 'Exclure aussi ceux qui ont reçu' });
    const perdue = within(choix).getByRole('checkbox', { name: 'Campagne absente de la liste' });
    expect(perdue).toBeChecked();
    await user.click(perdue);
    expect(contenuEtape(1, vu.at(-1) as Saisie)).toMatchObject({ exclure_campagnes: ['c-finie'] });
  });

  it('propose les campagnes qui ont pu envoyer, et enregistre le choix à l’étape 1', async () => {
    const user = userEvent.setup();
    const vu: Saisie[] = [];
    await ouvrir(vu);
    const choix = await screen.findByRole('group', { name: 'Exclure aussi ceux qui ont reçu' });
    expect(within(choix).queryByRole('checkbox', { name: 'Pas encore envoyée' })).toBeNull();
    expect(within(choix).queryByRole('checkbox', { name: 'Celle-ci' })).toBeNull();
    await user.click(within(choix).getByRole('checkbox', { name: 'Salon fictif' }));
    const saisie = vu.at(-1) as Saisie;
    expect(contenuEtape(1, saisie)).toMatchObject({ exclure_campagnes: ['c-cours'] });
    await user.click(within(choix).getByRole('checkbox', { name: 'Salon fictif' }));
    expect(contenuEtape(1, vu.at(-1) as Saisie)).toMatchObject({ exclure_campagnes: [] });
  });

  it('sans geste, la clé ne part pas ; un brouillon rouvert retrouve son choix', () => {
    expect(contenuEtape(1, SAISIE_INITIALE)).not.toHaveProperty('exclure_campagnes');
    const reprise = saisieDepuis({ id: 'bro-1', nom: 'x', version: 1, statut: 'brouillon', contenu: { exclure_campagnes: ['c-finie'] } } as never);
    expect(reprise.exclureCampagnes).toEqual(['c-finie']);
  });
});
