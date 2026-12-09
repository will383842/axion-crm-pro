/**
 * V1-11 (lot 1/3) — « une panne ne s'affiche jamais comme vide », sur deux blocs
 * restants : « Événements et démarche » (fiche entreprise) et « Codes de secours »
 * (mon compte). Même garde que `etats-erreur.test.tsx`, sans y toucher.
 *
 * - EvenementsCard : bloc invisible quand la fiche n'organise rien (200 + liste
 *   vide). Sous 403/500 il ne doit PLUS disparaître en silence.
 * - CodesDeSecours : ne doit pas taire l'échec de la lecture du nombre de codes.
 * Sous-chaînes SANS ACCENT (voir `etats-erreur.test.tsx`).
 */
import { describe, it, expect } from 'vitest';
import type { ReactElement } from 'react';
import { waitFor } from '@testing-library/react';

import { EvenementsCard } from '@/features/companies/components/EvenementsCard';
import { CodesDeSecours } from '@/features/settings/securite/CodesDeSecours';

import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, getJson, http, HttpResponse } from '../msw/handlers';

const TEXTE_REFUS = 'pas les droits';
const TEXTE_PANNE = 'serveur est en panne';

const texteEcran = (): string => document.body.textContent ?? '';

interface Cas {
  nom: string;
  rendre: () => ReactElement;
  path: string;
  api: string;
  vide: unknown;
  /** Présent seulement quand la lecture a réussi. */
  texteTemoin: string | null;
}

const CAS: Cas[] = [
  {
    nom: 'EvenementsCard',
    rendre: () => <EvenementsCard companyId={1} />,
    path: '/companies/1',
    api: '/companies/1/evenements',
    vide: { data: [] },
    texteTemoin: null,
  },
  {
    nom: 'CodesDeSecours',
    rendre: () => <CodesDeSecours />,
    path: '/compte',
    api: '/compte/codes-secours',
    vide: { restants: 7 },
    texteTemoin: 'Il vous en reste 7',
  },
];

describe.each(CAS)('$nom — refus, panne et vide ne se confondent pas', (cas) => {
  it('TEMOIN — 200 : ni refus ni panne affichés', async () => {
    await renderScreen(cas.rendre(), { path: cas.path, handlers: [getJson(cas.api, cas.vide)] });
    if (cas.texteTemoin !== null) {
      await waitFor(() => expect(texteEcran()).toContain(cas.texteTemoin as string));
    }
    expect(texteEcran()).not.toContain(TEXTE_REFUS);
    expect(texteEcran()).not.toContain(TEXTE_PANNE);
  });

  it('403 — nomme le refus de droits', async () => {
    await renderScreen(cas.rendre(), {
      path: cas.path,
      handlers: [http.get(apiUrl(cas.api), () => new HttpResponse(null, { status: 403 }))],
    });
    await waitFor(() => expect(texteEcran()).toContain(TEXTE_REFUS));
    expect(texteEcran()).toContain('code HTTP 403');
    expect(texteEcran()).not.toContain(TEXTE_PANNE);
  });

  it('500 — nomme la panne serveur, texte différent du 403', async () => {
    await renderScreen(cas.rendre(), {
      path: cas.path,
      handlers: [http.get(apiUrl(cas.api), () => new HttpResponse(null, { status: 500 }))],
    });
    await waitFor(() => expect(texteEcran()).toContain(TEXTE_PANNE));
    expect(texteEcran()).toContain('code HTTP 500');
    expect(texteEcran()).not.toContain(TEXTE_REFUS);
  });
});
