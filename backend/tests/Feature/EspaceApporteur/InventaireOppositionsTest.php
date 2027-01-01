<?php

/*
 * V4-03 — INVENTAIRE EXHAUSTIF, qui rougit si le schéma ou le code change sans être classé :
 *  (a) tout ce qui marque une opposition, un effacement ou une mise à l'écart ;
 *  (b) tout ce qui porte une coordonnée ou un lien, dans toute table reliée à une entreprise (company_id, entreprise_id, siren, siret)
 *      ou à une personne de l'entreprise (contact_id, personne_id, journalist_id).
 * Chaque entrée est LUE par l'annuaire (`lu(...)` cite le cas de `TableauxEspaceApporteur` qui le prouve), ou EXCLUE avec sa
 * raison (texte). Une entrée rouge se classe ici ; une entrée lue s'ajoute aussi au tableau.
 */

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

require_once __DIR__ . '/../../Support/TableauxEspaceApporteur.php';

uses(TestCase::class, RefreshDatabase::class);

const V403I_MARQUE = 'oppos|opt_?out|ecart|efface|retir|refus|exclu|deleted|anonym|desabon|unsub|suppr|archiv|masqu|bloqu|ferme|radi|diffusible|consent|accord|plainte|rebond|stop|demarch|interdit|joignab|statut|status|etat|motif|reason|raison|resultat|partenariat|stage';
const V403I_OPPOSITION = 'oppos|opt_?out|ecarte|_ecart|efface|desabon|unsub|anonym|retrait|demarcher|(^|_)dnc|refus|stop|plainte|bloqu|masqu|blacklist';
const V403I_COORDONNEE = 'mail|phone|tel(_|$)|telephone|mobile|fax|url|web|site|link|lien|slug|social|twitter|facebook|hash|empreinte|domain|adress|contact|payload|coordonnee|canal';

/** @return array{lu: list<string>} */
function lu(string ...$cas): array
{
    return ['lu' => array_values($cas)];
}

/** Filtre de la fiche elle-même, en SQL : prouvé par `ApiAnnuaireTest`. */
const V403I_FILTRE = 'lue : filtre `Annuaire::PRESENTABLE`, prouvé par ApiAnnuaireTest';

