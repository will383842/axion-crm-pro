<?php

namespace App\Services\Audit;

use Generator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use stdClass;
use Throwable;

/**
 * Audit append-only avec chaîne cryptographique vérifiable.
 *   hash_n = sha256( hash_(n-1) || canonical_json(row_n) || secret )
 *
 * INVARIANT CENTRAL : la forme canonicalisée à l'ÉCRITURE doit être exactement
 * celle recalculée à la RELECTURE. C'est le contrat que `canonical()` garantit :
 * il accepte la forme « colonnes de la table » (event_type / status_code) et
 * tolère la forme « appelant » (method / status) pour rester rétro-compatible.
 * Sans cet alignement, `verifyChain()` retourne false sur une chaîne pourtant
 * intacte — et l'alerte d'intégrité ne veut plus rien dire.
 */
class AuditHashChain
{
    /**
     * Sentinelle du maillon zéro. 64 zéros hex = même largeur qu'un SHA-256,
     * ce qui préserve l'invariant « prev_hash est toujours un digest 64-hex ».
     * NB (rectifié le 2026-08-22, B16-014) : ce commentaire annonçait un DEFAULT
     * SQL `'GENESIS'` sur `audit_logs.prev_hash`. C'était faux depuis la
     * migration 2026_08_16_000001, qui l'avait remplacé par `repeat('0', 64)`.
     * La colonne n'a plus AUCUN défaut depuis 2026_08_22_150000 (B16-013) : un
     * INSERT qui omet `prev_hash` échoue franchement, au lieu de créer en
     * silence une ligne que `verifyChain()` dénoncerait plus tard comme
     * falsifiée. Ce service, lui, fournit toujours `prev_hash` explicitement.
     */
    public const GENESIS_PREV_HASH = '0000000000000000000000000000000000000000000000000000000000000000';

    /**
     * Valeur historiquement livree PAR DEFAUT DANS LE CODE SOURCE.
     *
     * Un secret ecrit dans un depot n'est pas un secret : quiconque lit le code
     * peut recalculer toute la chaine. On la garde nommee pour la RECONNAITRE et
     * la refuser, pas pour s'en servir.
     */
    public const SECRET_DE_DEVELOPPEMENT = 'dev-only-secret-change-me';

    /** Type de la ligne repère posée à la main par `audit:poser-repere`. */
    public const REPERE = 'audit.repere';

    private string $secret;

    /** N'alerte qu'une fois par processus : sinon le journal noie son propre signal. */
    private static bool $alerteEmise = false;

    public function __construct()
    {
        // Constat P5-HMAC-002, deuxieme cas. Ce secret etait lu par `env()`
        // brut, sans entree `config/` -- voir `config/services.php`.
        $this->secret = (string) config('services.audit.hash_chain_secret', '');
    }

    /**
     * Le secret est-il utilisable ? Sinon la chaine ne prouve RIEN.
     *
     * 🔴 Mesure le 2026-08-19 (audit 360, B16-001, S0) : le code livrait par
     * defaut une valeur PUBLIQUE, ecrite en clair dans un depot public. Quiconque
     * peut lire cette ligne peut forger n'importe quel maillon : la chaine cesse
     * d'etre une preuve et devient une decoration.
     *
     * ⚠️ RECTIFICATION du 2026-08-20. Ce commentaire affirmait que le secret
     * « est la CHAINE VIDE en production ». C'est FAUX, et c'etait invérifiable
     * par celui qui l'a ecrit : il n'a aucun acces au serveur. L'agent 40, qui
     * l'avait, a mesure DEUX FOIS sur l'application de production en marche,
     * sans jamais afficher la valeur : longueur 64 caracteres, differente de la
     * chaine vide ET de la valeur de developpement. Le constat B16-001 est donc
     * REFUTE POUR LA PRODUCTION au registre.
     *
     * Le defaut que ce code corrige subsiste entierement : il ne porte pas sur
     * la valeur du secret, mais sur CE QUE LA VERIFICATION REPOND quand le
     * secret manque. Elle repondait `valid: true`. Un controle d'integrite qui
     * affirme « tout va bien » sans pouvoir le savoir est pire qu'un controle
     * absent : il endort celui qui le lit.
     */
    public function secretEstUtilisable(): bool
    {
        return $this->secret !== '' && $this->secret !== self::SECRET_DE_DEVELOPPEMENT;
    }

