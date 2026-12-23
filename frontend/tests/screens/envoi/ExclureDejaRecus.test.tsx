/** « Exclure ceux qui ont déjà reçu » : case de l'assistant (campagne neuve) et compteur à l'écran de la campagne. */
import { describe, expect, it } from 'vitest';
import { screen } from '@testing-library/react';
import { http, HttpResponse } from 'msw';
import { CampagneSuiviPage } from '@/features/envoi/campagnes/CampagneSuiviPage';
import { handlers, ficheDemo } from '@/demo/handlers/envoi/campagnes.handlers';
import { demoDb } from '@/demo/base';
import { SAISIE_INITIALE, contenuEtape, saisieDepuis } from '@/features/envoi/creation/saisie';
import type { Brouillon } from '@/features/envoi/creation/api';
import { renderScreen } from '../../helpers/renderScreen';

const brouillon = (contenu: Record<string, unknown>) => ({ id: 'b', nom: 'B', etapes_faites: [1], contenu }) as unknown as Brouillon;

describe('case « déjà reçu » de l’assistant', () => {
  it('cochée par défaut ; rien n’est envoyé tant que la personne n’y touche pas', () => {
    expect(SAISIE_INITIALE.exclureDejaRecus).toBe(true);
    expect(contenuEtape(1, SAISIE_INITIALE)).not.toHaveProperty('exclure_deja_recus');
  });

  it('décochée puis recochée : la valeur part à l’étape 1 ; un brouillon décoché reste décoché', () => {
    expect(contenuEtape(1, { ...SAISIE_INITIALE, exclureDejaRecus: false, exclureModifie: true })).toMatchObject({ exclure_deja_recus: false });
    expect(contenuEtape(1, { ...SAISIE_INITIALE, exclureDejaRecus: true, exclureModifie: true })).toMatchObject({ exclure_deja_recus: true });
    expect(saisieDepuis(brouillon({ exclure_deja_recus: false })).exclureDejaRecus).toBe(false);
    expect(saisieDepuis(brouillon({})).exclureDejaRecus).toBe(true);
  });
});

async function monter(dejaRecu: number | undefined) {
  const id = demoDb.campagnes.tous()[0]!.id;
  const base = ficheDemo(demoDb.campagnes.trouver(id)!);
  const fiche = { ...base, preparation: { etat: 'terminee', motif: null, inscrits: 10, membres: 12, ...(dejaRecu ? { deja_recu: dejaRecu } : {}) } };
  await renderScreen(<CampagneSuiviPage />, {
    path: '/envoi/campagnes/$campagneId',
    url: `/envoi/campagnes/${id}`,
    handlers: [http.get(`*/envoi/campagnes/${id}`, () => HttpResponse.json(fiche)), ...handlers],
    landingRoutes: ['/envoi/campagnes', '/envoi/campagnes/nouvelle'],
  });
  await screen.findByRole('heading', { level: 1 });
}

describe('écran de la campagne — compteur « déjà reçu »', () => {
  it('affiche le nombre de personnes écartées', async () => {
    await monter(2);
    expect(await screen.findByTestId('bandeau-deja-recu')).toHaveTextContent('2 personnes écartées, elles ont déjà reçu ce message');
  });

  it('n’affiche rien quand personne n’est écarté', async () => {
    await monter(undefined);
    await screen.findByRole('heading', { level: 2, name: 'Compteurs réels' }).catch(() => undefined);
    expect(screen.queryByTestId('bandeau-deja-recu')).not.toBeInTheDocument();
  });
});