/** @return array<string, string|array{lu: list<string>}> « table.colonne » => preuve ou raison */
function v403iMarques(): array
{
    $corbeille = 'corbeille seule : la console y range aussi les doublons. La ligne est lue quand même, avec ses coordonnées et ses marques';
    $preuve = 'preuve d’accord, pas un refus';
    $technique = 'état technique de la coordonnée, pas un refus de la personne';
    $commercial = 'suite commerciale décidée ou notée par nous, pas une opposition';

    $vide = 'table qu’aucun code n’alimente (gardé plus bas)';

    return [
        'abonnements.statut' => lu('personne désabonnée'), 'abonnements.desabonne_at' => 'toujours écrite avec statut = « desabonne »', 'abonnements.motif_desabonnement' => 'idem',
        'abonnements.consent_at' => $preuve, 'abonnements.consent_text_ref' => $preuve, 'abonnements.consent_version' => $preuve,
        'email_sends.status' => $vide, 'email_threads.status' => $vide, 'linkedin_invitations.status' => $vide, 'linkedin_messages.status' => $vide, 'linkedin_sequence_runs.status' => $vide,
        'envoi_reponses_classements.classement' => lu('contact d’une réponse classée STOP'),
        'personne_origines_archive.archive_le' => 'date de rangement d’une page visitée', 'personne_origines_archive.masque_le' => 'commentaire de page masqué à l’écran, pas la personne',
        'companies.deleted_at' => V403I_FILTRE,
        'companies.archive_reason' => V403I_FILTRE,
        'companies.insee_ferme_le' => V403I_FILTRE,
        'companies.insee_non_diffusible_le' => V403I_FILTRE,
        'companies.consent_at' => $preuve, 'companies.consent_text_ref' => $preuve, 'companies.consent_version' => $preuve,
        'companies.joignabilite' => 'calculée depuis opt_out et email_suppressions, tous deux lus en direct ; elle peut être périmée',
        'companies.lifecycle_stage' => $commercial, 'companies.prospection_status' => $technique, 'companies.website_status' => $technique,
        'contacts.deleted_at' => $corbeille,
        'contacts.consent_at' => $preuve, 'contacts.consent_text_ref' => $preuve, 'contacts.consent_version' => $preuve,
        'contacts.joignabilite' => 'calculée depuis opt_out et email_suppressions, tous deux lus en direct ; elle peut être périmée',
        'contacts.email_status' => $technique,
        'deals.derniere_tentative_resultat' => $commercial, 'deals.lost_reason_id' => $commercial, 'deals.raison_perte' => $commercial, 'deals.stage_id' => $commercial, 'deals.status' => $commercial,
        'entreprises_ne_pas_demarcher.siren' => 'lue : `NePasDemarcher::exclues`, prouvé par ApiAnnuaireTest',
        'envoi_inscriptions.motif_arret' => lu('envoi arrêté pour opposition', 'envoi arrêté par la garde d’opposition', 'contact inscrit par une autre fiche, envoi arrêté pour opposition', 'personne inscrite à un envoi, arrêté pour opposition'),
        'envoi_inscriptions.statut' => 'dit seulement que l’envoi est arrêté ; la raison est dans motif_arret, lue',
        'envoi_inscriptions_evenements.evenement' => lu('réponse STOP à un envoi', 'contact inscrit par une autre fiche, réponse STOP'),
        'federations.partenariat' => $commercial, 'federations.partenariat_note' => $commercial, 'federations.partenariat_relance_at' => $commercial,
        'health_practitioners.deleted_at' => $corbeille . ' ; l’effacement inscrit aussi l’adresse et le numéro à opt_out',
        'journalists.deleted_at' => $corbeille,
        'journalists.opt_out' => lu('journaliste opposé', 'journaliste du média opposé', 'journaliste du média relié par le SIREN', 'journaliste opposé, relié par son contact'),
        'listes_manuelles_membres.retire_le' => 'sortie d’une liste de travail, sans effet sur la personne', 'listes_manuelles_membres.retire_par' => 'auteur de cette sortie',
        'media.deleted_at' => $corbeille, 'media.enrich_status' => $technique, 'media.website_status' => $technique,
        'personnes.opposition_at' => lu('personne opposée', 'personne opposée, reliée par son contact', 'personne opposée, même clé qu’un contact'),
        'personnes.opposition_motif' => 'toujours écrite avec opposition_at, lue',
        'personnes.accords_at' => $preuve,
        'personnes.consentements' => lu('personne, dernier accord retiré'),
        'pl_prospects.etat' => '« ecarte » est aussi un tri humain ; le geste d’opposition inscrit le profil au registre LinkedIn dans la même transaction, et ce profil est jugé',
        'relations_linkedin.etat' => 'relation en attente, pas encore une personne du CRM ; « retiree » suit une inscription au registre LinkedIn, lu',
        'reseau_apporteur_historique.etat' => 'état d’un apporteur, pas d’une entreprise de l’annuaire',
        'reseau_enrichissements.statut' => lu('transmission d’un apporteur opposée', 'transmission d’un apporteur effacée'),
        'scraper_runs.status' => $technique,
    ];
}

