/** Les mots du journal du CRM : une action, une fiche ou un détail n'y paraît jamais sous son code technique. */
export const ACTIONS: Record<string, string> = {
  connexion: 'Connexion',
  'sessions.fermees': 'Sessions fermées',
  'compte.invite': 'Compte invité',
  'compte.ferme': 'Compte fermé',
  'compte.appareil.retire': 'Appareil retiré d’un compte',
  'compte.codes_secours.regeneres': 'Codes de secours refaits',
  'compte.double_auth.methode': 'Double authentification changée',
  'compte.double_auth.secours.emis': 'Code de secours envoyé',
  'compte.double_auth.secours.utilise': 'Code de secours utilisé',
  'compte.double_auth.secours.reinscrit': 'Téléphone réinscrit après secours',
  'auth.code_courriel.verifie': 'Code reçu par e-mail accepté',
  'auth.code_courriel.refuse': 'Code reçu par e-mail refusé',
  'role.change': 'Rôle changé',
  'contact.ajoute': 'Contact ajouté',
  'contact.modifie': 'Contact modifié',
  'contact.retire': 'Contact retiré',
  'contact.restaure': 'Contact restauré',
  'contacts.import': 'Contacts importés',
  'contacts.export': 'Contacts exportés',
  'file_contact.reglages_modifies': 'Réglages de la file d’appels modifiés',
  'company.archived': 'Entreprise archivée',
  'company.relation.saisie': 'Relation avec l’entreprise modifiée',
  'company.tags_synced': 'Étiquettes de l’entreprise mises à jour',
  'company.presse_media_incertain_reparee': 'Fiche de presse corrigée',
  'company.presse_provenance_levee': 'Origine presse retirée d’une fiche',
  'email.verified': 'Adresse e-mail vérifiée',
  'liste_manuelle.creee': 'Liste créée',
  'liste_manuelle.modifiee': 'Liste modifiée',
  'liste_manuelle.corbeille': 'Liste mise à la corbeille',
  'liste_manuelle.restauree': 'Liste sortie de la corbeille',
  'liste_manuelle.fiches_ajoutees': 'Fiches ajoutées à une liste',
  'liste_manuelle.fiches_retirees': 'Fiches retirées d’une liste',
  'liste_manuelle.import': 'Fichier importé dans une liste',
  'audience.refreshed': 'Segment mis à jour',
  'audience.refresh.failed': 'Mise à jour d’un segment en échec',
  'media.entreprise.rattachee': 'Médias rattachés à leur entreprise',
  'collecte.github.lancement_demande': 'Collecte GitHub demandée',
  'collecte.github.lancement_accepte': 'Collecte GitHub lancée',
  'collecte.github.lancement_echec': 'Collecte GitHub non lancée',
  'envoi.brouillon.creer': 'Brouillon de campagne créé',
  'envoi.brouillon.etape': 'Brouillon de campagne modifié',
  'envoi.brouillon.code': 'Code de validation demandé',
  'envoi.brouillon.valider': 'Campagne validée',
  'envoi.brouillon.annuler_validation': 'Validation de campagne annulée',
  'envoi.reponse.envoyee': 'Réponse envoyée',
  'envoi.reponse.non_partie': 'Réponse non partie',
  'envoi.reponse.issue_inconnue': 'Réponse à l’issue inconnue',
  'envoi.validation.valide': 'Message retenu : validé à la main',
  'envoi.validation.abandonne': 'Message retenu : abandonné',
  'envoi.validation.reponse': 'Message retenu : c’était une réponse',
  'envoi.recherche': 'Recherche d’envoi',
  'envoi.conversation_coupee': 'Conversation coupée',
  'envoi.liens.force': 'Liens autorisés malgré l’alerte',
  'envoi.liens.hote_suspendu': 'Site cité suspendu',
  'envoi.liens.hote_injoignable': 'Site cité injoignable',
  'envoi.liens.hote_repris': 'Site cité repris',
  'envoi.dkim.code_demande': 'Signature des messages : code demandé',
  'envoi.dkim.demandee': 'Signature des messages demandée',
  'envoi.dkim.refusee': 'Signature des messages refusée',
  'envoi.dkim.creee': 'Signature des messages créée',
};

export const RESSOURCES: Record<string, string> = {
  user: 'Compte', workspace: 'Réglages', contact: 'Contact', contacts_import: 'Import de contacts', company: 'Entreprise', media: 'Média', liste_manuelle: 'Liste', audience: 'Segment',
  email: 'Adresse e-mail', collecte_github: 'Collecte GitHub', envoi_campagne: 'Campagne d’envoi', envoi_sequence: 'Séquence d’envoi', envoi_domaine: 'Domaine d’envoi',
  envoi_lien_hote: 'Site cité dans un message', envoi_recherche: 'Recherche d’envoi', envoi_validation: 'Message retenu par un anti-spam',
};

const DETAILS: Record<string, string> = {
  par: 'par', avant: 'avant', apres: 'après', champs: 'champs', methode: 'méthode', appareil: 'appareil', portee: 'portée', nom: 'nom', name: 'nom', motif: 'motif', raison: 'raison',
  total: 'total', lignes: 'lignes', lignes_lues: 'lignes lues', crees: 'créées', refusees: 'refusées', doublons: 'doublons', sans_provenance: 'sans provenance',
  rapprochees: 'rapprochées', rejetees: 'rejetées', introuvable: 'introuvables', introuvables: 'introuvables', format_inconnu: 'illisibles', ajout: 'ajout', ajoutes: 'ajoutées',
  reactives: 'remises', retires: 'retirées', first_name: 'prénom', last_name: 'nom', email: 'adresse e-mail', phone: 'téléphone', title: 'fonction', role: 'rôle', reouverture: 'compte rouvert', deja_presents: 'déjà présentes', presse_refusees: 'fiches de presse refusées', member_count: 'membres', failed_jobs: 'lots en échec',
};

/** Action sans nom connu : dite « Envoi » ou « Autre action », le code reste entre parenthèses pour qu'on puisse la chercher. */
export const nomAction = (code: string): string => ACTIONS[code] ?? `${code.startsWith('envoi.') ? 'Action d’envoi' : 'Autre action'} (${code})`;
export const nomRessource = (type: string): string => RESSOURCES[type] ?? 'Élément';
export const nomDetail = (cle: string): string => DETAILS[cle] ?? cle.replaceAll('_', ' ');
/** Clés de service, sans intérêt pour qui lit le journal. */
export const DETAILS_CACHES = new Set(['batch_id']);
