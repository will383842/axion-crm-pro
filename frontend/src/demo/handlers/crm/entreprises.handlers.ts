/**
 * Faux serveur de la zone « entreprises » (DM1-ENT) : liste, indicateurs,
 * export CSV, étiquettes en masse, vues sauvegardées, fiche, relation, tâches.
 *
 * Les gestes modifient `demoDb` (étiquettes) et la zone `entreprises`
 * (relation, tâches, vues) : ils se voient après rechargement. Aucune
 * suppression (règle n° 2).
 */
import { http, HttpResponse, type HttpHandler } from 'msw';
import { demoDb } from '../../base';
import { zoneEntreprises, type FicheEntreprise } from '../../donnees/crm/entreprises';
import { genererTechniqueDemo, type LigneRoumanie } from '../../donnees/crm/technique';
import type { HistoriqueApporteurs, PeriodeApporteur } from '@/features/companies/components/ApporteursEchangesCard';
import type { Entreprise } from '../../donnees/types';
import { maintenant } from '../../horloge';
import { api, delai, erreur, filtrerTexte, normaliser, paginer, repondreEtatForce } from '../../outils';

/** Longueur maximale du nom d'une vue (même plafond que le serveur réel : max:120). */
export const NOM_VUE_MAX = 120;

const PAGE_VIDE = { data: [], meta: { total: 0, last_page: 1, current_page: 1, per_page: 100 } };

function lire(request: Request, cle: string): string {
  return new URL(request.url).searchParams.get(cle) ?? '';
}

const lettres = (nom: string): number => nom.match(/[\p{L}\p{N}]/gu)?.length ?? 0;

/** Comme le serveur : un nom trop court n'est pas cherché, et le refus dit pourquoi. Un nom SEUL de deux lettres ou chiffres l'est. */
function refusNomCourt(texte: string): string | null {
  const noms = texte.split(',').map((nom) => nom.trim()).filter((nom) => nom !== '');
  const court = noms.find((nom) => lettres(nom) < 3);
  if (court === undefined) return null;
  if (noms.length > 1) return `« ${court} » est trop court : quand vous cherchez plusieurs noms, chacun doit avoir au moins 3 lettres ou chiffres. Un nom de 2 lettres se cherche seul.`;
  return /[\p{L}\p{N}]{2}/u.test(court) ? null : 'Tapez au moins 2 lettres ou chiffres qui se suivent, sans compter les petits mots (le, la, de…).';
}

/** Applique les filtres de la liste (mêmes noms que l'écran réel). */
function filtrer(request: Request): Entreprise[] {
  const taille = lire(request, 'filter[size_category]');
  const priorite = lire(request, 'filter[priority]');
  const dep = lire(request, 'filter[department_code]');
  const etiquette = lire(request, 'filter[tag]');
  const qualite = lire(request, 'filter[quality]');
  const texte = lire(request, 'filter[denomination]');
  // Deux lettres : au début d'un mot du nom, comme le serveur.
  const parTexte = lettres(texte) === 2
    ? demoDb.entreprises.filtrer((e) => normaliser(e.denomination).split(/[^\p{L}\p{N}]+/u).some((mot) => mot.startsWith(normaliser(texte))))
    : filtrerTexte(demoDb.entreprises.tous(), texte, ['denomination', 'city']);
  return parTexte.filter(
    (e) =>
      (taille === '' || e.size_category === taille) &&
      (priorite === '' || e.priority === priorite) &&
      (dep === '' || e.department_code === dep) &&
      (etiquette === '' || e.etiquettes.includes(etiquette)) &&
      (qualite === '' ||
        (qualite === 'complete' && e.quality_score >= 85) ||
        (qualite === 'partielle' && e.quality_score >= 60 && e.quality_score < 85) ||
        (qualite === 'basique' && e.quality_score < 60)),
  );
}

function ligne(e: Entreprise) {
  return {
    id: e.id,
    siren: e.siren,
    denomination: e.denomination,
    naf: e.naf,
    naf_label: e.naf_label,
    size_category: e.size_category,
    effectif_range: e.effectif_range,
    city: e.city,
    postcode: e.postcode,
    quality_score: e.quality_score,
    priority: e.priority,
    enriched_at: e.enriched_at,
  };
}

function fiche(id: string): FicheEntreprise | undefined {
  return zoneEntreprises().fiches.find((f) => String(f.id) === id);
}

