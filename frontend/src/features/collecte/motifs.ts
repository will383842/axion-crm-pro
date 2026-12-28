/**
 * Motif d'arrêt d'un passage de collecte (`collecte_passages.motif_arret`) en phrase simple. Le serveur écrit un code ;
 * un code inconnu ou un motif déjà rédigé s'affiche tel quel, pour ne rien cacher.
 */
const PHRASES: Record<string, string> = {
  lecture_en_cours: 'une autre lecture de ce site était en cours',
  verrou_perdu: 'une autre lecture de ce site a pris la suite',
  duree_max: 'durée maximale atteinte, la reprise lira la suite',
  budget: 'temps de lecture épuisé, la reprise lira la suite',
  plafond_jour: 'nombre de pages du jour atteint, la reprise lira la suite un autre jour',
  hors_plage: 'hors de la plage horaire du site',
  arret_serveur: 'le serveur s’est arrêté, la reprise lira la suite',
  http_403: 'le site a refusé l’accès',
  http_429: 'le site demande de ralentir',
  defi: 'le site demande une vérification humaine',
  robots_acces: 'le fichier robots.txt du site est interdit',
  robots_delai: 'le site demande une attente trop longue entre deux pages',
  site_en_panne: 'le site ne répond pas ou renvoie une erreur',
  robots_interdit: 'le fichier robots.txt du site interdit la lecture',
  aucune_fiche: 'aucune fiche reconnue : le site a peut-être changé de présentation',
  recette_absente: 'aucune recette pour ce site',
  recette_invalide: 'la recette n’est pas valide',
  recette_a_reparer: 'la recette ne lit plus ce site comme avant',
  moteur_navigateur: 'cette recette demande un navigateur',
  interrupteur_ferme: 'la collecte est éteinte par son interrupteur',
  notice_absente: 'la notice d’information publique manque',
  notice_incomplete: 'la notice d’information publique est incomplète ou encore en projet',
  registre_absent: 'la mention au registre des traitements manque',
  site_inconnu: 'le site est introuvable',
  site_non_actif: 'le site n’est pas actif',
  reprise_demandee: 'reprise demandée',
  planification_eteinte: 'la planification est éteinte, la reprise attend son retour',
  erreur_passage: 'erreur pendant la lecture',
  erreur_essai: 'erreur pendant l’essai',
  job_interrompu: 'passage interrompu',
  duree_max_depassee: 'durée maximale dépassée',
};

/** Pourquoi les fiches absentes n'ont pas été signalées disparues ; tout autre code : la lecture n'est pas allée au bout. */
const SANS_SIGNALEMENT: Record<string, string> = {
  chute_anormale: 'trop de fiches ont disparu d’un coup, à vérifier sur le site',
  fiches_rejetees: 'des fiches lues n’ont pas pu être enregistrées',
};
const NON_MARQUEES = 'disparitions_non_marquees:';

/** Motifs que l'état dit déjà. */
const DEJA_DITS = ['arret_demande', 'pause_demandee', 'plafond_passage'];

/** Un essai arrêté par une autre lecture ne reprend pas seul : on dit quoi faire. */
export function consigneEssai(p: { mode: string; issue: string | null; motif_arret: string | null }, ou = ''): string | null {
  return p.mode === 'essai' && p.issue === 'pause' && p.motif_arret === 'lecture_en_cours'
    ? `Rien n’a été lu. Quand l’autre lecture est finie, cliquez de nouveau sur « Lancer un essai »${ou}.` : null;
}

/** `issue` : un motif que l'état dit déjà (« Arrêté : plafond du jour ») n'est pas répété. */
export function phraseMotif(motif: string | null, issue?: string | null): string | null {
  if (motif === null || motif === '' || issue === `arrete_${motif}` || DEJA_DITS.includes(motif)) return null;
  if (motif.startsWith(NON_MARQUEES)) return `fiches disparues non signalées : ${SANS_SIGNALEMENT[motif.slice(NON_MARQUEES.length)] ?? 'lecture incomplète'}`;
  return PHRASES[motif] ?? motif;
}

/** L'état seul : « Pas lancé » quand le serveur a refusé avant toute lecture (personne n'a rien arrêté à la main). */
export function libelleEtat(libelles: Record<string, string>, issue: string, motif: string | null): string {
  if (issue === 'arrete_manuel' && phraseMotif(motif) !== null) return 'Pas lancé';
  return libelles[issue] ?? issue;
}

/** L'état et son motif, en une phrase. */
export function etatDuPassage(libelles: Record<string, string>, issue: string, motif: string | null): string {
  const etat = libelleEtat(libelles, issue, motif);
  const phrase = phraseMotif(motif, issue);
  if (phrase === null) return etat;
  return issue === 'arrete_manuel' || issue === 'pause' ? `${etat} : ${phrase}` : `${etat} (${phrase})`;
}
