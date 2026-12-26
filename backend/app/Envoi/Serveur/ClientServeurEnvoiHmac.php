<?php

namespace App\Envoi\Serveur;

use App\Envoi\Serveur\Acces\DepotAccesServeur;
use App\Envoi\Serveur\Contrat\CommandeurReprise;
use App\Envoi\Serveur\Contrat\EvenementSuivi;
use App\Envoi\Serveur\Contrat\LotSuivi;
use App\Envoi\Serveur\Contrat\TireurEvenements;
use App\Envoi\Serveur\Kumo\CoupureTransport;
use App\Envoi\Serveur\Kumo\EchecAuthentification;
use App\Envoi\Smtp\ResolveurHote;
use App\Support\WorkspaceContext;
use Carbon\Carbon;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Client signé du serveur d'envoi (ADR K0 D3/D4/D6/D7). TIRAGE seulement : le CRM n'expose aucune route
 * entrante. L'adresse du serveur vient de l'accès enregistré dans le CRM pour cette source (D7 bis), sinon de l'environnement.
 * Interrupteurs `envoi.reel_actif` ET `envoi.k1_actif` (faux par défaut) : tout appel est refusé tant que l'un est éteint.
 * Chaque source a SA configuration (URL, secret) : sinon refus, aucun repli global. TLS mutuel + AC privée
 * obligatoires (voir GardeHoteServeur::optionsHttp). Le client ne garde aucun état (non singleton).
 */
final class ClientServeurEnvoiHmac implements CommandeurReprise, TireurEvenements
{
    public const MAX_EVENEMENTS = 500;

    public const MAX_CORPS_OCTETS = 1_048_576;

    /** Même plafond que la passerelle (contrat v3, C3-1) et que `envoi_retraits_demandes.cibles_nb`. */
    public const MAX_CIBLES_RETRAIT = 100;

    /** Liste blanche des commandes. « injection » est un nom RÉSERVÉ (journal local) : jamais émis vers le serveur. */
    public const COMMANDES_AUTORISEES = ['pause', 'reprise', 'retrait'];

    /** Corps JSON d'une injection (base64 du message ≤ 1 Mio, plus l'enveloppe) : plafond de la passerelle. */
    private const MAX_INJECTION_OCTETS = 1_500_000;

    private const TYPE_AUTORISE = '/^[a-z][a-z0-9_]{0,63}$/';

    private const EPOQUE = '/^[0-9a-f]{16}$/';

    public function __construct(private readonly JournalCommandes $journal, private readonly ResolveurHote $resolveur, private readonly DepotAccesServeur $acces) {}

