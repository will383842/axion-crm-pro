<?php

declare(strict_types=1);

namespace Passerelle;

/** Traitement d'une requête : authentification, rejeu, routage. Aucune route hors contrat. */
final class Passerelle
{
    public const FENETRE_HORODATAGE = 300;

    public const REJEU_EVENEMENTS = 72 * 3600;

    public const TAILLE_MAX_CORPS = 65536;

    /** Plafond AVANT authentification pour le seul chemin /v1/injections (message ≤ 1 Mio en base64 + JSON). */
    public const TAILLE_MAX_INJECTION_BRUTE = 1_500_000;

    public const LIMITE_EVENEMENTS = 500;

    /** Cibles d'un retrait (contrat v3) : 1 à CIBLES_MAX identifiants d'injection distincts. */
    public const CIBLES_MAX = 100;

    /** Commandes autorisées : les noms de K1 (ClientServeurEnvoiHmac::COMMANDES_AUTORISEES). Le reste est refusé. */
    private const OPERATIONS = ['pause', 'reprise', 'retrait'];

    private const OPERATIONS_INTERDITES = ['eteindre_temoins', 'modifier_socle', 'plafond', 'registre', 'domaine_principal'];

    /** Attente d'une requête concurrente de même commande_id : 50 × 100 ms au plus, puis 503 (K1 rejouera). */
    private const ATTENTES = 50;

    private const PAUSE_MS = 100;

    /** @var \Closure():int */
    private \Closure $horloge;

    /** @var array<string,array<string,string>> clés par espace puis par identifiant (`k=<id>`) */
    private array $cles;

    private ?Stockage $stockage = null;

    private readonly Sources $sources;

    /** @var \Closure(string,array<string,string>):mixed */
    private \Closure $alerte;

    /** @var \Closure(int):mixed */
    private \Closure $dormir;

    /**
     * @param Stockage|\Closure():Stockage $base   la base, ou sa fabrique : ouverte à la demande, dans le try de traiter()
     * @param array<string,string|array<string,string>> $cles clés HMAC par espace (UUID) : une clé (id « 1 ») ou {id: clé}
     * @param \Closure():int|null    $horloge
     * @param \Closure(int):mixed|null $dormir pause en millisecondes (injectable pour les tests)
     * @param \Closure(string,array<string,string>):mixed|null $alerte alerte de dérive (26 § 1.8) ; défaut : error_log
     * @param Sante\Mesureur|null $mesureur mesures de GET /v1/sante ; défaut : `horloge_unix` seulement
     * @param string|null $limites chemin de limites.json (ENV-L1B) ; null ou fichier refusé : aucune injection
     * @param int|null $compte compte (UID) du processus : un limites.json qui lui appartient est refusé ; null = non contrôlé
     * @param Dkim\CreationCles|null $dkim création des clés DKIM (EM-14) ; null = fonction éteinte (503)
     * @param Arret|null $arret état « tout arrêter » lu par KumoMTA ; null = pas d'arrêt durable (essais seulement)
     */
    public function __construct(
        private readonly Stockage|\Closure $base,
        private readonly Kumo $kumo,
        array $cles,
        ?\Closure $horloge = null,
        ?\Closure $dormir = null,
        ?\Closure $alerte = null,
        private readonly ?Sante\Mesureur $mesureur = null,
        private readonly ?string $limites = null,
        ?Sources $sources = null,
        private readonly ?int $compte = null,
        private readonly ?Dkim\CreationCles $dkim = null,
        private readonly ?Arret $arret = null,
    ) {
        $this->sources = $sources ?? new Sources(getenv('PASSERELLE_SOURCES') ?: Sources::FICHIER);
        if ($kumo->delaiMaximal() >= Stockage::DELAI_RESERVATION || $kumo->delaiMaximal() > Kumo::DELAI_MAX_SECONDES) {
            // K4c : un client plus lent que la réservation ferait exécuter une commande deux fois.
            throw new \InvalidArgumentException('délai du client KumoMTA trop long (< DELAI_RESERVATION exigé)');
        }
        $this->cles = [];
        foreach ($cles as $ws => $v) {
            $v = is_string($v) ? ['1' => $v] : $v;
            $this->cles[(string) $ws] = array_slice(array_filter($v, static fn ($c): bool => is_string($c) && $c !== ''), 0, Configuration::CLES_ACTIVES_MAX, true);
        }
        $this->alerte = $alerte ?? static function (string $code, array $ctx): void {
            error_log('passerelle: ALERTE derive '.$code.' '.json_encode($ctx));
        };
        $this->horloge = $horloge ?? static fn (): int => time();
        $this->dormir = $dormir ?? static fn (int $ms) => usleep($ms * 1000);
    }

    private function stockage(): Stockage
    {
        return $this->stockage ??= ($this->base instanceof \Closure ? ($this->base)() : $this->base);
    }