    /** Pourquoi le secret est refuse, en clair, pour l'exploitant. */
    public function raisonSecretInutilisable(): ?string
    {
        if ($this->secret === '') {
            return "AUDIT_HASH_CHAIN_SECRET n'est pas defini : la chaine d'audit ne prouve rien.";
        }

        if ($this->secret === self::SECRET_DE_DEVELOPPEMENT) {
            return 'AUDIT_HASH_CHAIN_SECRET porte encore la valeur de developpement, publiee dans le code source.';
        }

        return null;
    }

    private function signalerSecretAbsent(): void
    {
        if (self::$alerteEmise || $this->secretEstUtilisable()) {
            return;
        }

        self::$alerteEmise = true;
        Log::error("Chaine d'audit : " . $this->raisonSecretInutilisable());
    }

    /** @param  array<string,mixed>  $row */
    public function record(array $row): int
    {
        // On CONTINUE d'ecrire meme sans secret : perdre la trace serait pire que
        // de la garder faible, et ce service tourne sur chaque requete - le faire
        // echouer rendrait l'API entierement indisponible. Mais on le DIT, une
        // fois par processus, au niveau erreur.
        $this->signalerSecretAbsent();

        try {
            return $this->ecrire($row);
        } catch (Throwable $e) {
            // Compté ici, pour TOUS les appelants (beaucoup avalent l'erreur) ; relancé tel quel.
            EchecsJournal::noter($e);

            throw $e;
        }
    }

    /** @param  array<string,mixed>  $row */
    private function ecrire(array $row): int
    {
        return (int) DB::transaction(function () use ($row) {
            // Sérialise les écritures de la chaîne : deux inserts concurrents
            // liraient le même maillon de tête et produiraient deux lignes
            // pointant sur le même prev_hash — chaîne définitivement cassée.
            // Verrou de transaction : relâché au COMMIT/ROLLBACK.
            $this->verrouiller();

            $prev = DB::selectOne('SELECT id, current_hash FROM audit_logs ORDER BY id DESC LIMIT 1');
            $prevHash = $prev->current_hash ?? self::GENESIS_PREV_HASH;

            // On construit la ligne TELLE QU'ELLE SERA STOCKÉE, puis on hashe
            // cette forme-là : c'est la seule que `verifyChain()` relira.
            $stored = [
                'workspace_id' => $row['workspace_id'] ?? null,
                'user_id' => $row['user_id'] ?? null,
                'event_type' => $row['method'] ?? 'unknown',
                'path' => $row['path'] ?? null,
                'status_code' => $row['status'] ?? null,
                'ip' => $row['ip'] ?? null,
                'user_agent' => $row['user_agent'] ?? null,
                'payload_hash' => $row['payload_hash'] ?? null,
            ];

            $currentHash = $this->condense($prevHash, $stored);

            return DB::table('audit_logs')->insertGetId($stored + [
                'prev_hash' => $prevHash,
                'current_hash' => $currentHash,
                'created_at' => now(),
            ]);
        });
    }

    /** Vrai seulement si TOUTE la chaîne a été lue et vérifiée ; faux ne veut pas dire « modifiée » : voir `controler()`. */
    public function verifyChain(?int $maxRows = null): bool
    {
        return $this->controler($maxRows)['etat'] === 'intacte';
    }

