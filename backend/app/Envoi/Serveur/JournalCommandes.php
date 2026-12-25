<?php

namespace App\Envoi\Serveur;

use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Journal des commandes vers le serveur d'envoi (ADR K0) dans envoi_journal_commandes : AJOUT SEUL, jamais
 * d'UPDATE ni de DELETE. Deux sortes de lignes : l'INTENTION (commande_id renseigné, UNIQUE par espace) posée
 * AVANT l'appel réseau, et l'ACQUITTEMENT (ligne distincte « acquittement-serveur ») posé seulement quand le
 * serveur a répondu correctement. Une commande sans acquittement peut être renvoyée avec le même commande_id.
 */
final class JournalCommandes
{
    public const ACQUITTEMENT = 'acquittement-serveur';

    /**
     * Pose l'intention. Vrai = nouvelle ligne ; faux = déjà connue (même corps). Corps différent = refus + alerte.
     * Contrat v3 : pour un retrait, `details` = {corps_sha256 : empreinte du corps JSON exact, cibles : [...]} ; la même
     * commande avec d'autres cibles est un autre corps (refus : la passerelle répondrait 409).
     *
     * @param  list<string>  $cibles
     */
    public function enregistrer(string $workspaceId, string $commandeId, string $commande, string $source, array $cibles = [], ?int $repere = null): bool
    {
        $details = $cibles === []
            ? ['corps_sha256' => hash('sha256', $commande)]
            : ['corps_sha256' => hash('sha256', ClientServeurEnvoiHmac::corps($commandeId, $commande, $cibles)), 'cibles' => $cibles];
        $details += $repere === null ? [] : ['repere' => $repere];

        return WorkspaceContext::run($workspaceId, function () use ($workspaceId, $commandeId, $commande, $source, $details): bool {
            $pose = DB::affectingStatement(
                'INSERT INTO envoi_journal_commandes (workspace_id, commande_id, commande, source, auteur, details) VALUES (?, ?, ?, ?, ?, ?) ON CONFLICT (workspace_id, commande_id) DO NOTHING',
                [$workspaceId, $commandeId, $commande, $source, 'serveur-k1', json_encode($details, JSON_THROW_ON_ERROR)],
            ) === 1;
            if ($pose) {
                return true;
            }
            $existante = DB::table('envoi_journal_commandes')->where('workspace_id', $workspaceId)->where('commande_id', $commandeId)->first(['commande', 'details']);
            $memeCorps = $existante !== null && $existante->commande === $commande
                && (! isset($details['cibles']) || (json_decode((string) $existante->details, true)['corps_sha256'] ?? null) === $details['corps_sha256']);
            if (! $memeCorps) {
                Log::critical('envoi.commande_id_reutilise_avec_autre_corps', ['workspace_id' => $workspaceId, 'commande_id' => $commandeId]);
                throw ServeurEnvoiRefuse::motif('commande_id déjà utilisé avec un autre corps (refus, alerte levée).');
            }

            return false;
        });
    }

    /**
     * Cibles écrites dans le journal pour ce `commande_id` (retrait v3), dans l'ordre d'origine ; null si aucune.
     *
     * @return list<string>|null
     */
    public function cibles(string $workspaceId, string $commandeId): ?array
    {
        $details = WorkspaceContext::run($workspaceId, fn () => DB::table('envoi_journal_commandes')
            ->where('workspace_id', $workspaceId)->where('commande_id', $commandeId)->value('details'));
        $cibles = is_string($details) ? (json_decode($details, true)['cibles'] ?? null) : null;

        return is_array($cibles) && $cibles !== [] ? array_values(array_map('strval', $cibles)) : null;
    }

    public function estAcquittee(string $workspaceId, string $commandeId): bool
    {
        return WorkspaceContext::run($workspaceId, fn (): bool => DB::table('envoi_journal_commandes')
            ->where('workspace_id', $workspaceId)->where('commande', self::ACQUITTEMENT)->where('cle_idempotence', $commandeId)->exists());
    }

    public function acquitter(string $workspaceId, string $commandeId): void
    {
        // ON CONFLICT : deux rejeux concurrents ne produisent qu'UN acquittement (index unique partiel).
        WorkspaceContext::run($workspaceId, fn () => DB::affectingStatement(
            'INSERT INTO envoi_journal_commandes (workspace_id, commande, auteur, details, cle_idempotence) VALUES (?, ?, ?, ?, ?) ON CONFLICT (workspace_id, cle_idempotence) WHERE commande = \'acquittement-serveur\' DO NOTHING',
            [$workspaceId, self::ACQUITTEMENT, 'serveur-k1', json_encode(['commande_id' => $commandeId], JSON_THROW_ON_ERROR), $commandeId],
        ));
    }