    /**
     * Empreinte d'une commande. Pour un retrait (v3), les cibles TRIÉES en font partie : même commande_id avec d'autres
     * cibles = autre corps (409), mêmes cibles dans un autre ordre = même corps.
     *
     * @param list<string> $cibles
     */
    public static function empreinte(string $operation, string $commandeId, array $cibles = []): string
    {
        if ($operation !== 'retrait') {
            return hash('sha256', $operation."\n".$commandeId);
        }
        sort($cibles, SORT_STRING);

        return hash('sha256', $operation."\n".$commandeId."\n".implode(',', $cibles));
    }

    public function traiter(Requete $r): Reponse
    {
        try {
            $plafond = explode('?', $r->chemin, 2)[0] === '/v1/injections' ? self::TAILLE_MAX_INJECTION_BRUTE : self::TAILLE_MAX_CORPS * 2;
            $ws = $r->entete('x-envoi-workspace');
            $ts = $r->entete('x-envoi-timestamp');
            $nonce = $r->entete('x-envoi-nonce');
            $sig = $r->entete('x-envoi-signature');

            if ($ws === null || $ts === null || $nonce === null || $sig === null
                || ! Signature::estUuid($ws) || ! Signature::estUuid($nonce)
                || preg_match('/^\d{1,12}$/', $ts) !== 1
                || ! isset($this->cles[$ws])
                || strlen($r->corps) > $plafond
            ) {
                return $this->nonAutorise();
            }
            // Rotation : la clé est choisie par `k=<id>`. Sans `k` (formes héritées), seulement s'il n'y a qu'une clé active.
            $cles = $this->cles[$ws];
            $cleId = Signature::analyser($sig)[0] ?? (count($cles) === 1 ? (string) array_key_first($cles) : null);
            if ($cleId === null || ! isset($cles[$cleId])) {
                return $this->nonAutorise();
            }
            $cle = $cles[$cleId];

            // Chemin SANS requête ; pour un GET, le « corps » signé est la chaîne de requête exacte (comme K1).
            [$chemin, $requete] = array_pad(explode('?', $r->chemin, 2), 2, '');
            $signe = $r->methode === 'GET' ? $requete : $r->corps;
            if (! Signature::verifier($cle, $sig, Signature::chargeRequete($r->methode, $chemin, $ts, $nonce, $ws, $signe))) {
                return $this->nonAutorise();
            }
            if (abs(($this->horloge)() - (int) $ts) > self::FENETRE_HORODATAGE) {
                // Signature VALIDE : refus signé (le CRM le classe « horloge »). Ni base ouverte, ni nonce retenu.
                return $this->signer(Reponse::json(401, ['erreur' => 'horloge_hors_fenetre']), $cle, $ws, $nonce, (string) $cleId);
            }
        } catch (\Throwable) {
            return Reponse::erreur(500, 'erreur_interne'); // jamais de trace dans la réponse
        }

        // Authentifié : toute panne suivante (ouverture de la base comprise) donne un 500 SIGNÉ et propre.
        try {
            $stockage = $this->stockage();
        } catch (\Throwable) {
            return $this->signer(Reponse::erreur(500, 'erreur_interne'), $cle, $ws, $nonce, (string) $cleId);
        }
        try {
            $rep = $stockage->retenirNonce($ws, $nonce)
                ? $this->router($r, $chemin, $requete, $ws)
                : Reponse::erreur(409, 'nonce_rejoue'); // contrat 26 § 1.5 (VerificateurHmacEnvoi) : 409, pas 401
        } catch (\Throwable) {
            $rep = Reponse::erreur(503, 'indisponible');
        }

        return $this->signer($rep, $cle, $ws, $nonce, (string) $cleId);
    }

    private function nonAutorise(): Reponse
    {
        return Reponse::erreur(401, 'non_autorise');
    }

    /** Ajoute `workspace_id` au JSON (K1 le contrôle) puis signe : « REPONSE \n nonce \n ws \n statut \n corps ». */
    private function signer(Reponse $rep, string $cle, string $ws, string $nonce, string $cleId): Reponse
    {
        $d = json_decode($rep->corps, true);
        $corps = is_array($d) ? json_encode(['workspace_id' => $ws] + $d, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) : $rep->corps;

        return new Reponse($rep->statut, $corps, $rep->entetes + [
            'X-Envoi-Signature' => Signature::entete($cleId, Signature::signer($cle, Signature::chargeReponse($nonce, $ws, $rep->statut, $corps))),
        ]);
    }

