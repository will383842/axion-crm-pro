/**
 * « ACTIVITÉ RÉCENTE » EN PHRASES (lot 3, 2026-10-02).
 *
 * Le journal d'audit enregistre deux sortes de lignes :
 *   - les requêtes d'écriture de la console (`event_type` = verbe HTTP, `path`
 *     = route : « POST api/v1/auth/password/reset ») ;
 *   - les traitements en lot (`event_type` = « IMPORT_PRESSE »,
 *     « JOIGNABILITE_LOT »…, `path` = « artisan crm:presse:importer »).
 * L'accueil les affichait tels quels. On les traduit ici en phrases ; les
 * lignes de PROGRESSION d'un lot (`…_LOT`, `…_PAQUET`) ne sont pas des
 * événements métier et ne s'affichent pas (`null`) — le serveur les écarte
 * déjà quand on lui demande `metier=1`.
 */

/** Phrase d'un code de traitement inconnu (jamais masqué). */
export const AUTRE_OPERATION = 'Autre opération';

/** Codes écrits par le serveur dans `audit_logs.event_type`, en phrases. */
export const EVENEMENTS: Record<string, string> = {
  IMPORT_PRESSE: 'Import de la liste presse',
  RELAIS_ARRETE: 'Serveur relais arrêté',
  RELAIS_ACTIVE: 'Serveur relais activé',
  ROTATION_ARRETEE: 'Rotation arrêtée',
  ROTATION_ACTIVEE: 'Rotation activée',
  IMPORT_EVENEMENTS: 'Import des événements',
  IMPORT_FEDERATIONS: 'Import des fédérations',
  HARMONISER_PRESSE: 'Harmonisation des contacts presse',
  DOUBLONS_PRESSE: 'Traitement des doublons presse',
  REPARER_PRESSE_MEDIA_INCERTAIN: 'Correction des médias incertains',
  FUSION_FICHES: 'Fusion de deux fiches en double',
  DETECTION_DOUBLONS_FIN: 'Détection des doublons terminée',
  RECLASSEMENT_REFERENTIELS_FIN: 'Reclassement des fiches terminé',
  JOIGNABILITE_FIN: 'Calcul de la joignabilité terminé',
  VERIFICATION_EMAILS_FIN: 'Vérification des e-mails terminée',
  COMBLER_TROUS_FIN: 'Complétion des fiches terminée',
  RELATIONS_IMPORT_FIN: 'Import des relations terminé',
  GDPR_ERASURE_BISYSTEM: 'Effacement de données personnelles (site et CRM)',
  GDPR_ERASURE_REQUEST_BISYSTEM: 'Demande d’effacement reçue du site (personne mise à l’écart, rien supprimé)',
  GDPR_PURGE_VIVIER: 'Purge du vivier de candidats (RGPD)',
  GDPR_ERASURE: 'Effacement de données personnelles',
  GDPR_PURGE_PERSONNES: 'Effacement RGPD de personnes',
  GDPR_PURGE_BUSINESS: 'Effacement RGPD de prospects',
  MOT_DE_PASSE_MODIFIE: 'Mot de passe modifié',
  FUSION_FICHES_ANNULEE: 'Fusion de fiches annulée',
  FUSION_DOUBLONS_FIN: 'Fusion des doublons terminée',
  PRESSE_RATTACHEMENT: 'Journalistes rattachés à un média',
  PRESSE_RATTACHEMENT_ANNULE: 'Rattachement de journalistes annulé',
  PROSPECTS_SEGMENT_CREE: 'Segment de prospects créé',
  PROSPECT_PROPOSITION_DECIDEE: 'Information à vérifier tranchée sur un prospect',
  RECLASSEMENT_ETIQUETTES_SUPPRIMEES: 'Étiquettes retirées après reclassement',
  COLLECTE_LANCEE: 'Collecte du serveur lancée depuis l’écran',
  COLLECTE_SITE_AJOUT: 'Site de collecte ajouté',
  COLLECTE_SITE_ESSAI: 'Essai de collecte demandé pour un site',
  REGLAGES_SITE: 'Réglages d’un site de collecte modifiés',
  COLLECTE_RECETTE_IMPORT: 'Recette de collecte importée',
  COLLECTE_RECETTE_CLAUDE: 'Recette de collecte créée avec l’aide de Claude',
  COLLECTE_GITHUB_LANCEMENT: 'Collecte sur GitHub : lancement demandé',
  COLLECTE_RECETTE_REPARATION: 'Réparation d’une recette proposée par Claude',
  COLLECTE_RECETTE_VALIDATION: 'Réparation d’une recette validée',
  // Codes de `business_events` (journal métier, `AuditLogger::log`), lus par
  // « Santé du système › 50 derniers événements ». La garde
  // `tests/lib/evenements-metier-codes-serveur.test.ts` exige une phrase pour
  // chacun. « Mise à jour » plutôt que « recalcul » : c'est le mot des écrans
  // Audiences (bouton « Mettre à jour »).
  'company.enriched': 'Fiche enrichie',
  'audience.refreshed': 'Segment mis à jour',
  'audience.refresh.failed': 'Échec de mise à jour de segment',
  'auth.code_courriel.verifie': 'Connexion : code reçu par courriel accepté',
  'auth.code_courriel.refuse': 'Connexion : code reçu par courriel refusé',
  'compte.appareil.retire': 'Compte : appareil de confiance retiré',
  'compte.double_auth.methode': 'Compte : méthode de double authentification changée',
  'compte.double_auth.secours.emis': 'Secours de connexion : code envoyé, sessions fermées',
  'compte.double_auth.secours.utilise': 'Secours de connexion : code utilisé',
  'compte.double_auth.secours.reinscrit': 'Secours de connexion : nouveau téléphone inscrit',
  'file_contact.reglages_modifies': 'Réglages de la file de contact modifiés',
  'compte.codes_secours.regeneres': 'Compte : codes de secours régénérés',
  'compte.double_auth.confirmation.accordee': 'Compte : changement de la double authentification confirmé par un code',
  'compte.double_auth.confirmation.refusee': 'Compte : changement de la double authentification refusé, code non valide',
  'collecte.github.confirmation.accordee': 'Collecte sur GitHub : lancement confirmé par un code',
  'collecte.github.confirmation.refusee': 'Collecte sur GitHub : lancement refusé, code non valide',
  'collecte.github.lancement_demande': 'Collecte sur GitHub : lancement demandé',
  'collecte.github.lancement_accepte': 'Collecte sur GitHub : lancement accepté',
  'collecte.github.lancement_echec': 'Collecte sur GitHub : lancement en échec',
  'envoi.confirmation.accordee': 'Envoi : geste sensible confirmé par un code',
  'envoi.confirmation.refusee': 'Envoi : geste sensible refusé, code non valide',
  'envoi.regles.delais': 'Délai entre deux campagnes changé',
  'envoi.brouillon.creer': 'Brouillon de campagne créé',
  'envoi.brouillon.etape': 'Brouillon de campagne modifié',
  'envoi.brouillon.code': 'Code de validation d’une campagne demandé',
  'envoi.brouillon.valider': 'Campagne validée par un code',
  'envoi.brouillon.annuler_validation': 'Validation d’une campagne annulée',
  'compte.invite': 'Compte : utilisateur invité',
  'compte.ferme': 'Compte : utilisateur retiré',
  'role.change': 'Compte : rôle d’un utilisateur changé',
  'sessions.fermees': 'Compte : sessions fermées',
  'envoi.liens.force': 'Envoi : lien signalé autorisé à la main pour une campagne',
  'envoi.liens.hote_suspendu': 'Envoi : site d’un lien sur liste noire, départs suspendus',
  'envoi.liens.hote_injoignable': 'Envoi : site d’un lien injoignable, départs en attente',
  'envoi.liens.hote_repris': 'Envoi : site d’un lien repris à la main',
  'envoi.campagne.contenu_refuse': 'Envoi : contenu refusé, départs d’une campagne retenus',
  'envoi.campagne.hote_injoignable': 'Envoi : campagne en attente d’un site qui ne répond pas',
  'envoi.campagne.export': 'Envoi : destinataires d’une campagne exportés',
  'company.tags_synced': 'Étiquettes synchronisées',
  'company.archived': 'Fiche archivée',
  'media.entreprise.rattachee': 'Médias rattachés à leur entreprise',
  'envoi.validation.valide': 'Envoi : message retenu par un anti-spam, validé à la main',
  'envoi.validation.reponse': 'Envoi : message pris pour un anti-spam, rendu aux réponses',
  'envoi.validation.abandonne': 'Envoi : message retenu par un anti-spam, abandonné',
  'envoi.recherche': 'Recherche d’un envoi par adresse',
  'envoi.conversation_coupee': 'Envoi : message reçu dans une conversation trop longue ou en boucle, début non relu',
  'company.relation.saisie': 'Relation saisie à la main',
  'company.presse_media_incertain_reparee': 'Fiche presse incertaine corrigée',
  'company.presse_provenance_levee': 'Marque de provenance presse retirée',
  'email.verified': 'Adresse e-mail vérifiée',
  'affaire.modifiee': 'Affaire modifiée',
  'contact.ajoute': 'Contact ajouté',
  'contact.modifie': 'Contact modifié',
  'contact.retire': 'Contact retiré (corbeille)',
  'contacts.import': 'Contacts importés',
  'relations_linkedin.importees': 'Relations LinkedIn importées',
  'relations_linkedin.rattachee': 'Relation LinkedIn rattachée à une entreprise',
  'relations_linkedin.meme_personne': 'Relation LinkedIn reconnue dans une fiche existante',
  'relations_linkedin.autre_personne': 'Relation LinkedIn distinguée d’une fiche du même nom',
  'relations_linkedin.retiree': 'Relation LinkedIn retirée',
  'relations_linkedin.exportees': 'Relations LinkedIn téléchargées',
  'contacts.export': 'Contacts exportés',
  'contacts.pris': 'Contact pris noté',
  'contacts.pris_annule': 'Contact pris annulé',
  'contact.restaure': 'Contact restauré',
  'liste_manuelle.creee': 'Liste créée',
  'liste_manuelle.modifiee': 'Liste modifiée',
  'liste_manuelle.corbeille': 'Liste mise à la corbeille',
  'liste_manuelle.restauree': 'Liste restaurée',
  'liste_manuelle.fiches_ajoutees': 'Fiches ajoutées à une liste',
  'liste_manuelle.fiches_retirees': 'Fiches retirées d’une liste',
  'liste_manuelle.import': 'Import dans une liste',
};