    /**
     * Intentions SANS acquittement de l'espace (les plus anciennes d'abord), à rejouer avec le même commande_id.
     * Pour un couple (espace, source), une pause ou une reprise n'est rejouée que s'il n'existe aucune pause ou
     * reprise PLUS RÉCENTE (par id, acquittée ou non) : on ne rejoue jamais un état périmé. Un retrait est toujours
     * rejoué. Filtre dans la requête : le journal reste en ajout seul.
     *
     * @return list<array{commande_id: string, commande: string, source: string}>
     */
    public function nonAcquittees(string $workspaceId, int $limite): array
    {
        return WorkspaceContext::run($workspaceId, fn (): array => array_values(array_map(
            fn ($l): array => ['commande_id' => (string) $l->commande_id, 'commande' => (string) $l->commande, 'source' => (string) $l->source],
            DB::select(
                'SELECT i.commande_id, i.commande, i.source FROM envoi_journal_commandes i
                 WHERE i.workspace_id = ? AND i.commande_id IS NOT NULL AND i.source IS NOT NULL
                   AND NOT EXISTS (SELECT 1 FROM envoi_journal_commandes a WHERE a.workspace_id = i.workspace_id AND a.commande = ? AND a.cle_idempotence = i.commande_id)
                   AND NOT (i.commande IN (\'pause\', \'reprise\') AND EXISTS (SELECT 1 FROM envoi_journal_commandes n WHERE n.workspace_id = i.workspace_id AND n.source = i.source AND n.commande_id IS NOT NULL AND n.commande IN (\'pause\', \'reprise\') AND n.id > i.id))
                 ORDER BY i.id LIMIT ?',
                [$workspaceId, self::ACQUITTEMENT, $limite],
            ),
        )));
    }

    /** Trace de CHAQUE pause posée au registre local, écrite avec elle : une pause que le serveur n'a jamais reçue compte aussi comme un arrêt. */
    public const PAUSE_REGISTRE = 'pause_registre';

    /** Lignes du journal qui valent un arrêt demandé. */
    private const ARRETS = [self::PAUSE_REGISTRE, 'pause', 'tout_arreter'];

    public const RATTRAPAGE = 'restauration_rattrapage';

    /** Geste humain : « la file du serveur d'envoi est vide » (commande `envoi:restauration-file-vide`). */
    public const FILE_ATTESTEE = 'restauration_file_attestee';

    /** Serveur repris pour les SEULS essais aux témoins ; le registre reste en pause pour tout autre message. */
    public const TEMOINS_ROUVERTS = 'restauration_temoins_rouverts';

    /** Même clé que `DepotSocleDb` et `EnvoiSocleController::arretGeneral`. Ordre constant : celui-ci d'abord, puis {@see self::verrouPause()}. */
    public static function verrouArretGeneral(string $workspaceId): void
    {
        DB::select("SELECT pg_advisory_xact_lock(hashtextextended('envoi_arret_general|' || ?, 0))", [$workspaceId]);
    }

    /** Verrou de transaction par espace : pose d'une pause, repère, contrôle avant envoi d'une reprise et levée du registre se suivent. */
    public static function verrouPause(string $workspaceId): void
    {
        DB::select("SELECT pg_advisory_xact_lock(hashtextextended('envoi_kumo_pause|' || ?, 0))", [$workspaceId]);
    }

    /** À écrire sous {@see self::verrouPause()}, dans la transaction qui pose la pause. */
    public function marquerPause(string $workspaceId): void
    {
        WorkspaceContext::run($workspaceId, fn () => DB::table('envoi_journal_commandes')->insert(['workspace_id' => $workspaceId, 'commande' => self::PAUSE_REGISTRE, 'auteur' => 'registre']));
    }

    /** Dernier numéro du journal de l'espace, lu sous le verrou : toute pause posée ensuite porte un numéro plus grand. */
    public function repere(string $workspaceId): int
    {
        return WorkspaceContext::run($workspaceId, fn (): int => DB::transaction(function () use ($workspaceId): int {
            self::verrouPause($workspaceId);

            return (int) DB::table('envoi_journal_commandes')->where('workspace_id', $workspaceId)->max('id');
        }));
    }

    /** Un arrêt a-t-il été demandé depuis ce repère, ou « Tout arrêter » est-il armé ? À lire sous {@see self::verrouPause()} pour en décider. */
    public function arretDepuis(string $workspaceId, int $repere): bool
    {
        return WorkspaceContext::run($workspaceId, fn (): bool => DB::table('envoi_journal_commandes')->where('workspace_id', $workspaceId)->where('id', '>', $repere)
            ->whereIn('commande', self::ARRETS)->exists()
            || $this->arretArme($workspaceId));
    }

    /** Un rattrapage après restauration a-t-il eu lieu dans cet espace ? */
    public function rattrape(string $workspaceId): bool
    {
        return WorkspaceContext::run($workspaceId, fn (): bool => DB::table('envoi_journal_commandes')->where('workspace_id', $workspaceId)->where('commande', self::RATTRAPAGE)->exists());
    }

    /**
     * Ouvre le serveur aux essais, SEULEMENT si sa reprise est constatée et qu'aucun arrêt n'est postérieur au repère. Même verrou que les pauses :
     * un arrêt passe avant (refus) ou après (il porte un numéro plus grand, donc referme).
     */
    public function rouvrirAuxTemoins(string $workspaceId, string $source, int $repere, string $auteur): bool
    {
        return WorkspaceContext::run($workspaceId, fn (): bool => DB::transaction(function () use ($workspaceId, $source, $repere, $auteur): bool {
            self::verrouPause($workspaceId);
            $repris = array_filter($this->etatServeurs($workspaceId), static fn (array $s): bool => $s['source'] === $source && $s['etat'] === 'repris');
            if ($repris === [] || $this->arretDepuis($workspaceId, $repere)) {
                return false;
            }

            return DB::table('envoi_journal_commandes')->insert(['workspace_id' => $workspaceId, 'commande' => self::TEMOINS_ROUVERTS, 'auteur' => $auteur]);
        }));
    }

    /** Refermé par tout arrêt, tout nouveau rattrapage et toute sortie des témoins postérieurs : il faut alors attester de nouveau. */
    public function ouvertAuxTemoins(string $workspaceId): bool
    {
        return WorkspaceContext::run($workspaceId, function () use ($workspaceId): bool {
            $journal = fn () => DB::table('envoi_journal_commandes')->where('workspace_id', $workspaceId);
            $ouverture = $journal()->where('commande', self::TEMOINS_ROUVERTS)->max('id');

            return $ouverture !== null && ! $this->arretDepuis($workspaceId, (int) $ouverture)
                && ! $journal()->where('id', '>', $ouverture)->whereIn('commande', [self::RATTRAPAGE, 'temoins_off'])->exists();
        });
    }

    private function arretArme(string $workspaceId): bool
    {
        return DB::table('envoi_drapeaux')->where('workspace_id', $workspaceId)->where('tout_arreter', true)->exists();
    }

    /** Intention de reprise, écrite SEULEMENT si aucun arrêt n'est postérieur au repère. Faux : dépassée, ne rien envoyer. */
    public function enregistrerReprise(string $workspaceId, string $commandeId, string $source, int $repere): bool
    {
        return DB::transaction(function () use ($workspaceId, $commandeId, $source, $repere): bool {
            self::verrouPause($workspaceId);
            if ($this->arretDepuis($workspaceId, $repere)) {
                return false;
            }
            $this->enregistrer($workspaceId, $commandeId, 'reprise', $source, [], $repere);

            return true;
        });
    }

    /**
     * Un arrêt est arrivé pendant une reprise déjà partie : faut-il renvoyer une pause au serveur ? Décidé et écrit au journal sous le verrou.
     * Une reprise demandée APRÈS cet arrêt a pris le relais : c'est elle qui répond de l'état du serveur, une pause la démentirait.
     *
     * @return 'sans_arret'|'remplacee'|'a_envoyer' `a_envoyer` : l'intention de pause est au journal (rejouée si l'envoi échoue)
     */
    public function confirmerArret(string $workspaceId, string $source, int $repere, string $pauseId): string
    {
        return WorkspaceContext::run($workspaceId, fn (): string => DB::transaction(function () use ($workspaceId, $source, $repere, $pauseId): string {
            self::verrouPause($workspaceId);
            if (! $this->arretDepuis($workspaceId, $repere)) {
                return 'sans_arret';
            }
            $journal = fn () => DB::table('envoi_journal_commandes')->where('workspace_id', $workspaceId);
            $dernierArret = (int) $journal()->whereIn('commande', self::ARRETS)->max('id');
            if ($journal()->where('commande', 'reprise')->where('source', $source)->whereNotNull('commande_id')->where('id', '>', $dernierArret)->exists()) {
                return 'remplacee';
            }
            $this->enregistrer($workspaceId, $pauseId, 'pause', $source);

            return 'a_envoyer';
        }));
    }

    /** Au-delà, une reprise sans réponse n'est plus renvoyée d'elle-même : la situation a pu changer, un humain doit la redemander. */
    public const REPRISE_VALIDE_MINUTES = 60;

    /** @return array{repere: ?int, valide: bool} repère null (intention d'avant cette règle) : on ne sait pas, donc jamais renvoyée */
    public function intentionReprise(string $workspaceId, string $commandeId): array
    {
        $l = WorkspaceContext::run($workspaceId, fn () => DB::selectOne(
            'SELECT details, cree_le BETWEEN clock_timestamp() - make_interval(mins => ?) AND clock_timestamp() AS valide FROM envoi_journal_commandes WHERE workspace_id = ? AND commande_id = ?',
            [self::REPRISE_VALIDE_MINUTES, $workspaceId, $commandeId],
        ));
        $repere = $l === null ? null : (json_decode((string) $l->details, true)['repere'] ?? null);

        return ['repere' => is_int($repere) ? $repere : null, 'valide' => $l !== null && (bool) $l->valide];
    }

    /** Une commande sans réponse depuis moins que cela peut encore être en route (délais du client bornés à 30 s, attente de la passerelle comprise). */
    public const EN_ROUTE_SECONDES = 120;

    /**
     * État de chaque serveur (source) de l'espace, d'après sa DERNIÈRE commande pause ou reprise : `aucune`, `pause` (acquittée), `repris`,
     * ou `inconnu`. Inconnu : dernière commande sans réponse valable, ou commande contraire plus ancienne qui a pu arriver
     * APRÈS elle au serveur (réponse reçue après la demande, ou encore attendue). Dans le doute, jamais `repris` ni `pause`.
     *
     * @return list<array{source: string, actif: bool, etat: 'aucune'|'pause'|'repris'|'inconnu'}>
     */
    public function etatServeurs(string $workspaceId): array
    {
        $acquittement = 'SELECT 1 FROM envoi_journal_commandes a WHERE a.workspace_id = c.workspace_id AND a.commande = \'' . self::ACQUITTEMENT . '\' AND a.cle_idempotence = c.commande_id';

        return WorkspaceContext::run($workspaceId, fn (): array => array_values(array_map(
            static fn ($l): array => ['source' => (string) $l->source, 'actif' => (bool) $l->actif, 'etat' => match (true) {
                $l->commande === null => 'aucune',
                ! $l->acquittee || $l->contraire_tardive => 'inconnu',
                default => $l->commande === 'pause' ? 'pause' : 'repris',
            }],
            DB::select(
                "SELECT s.source, s.actif, d.commande, d.acquittee,
                        EXISTS (
                            SELECT 1 FROM envoi_journal_commandes c
                            WHERE c.workspace_id = s.workspace_id AND c.source = s.source AND c.commande IN ('pause', 'reprise') AND c.commande <> d.commande AND c.commande_id IS NOT NULL AND c.id < d.id
                              AND ((c.cree_le > now() - make_interval(secs => ?) AND NOT EXISTS ({$acquittement})) OR EXISTS ({$acquittement} AND a.id > d.id))
                        ) AS contraire_tardive
                 FROM envoi_serveurs s
                 LEFT JOIN LATERAL (
                    SELECT c.id, c.commande, EXISTS ({$acquittement}) AS acquittee FROM envoi_journal_commandes c
                    WHERE c.workspace_id = s.workspace_id AND c.source = s.source AND c.commande_id IS NOT NULL AND c.commande IN ('pause', 'reprise')
                    ORDER BY c.id DESC LIMIT 1
                 ) d ON true
                 WHERE s.workspace_id = ? ORDER BY s.source",
                [self::EN_ROUTE_SECONDES, $workspaceId],
            ),
        )));
    }
}