    private function router(Requete $r, string $chemin, string $requete, string $ws): Reponse
    {
        if ($chemin === '/v1/sante') {
            if ($r->methode !== 'GET') {
                return Reponse::erreur(405, 'methode');
            }

            return $requete === '' ? $this->sante() : Reponse::erreur(400, 'requete');
        }
        if ($chemin === '/v1/injections') {
            if ($r->methode !== 'POST') {
                return Reponse::erreur(405, 'methode');
            }

            return $requete === '' ? $this->injecter($ws, $r->corps) : Reponse::erreur(400, 'requete');
        }
        if (preg_match('#^/v1/injections/([^/]{1,64})$#', $chemin, $m) === 1 && Signature::estUuid($m[1])) {
            if ($r->methode !== 'GET') {
                return Reponse::erreur(405, 'methode');
            }

            return $requete === '' ? Reponse::json(200, ['id_injection' => $m[1], 'etat' => $this->stockage()->etatInjection($ws, $m[1])]) : Reponse::erreur(400, 'requete');
        }
        if ($chemin === '/v1/evenements') {
            return $r->methode === 'GET' ? $this->evenements($ws, $requete) : Reponse::erreur(405, 'methode');
        }
        if (preg_match('#^/v1/commandes/([a-z_]{1,32})$#', $chemin, $m) === 1) {
            return $r->methode === 'POST' ? $this->commande($ws, $m[1], $r->corps, $requete) : Reponse::erreur(405, 'methode');
        }

        return Reponse::erreur(404, 'introuvable');
    }

    private const MESURES_CONTRAT = ['file_age_s', 'disque_libre_pct', 'memoire_libre_pct', 'certificat_jours', 'tunnel_ok', 'ntp_synchro'];

    /** Lecture seule. Une clé inconnue, non finie ou d'un autre type est omise ; une panne du mesureur n'est jamais un 500. */
    private function sante(): Reponse
    {
        $mesures = [];
        try {
            foreach ($this->mesureur?->mesurer() ?? [] as $cle => $v) {
                if (in_array($cle, self::MESURES_CONTRAT, true) && (is_bool($v) || is_int($v) || (is_float($v) && is_finite($v)))) {
                    $mesures[$cle] = $v;
                }
            }
        } catch (\Throwable) {
            $mesures = [];
        }
        if ($this->arret !== null) { // répare seul un fichier en retard sur la base (coupure entre les deux) ; n'ouvre jamais rien
            $this->noterArrets($this->arret);
        }
        $mesures['horloge_unix'] = ($this->horloge)();
        $limites = Abus\Limites::lire($this->limites, $this->compte);
        if ($limites !== null) {
            $mesures['limites_version'] = $limites['version'];
        }

        $noms = $this->sources->nomsParIp(); // le moteur refuse tout message si SA liste donne un autre nom (kumomta/etiquettes.lua)

        return Reponse::json(200, ['mesures' => $mesures] + ($noms === [] ? [] : ['noms_annonces' => $noms]));
    }

    private function commande(string $ws, string $operation, string $corps, string $requete): Reponse
    {
        if ($requete !== '') {
            return Reponse::erreur(400, 'requete');
        }
        if (in_array($operation, self::OPERATIONS_INTERDITES, true)) {
            // Dérive (26 § 1.8) : une commande interdite signée valablement est un signal à ne pas perdre.
            try {
                ($this->alerte)('commande_interdite', ['workspace_id' => $ws, 'operation' => $operation]);
            } catch (\Throwable) {
                // l'alerte ne doit jamais changer la réponse
            }

            return Reponse::erreur(403, 'interdit');
        }
        if (! in_array($operation, self::OPERATIONS, true) && $operation !== 'dkim_generer') {
            return Reponse::erreur(404, 'introuvable');
        }
        if (strlen($corps) > self::TAILLE_MAX_CORPS) {
            return Reponse::erreur(413, 'trop_gros');
        }
        if ($operation === 'dkim_generer') {
            return $this->genererDkim($ws, $corps);
        }
        // Corps K1 : exactement {commande_id, commande} ; un retrait (v3) y ajoute `cibles`. L'espace vient de la signature.
        $d = json_decode($corps, true, 4);
        $cles = $operation === 'retrait' ? ['commande_id', 'commande', 'cibles'] : ['commande_id', 'commande'];
        if (! is_array($d) || array_keys($d) === [] || array_diff(array_keys($d), $cles) !== []
            || ! isset($d['commande_id'], $d['commande']) || ! is_string($d['commande_id']) || ! is_string($d['commande'])
            || ! Signature::estUuid($d['commande_id']) || $d['commande'] !== $operation) {
            return Reponse::erreur(400, 'corps');
        }
        $id = $d['commande_id'];
        $cibles = [];
        if ($operation === 'retrait') {
            if (! array_key_exists('cibles', $d)) {
                return Reponse::erreur(400, 'cibles_exigees'); // un retrait sans cible n'a aucun sens sûr
            }
            $cibles = $d['cibles'];
            if (! is_array($cibles) || ! array_is_list($cibles) || $cibles === [] || count($cibles) > self::CIBLES_MAX) {
                return Reponse::erreur(400, 'cibles');
            }
            foreach ($cibles as $c) {
                if (! is_string($c) || ! Signature::estUuid($c)) {
                    return Reponse::erreur(400, 'cibles');
                }
            }
            if (count(array_unique($cibles)) !== count($cibles)) {
                return Reponse::erreur(400, 'cibles');
            }
            sort($cibles, SORT_STRING);
        }
        $empreinte = self::empreinte($operation, $id, $cibles);

        $connue = $this->reserver($ws, $id, $operation, $empreinte);
        if ($connue !== null) {
            return $connue;
        }

        // Retrait : la liste est inscrite AVANT l'appel du moteur. Un moteur en panne n'empêche pas de refuser les injections à venir.
        if ($operation === 'retrait') {
            try {
                $this->stockage()->inscrireRetraits($ws, $cibles);
            } catch (\Throwable $e) {
                $this->stockage()->echouerCommande($ws, $id);
                throw $e;
            }
        }
        if ($this->arret !== null && $operation !== 'retrait') {
            return $this->commandeDurable($this->arret, $ws, $id, $operation === 'pause');
        }
        $resultat = $this->appelerMoteur($ws, $id, $operation, $operation === 'retrait' ? ['cibles' => $cibles] : []);
        if ($resultat === null) {
            return $this->echecCommande($id);
        }
        if ($operation === 'retrait') {
            $resultat = ['retirees' => count($cibles)] + $resultat;
        }

        return $this->reussirCommande($ws, $id, $operation, $resultat);
    }

