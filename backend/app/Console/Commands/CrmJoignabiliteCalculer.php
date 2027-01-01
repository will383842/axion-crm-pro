<?php

namespace App\Console\Commands;

use App\Console\Concerns\ArretSurSignal;
use App\Crm\EspaceProspection;
use App\Crm\Joignabilite\Joignabilite;
use App\Services\Audit\AuditHashChain;
use App\Support\CodeErreurSql;
use App\Support\WorkspaceContext;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * CALCUL DE LA JOIGNABILITÉ — `companies.joignabilite` et `contacts.joignabilite`
 * (chantier D, définition dans `App\Crm\Joignabilite\Joignabilite`).
 *
 *  - PAR LOTS d'entreprises (`--lot`, 1 000 par défaut), chacune avec SES
 *    personnes, chaque lot dans SA transaction courte (`lock_timeout` 5 s) ;
 *  - curseur par identifiant : interrompue, elle dit où reprendre
 *    (`--depuis-id`) ; `--reprendre` lit lui-même ce point au journal
 *    d'audit ;
 *  - un lot qui bute sur un verrou est REJOUÉ, avec des pauses croissantes
 *    (28/12/2026 : un seul verrou de nuit avait arrêté tout le passage) ;
 *  - idempotente : un état qui n'a pas changé n'est pas réécrit ;
 *  - `updated_at` n'est pas touché (`app.conserver_updated_at`) : calculer
 *    n'est pas modifier la fiche ;
 *  - RIEN n'est supprimé, aucune adresse n'est réécrite — seule la colonne
 *    `joignabilite` est écrite ;
 *  - journalisée : une entrée de la chaîne d'audit par lot écrit, une de fin ;
 *    aucune adresse à l'écran ni au journal, seulement des nombres.
 *
 * `--tranche=2/6` : une part des fiches seulement, toujours la même (numéro modulo 6). Chaque part se joue seule, à blanc comme en réel : un
 * passage coupé ne perd que la sienne. À blanc, les nombres des parts s'additionnent ; une part seule n'est jamais un total.
 *
 * `--dry-run` lit et calcule TOUT avec le même code, n'écrit RIEN, et annonce
 * la répartition qu'aurait l'exécution.
 *
 * `crm:emails:verifier` recalcule lui-même les fiches dont il change une
 * vérification. Cette commande sert au PREMIER calcul, et à rafraîchir après
 * des oppositions ou des rebonds (l'état est une photo — l'envoi, lui,
 * repose la question adresse par adresse).
 */
class CrmJoignabiliteCalculer extends Command
{
    use ArretSurSignal;