/** Requêtes de la console : [motif sur la route, verbe (ou * ), phrase]. */
const ROUTES: Array<[RegExp, string, string]> = [
  [/auth\/login$/, '*', 'Connexion'],
  [/auth\/logout$/, '*', 'Déconnexion'],
  [/auth\/password\/forgot$/, '*', 'Demande de réinitialisation du mot de passe'],
  [/auth\/password\/reset$/, '*', 'Mot de passe réinitialisé'],
  [/auth\/password$/, '*', 'Mot de passe modifié'],
  [/auth\/magic-link\/verify$/, '*', 'Connexion par lien'],
  [/auth\/magic-link$/, '*', 'Lien de connexion demandé'],
  [/(?:campaigns|collectes)\/\d+\/start$/, '*', 'Collecte démarrée'],
  [/(?:campaigns|collectes)\/\d+\/cancel$/, '*', 'Collecte annulée'],
  [/(?:campaigns|collectes)\/\d+\/pause$/, '*', 'Collecte mise en pause'],
  [/(?:campaigns|collectes)\/\d+\/resume$/, '*', 'Collecte reprise'],
  [/(?:campaigns|collectes)\/\d+\/archive$/, '*', 'Collecte archivée'],
  [/(?:campaigns|collectes)$/, 'POST', 'Collecte créée'],
  [/rgpd\/sans-contact\/\d+\/garder$/, '*', 'Fiche sans contact depuis 3 ans : gardée'],
  [/rgpd\/sans-contact\/\d+\/marquer$/, '*', 'Fiche sans contact depuis 3 ans : marquée à effacer'],
  [/rgpd\/sans-contact\/\d+\/effacer$/, '*', 'Fiche sans contact depuis 3 ans : demande d’effacement ouverte'],
  [/users$/, 'POST', 'Utilisateur invité'],
  [/users\/[^/]+$/, 'DELETE', 'Utilisateur retiré'],
  [/workspace$/, '*', 'Paramètres de l’espace modifiés'],
  [/audiences\/(preview|apercu-destinataires)$/, '*', 'Aperçu d’un segment'],
  [/audiences\/\d+\/refresh$/, '*', 'Mise à jour d’un segment demandée'],
  [/audiences$/, 'POST', 'Segment créé'],
  [/companies\/\d+\/enrich$/, '*', 'Enrichissement d’une fiche demandé'],
  [/companies$/, 'POST', 'Fiche entreprise créée'],
  [/companies\/\d+$/, 'PUT', 'Fiche entreprise modifiée'],
  [/companies\/\d+$/, 'DELETE', 'Fiche entreprise supprimée'],
  [/internal\/site-sync\/gdpr$/, '*', 'Effacement de données personnelles reçu du site'],
  [/internal\/site-sync$/, '*', 'Synchronisation avec le site'],
  [/internal\/email\//, '*', 'Retour d’envoi d’e-mail'],
  [/internal\/scraper-result$/, '*', 'Résultat de collecte reçu'],
];

const VERBES: Record<string, string> = {
  POST: 'Ajout',
  PUT: 'Modification',
  PATCH: 'Modification',
  DELETE: 'Suppression',
};

/**
 * La phrase d'une ligne du journal, ou `null` si la ligne n'est pas un
 * événement à montrer (progression d'un traitement en lot).
 */
export function libelleActivite(eventType?: string | null, path?: string | null): string | null {
  const type = typeof eventType === 'string' ? eventType.trim() : '';
  const route = typeof path === 'string' ? path.trim().replace(/^\/+/, '') : '';

  if (/_(LOT|PAQUET)$/.test(type)) return null;
  // `Object.hasOwn`, jamais `in` : « constructor » ou « __proto__ » sont
  // « dans » tout objet (hérités du prototype) et rendaient une fonction au
  // lieu d'une phrase.
  if (Object.hasOwn(EVENEMENTS, type)) return EVENEMENTS[type] ?? null;

  const verbeConnu = Object.hasOwn(VERBES, type);
  if (verbeConnu || type === 'GET') {
    for (const [motif, verbe, phrase] of ROUTES) {
      if ((verbe === '*' || verbe === type) && motif.test(route)) return phrase;
    }
    return verbeConnu ? `${VERBES[type]} dans la console` : 'Action dans la console';
  }

  // Un code INCONNU du dictionnaire ne s'affiche plus déguisé en phrase
  // (« Nouvel evenement », sans accents), mais il ne disparaît pas non plus :
  // un événement ne doit jamais sortir du fil sans bruit. La garde
  // `tests/lib/activite-codes-serveur.test.ts` exige une phrase pour chaque
  // code que le serveur écrit.
  return AUTRE_OPERATION;
}