/** @return array<string, string|array{lu: list<string>}> hors des tables reliées : registres et marques de personnes */
function v403iRegistres(): array
{
    $candidat = 'candidat à un emploi : aucun lien avec une entreprise ; son adresse opposée est dans opt_out, portée « vivier », que l’annuaire ne lit pas';
    $jamaisEcrite = 'table qu’aucun code n’alimente (gardé ci-dessous) ; opt_out et email_suppressions la remplacent';
    $registre = 'lue : cherchée par toutes les coordonnées';
    $annexe = 'annexe d’un registre lu : ';
    $compteur = 'nombre de plaintes par jour ou par domaine d’envoi, sans personne';
    $contenu = 'texte d’un de nos envois masqué à l’écran';

    return [
        'reseau_effacements' => 'empreintes d’apporteurs effacés, sans lien avec une entreprise ; le même effacement inscrit l’adresse à opt_out, lue',
        'reseau_apporteurs.efface_le' => 'effacement du nom d’un apporteur, pas d’une entreprise ; son adresse est inscrite à opt_out, lue',
        'media_podcasts.contacts_effaces_le' => 'date où les contacts publiés d’un podcast ont été vidés : la même demande inscrit l’adresse à opt_out, lue ; un podcast n’est jamais proposé à un apporteur',
        'opt_out' => lu('opt_out business', 'opt_out lettre', 'opt_out réseau', 'opt_out téléphone en clair', 'opt_out téléphone en empreinte'),
        'email_suppressions' => lu('liste de suppression'),
        'rgpd_requests' => lu('demande RGPD', 'demande d’effacement'),
        'envoi_oppositions' => lu('désinscription d’un envoi', 'contact désinscrit d’un envoi, adresse changée depuis'),
        'envoi_oppositions_registre' => lu('registre, adresse', 'registre, domaine', 'registre, téléphone', 'registre, téléphone, ancien format'),
        'envoi_oppositions_linkedin' => lu('registre LinkedIn'),
        'envoi_oppositions_imports' => $annexe . 'journal des imports, sans ligne de personne',
        'envoi_retraits_demandes' => $annexe . 'file technique ouverte par une opposition déjà enregistrée dans envoi_oppositions ou au registre',
        'commerciaux_collectes_oppositions' => lu('commerciaux, adresse', 'commerciaux, téléphone', 'commerciaux, url d’un site', 'commerciaux, url d’un site, autre écriture', 'commerciaux, url d’un profil', 'commerciaux, url d’un profil, autre écriture'),
        'commerciaux_collectes_oppositions_canaux' => lu('commercial, e-mail fermé', 'commercial, appel fermé', 'commercial, SMS fermé, ancien numéro', 'commercial, page, un canal fermé'),
        'commerciaux_collectes.oppose_le' => $registre . ' ; la base l’inscrit au registre durable, et `OppositionParCanal::personnes` ferme tous ses canaux',
        'commerciaux_collectes.efface_le' => $registre . ' ; idem',
        'entreprises_ne_pas_demarcher' => 'lue : `NePasDemarcher::exclues`, prouvé par ApiAnnuaireTest',
        'contacts_retires' => 'lue : masque le nom, l’enseigne et le site de l’entreprise, sans écarter la fiche (écrite aussi par des suppressions techniques) ; prouvé par TableauNomsEtOppositionsTest',
        'envoi_chauffe_jours.plaintes' => $compteur, 'envoi_reputation_constats.taux_plaintes' => $compteur, 'envoi_messages.refus' => 'refus technique d’un serveur de courrier, pas de la personne',
        'envoi_contenus_envoyes.masque_le' => $contenu, 'envoi_contenus_envoyes.masque_motif' => $contenu, 'envoi_contenus_envoyes.masque_par' => $contenu,
        'envoi_serveurs.tirage_bloque_le' => 'état d’un de nos serveurs', 'envoi_serveurs.tirage_bloque_motif' => 'idem',
        'contacts_retires_cle' => 'clé secrète de l’empreinte ci-dessus',
        'propositions_champs.effacee_le' => 'valeur proposée par un tiers, jamais posée sur la fiche ; acceptée, elle devient une colonne lue',
        'propositions_champs_ecartees' => 'idem ; l’effacement qui l’écarte inscrit l’adresse et le numéro à opt_out',
        'unsubscribes' => $jamaisEcrite, 'dnc_entries' => $jamaisEcrite, 'dnc_lists' => $jamaisEcrite,
        'candidates.opt_out' => $candidat, 'candidates.opt_out_at' => $candidat, 'candidates.anonymized_at' => $candidat,
    ];
}

