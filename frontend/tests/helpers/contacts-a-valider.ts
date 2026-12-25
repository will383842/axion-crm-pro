/** Décors de l'écran « Contacts à valider » : personnes et entreprises INVENTÉES, à la forme des réponses de l'API (#1141 et MC-07). */
import type { DecisionJournal, LigneAValider, TransmissionDetail } from '@/features/contacts-a-valider/types';

export const BASE = '/crm/reseau/a-valider';
export const LOT = '00000000-0000-4000-8000-000000000901';

export const ligne = (id: number, plus: Partial<LigneAValider> = {}): LigneAValider => ({
  id, type: 'entreprise_interlocuteur', statut: 'a_valider', action_proposee: 'creer', recu_le: '2026-12-18T09:12:00Z',
  entreprise: 'Atelier Fictif', personne: `Camille Exemple${id}`, candidats: 0, alerte: null, ...plus,
});

export const page = <T,>(data: T[], total = data.length) => ({ data, meta: { total, per_page: 50, page: 1 } });

export const detail = (id: number, plus: Partial<TransmissionDetail> = {}): TransmissionDetail => ({
  id, type: 'entreprise_interlocuteur', statut: 'a_valider', action_proposee: 'creer', recu_le: '2026-12-18T09:12:00Z', decidee_le: null, lot_id: null,
  empreinte: String(id).padStart(64, 'a'), alerte: null, coordonnees_fermees: [], transmis_par: 'Apporteur inconnu',
  transmis: {
    entreprise: { siren: '000001010', siret: null, denomination: 'Atelier Fictif', code_postal: '69002', ville: 'Lyon', site_web: null },
    personne: { prenom: 'Camille', nom: `Exemple${id}`, fonction: 'Direction', email: 'camille@example.test', telephone: '01 99 00 00 01' },
  },
  entreprises_candidates: [], personnes_candidates: [], ...plus,
});

/** Une fiche existante, seule candidate : la ville est vide, le nom diffère. */
export const avecFiche = (id: number, plus: Partial<TransmissionDetail> = {}): TransmissionDetail => detail(id, {
  action_proposee: 'mettre_a_jour',
  entreprises_candidates: [{
    id: 4102, entreprise_id: 4102, motif: 'meme_siren', a_la_corbeille: false, protegee: false, coordonnees_fermees: [],
    champs: [
      { champ: 'entreprise.denomination', avant: 'Atelier Ancien', origine_avant: null, transmis: 'Atelier Fictif', apres: 'Atelier Ancien', effet: 'conflit' },
      { champ: 'entreprise.ville', avant: null, origine_avant: null, transmis: 'Lyon', apres: 'Lyon', effet: 'rempli' },
    ],
  }],
  personnes_candidates: [{
    id: 812, entreprise_id: 4102, motif: 'meme_nom_personne', a_la_corbeille: false, protegee: false,
    champs: [
      { champ: 'personne.nom', avant: `Exemple${id}`, origine_avant: null, transmis: `Exemple${id}`, apres: `Exemple${id}`, effet: 'identique' },
      { champ: 'personne.email', avant: null, origine_avant: null, transmis: 'camille@example.test', apres: 'camille@example.test', effet: 'rempli' },
    ],
  }],
  ...plus,
});

export const decision = (id: number, plus: Partial<DecisionJournal> = {}): DecisionJournal => ({
  id, type: 'entreprise_interlocuteur', statut: 'validee', lot_id: LOT, decidee_le: '2026-12-23T10:05:00Z', decidee_par: 'Propriétaire',
  intitule: 'Lou Exemple', entreprise_id: 4090, entreprise_nom: 'Menuiserie Inventée', contact_id: 801, contact_nom: 'Lou Exemple', annulable: true,
  gestes: [
    { geste: 'champ_rempli', entite: 'entreprise', entite_id: 4090, nom: 'Menuiserie Inventée', champ: 'city', valeur_avant: null, valeur_apres: 'Lyon', origine_avant: null, le: '2026-12-23T10:05:00Z', par: 'Propriétaire' },
    { geste: 'fiche_creee', entite: 'personne', entite_id: 801, nom: 'Lou Exemple', champ: null, valeur_avant: null, valeur_apres: null, origine_avant: null, le: '2026-12-23T10:05:00Z', par: 'Propriétaire' },
  ], ...plus,
});