    public function tirer(string $workspaceId, string $source, ?string $curseur, int $limite, DateTimeImmutable $depuis, bool $reprise = false): LotSuivi
    {
        $limite = max(1, min($limite, self::MAX_EVENEMENTS));
        $prep = $this->preparer($workspaceId, $source);
        $this->refuserPasserelleJumelle($workspaceId, $source, $prep['cible']['base']);
        // Désynchronisation déjà constatée : AUCUN appel tant qu'un humain n'a pas vérifié (jamais d'oubli silencieux) ; `$reprise` EST cette vérification.
        $etat = $this->etatTirage($workspaceId, $source);
        if ($etat['bloque'] && ! $reprise) {
            throw ServeurEnvoiRefuse::motif('tirage arrêté pour ce serveur (désynchronisation constatée) : intervention humaine requise.');
        }
        $parametres = ['curseur' => $curseur ?? '', 'depuis' => DateTimeImmutable::createFromInterface($depuis)->setTimezone(new DateTimeZone('UTC'))->format('c'), 'limite' => $limite];
        if ($etat['epoque'] !== null) {
            $parametres['epoque'] = $etat['epoque']; // la passerelle répond 409 si sa base n'est plus la même
        }
        if ($reprise) {
            $parametres = ['depuis' => '', 'reprise' => '1'] + $parametres; // tout ce que le serveur garde encore
        }
        $requete = http_build_query($parametres);
        ['statut' => $statut, 'json' => $json] = $this->appeler($prep, $workspaceId, 'GET', SignatureEnvoi::CHEMIN_EVENEMENTS, $requete, '', [409, 410, 500]);
        $erreur = $json['erreur'] ?? null;
        if (($statut === 410 && $erreur === 'rejeu_hors_fenetre') || ($statut === 500 && $erreur === 'sequence_incoherente')) {
            throw new SequenceServeurPerdue($erreur, $statut === 410 && is_int($json['curseur_minimal'] ?? null) ? $json['curseur_minimal'] : null);
        }
        if ($statut === 410 || $statut === 500) {
            throw ServeurEnvoiRefuse::motif('réponse en erreur (statut ' . $statut . ').');
        }
        if ($statut === 409) {
            if (($json['erreur'] ?? null) !== 'curseur_desynchronise') {
                throw ServeurEnvoiRefuse::motif('réponse en erreur (statut 409).'); // ex. nonce rejoué : pas une dérive de curseur
            }
            $this->siReprise($reprise, $etat['epoque'], $json['epoque'] ?? null);
            $this->bloquerTirage($workspaceId, $source, 'la passerelle signale un curseur ou une époque désynchronisé (409)');
        }
        $epoque = $json['epoque'] ?? null;
        if (! is_string($epoque) || preg_match(self::EPOQUE, $epoque) !== 1) {
            throw ServeurEnvoiRefuse::motif('réponse invalide (époque).');
        }
        if ($etat['epoque'] !== null && ! hash_equals($etat['epoque'], $epoque)) {
            $this->siReprise($reprise, $etat['epoque'], $epoque);
            // Base recréée : même si le compteur a rattrapé l'ancien curseur, rien n'est cru ni écrasé en silence.
            $this->bloquerTirage($workspaceId, $source, 'époque de la passerelle changée (base recréée ?)');
        }

        $this->refuserPasserelleJumelle($workspaceId, $source, null, $epoque);

        $brut = $json['evenements'] ?? null;
        if (! is_array($brut) || ! array_is_list($brut) || count($brut) > self::MAX_EVENEMENTS || count($brut) > $limite) {
            throw ServeurEnvoiRefuse::motif('réponse invalide (événements).');
        }
        $evenements = [];
        foreach ($brut as $e) {
            if (! is_array($e) || ! is_string($e['event_id'] ?? null) || $e['event_id'] === '' || strlen($e['event_id']) > 128
                || ! is_int($e['seq'] ?? null) || $e['seq'] < 0
                || ! is_string($e['type'] ?? null) || preg_match(self::TYPE_AUTORISE, $e['type']) !== 1
                || ! is_string($e['id_injection'] ?? null) || strlen($e['id_injection']) > 128) {
                throw ServeurEnvoiRefuse::motif('réponse invalide (événement).');
            }
            $evenements[] = new EvenementSuivi($e['event_id'], $e['seq'], $e['type'], $e['id_injection'], ($e['observation'] ?? false) === true);
        }
        $suivant = $json['curseur_suivant'] ?? null;
        if ($suivant !== null && (! is_string($suivant) || strlen($suivant) > 128)) {
            throw ServeurEnvoiRefuse::motif('réponse invalide (curseur).');
        }
        if ($suivant !== null && $curseur !== null && ctype_digit($curseur) && ctype_digit($suivant) && (int) $suivant < (int) $curseur) {
            throw ServeurEnvoiRefuse::motif('le curseur ne peut pas reculer.');
        }

        if ($etat['epoque'] === null) {
            WorkspaceContext::run($workspaceId, fn () => DB::table('envoi_serveurs')->where('workspace_id', $workspaceId)->where('source', $source)
                ->whereNull('epoque_passerelle')->update(['epoque_passerelle' => $epoque]));
        }

        return new LotSuivi($evenements, $suivant, $epoque);
    }

    /**
     * En reprise, une AUTRE époque est rendue à l'appelant (il repart du début de cette époque). La MÊME époque avec un curseur
     * au-delà du dernier numéro (base restaurée d'une copie) est refusée : des numéros déjà rangés désigneraient d'autres
     * événements, ignorés en silence. Il faut alors recréer la base de la passerelle (nouvelle époque).
     */
    private function siReprise(bool $reprise, ?string $connue, mixed $recue): void
    {
        if (! $reprise) {
            return;
        }
        if (is_string($recue) && preg_match(self::EPOQUE, $recue) === 1 && $recue !== $connue) {
            throw new EpoqueServeurChangee($recue);
        }
        throw ServeurEnvoiRefuse::motif('même époque mais compteur revenu en arrière (base restaurée ?) : reprise impossible.');
    }