/** @return array<string, string|array{lu: list<string>}> « table.colonne » => canal du tableau, ou raison */
function v403iCoordonnees(): array
{
    $cle = 'clé de liaison, suivie ou sans coordonnée à elle';
    $mesure = 'qualité, date ou méthode de la coordonnée voisine, pas une coordonnée';
    $origine = 'nom de la source de chaque champ, sans valeur';
    $notreSite = 'pages de notre propre site visitées par la personne, pas une coordonnée à elle';
    $trace = 'trace technique d’une collecte : rien n’en est affiché, et ce qui en est retenu est écrit sur la fiche';

    $vide = 'table qu’aucun code n’alimente (gardé plus bas)';

    return [
        'abonnements.canal' => 'canal de NOTRE lettre', 'abonnements.source_slug' => $notreSite, 'abonnements.identifiants_externes' => 'numéros chez un prestataire, toujours vides',
        'activities.contact_id' => $cle, 'activities.payload' => 'journal des échanges : ce que la personne y a laissé est écrit aussi sur sa ligne `contacts` ou `personnes`, lue, et son opposition au registre',
        'contacts_provenances_tiers.contact_id' => $cle,
        'crm_notes.contact_id' => $vide, 'crm_tasks.contact_id' => $vide, 'email_sends.contact_id' => $vide, 'email_threads.contact_id' => $vide,
        'linkedin_invitations.contact_id' => $vide, 'linkedin_messages.contact_id' => $vide, 'linkedin_sequence_runs.contact_id' => $vide,
        'envoi_liens_desinscription.contact_id' => $cle, 'envoi_liens_desinscription.empreinte_adresse' => lu('email : contact, ancien lien de désinscription, empreinte seule'),
        'envoi_reponses_classements.contact_id' => $cle,
        'fusions_empreintes.contact_id' => $cle, 'fusions_empreintes.empreinte' => 'empreinte d’une valeur remplacée par une fusion, illisible par le rôle applicatif',
        'personne_origines_archive.origine' => $notreSite,
        'relations_linkedin.contact_id' => $cle,
        'relations_linkedin.profil_empreinte' => 'empreinte d’un profil en attente, jamais affichée ; le lien posé sur la fiche `contacts` est jugé là-bas',
        'audience_members.contact_id' => $cle,
        'companies.email_generic' => lu('email : email_generic'), 'companies.phone' => lu('telephone : phone'), 'companies.website' => lu('site : website', 'linkedin : website'),
        'companies.linkedin_url' => lu('linkedin : linkedin_url'),
        'companies.signals' => lu('email : contact_channels.emails', 'email : contact_channels.details', 'telephone : contact_channels.phones', 'site : contact_channels.sites', 'linkedin : contact_channels.linkedin', 'site : legal.siteweb', 'site : contact_form_url', 'email : signals, ailleurs', 'telephone : signals, ailleurs', 'site : signals, dans une phrase', 'linkedin : signals, dans une phrase'),
        'companies.metadata' => lu('email : metadata, ailleurs', 'telephone : metadata, ailleurs', 'site : metadata, site de l’entreprise', 'linkedin : metadata, ailleurs'),
        'companies.best_email_confidence' => $mesure, 'companies.website_checked_at' => $mesure, 'companies.website_method' => $mesure, 'companies.website_revalidated_at' => $mesure, 'companies.website_status' => $mesure,
        'companies.console_client_ref' => 'identifiant de notre console, sans coordonnée',
        'companies.field_origins' => $origine, 'companies.field_origins_at' => $origine,
        'contacts.email' => lu('email : contact', 'email : contact d’une affaire'), 'contacts.phone' => lu('telephone : contact', 'telephone : contact d’une affaire'),
        'contacts.linkedin_url' => lu('linkedin : contact', 'linkedin : contact d’une affaire'), 'contacts.twitter_url' => lu('site : contact, twitter_url'),
        'contacts.metadata' => lu('email : contact, metadata', 'telephone : contact, metadata', 'site : contact, metadata', 'linkedin : contact, metadata'),
        'contacts.sources' => lu('email : contact, sources', 'telephone : contact, sources', 'site : contact, sources', 'linkedin : contact, sources'),
        'contacts.normalized_hash' => 'empreinte du nom, pas d’une coordonnée',
        'contacts.email_confidence' => $mesure, 'contacts.email_pattern' => $mesure, 'contacts.email_score' => $mesure, 'contacts.email_status' => $mesure,
        'contacts.field_origins' => $origine, 'contacts.field_origins_at' => $origine,
        'deals.derniere_tentative_canal' => $mesure, 'deals.nb_tentatives_contact' => $mesure, 'deals.primary_contact_id' => $cle,
        'entreprises_ne_pas_demarcher.empreinte' => 'empreinte du message reçu, pour refuser un rejeu',
        'envoi_inscriptions.empreinte_adresse' => lu('email : inscription à un envoi, empreinte seule', 'email : contact inscrit par une autre fiche, empreinte seule', 'email : contact d’une affaire inscrit ailleurs, empreinte seule', 'email : personne inscrite à un envoi, empreinte seule'),
        'envoi_inscriptions.contact_id' => $cle, 'envoi_inscriptions.version_figee' => 'copie de nos textes d’envoi',
        'envoi_inscriptions_evenements.empreinte_adresse' => 'même adresse que son inscription, lue ; ses STOP sont cherchés comme un registre',
        'envoi_registre_envois.contact_id' => $cle, 'envoi_registre_envois.empreinte_destinataire' => 'empreinte à clé d’un envoi passé, sans registre d’opposition comparable ; l’adresse est celle d’une inscription ou d’un contact, lus',
        'federations.contactabilite' => $mesure,
        'health_practitioners.email' => lu('email : professionnel de santé'), 'health_practitioners.phone' => lu('telephone : professionnel de santé'),
        'journalists.email' => lu('email : journaliste'), 'journalists.phone' => lu('telephone : journaliste'), 'journalists.linkedin_slug' => lu('linkedin : journaliste'), 'journalists.source_url' => lu('site : journaliste, source_url'),
        'journalists.socials' => lu('email : journaliste, socials', 'telephone : journaliste, socials', 'site : journaliste, socials', 'linkedin : journaliste, socials', 'email : journaliste du média, socials'),
        'journalists.contact_id' => $cle, 'journalists.lien_linkedin' => 'état de la relation (« connecte »…), sans adresse', 'journalists.lien_linkedin_le' => 'sa date', 'journalists.lien_linkedin_verifie_le' => 'sa date',
        'liste_trois_ans.contact_id' => $cle, 'liste_trois_ans.dernier_contact_le' => 'date du dernier échange, recopiée pour trier la liste ; ni adresse ni opposition',
        'listes_manuelles_membres.contact_id' => $cle,
        'media.email' => lu('email : média'), 'media.phone' => lu('telephone : média'), 'media.website' => lu('site : média'),
        'media.socials' => lu('email : média, socials', 'telephone : média, socials', 'site : média, socials', 'linkedin : média, socials', 'email : média, socials.contact_channels', 'email : média relié par le SIREN'),
        'media.email_confidence' => $mesure, 'media.website_checked_at' => $mesure, 'media.website_method' => $mesure, 'media.website_status' => $mesure,
        'personnes.email' => lu('email : personne'), 'personnes.email_hash' => lu('email : personne, empreinte seule'), 'personnes.phone' => lu('telephone : personne'),
        'personnes.contact_id' => $cle, 'personnes.email_nature' => $mesure, 'personnes.field_origins' => $origine,
        'personnes.guides_recus' => $notreSite, 'personnes.origine_contenu' => $notreSite, 'personnes.origines' => $notreSite,
        'personnes.consentements' => 'nature, date et source d’un accord ; lue comme marque',
        'pl_prospects.linkedin_slug' => lu('linkedin : prospect LinkedIn, par le SIREN'), 'pl_prospects.contact_id' => $cle,
        'reseau_enrichissements.charge' => lu('email : transmission d’un apporteur', 'telephone : transmission d’un apporteur', 'site : transmission d’un apporteur', 'linkedin : transmission d’un apporteur'),
        'reseau_enrichissements.candidats' => 'AUTRES fiches ressemblantes, proposées à l’arbitrage', 'reseau_enrichissements.cible_contact_id' => $cle,
        'scraper_runs.payload_path' => $trace, 'scraper_runs.request_payload' => $trace, 'scraper_runs.response_payload' => $trace,
    ];
}

