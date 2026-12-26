<?php

/*
|--------------------------------------------------------------------------
| ENVOI — palier 0, socle local
|--------------------------------------------------------------------------
| `reel_actif` est ÉTEINT par défaut : tant qu'il l'est, la passerelle locale
| refuse toute injection et ne tente aucune connexion. L'ouvrir est une
| décision d'exploitation (variable d'environnement), jamais une route d'API.
| `plafond_jour` : plafond dur d'injections par workspace et par jour ; au-delà,
| le message est reporté au lendemain.
*/

return [
    // filter_var : « non », « off », « faux », « 0 » => false (un simple (bool) les lisait true).
    // R09 : fenêtre (jours) dans laquelle la date d'un envoi de campagne peut être choisie (demain à +90 jours).
    'campagne_date_fenetre_jours' => 90,

    // Témoin de restauration et journal hors base : HORS de PostgreSQL, sur le volume `storage` commun à l'API, aux files et au planificateur.
    'hors_base_dossier' => storage_path('app/envoi-hors-base'),
    // Attente du verrou de ce journal, en secondes (bornée de 1 à 30 dans le code) : au-delà, le message n'est PAS envoyé.
    'journal_verrou_secondes' => (int) env('ENVOI_JOURNAL_VERROU_SECONDES', 5),

    'reel_actif' => filter_var(env('ENVOI_REEL_ACTIF', false), FILTER_VALIDATE_BOOLEAN) === true,
    // Bornés à [0, 300] en V0 (App\Envoi\PasserelleLocale::PLAFOND_MAX) : au-delà, injection refusée.
    'plafond_jour' => (int) env('ENVOI_PLAFOND_JOUR', 20),
    // Message d'information seul (art. 14 RGPD) aux personnes gardées 30 jours ou plus sans avoir été informées. Interrupteur PROPRE, faux par
    // défaut, EN PLUS de `reel_actif` et de la notice validée (config/notice.php) : docs/envoi/message-information.md.
    'information_active' => filter_var(env('ENVOI_INFORMATION_ACTIVE', false), FILTER_VALIDATE_BOOLEAN) === true,
    // L8-F12 — relève IMAP planifiée (`envoi:releve-imap`, chaque minute). Interrupteur PROPRE, faux par défaut, EN PLUS de
    // `reel_actif` (les deux doivent être vrais) : éteint, aucun lecteur IMAP n'est instancié, aucune connexion n'est tentée.
    'releve_actif' => filter_var(env('ENVOI_RELEVE_ACTIF', false), FILTER_VALIDATE_BOOLEAN) === true,
    // ENV-RELEVE-N — relève des boîtes FOURRE-TOUT : une par domaine d'envoi (30 au plus). Tout vient de l'environnement, jamais du dépôt :
    // `ENVOI_FOURRE_TOUT_ESPACE` = identifiant de l'espace, `ENVOI_FOURRE_TOUT_BOITES` = JSON {"domaine":"identifiant-de-boîte"}.
    // Les accès IMAP restent lus par `DepotAccesImap` (chiffrés) ; ici seul le lien domaine -> boîte. Éteinte comme la relève (mêmes drapeaux) ; planifiée seulement si l'espace est renseigné.
    'fourre_tout' => [
        'espace' => (string) env('ENVOI_FOURRE_TOUT_ESPACE', ''),
        'boites' => (array) (json_decode((string) env('ENVOI_FOURRE_TOUT_BOITES', '{}'), true) ?: []),
    ],
    // R16 — relève automatique des indésirables des témoins (`envoi:temoins-releve`). Interrupteur PROPRE, faux par défaut, EN PLUS
    // de `reel_actif` (les deux doivent être vrais) : éteint, aucun lecteur IMAP n'est instancié, aucune connexion n'est tentée.
    'temoins_releve_actif' => filter_var(env('ENVOI_TEMOINS_RELEVE_ACTIF', false), FILTER_VALIDATE_BOOLEAN) === true,
    // ENV-COURBE — palier maximal de chauffe par ressource, réglage du propriétaire. Défaut 300 = comportement actuel.
    // Borné à [300, 500] (domaine) et [300, 2500] (IP) par App\Envoi\Chauffe\PlafondsChauffe. Hypothèses à confirmer au banc.
    'chauffe_plafond_domaine_jour' => (int) env('ENVOI_CHAUFFE_PLAFOND_DOMAINE_JOUR', 300),
    'chauffe_plafond_ip_jour' => (int) env('ENVOI_CHAUFFE_PLAFOND_IP_JOUR', 300),
    // Plafond GLOBAL (tous espaces), en plus du plafond par espace.
    'plafond_global_jour' => (int) env('ENVOI_PLAFOND_GLOBAL_JOUR', 20),
    // Borne du plafond GLOBAL, distincte du plafond dur d'un espace (`plafond.dur_max`) : 300 par défaut, 5000 au plus (code).
    'plafond_global_borne' => (int) env('ENVOI_PLAFOND_GLOBAL_BORNE', 300),
    // Clé HMAC des empreintes de témoins. Jamais dans le dépôt : posée dans l'environnement.
    'cle_empreinte' => (string) env('ENVOI_CLE_EMPREINTE', ''),
    // Clé HMAC DÉDIÉE des empreintes de personnes du coffre de clés (32 caractères au moins ; jamais dans le dépôt, jamais APP_KEY).
    // Stable : la changer rend les clés existantes introuvables. Vide => le coffre refuse (fermé).
    'cle_empreinte_personnes' => (string) env('ENVOI_CLE_EMPREINTE_PERSONNES', ''),
    // R08 — clés HMAC des codes de validation de campagne : JSON {"version":"clé"} dans l'environnement, jamais dans le dépôt.
    // 32 caractères au moins par clé ; vide => aucun code émis ni accepté. `cle_codes_campagne_version` = clé active à l'émission
    // (les anciennes versions restent lues pour vérifier les codes encore vivants).
    'cles_codes_campagne' => (array) json_decode((string) env('ENVOI_CLES_CODES_CAMPAGNE', '{}'), true),
    'cle_codes_campagne_version' => (int) env('ENVOI_CLE_CODES_CAMPAGNE_VERSION', 1),
    // Clé HMAC des jetons de désinscription. Jamais dans le dépôt : posée dans l'environnement.
    // Vide => aucun jeton émis ni accepté (porte fermée).
    'cle_desinscription' => (string) env('ENVOI_CLE_DESINSCRIPTION', ''),
    // Durée de validité d'un lien de désinscription (jours).
    'desinscription_validite_jours' => (int) env('ENVOI_DESINSCRIPTION_VALIDITE_JOURS', 730),
    // Hôte des liens de désinscription, FIXÉ ici et jamais déduit de la requête : `app` ou `api` (le Caddy route
    // /desinscription/* vers l'API sur les deux). Adresses sans chemin, en https (http toléré hors production).
    'desinscription_hote' => (string) (env('ENVOI_DESINSCRIPTION_HOTE') ?: 'app'),
    'desinscription_hotes' => [
        'app' => (string) env('ENVOI_DESINSCRIPTION_URL_APP', ''),
        'api' => (string) env('ENVOI_DESINSCRIPTION_URL_API', ''),
    ],
    // ENV-L1-DESINSC — lien sur `<préfixe>.<domaine d'envoi>` (domaines de `envoi_domaines` seulement). Faux par défaut : lien
    // inchangé, aucun contrôle d'hôte. À allumer APRÈS les CNAME et le TLS. Ne plus changer le préfixe ensuite (liens envoyés).
    'desinscription_par_domaine' => filter_var(env('ENVOI_DESINSCRIPTION_PAR_DOMAINE', false), FILTER_VALIDATE_BOOLEAN) === true,
    'desinscription_prefixe' => (string) (env('ENVOI_DESINSCRIPTION_PREFIXE') ?: 'desinscription'),
    // Adresse de contact générique affichée sur la page de refus d'un lien expiré (facultative).
    'contact_desinscription' => (string) env('ENVOI_CONTACT_DESINSCRIPTION', ''),
    // ENV-L5B — contrôle des liens du message final. « avertir » (défaut) journalise seulement ; toute autre valeur BLOQUE.
    // `reel_actif` vrai BLOQUE aussi, quel que soit le mode (App\Envoi\Liens\GardeLiens::bloque).
    'liens' => [
        'mode' => (string) env('ENVOI_CONTROLE_LIENS', 'avertir'),
        'site_principal' => (string) (env('ENVOI_LIENS_SITE_PRINCIPAL') ?: 'axion-ia.com'),
        'hotes_listes' => array_values(array_filter(array_map('trim', explode(',', (string) env('ENVOI_LIENS_HOTES_LISTES', ''))))),
        'domaines_clients' => array_values(array_filter(array_map('trim', explode(',', (string) env('ENVOI_LIENS_DOMAINES_CLIENTS', ''))))),
        // Surveillance DBL et SURBL toutes les 15 minutes, et sonde HTTP horaire : deux interrupteurs, faux par défaut. Allumée, un hôte
        // sans résultat favorable récent fait ATTENDRE les messages (45 minutes pour les listes, 170 pour la sonde).
        'surveillance_active' => filter_var(env('ENVOI_LIENS_SURVEILLANCE_ACTIVE', false), FILTER_VALIDATE_BOOLEAN) === true,
        'sonde_active' => filter_var(env('ENVOI_LIENS_SONDE_ACTIVE', false), FILTER_VALIDATE_BOOLEAN) === true,
        // Échecs de suite avant « lien injoignable ».
        'sonde_echecs_max' => (int) env('ENVOI_LIENS_SONDE_ECHECS_MAX', 3),
    ],
    // Identifiants (UUID) des opérateurs plateforme, seuls à pouvoir forcer. Vide = personne.
    'operateurs_plateforme' => array_values(array_filter(array_map('trim', explode(',', (string) env('ENVOI_OPERATEURS_PLATEFORME', ''))))),
    // K1 — serveur d'envoi (ADR K0 D3/D7). TOUT vient de l'environnement ; jamais de fichier ni de secret dans le
    // dépôt. Un accès enregistré depuis le CRM (D7 bis, `envoi_serveurs_acces`) passe devant, pour SA source. Appels réels bloqués tant que `reel_actif` est faux.
    // Interrupteur PROPRE à K1 (faux par défaut), en plus de `reel_actif` : les deux doivent être vrais.
    'k1_actif' => filter_var(env('ENVOI_K1_ACTIF', false), FILTER_VALIDATE_BOOLEAN) === true,
    'serveur' => [
        // Une source n'a AUCUN repli global : URL et secret PROPRES à chaque source, sinon refus.
        'urls' => (array) json_decode((string) env('ENVOI_SERVEUR_URLS', '{}'), true),      // {"source":"https://…"}
        'secrets' => (array) json_decode((string) env('ENVOI_SERVEUR_SECRETS', '{}'), true), // {"source":"secret"}
        'cle_id' => (string) env('ENVOI_SERVEUR_CLE_ID', '1'),              // identifiant « k= » par défaut (pas un secret)
        'cles' => (array) json_decode((string) env('ENVOI_SERVEUR_CLE_IDS', '{}'), true),
        // EM-13 (D7 bis) — clé de chiffrement SÉPARÉE des accès enregistrés depuis le CRM : « base64: » + 32 octets, jamais APP_KEY.
        // Absente ou invalide => aucun enregistrement. La changer rend les accès enregistrés illisibles (appels refusés, à ressaisir).
        'acces_cle' => (string) env('ENVOI_SERVEUR_ACCES_CLE', ''),
        // TLS mutuel + AC privée : OBLIGATOIRES dès que `reel_actif` est vrai (refus sinon, aucun repli public).
        'ca_path' => (string) env('ENVOI_SERVEUR_CA_PATH', ''),             // AC privée épinglée (chemin)
        'client_cert_path' => (string) env('ENVOI_SERVEUR_CLIENT_CERT_PATH', ''),
        'client_key_path' => (string) env('ENVOI_SERVEUR_CLIENT_KEY_PATH', ''),
        'empreinte_cle' => (string) env('ENVOI_SERVEUR_EMPREINTE_CLE', ''),  // optionnel : « sha256//base64= » (épinglage)
        // Délais bornés à [1, 30] s par le client (jamais 0 = infini).
        'connect_timeout' => (int) env('ENVOI_SERVEUR_CONNECT_TIMEOUT', 5),
        'timeout' => (int) env('ENVOI_SERVEUR_TIMEOUT', 10),
        // Dérogation de TEST (valeur littérale, honorée SEULEMENT sous APP_ENV=testing).
        'tolere_transaction_englobante' => false,
    ],
    // Délai (minutes) avant nouvelle tentative après une réponse SMTP 4xx.
    'smtp_delai_4xx_minutes' => (int) env('ENVOI_SMTP_DELAI_4XX_MINUTES', 15),
    // Boîte SMTP bloquée par une ligne a_verifier : report d'attente espacé (minutes), jamais chaque minute.
    'smtp_delai_boite_bloquee_minutes' => (int) env('ENVOI_SMTP_DELAI_BOITE_BLOQUEE_MINUTES', 60),
    // Dérogations de TEST uniquement. Valeurs littérales (jamais lues dans l'environnement) et, de
    // toute façon, honorées SEULEMENT sous APP_ENV=testing : boucle locale 127.0.0.1 pour le faux
    // serveur SMTP, et injection dans la transaction englobante de RefreshDatabase.
    'smtp_boucle_tests' => false,
    'smtp_tolere_transaction_englobante' => false,
    // K12 — paramètres DNS par domaine d'envoi, posés dans l'environnement (jamais dans le dépôt) :
    // JSON {"domaine": {"selecteur": "...", "helo": "...", "ip": "..."}}.
    'dns' => [
        'domaines' => (array) (json_decode((string) env('ENVOI_DNS_DOMAINES', '{}'), true) ?: []),
    ],
    // K13 : surveillance des listes noires. Spamhaus refuse les résolveurs publics, et un conteneur ne voit
    // que le relais de Docker : le code interroge donc DIRECTEMENT le résolveur dédié donné ici, et lui seul.
    'listes_noires' => [
        // Adresse PRIVÉE ou LOCALE, « adresse » ou « adresse:port » (docs/envoi/resolveur-listes-noires.md).
        // Vide (défaut), publique ou relais Docker (127.0.0.11) : contrôle « non fiable », jamais vert.
        'resolveur' => trim((string) env('LISTES_NOIRES_RESOLVEUR', '')),
        // « Non fiable » sans interruption au-delà de ce délai : domaine/IP traité comme en pause (fail-closed).
        'non_fiable_bloque_apres_minutes' => (int) env('ENVOI_LISTES_NON_FIABLE_BLOQUE_APRES_MINUTES', 30),
        'zones_ip' => ['zen.spamhaus.org'],
        'zones_domaine' => ['dbl.spamhaus.org'],
        // « ip@uuid-workspace », séparés par des virgules.
        'ips' => array_values(array_filter(array_map('trim', explode(',', (string) env('ENVOI_LISTES_IPS', ''))))),
    ],
    // K15 — supervision. Interrupteur PROPRE (faux par défaut) en plus de `reel_actif` et `k1_actif` : tant que la
    // route `/v1/sante` n'existe pas côté passerelle, l'allumer mettrait les files en pause (homme mort).
    'sante' => [
        'actif' => filter_var(env('ENVOI_SANTE_ACTIF', false), FILTER_VALIDATE_BOOLEAN) === true,
        // Silence du serveur au-delà duquel : alerte critique + pause (homme mort, INF-025).
        'silence_minutes' => 15,
        // Silence au-delà duquel une alerte d'ATTENTION part déjà (tunnel coupé < 10 min, plan 33 K15) ; la pause reste à `silence_minutes`.
        'silence_alerte_minutes' => 10,
        // Marge (s) retranchée aux deux seuils de silence : le planificateur passe toutes les 5 min, au plus juste ±quelques secondes.
        // Sans marge, un passage à 9 min 59 s ferait attendre le suivant (+5 min) : alerte à 15 min au lieu de < 10 (ADR K0), pause à 20 min.
        'silence_marge_s' => 60,
        // Trou (s) entre deux relevés au-delà duquel la supervision a été interrompue (arrêt, interrupteur éteint) : le silence est recompté depuis la reprise.
        'supervision_trou_s' => 900,
        // Relève IMAP (vie du canal des retours) sans passage réussi depuis N h alors que des envois vieux de N h ont eu lieu : critique + pause.
        'retours_muets_heures' => 2,
        // Seuils chiffrés. file/horloge : strictement au-delà ; disque/mémoire : strictement en deçà ; certificat : jours restants ≤.
        'file_age_s' => ['attention' => 900, 'critique' => 3600],
        'disque_libre_pct' => ['attention' => 20, 'critique' => 10],
        'memoire_libre_pct' => ['attention' => 15, 'critique' => 7],
        'certificat_jours' => ['attention' => 30, 'renforce' => 14, 'critique' => 7], // ADR K0 : 30, 14 et 7 jours
        'horloge_ecart_s' => ['attention' => 60, 'critique' => 300],
        // Dernier contrôle DNS (K12, quotidien) plus vieux que ceci : attention.
        'dns_age_max_heures' => 36,
    ],
];