    /**
     * Une passerelle sert les événements par ESPACE, pas par source : deux sources actives vers la même passerelle rangeraient
     * tout en double. Comparées par adresse configurée (avant l'appel), puis par époque (propre à chaque base de passerelle).
     */
    private function refuserPasserelleJumelle(string $workspaceId, string $source, ?string $base, ?string $epoque = null): void
    {
        $autres = WorkspaceContext::run($workspaceId, fn () => DB::table('envoi_serveurs')->where('workspace_id', $workspaceId)
            ->where('actif', true)->where('source', '<>', $source)->pluck('epoque_passerelle', 'source'));
        foreach ($autres as $autre => $sonEpoque) {
            $p = parse_url(trim($this->acces->lire($workspaceId, (string) $autre)->url ?? $this->propre('urls', (string) $autre)));
            $port = (int) ($p['port'] ?? 443);
            $saBase = 'https://' . rtrim(strtolower((string) ($p['host'] ?? '')), '.') . ($port === 443 ? '' : ':' . $port);
            if ($saBase === $base || ($epoque !== null && $sonEpoque === $epoque)) {
                throw ServeurEnvoiRefuse::configuration('deux sources actives vers la même passerelle : en désactiver une.');
            }
        }
    }

    /**
     * Injection signée (C2-4) : mêmes contrôles locaux que commander(), réponse signée exigée.
     * Un 401 NON signé donne EchecAuthentification ; une panne réseau après l'envoi donne CoupureTransport(true).
     *
     * `reessayer_dans` : en-tête `Retry-After` en secondes. Il n'est PAS couvert par la signature : à borner par l'appelant.
     *
     * @return array{statut: int, json: array<string, mixed>, reessayer_dans: ?int} statuts lus : 202, 401 (signé), 409, 422, 429, 503, 504
     */
    public function injecter(string $workspaceId, string $source, string $corpsJson): array
    {
        $prep = $this->preparer($workspaceId, $source);
        if (strlen($corpsJson) > self::MAX_INJECTION_OCTETS) {
            throw ServeurEnvoiRefuse::motif('injection trop volumineuse.');
        }
        $retour = $this->appeler($prep, $workspaceId, 'POST', SignatureEnvoi::CHEMIN_INJECTIONS, $corpsJson, $corpsJson, [401, 409, 422, 429, 503, 504], true);
        if (! in_array($retour['statut'], [202, 401, 409, 422, 429, 503, 504], true)) {
            throw ServeurEnvoiRefuse::motif('réponse inattendue (statut ' . $retour['statut'] . ').');
        }

        return $retour;
    }

    /**
     * @param  float|null  $secondes  attente la plus longue, préparation comprise ; null : les délais réglés. Un délai réglé plus court est gardé.
     * @return array{statut: int, json: array<string, mixed>}
     */
    public function etatInjection(string $workspaceId, string $source, string $idInjection, ?float $secondes = null): array
    {
        $debut = hrtime(true);
        $prep = $this->preparer($workspaceId, $source);
        if (! SignatureEnvoi::estUuid($idInjection)) {
            throw ServeurEnvoiRefuse::motif('identifiant d\'injection : UUID exigé.');
        }
        if ($secondes !== null) {
            $reste = $secondes - (hrtime(true) - $debut) / 1e9;
            if ($reste < 0.1) { // cURL compte en millisecondes : zéro voudrait dire « sans fin »
                throw ServeurEnvoiRefuse::motif('plus le temps d\'interroger le serveur.');
            }
            // Ici et non sur la requête : les options d'un accès enregistré portent leurs propres délais, qui l'emporteraient.
            $prep['options'] = ['timeout' => min($reste, self::delai('timeout', 10)), 'connect_timeout' => min($reste, self::delai('connect_timeout', 5))] + $prep['options'];
        }

        return $this->appeler($prep, $workspaceId, 'GET', SignatureEnvoi::CHEMIN_INJECTIONS . '/' . $idInjection, '', '');
    }

    /** Forme EXACTE d'une clé publique RSA 2048 (DER en base64), comme le CHECK de `envoi_dkim_publiques` : une clé privée n'y tient pas. */
    private const CLE_PUBLIQUE = '#^MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEA[A-Za-z0-9+/]{342}IDAQAB$#D';

    /** Même forme que la passerelle (`Dkim\CreationCles`). */
    public static function selecteurDkimValide(string $selecteur): bool
    {
        return preg_match('/^[a-z0-9]([a-z0-9-]{0,30}[a-z0-9])?$/D', $selecteur) === 1;
    }