/** @return array<string, string|array{lu: list<string>}> clés d'opposition écrites ou lues DANS un JSON de fiche, de contact ou de personne */
function v403iClesJson(): array
{
    return [
        'mis_a_l_ecart_le' => lu('contact mis à l’écart', 'contact d’une affaire', 'contact d’une personne rattachée', 'contact d’un journaliste', 'contact d’un journaliste du média'),
        'opposition_presse_le' => lu('contact, opposition presse'),
        'telephone_ecarte_le' => lu('contact, téléphone mis à l’écart'),
        'demande_effacement' => lu('contact, demande d’effacement'),
        'retire_console_le' => 'rangement par la console, réversible : le tableau des marques prouve qu’il n’écarte pas', 'retire_console_par' => 'son auteur',
        'ecartee_motif' => 'fiche fermée, posée avec companies.deleted_at, filtré', 'ecartee_le' => 'sa date', 'ecartee_instant' => 'son instant',
        'mise_a_l_ecart' => 'dans rgpd_requests, table lue', 'opposition' => 'champ reçu du site, écrit dans personnes.opposition_at, lue', 'exclure_deja_recus' => 'réglage d’une campagne', 'exclure_campagnes' => 'réglage d’une campagne', 'plaintes_jour' => 'compteur d’une journée d’envoi',
    ];
}

