/**
 * Démo d'Envoi — messages retenus par le contrôle des liens et geste « Autoriser ces liens » (ENV-L5B).
 * Contrat : `lireLiensCampagne` et `forcerLiensCampagne` de `backend/openapi/envoi/campagnes.yaml`. Aucun envoi.
 * Montés par `campagnes.handlers.ts`. cmp-01 : le propriétaire opérateur ; cmp-02 : sans le droit d'autoriser ;
 * cmp-04 : sites suspendu, muet ou pas encore contrôlé ; ailleurs : rien de retenu.
 */
import { http, HttpResponse, type HttpHandler } from 'msw';
import type { components } from '@/features/envoi/api/campagnes';
import type { components as HotesLiens } from '@/features/envoi/api/liens';
import { ENTETE_CONFIRMATION } from '@/lib/confirmation-forte';
import { demoDb } from '../../base';
import { decalage, maintenant } from '../../horloge';
import { api, delai, erreur, etatForce, repondreEtatForce } from '../../outils';

type Liens = components['schemas']['LiensCampagne'];
type Retenus = components['schemas']['LiensRetenus'];

const SITE = 'site-principal.example';
const DOMAINE = 'envoi-demo.example';
/** Seul code accepté par la démo : il est écrit dans la fenêtre. */
export const CODE_DEMO = '123456';

function groupe(g: Pick<Retenus, 'messages' | 'motifs' | 'hotes'> & Partial<Retenus>): Retenus {
  return {
    etape: 1, autorisable: true, raison_refus: null, autorise: false,
    retenu_depuis: decalage({ heures: -5 }), prochain_essai_le: decalage({ heures: 3 }), ...g,
  };
}

const premier = { code: 'premier_message', hote: null } as const;

function retenusDe(id: string): Retenus[] {
  if (id === 'cmp-02') return [groupe({ messages: 4, motifs: [premier], hotes: [DOMAINE] })];
  // L'état d'un site retient les messages : rien à corriger ni à autoriser.
  if (id === 'cmp-04') {
    const attente = (code: 'hote_suspendu' | 'lien_injoignable' | 'controle_en_attente', hote: string, messages: number) =>
      groupe({ messages, motifs: [{ code, hote }], hotes: [hote], autorisable: false, raison_refus: code });
    return [attente('hote_suspendu', 'liste-noire.example', 6), attente('lien_injoignable', 'desinscription.example', 5), attente('controle_en_attente', DOMAINE, 2)];
  }
  if (id !== 'cmp-01') return [];
  return [
    groupe({ messages: 12, motifs: [{ code: 'hors_domaine', hote: 'partenaire.example' }, premier], hotes: [DOMAINE, 'partenaire.example'] }),
    groupe({ messages: 3, motifs: [{ code: 'raccourcisseur', hote: 'lien-court.example' }], hotes: ['lien-court.example'], autorisable: false, raison_refus: 'motif_interdit' }),
    groupe({ etape: 2, messages: 2, motifs: [{ code: 'site_principal', hote: SITE }], hotes: [SITE], autorisable: false, raison_refus: 'site_principal' }),
  ];
}

/** Autorisations données pendant la démo (oubliées au rechargement), par campagne. */
const donnees = new Map<string, Liens['autorisations']>();

/** Pour les tests : chaque cas repart sans autorisation donnée. */
export function oublierAutorisationsDemo(): void {
  donnees.clear();
}

const cle = (hotes: string[]) => [...hotes].sort().join('|');

export function liensDemo(id: string): Liens {
  const passees: Liens['autorisations'] = id === 'cmp-01'
    ? [{ id: 1, hotes: ['ancien-partenaire.example'], motif: 'Page du salon demandée par le partenaire', par: 'Claire Martin', le: decalage({ jours: -9 }), en_vigueur: false }]
    : [];
  const autorisations = [...(donnees.get(id) ?? []), ...passees];
  const ouvertes = new Set(autorisations.filter((a) => a.en_vigueur).map((a) => cle(a.hotes)));
  const retenus = retenusDe(id).map((r) => ({ ...r, autorise: r.autorisable && ouvertes.has(cle(r.hotes)) }));
  return {
    maintenant: maintenant().toISOString(), mode: 'bloquer', surveillance_active: true, site_principal: SITE, peut_autoriser: id !== 'cmp-02',
    total_retenus: retenus.reduce((n, r) => n + r.messages, 0), retenus, autorisations,
  };
}