    /**
     * EM-14 : demande au serveur de CRÉER une clé DKIM. Même canal que les autres commandes, sans passer par {@see self::commander()} :
     * le rejoueur ne doit jamais refaire seul une demande confirmée par un code. Seuls la clé publique (forme contrôlée) et un mot
     * d'erreur connu sortent d'ici ; tout autre champ de la réponse est ignoré, jamais cité.
     *
     * @return array{publique?: string, erreur: ?string}
     *
     * @throws ServeurEnvoiRefuse issue inconnue : refaire la demande avec le même `$commandeId`
     */
    public function genererDkim(string $workspaceId, string $source, string $commandeId, string $domaine, string $selecteur, string $role): array
    {
        $prep = $this->preparer($workspaceId, $source);
        if (! SignatureEnvoi::estUuid($commandeId) || ! self::selecteurDkimValide($selecteur) || ! in_array($role, ['principal', 'secours'], true)) {
            throw ServeurEnvoiRefuse::motif('demande de clé DKIM invalide.');
        }
        $corps = json_encode(['commande_id' => $commandeId, 'commande' => 'dkim_generer', 'domaine' => $domaine, 'selecteur' => $selecteur, 'role' => $role], JSON_THROW_ON_ERROR);
        ['statut' => $statut, 'json' => $json] = $this->appeler($prep, $workspaceId, 'POST', SignatureEnvoi::PREFIXE_COMMANDES . 'dkim_generer', $corps, $corps, [404, 409, 422, 503]);
        if ($statut !== 200) {
            $erreur = $json['erreur'] ?? null;

            return ['erreur' => is_string($erreur) && preg_match('/^[a-z_]{1,40}$/D', $erreur) === 1 ? $erreur : null];
        }
        $r = is_array($json['resultat'] ?? null) ? $json['resultat'] : [];
        $publique = $r['publique'] ?? null;
        if (($json['statut'] ?? null) !== 'ok' || ($json['commande_id'] ?? null) !== $commandeId || ($r['selecteur'] ?? null) !== $selecteur
            || ! is_string($publique) || preg_match(self::CLE_PUBLIQUE, $publique) !== 1) {
            throw ServeurEnvoiRefuse::motif('réponse invalide (clé DKIM).');
        }

        return ['publique' => $publique, 'erreur' => null];
    }

    /** @return array{epoque: ?string, bloque: bool} */
    private function etatTirage(string $workspaceId, string $source): array
    {
        $ligne = WorkspaceContext::run($workspaceId, fn () => DB::table('envoi_serveurs')->where('workspace_id', $workspaceId)->where('source', $source)->first(['epoque_passerelle', 'tirage_bloque_le']));

        $epoque = $ligne?->epoque_passerelle;

        return ['epoque' => is_string($epoque) ? $epoque : null, 'bloque' => $ligne?->tirage_bloque_le !== null];
    }

    /** Arrêt persistant du tirage de CE serveur jusqu'à intervention humaine. */
    public function arreterTirage(string $workspaceId, string $source, string $motif): void
    {
        Log::critical('envoi.serveur_desynchronise : tirage arrêté, intervention humaine requise.', ['workspace_id' => $workspaceId, 'source' => $source, 'motif' => $motif]);
        WorkspaceContext::run($workspaceId, fn () => DB::table('envoi_serveurs')->where('workspace_id', $workspaceId)->where('source', $source)
            ->update(['tirage_bloque_le' => now(), 'tirage_bloque_motif' => $motif]));
    }

    public function tirageArrete(string $workspaceId, string $source): bool
    {
        return $this->etatTirage($workspaceId, $source)['bloque'];
    }

    /** Alerte critique, arrêt du tirage de CE serveur (persistant), puis exception : le lot n'est jamais utilisé. */
    private function bloquerTirage(string $workspaceId, string $source, string $motif): never
    {
        $this->arreterTirage($workspaceId, $source, $motif);

        throw ServeurEnvoiRefuse::motif('désynchronisation constatée : tirage arrêté pour ce serveur.');
    }

