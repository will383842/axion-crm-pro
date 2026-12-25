/**
 * Valider par lot : une lecture puis une validation par ligne, sous un même lot. L'API ne connaît que des lignes.
 *
 *  - 50 lignes au plus, et seulement les lignes SANS DOUTE. La liste en montre l'essentiel ; la lecture de chaque ligne, juste avant la
 *    confirmation, met de côté ce qui est devenu douteux (`raisonDeCote`).
 *  - Une ligne refusée n'arrête pas les autres. Une réponse perdue, un module éteint ou un droit retiré arrêtent tout : on ne valide pas à l'aveugle.
 *  - Trop de demandes (429) : le serveur n'a rien fait, la même ligne repart après l'attente qu'il demande.
 */
import { isAxiosError } from 'axios';
import { GESTE_PERDU, qualifierErreur, reponsePerdue } from '@/lib/api';
import { lireDetail, messageDuRefus, moduleEteint, motifDuRefus, valider } from './api';
import { EFFACEMENT_DANS_LE_CARNET, phraseFermees, type LigneAValider, type TransmissionDetail } from './types';

export const PRISE_PAR_LOT = 50;

export const sansDoute = (l: LigneAValider): boolean => l.statut === 'a_valider' && l.action_proposee !== 'a_arbitrer' && l.type !== 'media' && l.alerte === null;

export interface Restee { id: number; nom: string; raison: string }
export interface Prete { id: number; nom: string; action: 'creer' | 'mettre_a_jour'; empreinte: string }

/** Pourquoi cette ligne doit s'ouvrir seule ; `null` : elle peut partir avec le lot. */
export function raisonDeCote(d: TransmissionDetail): string | null {
  if (d.alerte === EFFACEMENT_DANS_LE_CARNET) return 'Une personne de ce carnet a demandé son effacement : à vérifier.';
  if (d.statut !== 'a_valider' || d.transmis === null) return 'Cette ligne n’est plus à valider.';
  if (d.type === 'media' || d.action_proposee === 'a_arbitrer' || d.alerte !== null) return 'À vous de choisir.';
  const [entreprise, ...autres] = d.entreprises_candidates;
  const [personne, ...homonymes] = d.personnes_candidates;
  if (d.action_proposee === 'creer') {
    if (entreprise !== undefined || personne !== undefined) return 'Une fiche proche existe : à vous de choisir.';
    if (!d.transmis.entreprise['siren'] && !d.transmis.entreprise['siret']) return 'Il manque le SIREN ou le SIRET.';
    return raisonFermees(d.coordonnees_fermees);
  }
  if (entreprise === undefined || autres.length > 0 || homonymes.length > 0) return 'À vous de choisir la fiche.';
  if (entreprise.a_la_corbeille || personne?.a_la_corbeille === true) return 'La fiche est à la corbeille.';
  const champs = [...entreprise.champs, ...(personne?.champs ?? [])];
  if (champs.some((c) => c.effet === 'bloquant')) return 'La fiche porte un autre identifiant ou une autre adresse.';
  if (d.transmis.personne === null) return null;
  if (personne === undefined) return raisonFermees(entreprise.coordonnees_fermees ?? null);
  return raisonFermees((['email', 'telephone'] as const).filter((c) => champs.some((x) => x.champ === `personne.${c}` && x.effet === 'laisse')));
}
const raisonFermees = (f: TransmissionDetail['coordonnees_fermees']): string | null =>
  f === null ? 'On n’a pas pu vérifier l’adresse et le numéro.' : f.length === 0 ? null : phraseFermees(f);

/** Attend ce que le serveur demande (`Retry-After`, en secondes ; 15 par défaut, 90 au plus). */
const patienter = (e: unknown): Promise<void> => {
  const brut: unknown = isAxiosError(e) ? e.response?.headers['retry-after'] : undefined;
  const secondes = Number(brut ?? 15);
  return new Promise((suite) => { setTimeout(suite, Math.min(90, Number.isFinite(secondes) ? Math.max(0, secondes) : 15) * 1000); });
};
/** Arrêté pendant l'attente : la demande refusée (429) n'a rien fait, et elle ne repart pas. */
class LotArrete extends Error {}
const PAS_ENVOYEE = 'Pas envoyée : le lot s’est arrêté avant.';

async function sansSeFairePresser<T>(geste: () => Promise<T>, attente: (enAttente: boolean) => void, arrete: () => boolean): Promise<T> {
  for (let essai = 0; ; essai += 1) {
    try {
      return await geste();
    } catch (e) {
      if (qualifierErreur(e).status !== 429 || essai >= 5 || arrete()) throw e;
      attente(true);
      await patienter(e);
      attente(false);
      if (arrete()) throw new LotArrete();
    }
  }
}

/** Rien ne sert de continuer : la suite échouerait pareil, ou on ne sait plus où on en est. */
const toutArreter = (e: unknown): boolean => {
  const { nature } = qualifierErreur(e);
  return reponsePerdue(e) || moduleEteint(e) || nature === 'refus' || nature === 'session' || motifDuRefus(e) === 'lot_invalide' || qualifierErreur(e).status === 429;
};

export interface Suivi { avance: (fait: number) => void; attente: (enAttente: boolean) => void; arrete: () => boolean }

export async function preparerLot(lignes: Array<{ id: number; nom: string }>, suivi: Suivi): Promise<{ pretes: Prete[]; restees: Restee[] }> {
  const pretes: Prete[] = [];
  const restees: Restee[] = [];
  for (const [i, l] of lignes.slice(0, PRISE_PAR_LOT).entries()) {
    if (suivi.arrete()) break;
    try {
      const d = await sansSeFairePresser(() => lireDetail(l.id), suivi.attente, suivi.arrete);
      const raison = raisonDeCote(d);
      if (raison === null) pretes.push({ ...l, action: d.action_proposee === 'mettre_a_jour' ? 'mettre_a_jour' : 'creer', empreinte: d.empreinte });
      else restees.push({ ...l, raison });
    } catch (e) {
      if (e instanceof LotArrete) break;
      restees.push({ ...l, raison: moduleEteint(e) ? 'Le module vient d’être éteint.' : 'Cette ligne n’a pas pu être lue.' });
    }
    suivi.avance(i + 1);
  }
  return { pretes, restees };
}

export async function envoyerLot(pretes: Prete[], suivi: Suivi): Promise<{ lot: string | null; validees: number; restees: Restee[] }> {
  let lot: string | null = null;
  let validees = 0;
  const restees: Restee[] = [];
  for (const [i, p] of pretes.entries()) {
    const reste = (): void => { restees.push(...pretes.slice(i + 1).map(({ id, nom }) => ({ id, nom, raison: PAS_ENVOYEE }))); };
    if (suivi.arrete()) {
      restees.push({ id: p.id, nom: p.nom, raison: PAS_ENVOYEE });
      reste();
      break;
    }
    try {
      const enCours: string | null = lot;
      const r: { lot_id: string } = await sansSeFairePresser(() => valider(p.id, { action: p.action, empreinte: p.empreinte, ...(enCours === null ? {} : { lot_id: enCours }) }), suivi.attente, suivi.arrete);
      lot = r.lot_id;
      validees += 1;
    } catch (e) {
      restees.push({ id: p.id, nom: p.nom, raison: e instanceof LotArrete ? PAS_ENVOYEE : reponsePerdue(e) ? `${GESTE_PERDU} Ouvrez la ligne pour le savoir.` : messageDuRefus(e) });
      if (e instanceof LotArrete || toutArreter(e)) { reste(); break; }
    }
    suivi.avance(i + 1);
  }
  return { lot, validees, restees };
}