    /**
     * Pause ou reprise avec l'arrêt durable. Pause : base et fichier AVANT le moteur, donc un moteur en panne démarrera arrêté.
     * Reprise : moteur d'abord, fichier ensuite ; un arrêt reçu après elle (même pendant l'appel) gagne toujours.
     */
    private function commandeDurable(Arret $arret, string $ws, string $id, bool $pause): Reponse
    {
        $verrou = null;
        try {
            $rang = $pause ? 0 : $this->stockage()->rangReprise($ws, $id);
            $ecrit = $pause && $this->noterArrets($arret, $ws, $id);
            for ($essai = 0; ($verrou = $this->stockage()->verrouArret($ws)) === null && $essai < self::ATTENTES; $essai++) {
                ($this->dormir)(self::PAUSE_MS);
            }
            if (! $pause && $verrou === null) {
                $this->stockage()->echouerCommande($ws, $id);

                return Reponse::erreur(503, 'commande_en_cours');
            }
            if (! $pause && $this->stockage()->pauseApres($ws, $rang)) {
                return $this->repriseDepassee($ws, $id);
            }
            $resultat = $this->appelerMoteur($ws, $id, $pause ? 'pause' : 'reprise', $pause ? [] : ['accord' => true]);
            if ($resultat === null) {
                return $this->echecCommande($id);
            }
            if (! $pause) {
                $this->stockage()->leverArret($ws, $rang);
                $ecrit = $this->noterArrets($arret, $ws);
                if ($this->stockage()->pauseApres($ws, $rang)) {
                    return $this->repriseDepassee($ws, $id);
                }
            }
            if (! $ecrit || $verrou === null) { // moteur suspendu, mais fichier non écrit, ou reprise en cours qui peut encore lever : à renvoyer
                $this->stockage()->echouerCommande($ws, $id);

                return $this->echecCommande($id);
            }

            return $this->reussirCommande($ws, $id, $pause ? 'pause' : 'reprise', $resultat);
        } catch (\Throwable $e) {
            $this->stockage()->echouerCommande($ws, $id);
            throw $e;
        } finally {
            if ($verrou !== null) {
                fclose($verrou);
            }
        }
    }

    /** Écrit l'état pour le moteur : nouvelle pause ($ws et $pause), reprise ($ws seul) ou simple contrôle. Un échec est dit, jamais levé. */
    private function noterArrets(Arret $arret, ?string $ws = null, ?string $pause = null): bool
    {
        try {
            if ($ws !== null && $pause !== null) {
                $this->stockage()->noterPause($ws, $pause);
            }
            if (! $this->stockage()->ecrireArrets($arret, array_values(array_filter(array_map('strval', array_keys($this->cles)), Signature::estUuid(...))), $pause === null ? $ws : null)) {
                $this->alerteSilencieuse('arret_incertain', []); // un espace au moins est arrêté par doute : sa reprise le rouvrira
            }

            return true;
        } catch (\Throwable) {
            $this->alerteSilencieuse('arret_non_ecrit', []);

            return false;
        }
    }

    private function repriseDepassee(string $ws, string $id): Reponse
    {
        $this->stockage()->echouerCommande($ws, $id);

        return Reponse::erreur(409, 'reprise_depassee');
    }

    private function echecCommande(string $id): Reponse
    {
        return Reponse::json(502, ['commande_id' => $id, 'statut' => 'echec']);
    }