    protected $signature = 'crm:joignabilite:calculer
                            {--dry-run : Tout lire et calculer, ne RIEN écrire}
                            {--workspace= : Identifiant ou slug de l\'espace (défaut : l\'espace business des campagnes)}
                            {--lot=1000 : Entreprises par lot (1 à 2000)}
                            {--depuis-id=0 : Reprendre APRÈS cette entreprise}
                            {--reprendre : Repartir du dernier passage réel interrompu depuis moins de 24 h (sinon du début)}
                            {--tranche= : « 2/6 » = la 2e des 6 tranches de toutes les fiches (vide = toutes ; jamais avec un point de reprise)}
                            {--max-lots=0 : S\'arrêter après N lots (0 = jusqu\'au bout)}
                            {--pause-ms=0 : Pause entre deux lots}
                            {--compteurs-seulement : N\'afficher que des nombres (journaux publics)}';

    protected $description = 'Calcule la joignabilité (e-mail valide, invalide, interdit, non vérifié, téléphone, sans contact) des entreprises et des personnes — sans rien supprimer.';

    private const LOT_MAX = 2000;

    /** Pauses (secondes) avant de rejouer un lot refusé pour un verrou ; la liste épuisée, la commande s'arrête. */
    private const PAUSES_VERROU = [5, 15, 30, 60, 120, 300];

    /** Verrou non obtenu à temps ; interblocage : seuls motifs de rejouer un lot. */
    private const SQLSTATE_VERROU = ['55P03', '40P01'];

    private const REPRISE_HEURES = 24;

    private const TRANCHES_MAX = 50;

    /** Début du résumé d'audit d'une tranche : ses traces ne sont jamais le point de reprise du passage entier. */
    private const TRACE_TRANCHE = 'tranche ';

    /** @var array<string, int> */
    private array $compteurs = [];

    /** @var array<string, array<string, array<string, int>>> table => avant|apres => état => n */
    private array $repartitions = [];

    public function handle(AuditHashChain $audit): int
    {
        $designation = is_string($this->option('workspace')) && $this->option('workspace') !== ''
            ? $this->option('workspace')
            : (string) config('crm.ingest.business_workspace', 'axion-ia');
        $workspaceId = EspaceProspection::resoudre($designation);
        if ($workspaceId === null) {
            $this->error("Espace introuvable : « {$designation} ».");

            return self::FAILURE;
        }
        $lot = (int) $this->option('lot');
        if ($lot < 1 || $lot > self::LOT_MAX) {
            $this->error('--lot : entre 1 et ' . self::LOT_MAX . '.');

            return self::FAILURE;
        }
        $dryRun = (bool) $this->option('dry-run');
        $discret = (bool) $this->option('compteurs-seulement');
        $maxLots = max(0, (int) $this->option('max-lots'));
        $pauseMs = max(0, (int) $this->option('pause-ms'));
        $dernier = max(0, (int) $this->option('depuis-id'));
        if ((bool) $this->option('reprendre')) {
            if ($dernier > 0) {
                $this->error('--reprendre et --depuis-id ne vont pas ensemble.');

                return self::FAILURE;
            }
            $dernier = self::pointDeReprise($workspaceId);
        }
        $tranche = $this->tranche();
        if ($tranche === false || ($tranche !== null && ($dernier > 0 || (bool) $this->option('reprendre')))) {
            $this->error('Tranche refusée : « 2/6 », de 2 à ' . self::TRANCHES_MAX . ' tranches, sans point de reprise.');

            return self::FAILURE;
        }
        $trace = $tranche === null ? '' : self::TRACE_TRANCHE . "{$tranche[0]}/{$tranche[1]}, ";
        $operateur = self::operateur();
        $this->compteurs = array_fill_keys([
            'lots', 'entreprises_lues', 'personnes_lues', 'entreprises_a_modifier', 'personnes_a_modifier',
            'entreprises_modifiees', 'personnes_modifiees', 'lots_rejoues',
        ], 0);
        $this->repartitions = [];

        $this->info(sprintf(
            '%s — espace %s, lots de %d, à partir de l\'id %d.',
            $dryRun ? '[À BLANC] rien ne sera écrit' : 'Calcul de la joignabilité',
            $discret ? '(masqué)' : $workspaceId,
            $lot,
            $dernier,
        ));
        if ($tranche !== null) {
            $this->info("Résultat partiel : tranche {$tranche[0]} sur {$tranche[1]}, à additionner.");
        }

        $termine = false;
        $erreur = null;
        $this->ecouterArret();
        try {
            WorkspaceContext::run($workspaceId, function () use ($workspaceId, $lot, $maxLots, $pauseMs, $dryRun, $audit, $operateur, $tranche, $trace, &$dernier, &$termine, &$erreur): void {
                $univers = Joignabilite::universDe($workspaceId);
                $lots = 0;
                $essais = 0;
                while (true) {
                    $ids = DB::table('companies')
                        ->where('workspace_id', $workspaceId)
                        ->where('id', '>', $dernier)
                        ->whereNull('deleted_at')
                        ->when($tranche !== null, static fn (Builder $q) => $q->whereRaw('id % ? = ?', [$tranche[1] ?? 1, ($tranche[0] ?? 1) - 1]))
                        ->orderBy('id')
                        ->limit($lot)
                        ->pluck('id')
                        ->map(static fn (mixed $id): int => (int) $id)
                        ->all();
                    if ($ids === []) {
                        $termine = true;

                        return;
                    }
                    $bas = min($ids);
                    $haut = max($ids);
                    $avant = $this->compteurs;
                    $avantRepartitions = $this->repartitions;

                    try {
                        if ($dryRun) {
                            $this->compter(Joignabilite::calculer($workspaceId, $ids, $univers));
                        } else {
                            // Relire ET écrire dans la MÊME transaction, fiches et
                            // personnes verrouillées (`FOR UPDATE`) : jamais un état
                            // périmé par-dessus un résultat récent de
                            // `crm:emails:verifier` (réserve R4 de la relecture).
                            DB::transaction(function () use ($workspaceId, $ids, $univers, $audit, $operateur, $trace, $bas, $haut): void {
                                DB::statement("SET LOCAL lock_timeout = '5s'");
                                DB::statement("SET LOCAL app.conserver_updated_at = 'on'");
                                $calcul = Joignabilite::calculer($workspaceId, $ids, $univers, true);
                                $this->compter($calcul);
                                $ecrites = Joignabilite::ecrire($workspaceId, $calcul);
                                $this->compteurs['entreprises_modifiees'] += $ecrites['entreprises'];
                                $this->compteurs['personnes_modifiees'] += $ecrites['personnes'];
                                if ($ecrites['entreprises'] + $ecrites['personnes'] > 0) {
                                    $this->auditer($audit, $workspaceId, $operateur, 'JOIGNABILITE_LOT', 200, [
                                        'ids' => [$bas, $haut],
                                        'entreprises_modifiees' => $ecrites['entreprises'],
                                        'personnes_modifiees' => $ecrites['personnes'],
                                    ], "{$trace}ids {$bas}-{$haut}");
                                }
                            });
                        }
                    } catch (Throwable $e) {
                        // Laravel rend une autre exception pour un interblocage dans une transaction imbriquée (l'audit) : lire la cause.
                        $code = CodeErreurSql::de($e);
                        $erreur = $code !== null ? 'SQLSTATE ' . $code : get_class($e);
                        Log::error('crm:joignabilite:calculer : lot annulé', ['apres_id' => $dernier, 'erreur' => $erreur]);
                        $this->compteurs = $avant;
                        $this->repartitions = $avantRepartitions;
                        if (in_array($code, self::SQLSTATE_VERROU, true) && isset(self::PAUSES_VERROU[$essais])) {
                            Sleep::for(self::PAUSES_VERROU[$essais])->seconds();
                            $essais++;
                            $this->compteurs['lots_rejoues']++;
                            if ($this->arretDemande) {
                                return;
                            }
                            $erreur = null;
                            WorkspaceContext::set($workspaceId); // reposé si la connexion est tombée pendant la pause

                            continue;
                        }

                        return;
                    }

                    $essais = 0;
                    $lots++;
                    $this->compteurs['lots']++;
                    $dernier = $haut;
                    $this->line(sprintf('  lot %d : ids %d à %d', $lots, $bas, $haut));
                    if ($this->arretDemande || ($maxLots > 0 && $lots >= $maxLots)) {
                        return;
                    }
                    if ($pauseMs > 0) {
                        Sleep::usleep($pauseMs * 1000);
                        if ($this->arretRecu()) { // SIGTERM pendant la pause : pas de lot de plus
                            return;
                        }
                    }
                }
            });
        } finally {
            $this->rendreSignaux();
            if (! $dryRun) {
                try {
                    $this->auditer($audit, $workspaceId, $operateur, 'JOIGNABILITE_FIN', $erreur === null ? 200 : 500, [
                        'termine' => $termine, 'dernier_id' => $dernier, 'erreur' => $erreur, 'compteurs' => $this->compteurs,
                    ], $trace . ($termine ? 'terminé' : 'arrêté' . ($erreur !== null ? " ({$erreur})" : '') . " après l'id {$dernier}"));
                } catch (Throwable $e) {
                    Log::error('crm:joignabilite:calculer : entrée d\'audit de fin NON écrite', ['erreur' => get_class($e)]);
                    $erreur ??= 'audit de fin : ' . get_class($e);
                }
            }
        }

        $this->afficherBilan($dryRun);

        if ($erreur !== null) {
            $this->error("ÉCHEC ({$erreur}). Rien n'a été écrit pour le lot en cours ; tout ce qui précède est acquis et journalisé. " . ($tranche === null ? "Reprendre avec : --depuis-id={$dernier}" : 'Relancer la même tranche.'));

            return self::FAILURE;
        }
        if (! $termine) {
            $this->warn('Arrêt demandé. ' . ($tranche === null ? "Reprendre avec : --depuis-id={$dernier}" : 'Relancer la même tranche.'));
        } else {
            $this->info($dryRun ? '[À BLANC] terminé : rien n\'a été écrit.' : 'Calcul terminé.');
        }

        return self::SUCCESS;
    }

    /** @return array{int, int}|false|null [rang, nombre] ; null : toutes les fiches ; false : mal écrite */
    private function tranche(): array|false|null
    {
        $brut = (string) ($this->option('tranche') ?? '');
        if ($brut === '') {
            return null;
        }
        if (preg_match('/^([1-9][0-9]?)\/([1-9][0-9]?)$/D', $brut, $m) !== 1) {
            return false;
        }
        [$rang, $nombre] = [(int) $m[1], (int) $m[2]];

        return $nombre >= 2 && $nombre <= self::TRANCHES_MAX && $rang <= $nombre ? [$rang, $nombre] : false;
    }

    /**
     * @param  array{entreprises: array<int, array{avant: ?string, apres: string}>, personnes: array<int, array{avant: ?string, apres: string}>}  $calcul
     */
    private function compter(array $calcul): void
    {
        foreach (['entreprises', 'personnes'] as $cle) {
            foreach ($calcul[$cle] as $e) {
                $this->compteurs[$cle . '_lues']++;
                if ($e['avant'] !== $e['apres']) {
                    $this->compteurs[$cle . '_a_modifier']++;
                }
                $avant = $e['avant'] ?? '(non calculé)';
                $this->repartitions[$cle]['avant'][$avant] = ($this->repartitions[$cle]['avant'][$avant] ?? 0) + 1;
                $this->repartitions[$cle]['apres'][$e['apres']] = ($this->repartitions[$cle]['apres'][$e['apres']] ?? 0) + 1;
            }
        }
    }

    private function afficherBilan(bool $dryRun): void
    {
        $this->newLine();
        $this->info($dryRun ? '═══ BILAN DE L\'ESSAI À BLANC (rien n\'a été écrit) ═══' : '═══ BILAN DU CALCUL ═══');
        $compteurs = $this->compteurs;
        if ($dryRun) {
            unset($compteurs['entreprises_modifiees'], $compteurs['personnes_modifiees']);
        }
        $this->table(['compteur', 'nombre'], array_map(
            static fn (string $cle, int $n): array => [$cle, $n],
            array_keys($compteurs),
            array_values($compteurs),
        ));
        foreach (['entreprises', 'personnes'] as $cle) {
            $lignes = [];
            foreach (array_merge(Joignabilite::ETATS, ['(non calculé)']) as $etat) {
                $avant = $this->repartitions[$cle]['avant'][$etat] ?? 0;
                $apres = $this->repartitions[$cle]['apres'][$etat] ?? 0;
                if ($avant > 0 || $apres > 0) {
                    $lignes[] = [$etat, $avant, $apres];
                }
            }
            $this->line(ucfirst($cle) . ' :');
            $this->table(['état', 'avant', 'après'], $lignes);
        }
        $this->line('Aucune adresse supprimée ni réécrite : seule la colonne `joignabilite` est écrite.');
    }

    /** « utilisateur@hôte » du processus qui a lancé la commande. */
    private static function operateur(): string
    {
        $utilisateur = get_current_user();
        $hote = gethostname();

        return ($utilisateur !== '' ? $utilisateur : '?') . '@' . ($hote !== false ? $hote : '?');
    }

    /**
     * Où reprendre : la dernière trace d'audit d'un passage réel de cet espace. « Terminé », ou rien depuis 24 h :
     * 0 (du début). Les traces d'une tranche ne comptent pas. Un passage coupé net n'a pas de ligne de fin : son dernier lot écrit fait foi.
     */
    private static function pointDeReprise(string $workspaceId): int
    {
        $trace = DB::table('audit_logs')
            ->where('workspace_id', $workspaceId)
            ->where('created_at', '>=', now()->subHours(self::REPRISE_HEURES))
            ->whereIn('event_type', ['JOIGNABILITE_LOT', 'JOIGNABILITE_FIN'])
            ->where('path', 'not like', '% — ' . self::TRACE_TRANCHE . '%')
            ->orderByDesc('id')
            ->value('path');

        return is_string($trace) && preg_match('/(?:ids \d+-|arrêté(?: \([^)]*\))? après l\'id )(\d+)$/u', $trace, $m) === 1 ? (int) $m[1] : 0;
    }

    /** @param  array<string, mixed>  $details */
    private function auditer(AuditHashChain $audit, string $workspaceId, string $operateur, string $evenement, int $statut, array $details, string $resume): void
    {
        $audit->record([
            'workspace_id' => $workspaceId,
            'user_id' => null,
            'method' => $evenement,
            'path' => 'artisan crm:joignabilite:calculer — ' . $resume,
            'status' => $statut,
            'ip' => null,
            'user_agent' => 'cli ' . $operateur,
            'payload_hash' => hash('sha256', json_encode($details, JSON_THROW_ON_ERROR)),
        ]);
    }
}