/** @return list<string> tables ordinaires reliées à une entreprise, ou à une personne de l'entreprise */
function v403iTablesReliees(): array
{
    return array_values(array_map(static fn (stdClass $l): string => $l->t, DB::select("SELECT DISTINCT c.table_name AS t FROM information_schema.columns c JOIN information_schema.tables t USING (table_schema, table_name)
        WHERE c.table_schema = 'public' AND t.table_type = 'BASE TABLE' AND (c.column_name ~ '(company|entreprise|contact|personne|journalist|journaliste)_id\$' OR c.column_name IN ('siren', 'siret')) ORDER BY 1")));
}

/** @return list<string> « table.colonne » */
function v403iColonnes(string $motif, bool $json, bool $reliees): array
{
    $lignes = DB::select("SELECT c.table_name AS t, c.column_name AS c FROM information_schema.columns c JOIN information_schema.tables t USING (table_schema, table_name)
        WHERE c.table_schema = 'public' AND t.table_type = 'BASE TABLE' AND (c.column_name ~* ?" . ($json ? " OR c.data_type IN ('json', 'jsonb')" : '') . ') ORDER BY 1, 2', [$motif]);
    $tables = v403iTablesReliees();

    return array_values(array_map(static fn (stdClass $l): string => "{$l->t}.{$l->c}", array_filter($lignes, static fn (stdClass $l): bool => in_array($l->t, $tables, true) === $reliees)));
}

/** @param list<string> $trouvees @param list<string> $classees */
function v403iNonClassees(array $trouvees, array $classees): array
{
    return array_values(array_diff($trouvees, $classees));
}

test('V4-03 — inventaire (a) : toute colonne qui peut marquer une opposition, dans une table reliée, est classée', function () {
    $trouvees = v403iColonnes(V403I_MARQUE, false, true);
    expect(v403iNonClassees($trouvees, array_keys(v403iMarques())))->toBe([])
        // Et rien de périmé : une colonne classée existe encore.
        ->and(array_values(array_filter(array_keys(v403iMarques()), static fn (string $c): bool => DB::table('information_schema.columns')->where('table_schema', 'public')->whereRaw("table_name || '.' || column_name = ?", [$c])->doesntExist())))->toBe([]);
});

test('V4-03 — inventaire (a) : tout registre et toute marque d’opposition, dans les autres tables, est classé', function () {
    $tables = array_column(DB::select("SELECT table_name AS t FROM information_schema.tables WHERE table_schema = 'public' AND table_type = 'BASE TABLE' AND table_name ~* ? ORDER BY 1", [V403I_OPPOSITION . '|suppress|retire|rgpd_req']), 't');
    $classes = array_keys(v403iRegistres());
    $colonnes = array_values(array_filter(v403iColonnes(V403I_OPPOSITION, false, false), static fn (string $c): bool => ! in_array(explode('.', $c)[0], $classes, true)));
    expect(v403iNonClassees($tables, $classes))->toBe([])->and(v403iNonClassees($colonnes, $classes))->toBe([]);
});

test('V4-03 — inventaire (b) : toute coordonnée, tout lien et tout JSON d’une table reliée est classé', function () {
    $trouvees = v403iColonnes(V403I_COORDONNEE, true, true);
    $classees = array_keys(v403iCoordonnees());
    expect(v403iNonClassees($trouvees, $classees))->toBe([])->and(v403iNonClassees($classees, $trouvees))->toBe([]);
});

test('V4-03 — inventaire : une colonne nouvelle fait rougir la garde', function (string $ajout, string $motif, bool $json, bool $reliees, string $attendue) {
    DB::statement($ajout);
    $classees = [...array_keys(v403iMarques()), ...array_keys(v403iCoordonnees()), ...array_keys(v403iRegistres())];
    expect(v403iNonClassees(v403iColonnes($motif, $json, $reliees), $classees))->toContain($attendue);
})->with([
    'marque' => ['ALTER TABLE health_practitioners ADD COLUMN oppose_le DATE', V403I_MARQUE, false, true, 'health_practitioners.oppose_le'],
    'coordonnée' => ['ALTER TABLE companies ADD COLUMN mobile TEXT', V403I_COORDONNEE, true, true, 'companies.mobile'],
    'JSON sans nom parlant' => ['ALTER TABLE media ADD COLUMN divers JSONB', V403I_COORDONNEE, true, true, 'media.divers'],
    'table nouvelle reliée par le SIREN' => ['CREATE TABLE fictive (siren CHAR(9), courriel_email TEXT)', V403I_COORDONNEE, true, true, 'fictive.courriel_email'],
    'marque hors des tables reliées' => ['ALTER TABLE tags ADD COLUMN opposition_le DATE', V403I_OPPOSITION, false, false, 'tags.opposition_le'],
    'refus' => ['ALTER TABLE tags ADD COLUMN refus_le DATE', V403I_OPPOSITION, false, false, 'tags.refus_le'],
    'stop' => ['ALTER TABLE tags ADD COLUMN stop_le DATE', V403I_OPPOSITION, false, false, 'tags.stop_le'],
    'plainte' => ['ALTER TABLE tags ADD COLUMN plainte_le DATE', V403I_OPPOSITION, false, false, 'tags.plainte_le'],
    'blocage' => ['ALTER TABLE tags ADD COLUMN bloque BOOLEAN', V403I_OPPOSITION, false, false, 'tags.bloque'],
    'masquage' => ['ALTER TABLE tags ADD COLUMN masque BOOLEAN', V403I_OPPOSITION, false, false, 'tags.masque'],
    'liste noire' => ['ALTER TABLE tags ADD COLUMN blacklisted BOOLEAN', V403I_OPPOSITION, false, false, 'tags.blacklisted'],
    'table reliée par contact_id' => ['ALTER TABLE activities ADD COLUMN opposition_le DATE', V403I_MARQUE, false, true, 'activities.opposition_le'],
    'table nouvelle reliée par personne_id' => ['CREATE TABLE fictive (personne_id BIGINT, refus_le DATE)', V403I_MARQUE, false, true, 'fictive.refus_le'],
    'table nouvelle reliée par journalist_id' => ['CREATE TABLE fictive (journalist_id BIGINT, courriel_email TEXT)', V403I_COORDONNEE, true, true, 'fictive.courriel_email'],
]);

/** @return list<string> clés d'un JSON de fiche ou de personne que le code écrit ou interroge, et qui parlent d'opposition */
function v403iClesDuCode(string $php): array
{
    $cles = [];
    $json = '(?:metadata|meta|signals|socials|attributes|consentements|channels|canaux)';
    preg_match_all('/\b' . $json . '\b\)?\s*(?:->>?|\?\??|\[)\s*[\'"](\w+)[\'"]/i', $php, $m);
    array_push($cles, ...$m[1]);
    preg_match_all('/(?:array_key_exists|jsonb_exists)\((?:[^()\'"]|\([^()]*\)|\'\{\}\')*[\'"](\w+)[\'"]/i', $php, $m);
    array_push($cles, ...$m[1]);
    preg_match_all('/jsonb_build_object\((.{0,400})/is', $php, $m);
    foreach ($m[1] as $suite) {
        preg_match_all('/\'(\w+)\'\s*,/', $suite, $n);
        array_push($cles, ...$n[1]);
    }
    preg_match_all('/[\'"](?:metadata|signals|socials|attributes)[\'"]\s*=>\s*(?:json_encode\()?\[(.{0,600})|\$(?:meta|metadata|signals|socials)\s*=\s*(?:json_encode\()?\[(.{0,600})/is', $php, $m);
    foreach ([...$m[1], ...$m[2]] as $suite) {
        preg_match_all('/[\'"](\w+)[\'"]\s*=>/', explode('];', $suite)[0], $n);
        array_push($cles, ...$n[1]);
    }

    return array_values(array_unique(array_filter($cles, static fn (string $c): bool => preg_match('/oppos|opt_?out|ecart|efface|retir|retrait|refus|desabon|anonym|masqu|stop|demarch|exclu|plainte|bloqu|blacklist/i', $c) === 1)));
}

test('V4-03 — inventaire (a) : toute clé JSON d’opposition écrite ou lue par le code est classée', function () {
    $cles = [];
    foreach ([app_path(), database_path('migrations')] as $dossier) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dossier, FilesystemIterator::SKIP_DOTS)) as $f) {
            if ($f->getExtension() === 'php') {
                foreach (v403iClesDuCode((string) file_get_contents($f->getPathname())) as $cle) {
                    $cles[$cle] = $f->getFilename();
                }
            }
        }
    }
    expect(array_diff_key($cles, v403iClesJson()))->toBe([])->and($cles)->toHaveKeys(['mis_a_l_ecart_le', 'opposition_presse_le', 'retire_console_le', 'ecartee_motif']);
    // La garde voit une clé nouvelle, quelle que soit la façon de l'écrire.
    foreach (["\$meta['oppose_par'] = 1;", "metadata->>'oppose_par'", "jsonb_build_object('le', now(), 'oppose_par', 1)", "'metadata' => json_encode(['a' => 1, 'oppose_par' => 1])", "array_key_exists('oppose_par', \$meta)"] as $code) {
        expect(v403iClesDuCode($code))->toBe(['oppose_par']);
    }
    foreach (['refus_le', 'stop_le', 'plainte_le', 'bloque_le', 'masque_le', 'blacklist'] as $cle) {
        expect(v403iClesDuCode("\$meta['{$cle}'] = 1;"))->toBe([$cle]);
    }
});

test('V4-03 — inventaire : chaque entrée « lue » cite un cas du tableau qui la prouve, chaque exclusion a sa raison', function () {
    $cas = [...array_keys(v403tMarques()), ...array_keys(v403tRegistres()), ...array_keys(v403tCanaux())];
    $cites = [];
    foreach ([v403iMarques(), v403iRegistres(), v403iCoordonnees(), v403iClesJson()] as $liste) {
        foreach ($liste as $entree => $preuve) {
            expect(is_array($preuve) ? $preuve['lu'] !== [] : trim($preuve) !== '')->toBeTrue($entree);
            array_push($cites, ...(is_array($preuve) ? $preuve['lu'] : []));
        }
    }
    expect(array_values(array_diff($cites, $cas)))->toBe([]);
});

test('V4-03 — inventaire : les tables exclues parce que jamais alimentées ne le sont toujours pas', function () {
    $vides = 'unsubscribes|dnc_entries|dnc_lists|crm_notes|crm_tasks|email_sends|email_threads|linkedin_invitations|linkedin_messages|linkedin_sequence_runs';
    $ecritures = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path(), FilesystemIterator::SKIP_DOTS)) as $f) {
        if (preg_match('/table\([\'"](' . $vides . ')[\'"]\)(?:(?!;).)*->\s*(insert|update|upsert)|INSERT\s+INTO\s+(' . $vides . ')/is', (string) file_get_contents($f->getPathname())) === 1) {
            $ecritures[] = $f->getFilename();
        }
    }
    expect($ecritures)->toBe([]);
});