    /**
     * Mesures de santé du serveur (K15) : GET signé, mêmes contrôles locaux que le tirage. Aucune écriture.
     *
     * @return array<string, mixed>
     */
    public function lireSante(string $workspaceId, string $source): array
    {
        // 401 lu : la passerelle SIGNE son refus pour écart d'horloge (`horloge_hors_fenetre`), seulement après avoir vérifié la signature.
        ['statut' => $statut, 'json' => $json] = $this->appeler($this->preparer($workspaceId, $source), $workspaceId, 'GET', SignatureEnvoi::CHEMIN_SANTE, '', '', [401]);
        if ($statut === 401) {
            throw ($json['erreur'] ?? null) === 'horloge_hors_fenetre' ? ServeurEnvoiRefuse::horloge() : ServeurEnvoiRefuse::motif('réponse en erreur (statut 401).');
        }

        return $json;
    }

    public function commander(string $workspaceId, string $source, string $commandeId, string $commande, array $cibles = []): bool
    {
        // TOUS les contrôles locaux (interrupteurs, source active, adresse, garde d'hôte, TLS) AVANT toute trace :
        // une erreur de configuration ou d'appel doit se voir tout de suite, sans intention orpheline.
        $prep = $this->preparer($workspaceId, $source);
        if (! SignatureEnvoi::estUuid($commandeId)) {
            throw ServeurEnvoiRefuse::motif('commande_id : UUID aléatoire exigé.');
        }
        if (! in_array($commande, self::COMMANDES_AUTORISEES, true)) {
            throw ServeurEnvoiRefuse::motif('commande hors liste blanche.');
        }
        self::controlerCibles($commande, $cibles);
        // Intention journalisée (avec sa source) AVANT le réseau : si l'appel échoue, la commande reste « non
        // acquittée » et sera rejouée avec le MÊME commande_id (le serveur est idempotent). Jamais perdue.
        $this->journal->enregistrer($workspaceId, $commandeId, $commande, $source, $cibles);

        return $this->emettre($prep, $workspaceId, $commandeId, $commande, $cibles);
    }

    /** La préparation (hôte résolu, TLS) peut durer : l'arrêt est recherché APRÈS elle, sous le verrou qui écrit l'intention. */
    public function reprendre(string $workspaceId, string $source, string $commandeId, int $repere): bool
    {
        $prep = $this->preparer($workspaceId, $source);
        if (! SignatureEnvoi::estUuid($commandeId)) {
            throw ServeurEnvoiRefuse::motif('commande_id : UUID aléatoire exigé.');
        }
        if (! $this->journal->enregistrerReprise($workspaceId, $commandeId, $source, $repere)) {
            return false;
        }
        $this->emettre($prep, $workspaceId, $commandeId, 'reprise', []);

        return true;
    }

    /**
     * @param  array{secret: string, cle: string, cible: array{base: string, hote: string, port: int, ip: string}, options: array<string, mixed>}  $prep
     * @param  list<string>  $cibles
     * @return bool faux : déjà acquittée, rien n'est renvoyé
     */
    private function emettre(array $prep, string $workspaceId, string $commandeId, string $commande, array $cibles): bool
    {
        if ($this->journal->estAcquittee($workspaceId, $commandeId)) {
            return false;
        }
        $corps = self::corps($commandeId, $commande, $cibles);
        ['json' => $json] = $this->appeler($prep, $workspaceId, 'POST', SignatureEnvoi::PREFIXE_COMMANDES . $commande, $corps, $corps);
        // Une reprise ne se présume pas : sans « ok » explicite pour CETTE commande, elle reste sans acquittement (état inconnu, rejouée).
        if ($commande === 'reprise' && (($json['statut'] ?? null) !== 'ok' || ($json['commande_id'] ?? null) !== $commandeId)) {
            throw ServeurEnvoiRefuse::motif('réponse invalide (reprise non confirmée).');
        }
        $this->journal->acquitter($workspaceId, $commandeId);

        return true;
    }

    /**
     * Corps JSON EXACT d'une commande (contrat v3) : `cibles` n'existe que pour `retrait`. Le rejeu rend les mêmes octets.
     *
     * @param  list<string>  $cibles
     */
    public static function corps(string $commandeId, string $commande, array $cibles): string
    {
        $donnees = ['commande_id' => $commandeId, 'commande' => $commande];
        if ($commande === 'retrait') {
            $donnees['cibles'] = $cibles;
        }

        return json_encode($donnees, JSON_THROW_ON_ERROR);
    }