    /**
     * @param  array<string,mixed>  $params
     * @return array<string,mixed>|null null : échec du moteur, commande_id rendu
     */
    private function appelerMoteur(string $ws, string $id, string $operation, array $params): ?array
    {
        // Les opérations sont idempotentes côté KumoMTA : une réservation abandonnée se refait sans effet nouveau.
        try {
            return $this->kumo->executer($ws, $operation, $params);
        } catch (\RuntimeException $e) {
            if ($e->getMessage() === 'sources_invalides') { // sources lisibles ou déjà vues suspendues ; la liste reste à corriger
                $this->alerteSilencieuse('sources_invalides', ['workspace_id' => $ws, 'operation' => $operation]);
            }
            $this->stockage()->echouerCommande($ws, $id); // le commande_id reste utilisable : K1 rejoue

            return null;
        } catch (\Throwable $e) {
            $this->stockage()->echouerCommande($ws, $id);
            throw $e;
        }
    }

    /** @param array<string,mixed> $resultat */
    private function reussirCommande(string $ws, string $id, string $operation, array $resultat): Reponse
    {
        $rep = Reponse::json(200, ['workspace_id' => $ws, 'commande_id' => $id, 'statut' => 'ok', 'resultat' => $resultat]);
        $this->stockage()->terminerCommande($ws, $id, $operation, $rep->statut, $rep->corps);

        return $rep;
    }

    /** Réservation AVANT l'action : une seule requête exécute (null) ; les concurrentes attendent puis rejouent la réponse. */
    private function reserver(string $ws, string $id, string $operation, string $empreinte): ?Reponse
    {
        for ($essai = 0; ; $essai++) {
            $res = $this->stockage()->reserverCommande($ws, $id, $operation, $empreinte);
            if ($res['action'] === 'conflit') {
                return Reponse::erreur(409, 'commande_id_deja_utilise');
            }
            if ($res['action'] === 'rejouer') {
                return new Reponse($res['statut'] ?? 200, $res['reponse'] ?? '{}', ['Content-Type' => 'application/json']);
            }
            if ($res['action'] === 'executer') {
                return null;
            }
            if ($essai >= self::ATTENTES) {
                return Reponse::erreur(503, 'commande_en_cours'); // réessayable avec le même commande_id
            }
            ($this->dormir)(self::PAUSE_MS);
        }
    }

    /**
     * POST /v1/commandes/dkim_generer (EM-14). KumoMTA n'est pas appelé. La réponse, gardée pour le rejeu, ne porte que le sélecteur
     * et la clé PUBLIQUE. Un refus laisse le commande_id rejouable.
     */
    private function genererDkim(string $ws, string $corps): Reponse
    {
        $d = json_decode($corps, true, 3);
        $cles = ['commande_id', 'commande', 'domaine', 'selecteur', 'role'];
        if (! is_array($d) || count($d) !== count($cles) || array_diff($cles, array_keys($d)) !== [] || array_filter($d, is_string(...)) !== $d
            || ! Signature::estUuid($d['commande_id']) || $d['commande'] !== 'dkim_generer'
            || ! Dkim\CreationCles::formeValide($d['domaine'], $d['selecteur'], $d['role'])) {
            return Reponse::erreur(400, 'corps');
        }
        if ($this->dkim === null) {
            return Reponse::erreur(503, 'dkim_non_disponible');
        }
        ['commande_id' => $id, 'domaine' => $domaine, 'selecteur' => $selecteur, 'role' => $role] = $d;
        $connue = $this->reserver($ws, $id, 'dkim_generer', hash('sha256', implode("\n", ['dkim_generer', $id, $domaine, $selecteur, $role])));
        if ($connue !== null) {
            return $connue;
        }
        try {
            $publique = $this->dkim->creer($ws, $id, $domaine, $selecteur, $role);
            $rep = Reponse::json(200, ['workspace_id' => $ws, 'commande_id' => $id, 'statut' => 'ok', 'resultat' => ['selecteur' => $selecteur, 'publique' => $publique]]);
            $this->stockage()->terminerCommande($ws, $id, 'dkim_generer', $rep->statut, $rep->corps);

            return $rep;
        } catch (Dkim\RefusDkim $e) {
            $this->stockage()->echouerCommande($ws, $id);
            if ($e->getMessage() === 'domaine_non_autorise') {
                $this->alerteSilencieuse('dkim_domaine_non_autorise', ['workspace_id' => $ws]);
            }

            return Reponse::erreur($e->getCode(), $e->getMessage());
        } catch (\Throwable $e) {
            $this->stockage()->echouerCommande($ws, $id);
            throw $e;
        }
    }

