/**
 * Démo d'Envoi — adresses écartées (ENV-ECARTEES) et saisie groupée de réputation (ENV-REPUTATION-N).
 * Lecture seule pour les adresses ; le lot « mauvaise » annonce une pause comme le vrai serveur. Aucun envoi.
 * Données fictives (`.example.test`).
 */
import { http, HttpResponse, type HttpHandler } from 'msw';
import { api, delai, erreur, paginer, repondreEtatForce } from '../../outils';

const MOTIFS = ['rebond_definitif', 'plainte', 'stop', 'opposition'] as const;
const LIGNES = MOTIFS.map((motif, i) => ({
  id: `${i + 1}:${motif}`, contact_id: i + 1, company_id: 100 + i + 1, entreprise: `Société fictive ${i + 1}`, adresse: null,
  adresse_masquee: `c***${i + 1}@societe.example.test`, motif, survenue_le: `2026-12-0${i + 1}T09:00:00+01:00`,
}));
const MOTIF_ADRESSE = /[@＠﹫]|arobase/i;

export const handlers: HttpHandler[] = [
  http.get(api('/envoi/adresses-ecartees'), async ({ request }) => {
    await delai();
    const url = new URL(request.url);
    const motif = url.searchParams.get('motif');
    const liste = LIGNES.filter((l) => motif === null || motif === '' || l.motif === motif);
    const resume = Object.fromEntries(MOTIFS.map((m) => [m, LIGNES.filter((l) => l.motif === m).length]));
    const force = await repondreEtatForce(request, { data: [], meta: paginer([], request).meta, resume });
    if (force) return force;
    const { data, meta } = paginer(liste, request);
    return HttpResponse.json({ data, meta, resume });
  }),

  http.post(api('/envoi/reputation/constats/lot'), async ({ request }) => {
    await delai();
    const corps = (await request.json()) as { constats?: Array<{ ressource?: string; reputation?: string; preuve?: string }> };
    const liste = corps.constats ?? [];
    if (liste.length < 1 || liste.length > 12) return erreur(422, 'validation', 'Le lot doit contenir de 1 à 12 constats.');
    if (liste.some((c) => !c.ressource || MOTIF_ADRESSE.test(c.ressource) || (c.preuve ?? '').trim().length < 10 || MOTIF_ADRESSE.test(c.preuve ?? ''))) {
      return erreur(422, 'validation', 'Lot refusé, rien n’est enregistré.');
    }
    return HttpResponse.json({ data: [], pauses_ouvertes: liste.some((c) => c.reputation === 'mauvaise') ? 1 : 0 }, { status: 201 });
  }),
];