    /**
     * Un retrait sans cible n'a aucun sens sûr : refusé ICI, avant toute trace et tout réseau.
     *
     * @param  array<mixed>  $cibles
     */
    private static function controlerCibles(string $commande, array $cibles): void
    {
        if ($commande !== 'retrait') {
            if ($cibles !== []) {
                throw ServeurEnvoiRefuse::motif('cibles interdites hors retrait.');
            }

            return;
        }
        if ($cibles === [] || ! array_is_list($cibles) || count($cibles) > self::MAX_CIBLES_RETRAIT || count(array_unique($cibles)) !== count($cibles)) {
            throw ServeurEnvoiRefuse::motif('retrait : 1 à ' . self::MAX_CIBLES_RETRAIT . ' cibles distinctes exigées.');
        }
        foreach ($cibles as $cible) {
            if (! is_string($cible) || ! SignatureEnvoi::estUuid($cible)) {
                throw ServeurEnvoiRefuse::motif('retrait : chaque cible est un identifiant d’injection (UUID).');
            }
        }
    }

    private function controlesGeneraux(): void
    {
        if (DB::transactionLevel() > 0
            && ! ((bool) config('envoi.serveur.tolere_transaction_englobante', false) && app()->environment('testing'))) {
            throw ServeurEnvoiRefuse::motif('appel réseau refusé dans une transaction ouverte.');
        }
        if (config('envoi.reel_actif') !== true) {
            throw ServeurEnvoiRefuse::motif('envoi réel éteint (ENVOI_REEL_ACTIF), appel refusé.');
        }
        if (config('envoi.k1_actif') !== true) {
            throw ServeurEnvoiRefuse::motif('serveur d’envoi K1 éteint (ENVOI_K1_ACTIF), appel refusé.');
        }
    }

    /** Configuration PROPRE à la source, sans aucun repli sur une valeur globale. */
    private function propre(string $cle, string $source): string
    {
        $table = config('envoi.serveur.' . $cle, []);
        $valeur = is_array($table) ? ($table[$source] ?? '') : '';

        return is_string($valeur) ? $valeur : '';
    }

    private function cleIdPour(string $source): string
    {
        $cle = $this->propre('cles', $source);

        return preg_match('/^[A-Za-z0-9_-]{1,32}$/', $cle) === 1 ? $cle : (string) config('envoi.serveur.cle_id', '1');
    }

    private static function delai(string $cle, int $defaut): int
    {
        return max(1, min(30, (int) config('envoi.serveur.' . $cle, $defaut))); // jamais 0 (= infini), jamais > 30 s
    }

    /**
     * Tous les contrôles locaux, sans réseau ni écriture.
     *
     * @return array{secret: string, cle: string, cible: array{base: string, hote: string, port: int, ip: string}, options: array<string, mixed>}
     */
    private function preparer(string $workspaceId, string $source): array
    {
        $this->controlesGeneraux();
        $acces = $this->acces->lire($workspaceId, $source); // null : aucun accès enregistré, l'environnement fait foi
        $secret = $acces->secret ?? $this->propre('secrets', $source);
        if ($secret === '') {
            throw ServeurEnvoiRefuse::configuration('secret HMAC propre à la source absent, appel refusé.');
        }
        $actif = WorkspaceContext::run($workspaceId, fn () => DB::table('envoi_serveurs')
            ->where('workspace_id', $workspaceId)->where('source', $source)->where('actif', true)->exists());
        if (! $actif) {
            throw ServeurEnvoiRefuse::motif('source inconnue ou inactive.');
        }
        $url = $acces->url ?? $this->propre('urls', $source);
        if ($url === '') {
            throw ServeurEnvoiRefuse::configuration('adresse propre à la source absente de la configuration.');
        }
        $cible = $acces === null ? GardeHoteServeur::controler($url, $this->resolveur) : GardeHoteServeur::controlerAccesEnregistre($url, $this->resolveur);
        $max = self::MAX_CORPS_OCTETS;
        $options = GardeHoteServeur::optionsHttp($cible, $acces) + [
            // Plafond en FLUX (compteur d'octets) : vaut aussi sans Content-Length ; l'en-tête sert de coupe-circuit précoce.
            'sink' => new FluxReponsePlafonne($max),
            'on_headers' => function ($r) use ($max): void {
                if ((int) $r->getHeaderLine('Content-Length') > $max) {
                    throw new \RuntimeException('corps trop volumineux');
                }
            },
        ];

        return ['secret' => $secret, 'cle' => $this->cleIdPour($source), 'cible' => $cible, 'options' => $options];
    }