    /**
     * POST /v1/injections (C2-2). L'espace vient de la SIGNATURE. Réservation AVANT l'appel au moteur : une seule exécution
     * par (espace, id_injection). Le message n'est ni journalisé ni rendu ; seule l'empreinte du corps est gardée.
     */
    private function injecter(string $ws, string $corps): Reponse
    {
        try {
            $d = Injection\Validateur::valider($corps);
        } catch (\DomainException $e) {
            return Reponse::erreur($e->getCode(), $e->getMessage());
        }
        $id = $d['id_injection'];
        if ($this->stockage()->estRetire($ws, $id)) {
            // Liste de retrait (C3-1) : refus AVANT toute réservation et tout appel du moteur, même pour un rejeu.
            return Reponse::erreur(409, 'retire');
        }
        $empreinte = hash('sha256', $corps);

        for ($essai = 0; ; $essai++) {
            $res = $this->stockage()->reserverInjection($ws, $id, $empreinte);
            if ($res['action'] === 'conflit') {
                return Reponse::erreur(409, 'id_injection_deja_utilise');
            }
            if ($res['action'] === 'rejouer') {
                return new Reponse($res['statut'] ?? 200, $res['reponse'] ?? '{}', ['Content-Type' => 'application/json']);
            }
            if ($res['action'] === 'incertaine') {
                return $this->incertaine($ws, $id);
            }
            if ($res['action'] === 'executer') {
                break;
            }
            if ($essai >= self::ATTENTES) {
                return Reponse::erreur(503, 'injection_en_cours'); // réessayable avec le même id_injection
            }
            ($this->dormir)(self::PAUSE_MS);
        }

        if ($this->stockage()->estRetire($ws, $id)) { // retrait arrivé pendant l'attente : refus, jamais le moteur
            $this->stockage()->rendreInjection($ws, $id);

            return Reponse::erreur(409, 'retire');
        }

        // Pause et source, PUIS garde-fou (ENV-L1B) : APRÈS la réservation (un rejeu rend la réponse gardée). Dans l'autre
        // ordre, un refus de source garderait une place de plafond. Tout refus rend l'id rejouable.
        try {
            [$source, $refus] = $this->choisirSource($ws, $d['source']);
            $refus ??= $this->gardeFou($ws, $id, $d['mail_from'], $d['message']);
        } catch (\Throwable $e) { // base en panne avant tout appel du moteur : rien n'est parti
            $this->stockage()->rendreInjection($ws, $id);
            throw $e;
        }
        if ($refus !== null) {
            $this->stockage()->rendreInjection($ws, $id);

            return $refus;
        }

        $debut = ($this->horloge)();
        try {
            $this->kumo->executer($ws, 'injecter', ['id_injection' => $id, 'source' => $source[0], 'ip' => $source[1], 'nom' => $source[2], 'mail_from' => $d['mail_from'], 'rcpt_to' => $d['rcpt_to'], 'message' => $d['message']]);
        } catch (Injection\RefusKumo $e) {
            if ($e->temporaire()) {
                $this->rendre($ws, $id); // 4xx : rien n'est accepté, l'id reste rejouable
                $rep = Reponse::json(429, ['code_smtp' => $e->codeSmtp]);

                return new Reponse($rep->statut, $rep->corps, $rep->entetes + ['Retry-After' => '900']);
            }
            return $this->conclure($ws, $id, 'refuse', Reponse::json(422, ['erreur' => 'refus_definitif', 'code_smtp' => $e->codeSmtp]));
        } catch (Injection\IssueIncertaine) {
            return $this->incertaine($ws, $id);
        } catch (\RuntimeException) {
            if (($this->horloge)() - $debut > Kumo::DELAI_MAX_SECONDES) {
                return $this->incertaine($ws, $id);
            }
            $this->rendre($ws, $id); // rien n'a été accepté : l'id reste rejouable

            return Reponse::erreur(503, 'indisponible');
        } catch (\Throwable $e) {
            $this->rendre($ws, $id);
            throw $e;
        }
        if (($this->horloge)() - $debut > Kumo::DELAI_MAX_SECONDES) {
            return $this->incertaine($ws, $id); // trop lent : on ignore si le moteur a accepté ; jamais renvoyé
        }

        return $this->conclure($ws, $id, 'en_file', Reponse::json(202, ['id_injection' => $id, 'etat' => 'en_file']));
    }

    /**
     * Le moteur a (peut-être) le message : la réponse est rendue même si l'écriture échoue. Un 503 ferait croire que rien
     * n'est parti ; la ligne, restée « en_cours » sans être rendue, n'est de toute façon jamais ré-exécutée.
     */
    private function conclure(string $ws, string $id, string $etat, Reponse $rep): Reponse
    {
        try {
            $this->stockage()->terminerInjection($ws, $id, $etat, $rep->statut, $rep->corps);
        } catch (\Throwable) {
            $this->alerteSilencieuse('issue_injection_non_ecrite', ['workspace_id' => $ws, 'etat' => $etat]);
        }

        return $rep;
    }