    /**
     * Le contrôle complet, en lecture seule. États :
     *  - `intacte`    : tout a été lu, tout correspond ;
     *  - `partielle`  : une partie n'est PAS PROUVÉE : l'adresse de lignes d'ancienne forme a été réduite après 30 jours,
     *                   leur condensé ne se recalcule plus. Leurs liens ne suffisent pas : on peut les recoudre.
     *                   Un repère prouve seulement qu'elles n'ont pas changé DEPUIS qu'il est posé ;
     *  - `impossible` : secret inutilisable (B16-001), ou lignes cachées au rôle courant par une règle de la base ;
     *  - `vide`       : aucun maillon, donc rien de prouvé (X39-035) ;
     *  - `rompue`     : un maillon est en défaut ; le premier est donné.
     *
     * @return array{etat: string, raison: string|null, lignes: int, non_verifiables: int, liens_rompus: int, contenus_rompus: int, premier_maillon: array{id: int, date: string, nature: string, espace: string|null}|null, cle_probable: bool, reperes: int, sceau: string, non_prouvees_jusqu_au: int}
     */
    public function controler(?int $maxRows = null): array
    {
        $bilan = [
            'etat' => 'impossible', 'raison' => null, 'lignes' => 0, 'non_verifiables' => 0,
            'liens_rompus' => 0, 'contenus_rompus' => 0, 'premier_maillon' => null, 'cle_probable' => false,
            'reperes' => 0, 'sceau' => '', 'non_prouvees_jusqu_au' => 0,
        ];
        if (! $this->secretEstUtilisable()) {
            $this->signalerSecretAbsent();

            return ['raison' => $this->raisonSecretInutilisable()] + $bilan;
        }
        if (DB::scalar("SELECT row_security_active('audit_logs')")) {
            return ['raison' => 'Une règle de la base cache une partie du journal à l’application : contrôle impossible.'] + $bilan;
        }

        $reduiteAvant = now()->subDays(30);
        $prevHash = self::GENESIS_PREV_HASH;
        $bonsAvantDefaut = $bons = 0;
        $formeNouvelle = false;
        $dateRepere = null;
        $dernierLu = 0;
        $defaut = function (stdClass $row, string $nature) use (&$bilan): void {
            // Un défaut peut être tranché après coup (lignes en attente d'un repère) : on garde le plus ancien.
            if ($bilan['premier_maillon'] === null || (int) $row->id < $bilan['premier_maillon']['id']) {
                $bilan['premier_maillon'] = ['id' => (int) $row->id, 'date' => Carbon::parse($row->created_at)->toIso8601String(), 'nature' => $nature, 'espace' => $row->workspace_id];
            }
        };
        // Lignes dont le condensé ne se recalcule plus, en attente d'un repère. Avant la forme nouvelle : non prouvées
        // (le numéro suffit, il peut y en avoir beaucoup). Après elle : en défaut.
        /** @var list<int> $anciennes */
        $anciennes = [];
        /** @var list<stdClass> $tardives */
        $tardives = [];
        // Tranche les lignes en attente jusqu'à ce numéro ; les suivantes étaient vérifiables quand le repère les a scellées.
        $trancher = function (int $jusquAu) use (&$bilan, &$anciennes, &$tardives, $defaut): void {
            foreach ($anciennes as $id) {
                if ($id <= $jusquAu) {
                    $bilan['non_verifiables']++;
                    $bilan['non_prouvees_jusqu_au'] = max($bilan['non_prouvees_jusqu_au'], $id);
                }
            }
            foreach ($tardives as $ligne) {
                if ((int) $ligne->id <= $jusquAu) {
                    $bilan['contenus_rompus']++;
                    $defaut($ligne, 'contenu');
                }
            }
            $anciennes = $tardives = [];
        };
        $sceau = hash_init('sha256', HASH_HMAC, 'repere|' . $this->secret);

        foreach ($this->lignes($maxRows) as $row) {
            if (! hash_equals($prevHash, (string) $row->prev_hash)) {
                $bilan['liens_rompus']++;
                $defaut($row, 'lien');
            }

            $forme = $this->formeReconnue((array) $row);
            if ($forme !== null) {
                $bons++;
            } elseif ($row->ip !== null && $row->ip === self::adresseReduite($row->ip) && $reduiteAvant->gt($row->created_at)) {
                if ($formeNouvelle) {
                    $tardives[] = $row;
                } else {
                    $anciennes[] = (int) $row->id;
                }
            } else {
                $bilan['contenus_rompus']++;
                $bonsAvantDefaut = $bons;
                $defaut($row, 'contenu');
            }

            if ($forme === 2 && $row->event_type === self::REPERE) {
                $bilan['reperes']++;
                $dateRepere ??= Carbon::parse($row->created_at)->timezone('Europe/Paris')->format('d/m/Y');
                if (hash_equals(hash_final(hash_copy($sceau)), (string) $row->payload_hash)) {
                    // Scellées et inchangées : son chemin dit jusqu'où l'état d'avant lui n'était déjà plus prouvé.
                    $trancher((int) substr((string) strrchr((string) $row->path, '='), 1));
                } else {
                    $defaut($row, 'repere');
                }
            }

            $formeNouvelle = $formeNouvelle || $forme === 2;
            $bilan['lignes']++;
            hash_update($sceau, $this->ligneScellee($row));
            $prevHash = (string) $row->current_hash;
            $dernierLu = (int) $row->id;
        }
        // Lecture limitée, et un repère existe plus loin : lui seul peut trancher ces lignes. Ni prouvées, ni en défaut.
        $repereNonLu = $maxRows !== null && ($anciennes !== [] || $tardives !== [])
            && DB::table('audit_logs')->where('event_type', self::REPERE)->where('id', '>', $dernierLu)->exists();
        if ($repereNonLu) {
            $bilan['non_verifiables'] += count($anciennes) + count($tardives);
            $anciennes = $tardives = [];
        }
        $sansRepere = $anciennes !== [];
        $trancher(PHP_INT_MAX);
        $bilan['sceau'] = hash_final($sceau);

        // Tous les défauts de contenu se suivent depuis le début, sans une ligne bonne au milieu : le secret a sans doute changé.
        $bilan['cle_probable'] = $bilan['contenus_rompus'] > 1 && $bonsAvantDefaut === 0 && $bilan['liens_rompus'] === 0;
        $bilan['etat'] = match (true) {
            $bilan['lignes'] === 0 => 'vide',
            $bilan['premier_maillon'] !== null => 'rompue',
            $bilan['non_verifiables'] > 0 => 'partielle',
            default => 'intacte',
        };
        $bilan['raison'] = match ($bilan['etat']) {
            'vide' => $this->raisonChaineVide(),
            'partielle' => $repereNonLu
                ? "Lecture arrêtée après {$bilan['lignes']} ligne(s), avant un repère qui peut en couvrir : non tranché. Relancer sans `--max`."
                : 'Non prouvé : l’adresse de lignes anciennes a été réduite après 30 jours (protection des données), leur contenu ne peut plus être revérifié. '
                . ($sansRepere || $dateRepere === null
                    ? 'Et aucun repère ne les couvre toutes : une modification de ces lignes ne se verrait pas.'
                    : "Elles n’ont pas changé depuis le repère du {$dateRepere} ; ce qui s’est passé avant lui reste non prouvé."),
            default => null,
        };

        return $bilan;
    }