export function csv(liste: readonly Entreprise[]): string {
  // Neutralise l'injection de formule : une cellule commençant par = + - @ (ou tabulation/retour) est préfixée d'une apostrophe.
  const echapper = (brut: string | null | undefined) => {
    const texte = brut ?? '';
    const v = /^[=+\-@\t\r]/.test(texte) ? `'${texte}` : texte;
    return /[",\n\r]/.test(v) ? `"${v.replaceAll('"', '""')}"` : v;
  };
  const entete = ['SIREN', 'Dénomination', 'NAF', 'Taille', 'Département', 'Ville', 'Email', 'Téléphone', 'Site web'];
  const lignes = liste.map((e) =>
    [e.siren, e.denomination, e.naf, e.size_category, e.department_code, e.city, e.email_generic, e.phone, e.website].map(echapper).join(','),
  );
  return `\uFEFF${[entete.join(','), ...lignes].join('\n')}\n`;
}

export const handlers: HttpHandler[] = [
  http.get(api('/referentiels/geo'), async () => {
    await delai();
    return HttpResponse.json({
      regions: [{ code: '84', name: 'Auvergne-Rhône-Alpes' }],
      departments: [
        { code: '01', name: 'Ain' },
        { code: '26', name: 'Drôme' },
        { code: '38', name: 'Isère' },
        { code: '69', name: 'Rhône' },
        { code: '73', name: 'Savoie' },
        { code: '74', name: 'Haute-Savoie' },
      ],
    });
  }),

  // Pays présents (filtre « Pays »). DOIT rester AVANT `/companies/:id`, sinon « pays » est pris pour un identifiant (404).
  http.get(api('/companies/pays'), async () => {
    await delai();
    demoDb.etendre('technique', (alea) => genererTechniqueDemo(alea));
    const roumanie = demoDb.zone<LigneRoumanie>('technique', 'roumanie').tous().length;
    const pays = [{ code: 'FR', count: demoDb.entreprises.tous().length }];
    if (roumanie > 0) pays.push({ code: 'RO', count: roumanie });
    return HttpResponse.json({ data: pays });
  }),

  http.get(api('/companies/stats'), async () => {
    await delai();
    const toutes = demoDb.entreprises.tous();
    const enrichies = toutes.filter((e) => e.enriched_at !== null).length;
    return HttpResponse.json({
      total: toutes.length,
      enrichies_pct: Math.round((enrichies / toutes.length) * 100),
      top_taille: { code: 'tpe', n: toutes.filter((e) => e.size_category === 'tpe').length, pct: 72 },
      top_secteur: { code: 'commerce_detail', n: Math.round(toutes.length * 0.13), pct: 13 },
      computed_at: maintenant().toISOString(),
    });
  }),

  // L'export précède la fiche (`/companies/export` ne doit pas être pris pour un identifiant).
  http.get(api('/companies/export'), async ({ request }) => {
    await delai();
    const url = new URL(request.url);
    // Export de la sélection : `filter[ids]` présent mais vide = refusé (jamais toute la liste).
    let liste;
    if (url.searchParams.has('filter[ids]')) {
      const ids = lire(request, 'filter[ids]').split(',').filter((v) => v !== '');
      if (ids.length === 0) return erreur(422, 'selection_vide', 'Aucune fiche sélectionnée.');
      liste = demoDb.entreprises.filtrer((e) => ids.includes(String(e.id)));
    } else {
      liste = filtrer(request);
      // Export d'une étiquette (gestion des étiquettes) : paramètre `tag` de la route réelle.
      const tag = lire(request, 'tag');
      if (tag !== '') liste = liste.filter((e) => e.etiquettes.includes(tag));
    }
    return new HttpResponse(csv(liste), { headers: { 'Content-Type': 'text/csv; charset=UTF-8' } });
  }),

  http.post(api('/companies/tags/bulk'), async ({ request }) => {
    await delai();
    const corps = (await request.json()) as { ids?: number[]; tag?: string; action?: 'add' | 'remove' };
    const slug = (corps.tag ?? '').trim();
    if (!demoDb.etiquettes.tous().some((t) => t.slug === slug)) {
      return erreur(422, 'etiquette_inconnue', `L’étiquette « ${slug} » n’existe pas.`);
    }
    let modifiees = 0;
    let ignorees = 0;
    for (const id of corps.ids ?? []) {
      const e = demoDb.entreprises.trouver(id);
      if (!e) {
        ignorees += 1;
        continue;
      }
      const a = corps.action === 'remove';
      if (a !== e.etiquettes.includes(slug)) {
        ignorees += 1;
        continue;
      }
      demoDb.entreprises.modifier(id, { etiquettes: a ? e.etiquettes.filter((s) => s !== slug) : [...e.etiquettes, slug] });
      modifiees += 1;
    }
    return HttpResponse.json({ modifiees, ignorees });
  }),

  http.get(api('/companies'), async ({ request }) => {
    await delai();
    const force = await repondreEtatForce(request, PAGE_VIDE);
    if (force) return force;
    const url = new URL(request.url);
    // Le vivier Roumanie (section Technique) passe par la même route : sa zone est tenue par technique.handlers.ts.
    if (url.searchParams.get('filter[country_code]') === 'RO') {
      const nature = url.searchParams.get('filter[entity_nature]');
      const statut = url.searchParams.get('filter[prospection_status]');
      // La zone « technique » est créée ici si elle est absente (ne suppose pas que technique.handlers.ts l'a déjà fait).
      demoDb.etendre('technique', (alea) => genererTechniqueDemo(alea));
      const vivier = demoDb.zone<LigneRoumanie>('technique', 'roumanie').filtrer(
        (l) => (nature === null || nature === '' || l.entity_nature === nature) && (statut === null || statut === '' || l.prospection_status === statut),
      );
      const pageRo = paginer(vivier, request, 50);
      return HttpResponse.json({ data: pageRo.data, meta: { total: vivier.length, current_page: pageRo.meta.current_page, last_page: pageRo.meta.last_page } });
    }
    const refus = refusNomCourt(lire(request, 'filter[denomination]'));
    if (refus !== null) {
      const meta = { total: null, last_page: 1, current_page: 1, per_page: 100 };
      return HttpResponse.json({ data: [], meta, indice: 'trop_court', message: refus });
    }
    const page = paginer(filtrer(request).map(ligne), request, 100);
    // `export_selection` : la démo annonce l'export d'une sélection ; le vrai serveur pas encore.
    return HttpResponse.json({ data: page.data, meta: { total: page.meta.total, last_page: page.meta.last_page, current_page: page.meta.current_page, per_page: page.meta.per_page, export_selection: true } });
  }),

  http.get(api('/companies/:id'), async ({ request, params }) => {
    await delai();
    const force = await repondreEtatForce(request, { error: 'introuvable' });
    if (force) return force;
    const e = demoDb.entreprises.trouver(String(params['id']));
    const f = fiche(String(params['id']));
    if (!e || !f) return erreur(404, 'introuvable', 'Cette entreprise n’existe pas.');
    const contacts = demoDb.contacts.filtrer((c) => c.company_id === e.id).map((c) => ({
      id: c.id,
      first_name: c.first_name,
      last_name: c.last_name,
      role: c.role,
      email: c.email,
      email_status: c.ne_plus_ecrire ? 'invalid' : c.id % 4 === 0 ? 'catchall' : 'valid',
    }));
    return HttpResponse.json({
      id: e.id,
      siren: e.siren,
      denomination: e.denomination,
      naf: e.naf,
      naf_label: e.naf_label,
      legal_form: f.legal_form,
      effectif_range: e.effectif_range,
      size_category: e.size_category,
      address: f.address,
      postcode: e.postcode,
      city: e.city,
      department: e.department_code,
      website: e.website,
      phone: e.phone,
      linkedin_url: null,
      quality_score: e.quality_score,
      quality_breakdown: { email: 100, phone: 100, website: 80, contact: 90 },
      priority: e.priority,
      created_at: e.created_at,
      enriched_at: e.enriched_at,
      contacts,
      tags: e.etiquettes.map((slug) => {
        const t = demoDb.etiquettes.tous().find((x) => x.slug === slug);
        return { id: t?.id ?? 0, slug, name: t?.name ?? slug };
      }),
      relation_type: f.relation_type,
      lifecycle_stage: f.lifecycle_stage,
      relation_saisie_manuelle_at: f.relation_saisie_manuelle_at,
      joignabilite: f.joignabilite,
      responsable: f.responsable,
      affaire: f.affaire,
      historique: f.historique,
      liens: f.liens,
      envois: f.envois,
    });
  }),

  // Création à la main : les refus du serveur (SIREN, puis nom et ville). La démo garde ses fiches : elle n'en crée pas de nouvelle.
  http.post(api('/companies'), async ({ request }) => {
    await delai();
    const d = (await request.json()) as { siren: string; denomination: string; city?: string; malgre_doublons?: boolean };
    const vue = (e: { id: number; denomination: string; siren: string; postcode: string | null; city: string | null }) => ({ id: e.id, denomination: e.denomination, siren: e.siren, code_postal: e.postcode, ville: e.city });
    const meme = demoDb.entreprises.filtrer((e) => e.siren.replace(/\s/g, '') === d.siren);
    if (meme.length > 0) return HttpResponse.json({ error: 'siren_existant', message: 'Une fiche à ce SIREN existe déjà.', doublons: meme.map(vue) }, { status: 409 });
    const homonymes = demoDb.entreprises.filtrer((e) => e.denomination.toLowerCase() === d.denomination.toLowerCase() && (!d.city || (e.city ?? '').toLowerCase() === d.city.toLowerCase()));
    if (homonymes.length > 0 && d.malgre_doublons !== true) return HttpResponse.json({ error: 'doublons', message: 'Une entreprise porte déjà ce nom dans cette ville.', doublons: homonymes.map(vue) }, { status: 409 });
    return erreur(422, 'demo', 'En démo, aucune entreprise n’est créée.');
  }),

  http.post(api('/companies/bulk-enrich'), async ({ request }) => {
    await delai();
    return HttpResponse.json({ queued: ((await request.json()) as { ids: number[] }).ids.length });
  }),

  http.post(api('/companies/:id/recompute-score'), async ({ params }) => {
    await delai();
    return HttpResponse.json({ id: Number(params['id']) });
  }),

  http.post(api('/companies/:id/enrich'), async ({ params }) => {
    await delai();
    const e = demoDb.entreprises.trouver(String(params['id']));
    if (!e) return erreur(404, 'introuvable', 'Cette entreprise n’existe pas.');
    demoDb.entreprises.modifier(e.id, { enriched_at: maintenant().toISOString() });
    return HttpResponse.json({ id: e.id });
  }),

  http.put(api('/companies/:id/relation'), async ({ params, request }) => {
    await delai();
    const f = fiche(String(params['id']));
    if (!f) return erreur(404, 'introuvable', 'Cette entreprise n’existe pas.');
    const corps = (await request.json()) as { relation_type: FicheEntreprise['relation_type']; lifecycle_stage: FicheEntreprise['lifecycle_stage'] };
    demoDb.zone<FicheEntreprise>('entreprises', 'fiches').modifier(f.id, {
      relation_type: corps.relation_type,
      lifecycle_stage: corps.lifecycle_stage,
      relation_saisie_manuelle_at: maintenant().toISOString(),
    });
    return HttpResponse.json({ ok: true });
  }),

  http.get(api('/companies/:id/evenements'), async () => {
    await delai();
    return HttpResponse.json({ data: [] });
  }),

  // V4-13 — historique des apporteurs (mêmes apporteurs fictifs que `prospection.handlers.ts`) ; une fiche sur trois est vide.
  http.get(api('/companies/:id/historique-apporteurs'), async ({ params, request }) => {
    await delai();
    const force = await repondreEtatForce(request, { data: [] });
    if (force) return force;
    const e = demoDb.entreprises.trouver(String(params['id']));
    if (!e) return erreur(404, 'introuvable', 'Cette entreprise n’existe pas.');
    const connu = { id: 'ap-1', nom: 'Apporteur APP-DEMO-001', reference: 'APP-DEMO-001' };
    const data: PeriodeApporteur[] =
      e.id % 3 === 0
        ? []
        : [
            { etat: 'declaree', du: '2026-02-03T09:00:00Z', au: '2026-02-10T09:00:00Z', siret: null, apporteur: connu },
            { etat: 'reservee', du: '2026-02-10T09:00:00Z', au: '2026-05-11T09:00:00Z', siret: null, apporteur: connu },
            { etat: 'echue', du: '2026-05-11T09:00:00Z', au: null, siret: null, apporteur: connu },
            { etat: 'declaree', du: '2026-06-02T09:00:00Z', au: null, siret: null, apporteur: { id: null, nom: 'apporteur inconnu', reference: 'site:apporteur:00000000-0000-4000-8000-00000000000b' } },
          ];
    // V3-09 — adresse fictive : en vrai, le serveur la construit depuis `CONSOLE_SITE_URL`.
    const reponse: HistoriqueApporteurs = { data, lien_console: `https://console.example.invalid/apporteurs/entreprises?siren=${e.siren}` };
    return HttpResponse.json(reponse);
  }),

  http.get(api('/companies/:id/taches'), async ({ params }) => {
    await delai();
    zoneEntreprises();
    const liste = demoDb.zone<{ id: number; company_id: number }>('entreprises', 'taches').filtrer((t) => String(t.company_id) === String(params['id']));
    return HttpResponse.json({ data: liste });
  }),

  http.post(api('/companies/:id/taches'), async ({ params, request }) => {
    await delai();
    zoneEntreprises();
    const corps = (await request.json()) as { title: string; due_at: string | null };
    const taches = demoDb.zone<{ id: number }>('entreprises', 'taches');
    const creee = taches.ajouter({ id: taches.prochainId(), company_id: Number(params['id']), title: corps.title, content: null, due_at: corps.due_at, done_at: null, done: false } as never);
    return HttpResponse.json({ data: creee }, { status: 201 });
  }),

  http.post(api('/companies/:id/taches/:tache/terminer'), async ({ params }) => {
    await delai();
    zoneEntreprises();
    demoDb.zone('entreprises', 'taches').modifier(Number(params['tache']), { done: true, done_at: maintenant().toISOString() } as never);
    return HttpResponse.json({ ok: true });
  }),

  // ── Vues sauvegardées (le contrat réel du `SavedViewsController`) ───────
  http.get(api('/saved-views'), async ({ request }) => {
    await delai();
    zoneEntreprises();
    const entite = lire(request, 'entity');
    const vues = demoDb.zone<{ id: number; entity: string; name: string }>('entreprises', 'vues').filtrer((v) => entite === '' || v.entity === entite);
    return HttpResponse.json({ data: vues });
  }),

  // Renommer / mettre par défaut (le contrat réel : 409 si le nom est pris, un seul défaut). Pas de suppression
  // dans le faux serveur : sa base ne sait pas retirer une ligne.
  http.put(api('/saved-views/:id'), async ({ params, request }) => {
    await delai();
    zoneEntreprises();
    const corps = (await request.json()) as { name?: string; is_default?: boolean };
    const vues = demoDb.zone<{ id: number; entity: string; name: string; is_default: boolean }>('entreprises', 'vues');
    const cible = vues.trouver(Number(params['id']));
    if (!cible) return erreur(404, 'introuvable', 'Cette vue n’existe pas.');
    const nom = corps.name === undefined ? cible.name : corps.name.trim();
    if (nom === '') return erreur(422, 'nom_vide', 'Donnez un nom à la vue.');
    if (vues.tous().some((v) => v.id !== cible.id && v.entity === cible.entity && v.name.toLocaleLowerCase('fr') === nom.toLocaleLowerCase('fr'))) {
      return erreur(409, 'nom_deja_pris', 'Une vue porte déjà ce nom.');
    }
    if (corps.is_default === true) {
      for (const v of vues.filtrer((v) => v.entity === cible.entity && v.is_default && v.id !== cible.id)) vues.modifier(v.id, { is_default: false });
    }
    const mise = vues.modifier(cible.id, { name: nom, ...(corps.is_default === undefined ? {} : { is_default: corps.is_default }) });
    return HttpResponse.json({ data: mise });
  }),

  http.post(api('/saved-views'), async ({ request }) => {
    await delai();
    zoneEntreprises();
    const corps = (await request.json()) as { entity: string; name: string; filters?: Record<string, string>; is_default?: boolean };
    const nom = (corps.name ?? '').trim();
    if (nom === '') return erreur(422, 'nom_vide', 'Donnez un nom à la vue.');
    const vues = demoDb.zone<{ id: number; entity: string; name: string }>('entreprises', 'vues');
    if (nom.length > NOM_VUE_MAX) return erreur(422, 'nom_trop_long', `Le nom de la vue ne peut pas dépasser ${NOM_VUE_MAX} caractères.`);
    const minuscule = nom.toLocaleLowerCase('fr');
    if (vues.tous().some((v) => v.entity === corps.entity && v.name.toLocaleLowerCase('fr') === minuscule)) {
      return erreur(409, 'nom_deja_pris', 'Une vue porte déjà ce nom.');
    }
    const maintenantIso = maintenant().toISOString();
    const creee = vues.ajouter({ id: vues.prochainId(), entity: corps.entity, name: nom, filters: corps.filters ?? {}, is_default: corps.is_default ?? false, created_at: maintenantIso, updated_at: maintenantIso } as never);
    return HttpResponse.json({ data: creee }, { status: 201 });
  }),
];
