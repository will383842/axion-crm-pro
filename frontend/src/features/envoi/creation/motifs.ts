/** Pourquoi une fiche n'est pas écrite : les raisons du serveur (`SelectionDestinataires::MOTIFS`), dites en mots simples et rangées en 6 lignes. */

export const RAISONS: Record<string, string> = {
  opposition: 'Oppositions', ressemble_a_un_refus: 'ressemble à une personne qui a refusé, à vérifier', deja_repondu: 'réponse ou refus déjà reçu, d’eux ou d’un collègue', rgpd_en_cours: 'demandes RGPD en cours',
  non_verifiee: 'adresses construites à partir d’un nom, jamais lues ailleurs', site_non_verifie: 'Adresse ou site non vérifié', adresse_a_verifier: 'adresses jamais vérifiées (à vérifier avant l’envoi)',
  deja_recu: 'ont déjà reçu ce message', deja_recu_campagne: 'ont déjà reçu cette campagne', campagne_exclue: 'ont reçu une campagne que vous excluez', sollicitee_recemment: 'sollicitées trop récemment par une autre campagne',
  deja_en_sequence: 'déjà dans une campagne en cours', entreprise_deja_couverte: 'autres personnes d’une entreprise déjà comptée', doublon: 'doublons',
  clients: 'clients et affaires en cours', adresses_partagees: 'adresses partagées', presse: 'presse', adresse_hors_prospection: 'apporteurs du réseau, jamais démarchés', ne_pas_demarcher: 'entreprises à ne pas démarcher',
  presentation_dementie: 'présentation démentie', information_a_donner: 'fiches qui attendent une information (article 14) : informées depuis 15 jours, dupliquer la campagne',
  sans_contact: 'fiches sans contact', sans_adresse: 'sans adresse e-mail', sans_entreprise: 'sans entreprise', fiche_supprimee: 'fiches à la corbeille', generique_cible: 'adresses génériques',
  adresse_invalide: 'adresses invalides', adresse_risquee: 'adresses risquées',
  personne_joignable: 'une personne peut être jointe : pas de message à l’adresse générale',
  segment_ferme: 'entreprises (segment fermé : après ouverture, dupliquer la campagne)', hors_segment: 'type d’entreprise non ouvert aux campagnes',
  fonction_non_retenue: 'fonction non demandée par le segment', personne_non_cochee: 'personnes non cochées dans la liste du segment', hors_reseau: 'hors du réseau choisi',
};

const LIGNES: readonly { cle: string; libelle: string; motifs: readonly string[] }[] = [
  { cle: 'opposition', libelle: 'Opposition ou refus', motifs: ['opposition', 'ressemble_a_un_refus', 'deja_repondu', 'rgpd_en_cours'] },
  { cle: 'verification', libelle: 'Adresse non vérifiée', motifs: ['non_verifiee', 'site_non_verifie', 'adresse_a_verifier'] },
  { cle: 'contactee', libelle: 'Déjà contactée ou déjà comptée', motifs: ['deja_recu', 'deja_recu_campagne', 'campagne_exclue', 'sollicitee_recemment', 'deja_en_sequence', 'entreprise_deja_couverte', 'doublon'] },
  { cle: 'protegee', libelle: 'Cliente ou protégée (presse comprise)', motifs: ['clients', 'adresses_partagees', 'presse', 'adresse_hors_prospection', 'ne_pas_demarcher', 'presentation_dementie', 'information_a_donner'] },
  { cle: 'adresse', libelle: 'Pas d’adresse utilisable', motifs: ['sans_contact', 'personne_joignable', 'sans_adresse', 'sans_entreprise', 'fiche_supprimee', 'generique_cible', 'adresse_invalide', 'adresse_risquee'] },
  { cle: 'type', libelle: 'Type d’entreprise non ouvert, ou hors de votre choix', motifs: ['segment_ferme', 'hors_segment', 'fonction_non_retenue', 'personne_non_cochee', 'hors_reseau'] },
];

/** Comptées à part (« vos exclusions »), ou sous-compte déjà inclus ailleurs. */
const DITES_A_PART = new Set(['saisies', 'sans_contact_generique_disponible']);
/** Plusieurs clés du serveur pour « client ». */
const CLIENTS = ['clients', 'client', 'client_console'];

export interface Raison {
  cle: string;
  libelle: string;
  total: number;
  /** Raison à demander au serveur pour des exemples ; `null` : aucun exemple possible. */
  exemples: string | null;
}

export interface Ligne {
  cle: string;
  libelle: string;
  total: number;
  raisons: Raison[];
}

/** Les lignes non vides. Une raison inconnue reste comptée (« autres raisons ») : la somme des lignes tombe toujours juste. */
export function lignesDeRetrait(exclusions: Record<string, number>): Ligne[] {
  const clients = CLIENTS.reduce((n, c) => n + (exclusions[c] ?? 0), 0);
  const comptes: Record<string, number> = { ...exclusions, clients };
  delete comptes['client'];
  delete comptes['client_console'];
  const exemples = (cle: string): string | null => {
    if (cle === 'clients') return (exclusions['client'] ?? 0) > 0 ? 'client' : (exclusions['client_console'] ?? 0) > 0 ? 'client_console' : null;
    return cle === 'adresses_partagees' ? null : cle;
  };
  const connues = new Set(LIGNES.flatMap((l) => l.motifs));
  const inconnues = Object.entries(comptes).filter(([cle, n]) => n > 0 && !connues.has(cle) && !DITES_A_PART.has(cle)).reduce((n, [, v]) => n + v, 0);

  return LIGNES.map((l) => {
    const raisons: Raison[] = l.motifs.filter((c) => (comptes[c] ?? 0) > 0).map((c) => ({ cle: c, libelle: RAISONS[c] ?? 'autres raisons', total: comptes[c] ?? 0, exemples: exemples(c) }));
    if (l.cle === 'type' && inconnues > 0) raisons.push({ cle: 'autres', libelle: 'autres raisons', total: inconnues, exemples: null });
    return { cle: l.cle, libelle: l.libelle, total: raisons.reduce((n, r) => n + r.total, 0), raisons };
  }).filter((l) => l.total > 0);
}