type Hote = HotesLiens['schemas']['HoteLien'];
/** Hôtes repris pendant la démo (oubliés au rechargement). */
const repris = new Set<string>();
const hotesDemo = (): Hote[] => {
  const hote = (id: string, nom: string, suspendu: boolean): Hote => {
    const arrete = suspendu && !repris.has(id);
    return {
      id, hote: nom, liste_statut: 'non_liste', liste_detail: null, liste_controle_le: decalage({ heures: -1 }), suspendu_le: arrete ? decalage({ heures: -20 }) : null,
      suspension_motif: arrete ? 'liste.example' : null, sonde_statut: 'joignable', sonde_detail: null, sonde_controle_le: decalage({ heures: -1 }), repris_le: repris.has(id) ? maintenant().toISOString() : null, reprise_possible: arrete,
    };
  };
  return [hote('1', 'liste-noire.example', true), hote('2', DOMAINE, false)];
};

export const handlersLiens: HttpHandler[] = [
  http.get(api('/envoi/liens/hotes'), async () => {
    await delai();
    return HttpResponse.json({ surveillance_active: true, sonde_active: true, data: hotesDemo() });
  }),
  http.post(api('/envoi/liens/hotes/:id/reprise'), async ({ params }) => {
    await delai();
    repris.add(String(params['id']));
    return HttpResponse.json(hotesDemo().find((h) => h.id === String(params['id'])));
  }),
  http.get(api('/envoi/campagnes/:id/liens'), async ({ request, params }) => {
    await delai();
    const id = String(params['id']);
    if (etatForce(request) !== null) {
      const forcee = await repondreEtatForce(request, { ...liensDemo(id), total_retenus: 0, retenus: [], autorisations: [] });
      if (forcee) return forcee;
    }
    return HttpResponse.json(liensDemo(id));
  }),

  http.post(api('/envoi/campagnes/:id/forcer-liens'), async ({ request, params }) => {
    await delai();
    const id = String(params['id']);
    if (demoDb.campagnes.trouver(id) === undefined) return erreur(404, 'introuvable', 'Campagne introuvable.');
    if (!liensDemo(id).peut_autoriser) return erreur(403, 'operateur_requis', 'Le forçage est réservé à l’opérateur de la plateforme.');
    const corps = (await request.json().catch(() => ({}))) as { motif?: unknown; hotes?: unknown };
    const motif = typeof corps.motif === 'string' ? corps.motif.trim() : '';
    if (motif.length < 10 || motif.length > 500) return erreur(422, 'validation', 'Le motif compte de 10 à 500 caractères.');
    const hotes = Array.isArray(corps.hotes) ? corps.hotes.map(String).sort() : [];
    if (hotes.length === 0) return erreur(422, 'validation', 'Donnez de 1 à 20 hôtes (nom de domaine seul, sans « https:// »).');
    const code = request.headers.get(ENTETE_CONFIRMATION);
    if (code !== CODE_DEMO) {
      return HttpResponse.json(
        code === null
          ? { error: 'confirmation_requise', message: `Confirmez ce geste avec un code de double authentification. En démonstration : ${CODE_DEMO}.`, methode: 'totp' }
          : { error: 'confirmation_refusee', message: 'Code incorrect ou déjà utilisé. Attendez le code suivant et réessayez.', methode: 'totp' },
        { status: 403 },
      );
    }
    const avant = donnees.get(id) ?? [];
    donnees.set(id, [{ id: 100 + avant.length, hotes, motif, par: 'Vous', le: maintenant().toISOString(), en_vigueur: true }, ...avant]);
    return HttpResponse.json(
      { hotes, avertissement: `Ce forçage reste sans effet tant que ces hôtes ne sont pas autorisés sur le serveur d’envoi. Un lien vers le domaine principal (${SITE}) reste refusé, même forcé.` },
      { status: 201 },
    );
  }),
];