    /**
     * @param  array{secret: string, cle: string, cible: array{base: string, hote: string, port: int, ip: string}, options: array<string, mixed>}  $prep
     * @param  list<int>  $statutsLus  statuts non 2xx dont le corps SIGNÉ est lu (au lieu d'un refus)
     * @return array{statut: int, json: array<string, mixed>, reessayer_dans: ?int}
     */
    private function appeler(array $prep, string $workspaceId, string $methode, string $chemin, string $signe, string $corps, array $statutsLus = [], bool $injection = false): array
    {
        $secret = $prep['secret'];
        $ts = (string) Carbon::now('UTC')->getTimestamp();
        $nonce = (string) Str::uuid();
        $requete = Http::connectTimeout(self::delai('connect_timeout', 5))
            ->timeout(self::delai('timeout', 10))
            ->withOptions($prep['options'])
            ->withHeaders([
                'X-Envoi-Timestamp' => $ts,
                'X-Envoi-Nonce' => $nonce,
                'X-Envoi-Workspace' => $workspaceId,
                'X-Envoi-Signature' => SignatureEnvoi::entete($prep['cle'], SignatureEnvoi::signer($secret, SignatureEnvoi::chargeRequete($methode, $chemin, $ts, $nonce, $workspaceId, $signe))),
            ]);
        try {
            $reponse = $methode === 'GET'
                ? $requete->get($prep['cible']['base'] . $chemin . '?' . $signe)
                : $requete->withBody($corps, 'application/json')->post($prep['cible']['base'] . $chemin);
        } catch (Throwable) {
            // Injection : le message a pu partir avant la coupure ou le délai : sort INCERTAIN, jamais renvoyé à l'aveugle.
            throw $injection ? new CoupureTransport(true) : ServeurEnvoiRefuse::motif('injoignable ou en échec réseau.');
        }
        if ($injection && $reponse->status() === 401 && ! $this->reponseSignee($reponse, $secret, $nonce, $workspaceId)) {
            throw new EchecAuthentification; // la passerelle refuse nos identifiants : refus NON signé
        }

        $delai = $reponse->header('Retry-After');

        return [
            'statut' => $reponse->status(), 'json' => $this->lireReponse($reponse, $secret, $nonce, $workspaceId, $statutsLus),
            'reessayer_dans' => preg_match('/^\d{1,6}$/D', $delai) === 1 ? (int) $delai : null,
        ];
    }

    private function reponseSignee(Response $reponse, #[\SensitiveParameter] string $secret, string $nonce, string $workspaceId): bool
    {
        [, $recue] = SignatureEnvoi::analyser($reponse->header('X-Envoi-Signature') ?: null);
        $recue = str_starts_with($recue, 'sha256=') ? substr($recue, 7) : $recue;

        return $recue !== '' && hash_equals(SignatureEnvoi::signer($secret, SignatureEnvoi::chargeReponse($nonce, $workspaceId, $reponse->status(), $reponse->body())), $recue);
    }

    /**
     * @param  list<int>  $statutsLus
     * @return array<string, mixed>
     */
    private function lireReponse(Response $reponse, #[\SensitiveParameter] string $secret, string $nonce, string $workspaceId, array $statutsLus = []): array
    {
        if (! $reponse->successful() && ! in_array($reponse->status(), $statutsLus, true)) {
            throw ServeurEnvoiRefuse::motif('réponse en erreur (statut ' . $reponse->status() . ').');
        }
        $corps = $reponse->body();
        if (strlen($corps) > self::MAX_CORPS_OCTETS) {
            throw ServeurEnvoiRefuse::motif('réponse trop volumineuse.');
        }
        [, $recue] = SignatureEnvoi::analyser($reponse->header('X-Envoi-Signature') ?: null);
        $attendue = SignatureEnvoi::signer($secret, SignatureEnvoi::chargeReponse($nonce, $workspaceId, $reponse->status(), $corps));
        $recue = str_starts_with($recue, 'sha256=') ? substr($recue, 7) : $recue;
        if ($recue === '' || ! hash_equals($attendue, $recue)) {
            throw ServeurEnvoiRefuse::motif('signature de réponse invalide.');
        }
        $json = json_decode($corps, true);
        if (! is_array($json) || ($json['workspace_id'] ?? null) !== $workspaceId) {
            throw ServeurEnvoiRefuse::motif('réponse invalide (espace).');
        }

        return $json;
    }
}