    /**
     * Ajoute en FIN de chaîne une ligne repère qui scelle l'état présent de toutes les lignes d'avant. Aucune autre ligne
     * n'est touchée. Geste manuel. Refusé si la chaîne n'est pas lisible ou déjà rompue : on ne scelle pas un défaut.
     *
     * @return array{id: int|null, bilan: array<string, mixed>}
     */
    public function poserRepere(): array
    {
        return DB::transaction(function (): array {
            // Même verrou que l'écriture : rien ne s'ajoute entre la lecture et le repère.
            $this->verrouiller();
            $bilan = $this->controler();
            if (! in_array($bilan['etat'], ['intacte', 'partielle'], true)) {
                return ['id' => null, 'bilan' => $bilan];
            }

            return ['bilan' => $bilan, 'id' => $this->record([
                'method' => self::REPERE,
                'path' => "lignes={$bilan['lignes']} non_prouvees_jusqu_au={$bilan['non_prouvees_jusqu_au']}",
                'payload_hash' => $bilan['sceau'],
            ])];
        });
    }

    private function verrouiller(): void
    {
        DB::statement("SELECT pg_advisory_xact_lock(hashtext('audit_logs.hash_chain'))");
    }

    /**
     * Ce qu'un repère scelle d'une ligne : tout, sauf l'adresse entière, prise RÉDUITE pour survivre à la règle des 30 jours.
     * La date et l'agent, absents du condensé de la ligne, sont scellés ici.
     */
    private function ligneScellee(stdClass $row): string
    {
        return json_encode([
            (int) $row->id, $row->epoque, $row->prev_hash, $row->current_hash, $row->user_agent,
            $this->canonical(['ip' => self::adresseReduite($row->ip)] + (array) $row),
        ], JSON_THROW_ON_ERROR) . "\n";
    }

