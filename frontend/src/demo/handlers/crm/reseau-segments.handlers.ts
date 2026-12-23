/**
 * Démo — segments des apporteurs (contrat `backend/openapi/crm/reseau-segments.yaml`). Des nombres seulement, rien ne part.
 * La garde de contenu est ici une IMITATION réduite : les vraies règles sont celles du serveur.
 */
import { http, HttpResponse, type HttpHandler } from 'msw';
import type { CritereApporteur, Criteres } from '@/features/audiences/apporteurs/criteres';
import { api, delai, erreur, repondreEtatForce } from '../../outils';

const REGISTRE: CritereApporteur[] = [
  { nom: 'ca_periode', libelle: 'CA HT sur la période (€)', type: 'intervalle', source: 'indicateurs.ventes', periode: true },
  { nom: 'cooptations', libelle: 'Nombre de cooptations', type: 'intervalle', source: 'indicateurs.cooptations', periode: false },
  { nom: 'departement', libelle: 'Département', type: 'liste', source: 'indicateurs.departement', periode: false },
];

const refus = (texte: string): string | null => /objectif|vous devez|il faut|minimum|prime/i.exec(texte)?.[0] ?? null;
const compter = (criteres: Criteres): number => Math.max(0, 24 - 8 * Object.keys(criteres).length);
/** Comme le serveur : un critère sur les ventes demande une période. */
const PERIODE_DEMANDEE = 'Une période (du, au) est demandée.';
const sansPeriode = (criteres: Criteres, periode: unknown): boolean => !periode && REGISTRE.some((c) => c.periode && c.nom in criteres);
let validations = 0;

export const handlers: HttpHandler[] = [
  http.get(api('/crm/reseau-segments/criteres'), async ({ request }) => {
    await delai();
    return (await repondreEtatForce(request, { data: [] })) ?? HttpResponse.json({ data: REGISTRE });
  }),
  http.post(api('/crm/reseau-segments/apercu'), async ({ request }) => {
    await delai();
    const force = await repondreEtatForce(request, { data: { compte: 0, avertissement: 'moins_de_10_destinataires', flux: 'reseau' } });
    if (force !== null) return force;
    const { criteres = {}, periode } = (await request.json()) as { criteres?: Criteres; periode?: unknown };
    if (sansPeriode(criteres, periode)) return erreur(422, 'validation', PERIODE_DEMANDEE);
    const compte = compter(criteres);
    return HttpResponse.json({ data: { compte, avertissement: compte < 10 ? 'moins_de_10_destinataires' : null, flux: 'reseau' } });
  }),
  http.post(api('/crm/reseau-segments/controle-contenu'), async ({ request }) => {
    await delai();
    const { texte } = (await request.json()) as { texte?: string | null };
    return HttpResponse.json({ data: { refus: refus(texte ?? '') } });
  }),
  http.post(api('/crm/reseau-segments/validations'), async ({ request }) => {
    await delai();
    const { texte = '', criteres = {}, periode } = (await request.json()) as { texte?: string; criteres?: Criteres; periode?: unknown };
    if (sansPeriode(criteres, periode)) return erreur(422, 'validation', PERIODE_DEMANDEE);
    const passage = refus(texte);
    if (passage !== null) return erreur(422, 'validation', `Contenu refusé (« ${passage} »).`);
    validations += 1;
    const compte = compter(criteres);
    return HttpResponse.json({ data: { id: validations, compte, avertissement: compte < 10 ? 'moins_de_10_destinataires' : null } }, { status: 201 });
  }),
];
