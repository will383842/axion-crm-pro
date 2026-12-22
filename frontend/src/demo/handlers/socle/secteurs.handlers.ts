/**
 * Démo — réglage des secteurs. Données fictives ; ajouter, renommer et (dés)activer se font en mémoire de session,
 * rien ne se supprime.
 */
import { http, HttpResponse, type HttpHandler } from 'msw';
import type { Secteur } from '@/features/reglages/SecteursPage';
import { api, delai, erreur, repondreEtatForce } from '../../outils';

const SECTEURS: Secteur[] = [
  { code: 'batiment', libelle: 'Bâtiment', actif: true },
  { code: 'restauration', libelle: 'Restauration', actif: true },
  { code: 'sante', libelle: 'Santé', actif: true },
  { code: 'transport', libelle: 'Transport', actif: true },
  { code: 'artisanat', libelle: 'Artisanat', actif: false },
];

export const handlers: HttpHandler[] = [
  http.get(api('/reglages/secteurs'), async ({ request }) => {
    await delai();
    const force = await repondreEtatForce(request, []);
    if (force) return force;
    return HttpResponse.json(SECTEURS);
  }),
  http.post(api('/reglages/secteurs'), async ({ request }) => {
    await delai();
    const saisie = (await request.json().catch(() => ({}))) as Partial<Secteur>;
    const libelle = typeof saisie.libelle === 'string' ? saisie.libelle.trim() : '';
    if (libelle === '') return erreur(422, 'libelle_manquant', 'Indiquez le nom du secteur.');
    const code = (saisie.code ?? libelle).toString().normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '');
    if (SECTEURS.some((s) => s.code === code)) return erreur(422, 'doublon', 'Ce secteur existe déjà.');
    const s: Secteur = { code, libelle, actif: true };
    SECTEURS.push(s);
    return HttpResponse.json(s, { status: 201 });
  }),
  http.put(api('/reglages/secteurs/:code'), async ({ params, request }) => {
    await delai();
    const s = SECTEURS.find((x) => x.code === params['code']);
    if (!s) return erreur(404, 'introuvable', 'Secteur introuvable.');
    const saisie = (await request.json().catch(() => ({}))) as Partial<Secteur>;
    if (typeof saisie.libelle === 'string' && saisie.libelle.trim() !== '') s.libelle = saisie.libelle.trim();
    if (typeof saisie.actif === 'boolean') s.actif = saisie.actif;
    return HttpResponse.json(s);
  }),
];
