/**
 * Démo — Affaires. L'étape d'une affaire prolonge `lifecycle_stage` de la fiche.
 * Rien ne se supprime : une affaire perdue change d'étape et garde sa raison.
 */
import { http, HttpResponse, type HttpHandler } from 'msw';
import { ETAPES, RAISONS_DE_PERTE, type ReponseAffaires } from '@/features/crm/affaires/etapes';
import { demoDb } from '../../base';
import { zoneAccueil } from '../../donnees/crm/affaires';
import { jourIso } from '../../horloge';
import { api, delai, erreur, repondreEtatForce } from '../../outils';

export const handlers: HttpHandler[] = [
  http.get(api('/crm/affaires'), async ({ request }) => {
    await delai();
    const force = await repondreEtatForce(request, { aujourdhui: jourIso(0), data: [] } satisfies ReponseAffaires);
    if (force) return force;
    return HttpResponse.json({ aujourdhui: jourIso(0), data: [...zoneAccueil().affaires.tous()] } satisfies ReponseAffaires);
  }),

  http.post(api('/crm/affaires'), async ({ request }) => {
    await delai();
    const s = (await request.json().catch(() => ({}))) as { entreprise_id?: unknown; titre?: unknown; montant?: unknown; chance?: unknown; signature_prevue?: unknown };
    const entreprise = demoDb.entreprises.tous().find((e) => e.id === s.entreprise_id);
    if (!entreprise) return erreur(404, 'entreprise_introuvable', 'Entreprise introuvable.');
    const { affaires } = zoneAccueil();
    return HttpResponse.json(affaires.ajouter({
      id: `affaire-${affaires.compter() + 1}`, entreprise: entreprise.denomination, entreprise_id: entreprise.id, etape: 'a_contacter', raison_perte: null,
      titre: typeof s.titre === 'string' ? s.titre : null, montant: typeof s.montant === 'number' ? s.montant : null,
      chance: typeof s.chance === 'number' ? s.chance : 0, signature_prevue: typeof s.signature_prevue === 'string' ? s.signature_prevue : null,
    }), { status: 201 });
  }),

  http.put(api('/crm/affaires/:id'), async ({ request, params }) => {
    await delai();
    const s = (await request.json().catch(() => ({}))) as { montant?: number | null; chance?: number | null; signature_prevue?: string | null };
    const { affaires } = zoneAccueil();
    const cible = affaires.trouver(String(params['id']));
    if (!cible) return erreur(404, 'affaire_introuvable', 'Cette affaire n’existe plus.');
    return HttpResponse.json(affaires.modifier(cible.id, {
      ...(s.montant === undefined ? {} : { montant: s.montant }),
      ...(s.chance === undefined ? {} : { chance: s.chance ?? 0 }),
      ...(s.signature_prevue === undefined ? {} : { signature_prevue: s.signature_prevue }),
    }));
  }),

  http.patch(api('/crm/affaires/:id'), async ({ request, params }) => {
    await delai();
    const saisie = (await request.json().catch(() => ({}))) as { etape?: unknown; raison_perte?: unknown };
    const etape = ETAPES.find((e) => e.valeur === saisie.etape)?.valeur;
    if (etape === undefined) return erreur(422, 'etape_inconnue', 'Cette étape n’existe pas.');
    const raison = typeof saisie.raison_perte === 'string' ? saisie.raison_perte : '';
    if (etape === 'perdu' && !RAISONS_DE_PERTE.includes(raison)) {
      return erreur(422, 'raison_manquante', 'Choisissez la raison de la perte.');
    }
    const { affaires } = zoneAccueil();
    const cible = affaires.trouver(String(params['id']));
    if (!cible) return erreur(404, 'affaire_introuvable', 'Cette affaire n’existe plus.');
    return HttpResponse.json(
      affaires.modifier(cible.id, {
        etape,
        gagnee_le: etape !== 'gagne' ? null : cible.etape === 'gagne' ? (cible.gagnee_le ?? null) : jourIso(0),
        raison_perte: etape === 'perdu' ? raison : null,
        chance: etape === 'gagne' ? 100 : etape === 'perdu' ? 0 : cible.chance === 100 || cible.chance === 0 ? 50 : cible.chance,
      }),
    );
  }),
];