    /** Réservation ET place de compteur rendues : le moteur n'a rien accepté. */
    private function rendre(string $ws, string $id): void
    {
        try {
            $this->stockage()->rendrePlace($ws, $id);
        } finally {
            // Place non rendue = un envoi de moins aujourd'hui ; réservation non rendue = ce message bloqué pour toujours.
            $this->stockage()->rendreInjection($ws, $id);
        }
    }

    /**
     * ENV-L1B : le serveur refuse SEUL, quoi que dise le CRM. Contenu d'abord, compteurs ensuite (une place n'est prise
     * que par un message conforme).
     */
    private function gardeFou(string $ws, string $id, string $mailFrom, string $message): ?Reponse
    {
        $limites = Abus\Limites::lire($this->limites, $this->compte);
        if ($limites === null) {
            $this->alerteSilencieuse('limites_indisponibles', ['workspace_id' => $ws]);

            return Reponse::erreur(503, 'limites_indisponibles');
        }
        $domaine = substr($mailFrom, strpos($mailFrom, '@') + strlen('@bounce.'));
        $controle = new Abus\ControleAbus($limites);
        $motif = match (true) {
            ! $controle->domaineAutorise($domaine) => 'from_interdit',
            ! $controle->liensAutorises($message) => 'lien_interdit',
            default => $this->stockage()->prendrePlace($ws, $id, $domaine, $limites['plafonds'], $limites['debit_minute']),
        };
        if ($motif === null) {
            return null;
        }
        if (! in_array($motif, ['pause_abus', 'debit'], true)) {
            $this->alerteSilencieuse($motif, ['workspace_id' => $ws]);
        }
        if (in_array($motif, ['from_interdit', 'lien_interdit'], true)) {
            return Reponse::erreur(422, $motif);
        }
        $rep = Reponse::erreur(429, $motif);

        return new Reponse($rep->statut, $rep->corps, $rep->entetes + ['Retry-After' => $motif === 'debit' ? '60' : '900']);
    }

    /** @return array{0: ?array{0: string, 1: string, 2: string}, 1: ?Reponse} la source d'envoi (source, IP, nom annoncé), ou le refus */
    private function choisirSource(string $ws, ?string $demandee): array
    {
        if ($this->stockage()->suspensionsActives($ws) !== [] || ($this->arret !== null && ($this->arret->ferme($ws) || in_array($ws, $this->stockage()->espacesArretes(), true)))) {
            return [null, Reponse::erreur(503, 'espace_en_pause')];
        }
        try {
            $source = $this->sources->choisir($demandee);
        } catch (\RuntimeException) {
            return [null, Reponse::erreur(503, 'sources_invalides')];
        }
        if ($source === null) {
            return [null, $demandee === null ? Reponse::erreur(503, 'source_requise') : Reponse::erreur(422, 'source_inconnue')];
        }
        // AVANT l'envoi : une pause saura quoi suspendre, même si le fichier devient illisible ou si l'IP change ensuite.
        $this->stockage()->noterSources([Sources::etiquette($source[0], $source[1]), ...$this->sources->etat()['etiquettes']]);

        return [$source, null];
    }

    /** Issue inconnue (délai du moteur dépassé après l'envoi) : gardée telle quelle et rejouée, jamais ré-exécutée. */
    private function incertaine(string $ws, string $id): Reponse
    {
        return $this->conclure($ws, $id, 'incertain', Reponse::erreur(504, 'issue_incertaine'));
    }

    /** ISO 8601 strict « AAAA-MM-JJThh:mm:ss[.fraction](Z|±hh:mm) » ; rien d'autre (« demain », « @123 », dates débordantes). */
    private static function horodatageIso(string $v): ?int
    {
        if (preg_match('/^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})(?:\.\d{1,9})?(Z|[+-]\d{2}:\d{2})$/', $v, $m) !== 1) {
            return null;
        }
        $norm = $m[1].($m[2] === 'Z' ? '+00:00' : $m[2]);
        $d = \DateTimeImmutable::createFromFormat('Y-m-d\TH:i:sP', $norm);
        $e = \DateTimeImmutable::getLastErrors();
        if ($d === false || ($e !== false && ($e['warning_count'] > 0 || $e['error_count'] > 0))) {
            return null;
        }

        return $d->getTimestamp();
    }

    private function desynchronise(string $ws, string $epoque): Reponse
    {
        $this->alerteSilencieuse('curseur_desynchronise', ['workspace_id' => $ws, 'epoque' => $epoque]);

        return Reponse::json(409, ['erreur' => 'curseur_desynchronise', 'epoque' => $epoque, 'dernier' => $this->stockage()->dernierSequence($ws)]);
    }

    /** @param array<string,string> $ctx */
    private function alerteSilencieuse(string $code, array $ctx): void
    {
        try {
            ($this->alerte)($code, $ctx);
        } catch (\Throwable) {
        }
    }