    /**
     * Les lignes dans l'ordre de la chaîne, par paquets : une seule requête sur tout le journal chargerait tout en
     * mémoire et finirait par dépasser le délai SQL du web.
     *
     * @return Generator<int, stdClass>
     */
    private function lignes(?int $maxRows): Generator
    {
        $dernier = null;
        $reste = $maxRows ?? PHP_INT_MAX;
        while ($reste > 0) {
            // `epoque` : la date sans fuseau de session, stable d'une connexion à l'autre.
            $paquet = DB::table('audit_logs')->selectRaw('*, extract(epoch FROM created_at)::text AS epoque')
                ->when($dernier !== null, fn ($q) => $q->whereRaw('(id, created_at) > (?, ?)', [$dernier?->id, $dernier?->created_at]))
                ->orderBy('id')->orderBy('created_at')->limit(min(5000, $reste))->get();
            yield from $paquet;
            $dernier = $paquet->last();
            $reste -= $paquet->count();
            if ($paquet->count() < 5000) {
                return;
            }
        }
    }

    /** Le journal porte-t-il au moins un maillon ? */
    public function chaineEstVide(): bool
    {
        return ! DB::table('audit_logs')->exists();
    }

    /** Pourquoi un journal vide ne vaut pas un journal valide. */
    public function raisonChaineVide(): string
    {
        return "Le journal d'audit est VIDE : la chaine ne porte aucun maillon, "
            . "elle ne prouve donc rien. Sur une installation neuve c'est normal ; "
            . 'sur un systeme en service, cela signifie que le journal a ete efface.';
    }

    /**
     * Forme écrite depuis le 24/12/2026 : l'adresse entre RÉDUITE dans le condensé (/24 ou /48, comme `rgpd:anonymize-ips`),
     * si bien que la réduction des 30 jours ne rompt plus rien. Prix : les derniers octets de l'adresse ne sont plus
     * couverts. Les lignes déjà écrites gardent leur forme et ne sont pas touchées : `formeReconnue()` accepte les deux.
     *
     * @param  array<string,mixed>  $row
     */
    private function condense(string $prevHash, array $row): string
    {
        $row['ip'] = self::adresseReduite(self::normalizeText($row['ip'] ?? null));

        return hash('sha256', $prevHash . 'v2' . $this->canonical($row) . $this->secret);
    }

    /**
     * Sous quelle forme le condensé de la ligne se recalcule : 2 (nouvelle), 1 (ancienne), `null` (aucune).
     *
     * @param  array<string,mixed>  $row
     */
    private function formeReconnue(array $row): ?int
    {
        $prev = (string) $row['prev_hash'];
        $lu = (string) $row['current_hash'];

        return match (true) {
            hash_equals($this->condense($prev, $row), $lu) => 2,
            hash_equals(hash('sha256', $prev . $this->canonical($row) . $this->secret), $lu) => 1,
            default => null,
        };
    }

    private static function adresseReduite(?string $ip): ?string
    {
        $octets = $ip === null ? false : @inet_pton($ip);
        if ($octets === false) {
            return $ip;
        }
        $gardes = strlen($octets) === 4 ? 3 : 6;

        return (string) inet_ntop(str_pad(substr($octets, 0, $gardes), strlen($octets), "\0"));
    }

    /**
     * Représentation canonique STABLE d'une ligne d'audit.
     *
     * Accepte indifféremment la forme « colonnes » (event_type, status_code) et
     * la forme « appelant » (method, status). Les valeurs sont normalisées en
     * type PHP fixe : Postgres peut rendre un SMALLINT en chaîne selon le
     * driver, et json_encode(200) !== json_encode("200").
     *
     * @param  array<string,mixed>  $row
     */
    private function canonical(array $row): string
    {
        $payload = [
            'workspace_id' => self::normalizeId($row['workspace_id'] ?? null),
            'user_id' => self::normalizeId($row['user_id'] ?? null),
            'method' => self::normalizeText($row['event_type'] ?? $row['method'] ?? null),
            'path' => self::normalizeText($row['path'] ?? null),
            'status' => self::normalizeInt($row['status_code'] ?? $row['status'] ?? null),
            'ip' => self::normalizeText($row['ip'] ?? null),
            'payload_hash' => self::normalizeText($row['payload_hash'] ?? null),
        ];
        ksort($payload);

        return json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /** UUID : Postgres restitue toujours en minuscules, on aligne l'écriture. */
    private static function normalizeId(mixed $v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }

        return strtolower((string) $v);
    }

    private static function normalizeText(mixed $v): ?string
    {
        return $v === null ? null : (string) $v;
    }

    private static function normalizeInt(mixed $v): ?int
    {
        return $v === null ? null : (int) $v;
    }
}
