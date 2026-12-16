/**
 * V1-11 (lot 1/3) — « une panne ne s'affiche jamais comme vide », sur deux blocs
 * restants : « Événements et démarche » (fiche entreprise) et « Codes de secours »
 * (mon compte). Même garde que `etats-erreur.test.tsx`, sans y toucher.
 *
 * - EvenementsCard : bloc invisible quand la fiche n'organise rien (200 + liste
 *   vide). Sous 403/500 il ne doit PLUS disparaître en silence.
 * - CodesDeSecours : ne doit pas taire l'échec de la lecture du nombre de codes.
 *   Sous 403, EvenementsCard n'affiche PAS d'alarme : une ligne discrète « droits limités ».
 *   Les nouveaux essais React Query (main.tsx) sont coupés ici (retry: false) :
 *   en prod un 5xx s'affiche après 2 essais (~3 s), un 403 immédiatement.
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
  /** 403 : ligne discrète au lieu de la carte d'alerte. */
  refusDiscret?: boolean;
}

const CAS: Cas[] = [
  {
    nom: 'EvenementsCard',
    rendre: () => <EvenementsCard companyId={1} />,
    path: '/companies/1',
    api: '/companies/1/evenements',
    vide: { data: [] },
    texteTemoin: null,
    refusDiscret: true,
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

describe('EvenementsCard — 200 avec une liste non vide', () => {
  it('affiche le bloc, l\x27événement et aucune alerte', async () => {
    const evt = {
      id: 7, nom: 'Salon Test Pro', type: 'salon', date_debut: '2026-10-05', date_fin: null,
      recurrence: null, heure: null, ville: null, departement_code: null, region: null,
      appel_intervenants: 'non', verifie: true, participation: 'a_evaluer',
      intervention: 'proposee', prochaine_relance_at: null, organisateurs: [],
    };
    await renderScreen(<EvenementsCard companyId={1} />, {
      path: '/companies/1',
      handlers: [getJson('/companies/1/evenements', { data: [evt] })],
    });
    await waitFor(() => expect(texteEcran()).toContain('Salon Test Pro'));
    expect(texteEcran()).toContain('Événements et démarche');
    expect(texteEcran()).toContain('Proposée');
    expect(texteEcran()).not.toContain(TEXTE_REFUS);
    expect(texteEcran()).not.toContain(TEXTE_PANNE);
    expect(texteEcran()).not.toContain('droits limités');
  });
});

describe.each(CAS)('$nom — refus, panne et vide ne se confondent pas', (cas) => {
  it('TEMOIN — 200 : ni refus ni panne affichés', async () => {
    await renderScreen(cas.rendre(), { path: cas.path, handlers: [getJson(cas.api, cas.vide)] });
    if (cas.texteTemoin !== null) {
      await waitFor(() => expect(texteEcran()).toContain(cas.texteTemoin as string));
    }
    expect(texteEcran()).not.toContain(TEXTE_REFUS);
    expect(texteEcran()).not.toContain(TEXTE_PANNE);
  });

  it(cas.refusDiscret ? "403 — ligne discrète, pas d'alarme" : "403 — nomme le refus de droits", async () => {
    await renderScreen(cas.rendre(), {
      path: cas.path,
      handlers: [http.get(apiUrl(cas.api), () => new HttpResponse(null, { status: 403 }))],
    });
    if (cas.refusDiscret) {
      await waitFor(() => expect(texteEcran()).toContain("droits limités"));
      expect(texteEcran()).not.toContain(TEXTE_REFUS);
      expect(texteEcran()).not.toContain("code HTTP 403");
      expect(texteEcran()).not.toContain(TEXTE_PANNE);
      return;
    }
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