    private function evenements(string $ws, string $requete): Reponse
    {
        parse_str($requete, $q);
        $noms = array_map(static fn (string $p): string => urldecode(explode('=', $p, 2)[0]), $requete === '' ? [] : explode('&', $requete));
        if (count($noms) !== count(array_unique($noms))) {
            return Reponse::erreur(400, 'curseur'); // paramètre en double : ambigu
        }
        if ($requete === '' || array_diff(array_keys($q), ['curseur', 'depuis', 'limite', 'epoque', 'reprise']) !== []
            || ! isset($q['curseur']) || ! is_string($q['curseur']) || ($q['curseur'] !== '' && preg_match('/^\d{1,15}$/', $q['curseur']) !== 1)) {
            return Reponse::erreur(400, 'curseur');
        }
        $limite = self::LIMITE_EVENEMENTS;
        if (isset($q['limite'])) {
            if (! is_string($q['limite']) || preg_match('/^\d{1,4}$/', $q['limite']) !== 1
                || (int) $q['limite'] < 1 || (int) $q['limite'] > self::LIMITE_EVENEMENTS) {
                return Reponse::erreur(400, 'limite');
            }
            $limite = (int) $q['limite'];
        }
        $epoque = $this->stockage()->epoque();
        if (isset($q['epoque'])) {
            if (! is_string($q['epoque']) || preg_match('/^[0-9a-f]{16}$/', $q['epoque']) !== 1) {
                return Reponse::erreur(400, 'epoque');
            }
            if (! hash_equals($epoque, $q['epoque'])) {
                return $this->desynchronise($ws, $epoque); // le client parle d'une autre base
            }
        }
        // Reprise après un 410, demandée par un humain côté CRM (paramètre signé comme les autres) : la borne des 72 h est
        // levée, celle de la purge reste. Sans ce paramètre, rien ne change.
        if (isset($q['reprise']) && $q['reprise'] !== '1') {
            return Reponse::erreur(400, 'reprise');
        }
        $depuis = null;
        if (isset($q['depuis']) && $q['depuis'] !== '') {
            $depuis = is_string($q['depuis']) ? self::horodatageIso($q['depuis']) : null;
            if ($depuis === null) {
                return Reponse::erreur(400, 'depuis');
            }
        }

        if ($q['curseur'] === '') {
            // Premier tirage : tout ce qui reste après la borne de purge ; « depuis » n'a d'effet que dans ce cas.
            $depart = $this->stockage()->dernierPurge($ws);
            if ($depuis !== null) {
                $depart = max($depart, $this->stockage()->curseurDepuis($ws, $depuis));
            }
        } else {
            $depart = (int) $q['curseur'];
            if ($depart > $this->stockage()->dernierSequence($ws)) {
                // Curseur au-delà du dernier numéro : base recréée ou client désynchronisé. Jamais un 200 vide qui
                // ferait perdre sans signal des désinscriptions ou des rebonds durs.
                return $this->desynchronise($ws, $epoque);
            }
            $min = isset($q['reprise']) ? $this->stockage()->dernierPurge($ws) : $this->stockage()->curseurMinimal($ws, self::REJEU_EVENEMENTS);
            if ($depart < $min) {
                return Reponse::json(410, ['erreur' => 'rejeu_hors_fenetre', 'curseur_minimal' => $min]);
            }
        }
        if ($this->stockage()->trous($ws) !== []) {
            return Reponse::erreur(500, 'sequence_incoherente'); // alerte : on ne sert jamais une séquence trouée
        }
        $ev = $this->stockage()->evenementsApres($ws, $depart, $limite);
        $dernier = $ev === [] ? $depart : $ev[array_key_last($ev)]['sequence'];

        return Reponse::json(200, [
            'epoque' => $epoque,
            'evenements' => array_map(static function (array $e) use ($ws, $epoque): array {
                $id = is_array($e['donnees']) ? ($e['donnees']['id_injection'] ?? '') : '';

                // Les « donnees » (adresses possibles) ne sortent pas : K1 ne lit que ces champs. `observation` (K7) :
                // un rebond dur en observation compte dans les freins du CRM, mais sa mise à l'écart attend une validation humaine.
                $obs = is_array($e['donnees']) && ($e['donnees']['observation'] ?? false) === true;

                $sortie = ['event_id' => $ws.':'.$epoque.':'.$e['sequence'], 'seq' => $e['sequence'], 'type' => $e['type'], 'id_injection' => is_string($id) ? $id : ''];

                // Le champ n'existe QUE pour un événement en observation : le format historique (4 champs) est inchangé.
                return $obs ? $sortie + ['observation' => true] : $sortie;
            }, $ev),
            'curseur_suivant' => (string) $dernier,
        ]);
    }
}
