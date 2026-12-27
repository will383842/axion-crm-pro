<?php

namespace App\Envoi\Depot;

use App\Crm\NePasDemarcher\NePasDemarcher;
use App\Envoi\Conformite\RegistreOppositionManuel;
use App\Envoi\EmpreinteTemoin;
use App\Envoi\Exceptions\TemoinRefuse;
use App\Envoi\JourEnvoi;
use App\Envoi\PasserelleLocale;
use App\Envoi\Reglages\ReglesPrudence;
use App\Envoi\Sequence\Evenement;
use App\Support\EligibiliteCampagne;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Closure;
use DateTimeImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;

/** Dépôt Postgres (RLS par workspace). Aucune suppression de ligne, nulle part. */
final class DepotSocleDb implements DepotSocle
{
    /** Les 6 fournisseurs témoins (A10) ; la base porte le même CHECK. */
    public const FOURNISSEURS_TEMOINS = ['gmail', 'google_workspace', 'outlook_com', 'microsoft_365', 'yahoo', 'orange'];

    public function toutArreter(string $workspaceId): bool
    {
        return ($this->ligne($workspaceId)['tout_arreter'] ?? false) === true;
    }

    public function modeTemoins(string $workspaceId): bool
    {
        // Fermé par défaut : sans ligne, le mode témoins est ALLUMÉ.
        return ($this->ligne($workspaceId)['mode_temoins'] ?? true) === true;
    }

    public function estTemoin(string $workspaceId, string $adresse): bool
    {
        $empreinte = EmpreinteTemoin::pourDecision($adresse);
        if ($empreinte === null) {
            return false; // adresse non ASCII : jamais témoin (fermé)
        }

        return WorkspaceContext::run($workspaceId, fn (): bool => DB::table('envoi_temoins')
            ->where('workspace_id', $workspaceId)
            ->where('empreinte', $empreinte)
            ->exists());
    }

    public function injectesLe(string $workspaceId, DateTimeImmutable $jour): int
    {
        return WorkspaceContext::run($workspaceId, fn (): int => $this->injectionsDuJour($workspaceId, $jour)->count());
    }

    public function essaisTemoinsLe(string $workspaceId, DateTimeImmutable $jour): int
    {
        return WorkspaceContext::run($workspaceId, fn (): int => $this->injectionsDuJour($workspaceId, $jour)
            ->whereRaw("(CASE WHEN commande = 'injection' THEN details::jsonb->>'essai' END) = 'temoin'")->count());
    }

    private function injectionsDuJour(string $workspaceId, DateTimeImmutable $jour): Builder
    {
        return DB::table('envoi_journal_commandes')
            ->where('workspace_id', $workspaceId)
            ->where('commande', 'injection')
            ->where('jour', $jour->format('Y-m-d'))
            ->whereNotExists(fn ($q) => $this->conclusion($q, 'liberee'));
    }

    public function injectesLeGlobal(DateTimeImmutable $jour): int
    {
        return (int) (DB::table('envoi_compteur_global')->where('jour', $jour->format('Y-m-d'))->value('n') ?? 0);
    }

    public function dejaInjecte(string $workspaceId, string $cleIdempotence): bool
    {
        return $this->etatInjection($workspaceId, $cleIdempotence) !== null;
    }

    /** Sous-requête : une conclusion de ce statut existe pour la réservation de la ligne `j` (table du dessus). */
    private function conclusion(Builder $q, ?string $statut): void
    {
        $q->selectRaw('1')->from('envoi_journal_commandes as c')->where('c.commande', 'injection_issue')
            ->whereColumn('c.workspace_id', 'envoi_journal_commandes.workspace_id')
            ->whereColumn('c.cle_idempotence', 'envoi_journal_commandes.cle_idempotence');
        if ($statut !== null) {
            $q->where('c.statut', $statut);
        }
    }

    /**
     * Clé de journal de la tentative EN COURS : le journal est « ajout seul », une réservation libérée ne se rouvre
     * pas ; une nouvelle tentative prend donc `<clé>~2`, `<clé>~3`… (le serveur, lui, reçoit toujours la clé d'origine).
     */
    private function cleJournal(string $workspaceId, string $cle): string
    {
        // Une recherche par égalité (index unique des conclusions) par tentative libérée : pas de balayage sous le verrou.
        $k = 1;
        $courante = $cle;
        while (DB::table('envoi_journal_commandes')->where('workspace_id', $workspaceId)->where('commande', 'injection_issue')
            ->where('statut', 'liberee')->where('cle_idempotence', $courante)->exists()) {
            $courante = $cle . '~' . (++$k);
        }

        return $courante;
    }

    public function cleReservation(string $workspaceId, string $cleIdempotence): string
    {
        return WorkspaceContext::run($workspaceId, fn (): string => $this->cleJournal($workspaceId, $cleIdempotence));
    }

    /** Réservation posée par une passerelle qui écrit ce repère ; sans cette marque, son absence ne prouve rien. */
    public const REPERE_APPEL = 'repere_appel';

    public function debuterAppel(string $workspaceId, string $reservation): bool
    {
        return WorkspaceContext::run($workspaceId, fn (): bool => DB::transaction(function () use ($workspaceId, $reservation): bool {
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [self::cleVerrouAppel($workspaceId, $reservation)]);
            $jour = $this->reservation($workspaceId, $reservation)?->jour;
            if ($jour === null || DB::table('envoi_journal_commandes')->where('workspace_id', $workspaceId)->where('commande', 'injection_issue')
                ->where('cle_idempotence', $reservation)->where('statut', 'liberee')->exists()) {
                return false;
            }
            DB::table('envoi_journal_commandes')->insert(['workspace_id' => $workspaceId, 'commande' => 'injection_appel', 'auteur' => 'passerelle', 'jour' => $jour, 'cle_idempotence' => $reservation]);

            return true;
        }));
    }

    public function libererSansAppel(string $workspaceId, string $reservation): bool
    {
        return WorkspaceContext::run($workspaceId, fn (): bool => DB::transaction(function () use ($workspaceId, $reservation): bool {
            $l = $this->reservation($workspaceId, $reservation);
            if ($l === null || $l->statut !== 'reservee' || (json_decode((string) $l->details, true)[self::REPERE_APPEL] ?? null) !== '1'
                // Sans attendre : verrou pris, l'appel est justement en train de commencer.
                || ! (bool) DB::selectOne('SELECT pg_try_advisory_xact_lock(hashtextextended(?, 0)) AS ok', [self::cleVerrouAppel($workspaceId, $reservation)])->ok
                || DB::table('envoi_journal_commandes')->where('workspace_id', $workspaceId)->where('commande', 'injection_appel')->where('jour', $l->jour)->where('cle_idempotence', $reservation)->exists()) {
                return false;
            }

            return (bool) (DB::selectOne('SELECT envoi_injection_liberer(?::uuid, ?) AS ok', [$workspaceId, $reservation])->ok ?? false);
        }));
    }

    private function reservation(string $workspaceId, string $reservation): ?\stdClass
    {
        return DB::table('envoi_journal_commandes')->where('workspace_id', $workspaceId)->where('commande', 'injection')->where('cle_idempotence', $reservation)->first(['jour', 'statut', 'details']);
    }

    /** Verrou de transaction par réservation : le début de l'appel et la reprise de la place s'excluent. */
    private static function cleVerrouAppel(string $workspaceId, string $reservation): string
    {
        return "envoi:appel:{$workspaceId}:{$reservation}";
    }

    public function etatInjection(string $workspaceId, string $cleIdempotence): ?string
    {
        return WorkspaceContext::run($workspaceId, function () use ($workspaceId, $cleIdempotence): ?string {
            $cle = $this->cleJournal($workspaceId, $cleIdempotence);
            $reservation = DB::table('envoi_journal_commandes')->where('workspace_id', $workspaceId)
                ->where('commande', 'injection')->where('cle_idempotence', $cle)->first();
            if ($reservation === null) {
                return null;
            }
            $conclusion = DB::table('envoi_journal_commandes')->where('workspace_id', $workspaceId)
                ->where('commande', 'injection_issue')->where('cle_idempotence', $cle)->value('statut');
            if ($conclusion === 'a_verifier' && DB::table('envoi_journal_commandes')->where('workspace_id', $workspaceId)
                ->where('commande', 'injection_confirmee')->where('cle_idempotence', $cle)->exists()) {
                return 'acceptee'; // renvoi confirmé après une issue incertaine
            }

            return (string) ($conclusion ?? $reservation->statut);
        });
    }

    public function adresseOpposee(string $workspaceId, string $adresse): bool
    {
        if (! EligibiliteCampagne::peutRecevoir($adresse, 'business') || ListeSuppression::estSupprimee($adresse, 'business')) {
            return true;
        }

        // Lecture seule. Registre R13 de CET espace : domaine de l'adresse et domaines parents (la portée adresse est déjà vue
        // ci-dessus via `opt_out` et `email_suppressions`). Le SIREN n'est pas relu ici : il est appliqué au temps A par `EnvoiAutorise`.
        return WorkspaceContext::run($workspaceId, fn (): bool => RegistreOppositionManuel::refuse($workspaceId, $adresse, null)
            || DB::table('envoi_inscriptions_evenements')->where('workspace_id', $workspaceId)
                ->where('empreinte_adresse', ListeSuppression::empreinte($adresse))->whereIn('evenement', Evenement::VALENT_POUR_L_ADRESSE)->exists())
            // V2-39 : même endroit, même refus définitif. La liste a pu changer depuis la sélection.
            || $this->entrepriseANePasDemarcher($workspaceId, $adresse);
    }

    /**
     * V2-39 : l'entreprise de cette adresse (SIREN de l'inscription) est-elle à ne pas démarcher aujourd'hui ? BLOQUÉ PAR DÉFAUT :
     * toute erreur de lecture ou de résolution vaut « oui ». La lecture est dans un point de sauvegarde : son échec n'avorte pas
     * la transaction du verrou d'injection.
     */
    private function entrepriseANePasDemarcher(string $workspaceId, string $adresse): bool
    {
        try {
            return DB::transaction(function () use ($workspaceId, $adresse): bool {
                $sirens = array_values(WorkspaceContext::run($workspaceId, fn (): array => DB::table('envoi_inscriptions as i')
                    ->join('companies as c', fn ($j) => $j->on('c.id', '=', 'i.entreprise_id')->on('c.workspace_id', '=', 'i.workspace_id'))
                    ->where('i.workspace_id', $workspaceId)->where('i.empreinte_adresse', ListeSuppression::empreinte($adresse))
                    ->whereNotNull('c.siren')->distinct()->pluck('c.siren')->map(static fn ($s): string => trim((string) $s))->all()));

                return $sirens !== [] && NePasDemarcher::exclues($workspaceId, $sirens) !== [];
            });
        } catch (\Throwable $e) {
            Log::error('envoi.ne_pas_demarcher_lecture_impossible : injection bloquée par défaut.', ['workspace_id' => $workspaceId, 'classe' => $e::class]);

            return true;
        }
    }

    public function reserverInjection(string $workspaceId, DateTimeImmutable $jour, string $cleIdempotence, DateTimeImmutable $instant, array $ressources = []): bool
    {
        return WorkspaceContext::run($workspaceId, function () use ($workspaceId, $jour, $cleIdempotence, $instant, $ressources): bool {
            $insere = DB::affectingStatement(
                "INSERT INTO envoi_journal_commandes (workspace_id, commande, auteur, details, jour, cle_idempotence, statut, cree_le)
                 VALUES (?, 'injection', 'passerelle', ?, ?, ?, 'reservee', ?)
                 ON CONFLICT (workspace_id, cle_idempotence) WHERE commande = 'injection' AND cle_idempotence IS NOT NULL DO NOTHING",
                [$workspaceId, json_encode(array_filter($ressources, 'is_string'), JSON_THROW_ON_ERROR), $jour->format('Y-m-d'), $this->cleJournal($workspaceId, $cleIdempotence), $instant->format('c')],
            );
            if ($insere > 0) {
                DB::select('SELECT envoi_compteur_global_incrementer(?::date)', [$jour->format('Y-m-d')]);
            }

            return $insere > 0;
        });
    }

    public function plafondEspace(string $workspaceId): int
    {
        $defaut = (int) ReglesPrudence::defauts()['plafond_jour'];

        return WorkspaceContext::run($workspaceId, function () use ($workspaceId, $defaut): int {
            $v = DB::table('envoi_reglages')->where('workspace_id', $workspaceId)->where('cle', 'regles.plafond_jour')->value('valeur');
            $n = $v === null ? $defaut : json_decode((string) $v, true);

            return is_int($n) && $n >= 0 ? $n : 0; // réglage illisible : le plus prudent, aucune réservation
        });
    }

    public function plafondDur(string $workspaceId): int
    {
        return WorkspaceContext::run($workspaceId, function () use ($workspaceId): int {
            $v = DB::table('envoi_reglages')->where('workspace_id', $workspaceId)->where('cle', PasserelleLocale::CLE_PLAFOND_DUR)->value('valeur');
            $n = is_string($v) && preg_match('/^[0-9]{1,5}$/', $v) === 1 ? (int) $v : 0;

            return $n >= 1 ? min($n, PasserelleLocale::PLAFOND_ABSOLU) : PasserelleLocale::PLAFOND_MAX;
        });
    }

    public function reserverPlaceEspace(string $workspaceId, DateTimeImmutable $jour, int $plafond): bool
    {
        return WorkspaceContext::run($workspaceId, fn (): bool => (bool) (DB::selectOne(
            'SELECT envoi_compteur_espace_reserver_v2(?::uuid, ?::date, ?::int) AS r',
            [$workspaceId, $jour->format('Y-m-d'), $plafond],
        )->r ?? false));
    }

    public function concluireInjection(string $workspaceId, DateTimeImmutable $jour, string $cleIdempotence, string $statut, ?string $idInjection = null, ?string $reservation = null): bool
    {
        if (! in_array($statut, ['acceptee', 'liberee', 'a_verifier'], true)) {
            throw new InvalidArgumentException('Conclusion d\'injection inconnue.');
        }

        return WorkspaceContext::run($workspaceId, function () use ($workspaceId, $jour, $cleIdempotence, $statut, $idInjection, $reservation): bool {
            $cle = $reservation ?? $this->cleJournal($workspaceId, $cleIdempotence);
            if ($statut === 'liberee') {
                // Conclusion ET décrément du compteur global dans un seul acte SQL, une fois par réservation.
                return (bool) (DB::selectOne('SELECT envoi_injection_liberer(?::uuid, ?) AS ok', [$workspaceId, $cle])->ok ?? false);
            }
            $details = json_encode($idInjection === null ? new \stdClass : ['id_injection' => $idInjection], JSON_THROW_ON_ERROR);
            // Une conclusion NE se pose que sur une réservation existante ; l'index unique en fait une seule.
            $insere = DB::affectingStatement(
                "INSERT INTO envoi_journal_commandes (workspace_id, commande, auteur, details, jour, cle_idempotence, statut)
                 SELECT ?, 'injection_issue', 'passerelle', ?, ?, ?, ?
                 WHERE EXISTS (SELECT 1 FROM envoi_journal_commandes WHERE workspace_id = ? AND commande = 'injection' AND cle_idempotence = ?)
                 ON CONFLICT (workspace_id, cle_idempotence) WHERE commande = 'injection_issue' AND cle_idempotence IS NOT NULL DO NOTHING",
                [$workspaceId, $details, $jour->format('Y-m-d'), $cle, $statut, $workspaceId, $cle],
            );
            if ($insere === 0 && $statut === 'acceptee') {
                // a_verifier -> acceptee : une ligne de confirmation, une seule (index unique), seulement si la conclusion est a_verifier.
                $insere = DB::affectingStatement(
                    "INSERT INTO envoi_journal_commandes (workspace_id, commande, auteur, details, jour, cle_idempotence, statut)
                     SELECT ?, 'injection_confirmee', 'passerelle', ?, ?, ?, 'acceptee'
                     WHERE EXISTS (SELECT 1 FROM envoi_journal_commandes WHERE workspace_id = ? AND commande = 'injection_issue' AND cle_idempotence = ? AND statut = 'a_verifier')
                     ON CONFLICT (workspace_id, cle_idempotence) WHERE commande = 'injection_confirmee' AND cle_idempotence IS NOT NULL DO NOTHING",
                    [$workspaceId, $details, $jour->format('Y-m-d'), $cle, $workspaceId, $cle],
                );
            }

            return $insere > 0;
        });
    }

    public function reservationsEnCours(string $workspaceId, DateTimeImmutable $jour, ?string $boite, ?string $domaine, ?string $ip = null): array
    {
        return WorkspaceContext::run($workspaceId, function () use ($workspaceId, $jour, $boite, $domaine, $ip): array {
            // Réservations ni libérées, ni acceptées (donc notées dans la chauffe), ni confirmées : leur envoi n'est PAS encore compté.
            $base = fn () => DB::table('envoi_journal_commandes')->where('workspace_id', $workspaceId)->where('commande', 'injection')
                ->where('statut', 'reservee')->where('jour', $jour->format('Y-m-d'))
                ->whereNotExists(function ($q): void {
                    $q->selectRaw('1')->from('envoi_journal_commandes as c')->whereIn('c.commande', ['injection_issue', 'injection_confirmee'])
                        ->whereColumn('c.workspace_id', 'envoi_journal_commandes.workspace_id')
                        ->whereColumn('c.cle_idempotence', 'envoi_journal_commandes.cle_idempotence')
                        ->whereIn('c.statut', ['liberee', 'acceptee']);
                });
            $compter = fn (string $cle, ?string $valeur): int => $valeur === null ? 0
                : (int) $base()->whereRaw("(CASE WHEN commande = 'injection' THEN details::jsonb->>? END) = ?", [$cle, $valeur])->count();

            return ['boite' => $compter('boite', $boite), 'domaine' => $compter('domaine', $domaine), 'ip' => $compter('ip', $ip)];
        });
    }

    public function idInjection(string $workspaceId, string $cleIdempotence): ?string
    {
        return WorkspaceContext::run($workspaceId, function () use ($workspaceId, $cleIdempotence): ?string {
            $details = DB::table('envoi_journal_commandes')->where('workspace_id', $workspaceId)->whereIn('commande', ['injection_confirmee', 'injection_issue'])
                ->where('cle_idempotence', $this->cleJournal($workspaceId, $cleIdempotence))->where('statut', 'acceptee')->value('details');

            return $details === null ? null : (json_decode((string) $details, true)['id_injection'] ?? null);
        });
    }

    public function perimerToutesLesReservations(DateTimeImmutable $avant): array
    {
        $espaces = WorkspaceContext::runWithoutScope(
            'envoi:perimer-reservations : parcourt tous les espaces (lecture des identifiants seulement)',
            fn (): array => array_values(array_map('strval', DB::table('workspaces')->whereNull('deleted_at')->orderBy('id')->pluck('id')->all())),
        );
        $faites = [];
        foreach ($espaces as $ws) {
            foreach ($this->perimerReservations($ws, $avant) as $cle) {
                $faites[] = [$ws, $cle];
            }
        }

        return $faites;
    }

    public function perimerReservations(string $workspaceId, DateTimeImmutable $avant, ?DateTimeImmutable $depuisJour = null, ?string $reservationEnCours = null): array
    {
        return WorkspaceContext::run($workspaceId, function () use ($workspaceId, $avant, $depuisJour, $reservationEnCours): array {
            $sansIssue = fn (): Builder => DB::table('envoi_journal_commandes')->where('workspace_id', $workspaceId)->where('commande', 'injection')
                ->where('statut', 'reservee')->where('cree_le', '<', $avant->format('c'))
                ->whereNotExists(fn ($q) => $this->conclusion($q, null));
            if ($depuisJour === null) {
                $lignes = $sansIssue()->get(['cle_idempotence', 'jour']);
            } else {
                // Deux lectures, chacune sur son index : (espace, commande, jour), puis l'égalité sur la clé.
                $lignes = $sansIssue()->where('jour', '>=', $depuisJour->format('Y-m-d'))->get(['cle_idempotence', 'jour']);
                if ($reservationEnCours !== null) {
                    $lignes = $lignes->concat($sansIssue()->where('cle_idempotence', $reservationEnCours)->get(['cle_idempotence', 'jour']))
                        ->unique('cle_idempotence');
                }
            }
            $cles = [];
            foreach ($lignes as $l) {
                if ($this->libererSansAppel($workspaceId, (string) $l->cle_idempotence)) {
                    continue; // l'appel n'a jamais commencé : rien n'est parti, rien à vérifier
                }
                $fait = DB::affectingStatement(
                    "INSERT INTO envoi_journal_commandes (workspace_id, commande, auteur, details, jour, cle_idempotence, statut)
                     VALUES (?, 'injection_issue', 'passerelle', '{}', ?, ?, 'a_verifier')
                     ON CONFLICT (workspace_id, cle_idempotence) WHERE commande = 'injection_issue' AND cle_idempotence IS NOT NULL DO NOTHING",
                    [$workspaceId, $l->jour, $l->cle_idempotence],
                );
                if ($fait > 0) {
                    $cles[] = (string) $l->cle_idempotence; // alerte seulement si la conclusion a réellement été posée
                }
            }

            return $cles;
        });
    }

    public function sousVerrouInjection(DateTimeImmutable $jour, Closure $f): mixed
    {
        return DB::transaction(function () use ($jour, $f) {
            // Verrou consultatif de transaction, par jour : relâché au COMMIT/ROLLBACK.
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['envoi:injection:' . $jour->format('Y-m-d')]);

            return $f();
        });
    }

    public function noterInjection(string $workspaceId, DateTimeImmutable $jour, string $cleIdempotence): void
    {
        $insere = WorkspaceContext::run($workspaceId, fn (): int => DB::affectingStatement(
            "INSERT INTO envoi_journal_commandes (workspace_id, commande, auteur, details, jour, cle_idempotence)
             VALUES (?, 'injection', 'passerelle', '{}', ?, ?)
             ON CONFLICT (workspace_id, cle_idempotence) WHERE commande = 'injection' AND cle_idempotence IS NOT NULL DO NOTHING",
            [$workspaceId, $jour->format('Y-m-d'), $cleIdempotence],
        ));
        if ($insere > 0) {
            // Seule voie d'écriture du compteur : le rôle applicatif n'a ni INSERT ni UPDATE direct.
            DB::select('SELECT envoi_compteur_global_incrementer(?::date)', [$jour->format('Y-m-d')]);
        }
    }

    public function eteindreTemoins(string $workspaceId, string $auteur, ?int $decision = null): void
    {
        // UNE transaction, journal d'abord : si le journal échoue, le mode reste allumé.
        DB::transaction(function () use ($workspaceId, $auteur, $decision): void {
            $this->journaliser($workspaceId, 'temoins_off', $auteur, $decision === null ? [] : ['decision' => $decision]);
            $this->ecrireDrapeaux($workspaceId, true, fn () => DB::statement(
                'INSERT INTO envoi_drapeaux (workspace_id, mode_temoins) VALUES (?, false)
                 ON CONFLICT (workspace_id) DO UPDATE SET mode_temoins = false, mis_a_jour_le = now()',
                [$workspaceId],
            ));
        });
    }

    public function rallumerTemoins(string $workspaceId, string $auteur, string $motif, ?int $decision): bool
    {
        return DB::transaction(function () use ($workspaceId, $auteur, $motif, $decision): bool {
            $deja = $this->modeTemoins($workspaceId);
            $this->journaliser($workspaceId, 'temoins_on', $auteur, ['motif' => $motif, 'decision' => $decision, 'deja_actif' => $deja]);
            $this->ecrireDrapeaux($workspaceId, false, fn () => DB::statement(
                'INSERT INTO envoi_drapeaux (workspace_id, mode_temoins) VALUES (?, true)
                 ON CONFLICT (workspace_id) DO UPDATE SET mode_temoins = true, mis_a_jour_le = now()',
                [$workspaceId],
            ));

            return $deja;
        });
    }

    public function debuterRejeu(string $workspaceId, DateTimeImmutable $jour, string $cleIdempotence): string
    {
        $jeton = (string) Str::uuid();
        $this->journaliser($workspaceId, 'injection_rejeu', 'passerelle', ['jeton' => $jeton, 'cle' => $cleIdempotence], $jour);

        return $jeton;
    }

    public function finirRejeu(string $workspaceId, DateTimeImmutable $jour, string $jeton): void
    {
        $this->journaliser($workspaceId, 'injection_rejeu_fini', 'passerelle', ['jeton' => $jeton], $jour);
    }

    public function injectionsSansIssue(string $workspaceId): int
    {
        return WorkspaceContext::run($workspaceId, fn (): int => DB::table('envoi_journal_commandes')->where('workspace_id', $workspaceId)
            ->where('commande', 'injection')->where('statut', 'reservee')->whereNotExists(fn ($q) => $this->conclusion($q, null))->count()
            // Un rejeu tué en route n'écrit jamais sa fin : comme une réservation, il n'est plus tenu pour vivant après ce délai.
            + (int) DB::selectOne(
                "SELECT count(*) AS n FROM envoi_journal_commandes r WHERE r.workspace_id = ? AND r.commande = 'injection_rejeu' AND r.cree_le > now() - make_interval(mins => ?)
                 AND NOT EXISTS (SELECT 1 FROM envoi_journal_commandes f WHERE f.workspace_id = r.workspace_id AND f.commande = 'injection_rejeu_fini' AND f.details::jsonb ->> 'jeton' = r.details::jsonb ->> 'jeton')",
                [$workspaceId, PasserelleLocale::DELAI_RESERVATION_MINUTES],
            )->n);
    }

    public function ajouterTemoin(string $workspaceId, string $adresse, string $fournisseur, string $libelle, string $auteur): bool
    {
        $empreinte = EmpreinteTemoin::pourDecision($adresse);
        if ($empreinte === null || ! in_array($fournisseur, self::FOURNISSEURS_TEMOINS, true)) {
            throw new InvalidArgumentException('Témoin refusé : adresse non ASCII ou fournisseur inconnu.');
        }

        $sansAlias = EmpreinteTemoin::desBoitesSansAlias($adresse);

        // UNE transaction : le témoin et sa trace dans le journal vont ensemble ou pas du tout.
        return DB::transaction(function () use ($workspaceId, $empreinte, $sansAlias, $fournisseur, $libelle, $auteur): bool {
            // Verrou par workspace : deux ajouts simultanés ne dépassent ni le plafond ni « un par fournisseur ».
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['envoi_temoins:' . $workspaceId]);
            WorkspaceContext::run($workspaceId, function () use ($workspaceId, $empreinte, $sansAlias, $fournisseur): void {
                $existe = DB::table('envoi_temoins')->where('workspace_id', $workspaceId)->where('empreinte', $empreinte)->exists();
                if ($existe) {
                    return; // doublon : idempotent, jamais refusé
                }
                if (DB::table('envoi_temoins')->where('workspace_id', $workspaceId)->whereIn('empreinte', $sansAlias)->exists()) {
                    throw TemoinRefuse::aliasDUnTemoin();
                }
                if (DB::table('envoi_temoins')->where('workspace_id', $workspaceId)->count() >= TemoinRefuse::PLAFOND) {
                    throw TemoinRefuse::plafondAtteint();
                }
                if (DB::table('envoi_temoins')->where('workspace_id', $workspaceId)->where('fournisseur', $fournisseur)->exists()) {
                    throw TemoinRefuse::fournisseurDejaCouvert($fournisseur);
                }
            });
            $nouveau = WorkspaceContext::run($workspaceId, fn (): bool => DB::affectingStatement(
                'INSERT INTO envoi_temoins (workspace_id, empreinte, libelle, fournisseur) VALUES (?, ?, ?, ?)
                 ON CONFLICT (workspace_id, empreinte) DO NOTHING',
                [$workspaceId, $empreinte, $libelle, $fournisseur],
            ) > 0);
            $this->journaliser($workspaceId, 'temoin_ajoute', $auteur, [
                'empreinte' => substr($empreinte, 0, 12),
                'fournisseur' => $fournisseur,
                'nouveau' => $nouveau,
            ]);

            return $nouveau;
        });
    }

    public function listerTemoins(string $workspaceId): array
    {
        return array_values(WorkspaceContext::run($workspaceId, fn (): array => DB::table('envoi_temoins')
            ->where('workspace_id', $workspaceId)
            ->orderBy('id')
            ->get(['empreinte', 'libelle', 'fournisseur', 'cree_le'])
            ->map(fn ($l): array => [
                'empreinte' => (string) $l->empreinte,
                'libelle' => (string) $l->libelle,
                'fournisseur' => $l->fournisseur === null ? null : (string) $l->fournisseur,
                'cree_le' => (string) $l->cree_le,
            ])->all()));
    }

    public function armerToutArreter(string $workspaceId, string $auteur): void
    {
        DB::transaction(function () use ($workspaceId, $auteur): void {
            $this->verrouArretGeneral($workspaceId);
            $this->journaliser($workspaceId, 'tout_arreter', $auteur);
            $this->ecrireDrapeaux($workspaceId, false, fn () => DB::statement(
                'INSERT INTO envoi_drapeaux (workspace_id, tout_arreter) VALUES (?, true)
                 ON CONFLICT (workspace_id) DO UPDATE SET tout_arreter = true, mis_a_jour_le = now()',
                [$workspaceId],
            ));
        });
    }

    public function leverToutArreter(string $workspaceId, string $auteur): bool
    {
        return DB::transaction(function () use ($workspaceId, $auteur): bool {
            $this->verrouArretGeneral($workspaceId);
            if (! $this->toutArreter($workspaceId)) {
                return false;
            }
            $this->journaliser($workspaceId, 'reprise', $auteur);
            $this->ecrireDrapeaux($workspaceId, true, fn () => DB::table('envoi_drapeaux')->where('workspace_id', $workspaceId)->update(['tout_arreter' => false, 'mis_a_jour_le' => now()]));

            return true;
        });
    }

    /**
     * Verrou de transaction PAR ESPACE, même clé que `EnvoiSocleController::arretGeneral` : armement et levée du drapeau
     * ne se croisent plus (la levée lisait « armé » puis reprenait pendant qu'un armement s'écrivait). Réentrant dans la
     * même session : le contrôleur qui le tient déjà n'attend pas. Libéré à la fin de la transaction.
     */
    private function verrouArretGeneral(string $workspaceId): void
    {
        DB::select("SELECT pg_advisory_xact_lock(hashtextextended('envoi_arret_general|' || ?, 0))", [$workspaceId]);
    }

    /**
     * Écrit `envoi_drapeaux` dans un SAVEPOINT. Si l'écriture échoue, le retour au savepoint garde la
     * transaction saine : sans lui, le nettoyage du contexte lèverait 25P02 et masquerait l'erreur
     * réelle. L'autorisation locale (lue par le trigger, qui exige en plus la ligne de journal) est
     * posée dans le savepoint et retirée dès l'écriture faite ; en cas d'échec le retour au savepoint
     * la retire aussi (pas de try/finally : sur transaction avortée, il lèverait 25P02).
     */
    private function ecrireDrapeaux(string $workspaceId, bool $gardee, Closure $ecriture): void
    {
        WorkspaceContext::run($workspaceId, fn () => DB::transaction(function () use ($gardee, $ecriture): void {
            if ($gardee) {
                DB::select("SELECT set_config('app.envoi_ecriture_gardee', 'oui', true)");
            }
            $ecriture();
            if ($gardee) {
                DB::select("SELECT set_config('app.envoi_ecriture_gardee', '', true)");
            }
        }));
    }

    public function journaliser(string $workspaceId, string $commande, string $auteur, array $details = [], ?DateTimeImmutable $jour = null): void
    {
        WorkspaceContext::run($workspaceId, function () use ($workspaceId, $commande, $auteur, $details, $jour): void {
            // SAVEPOINT propre à l'insertion : si elle échoue, la transaction englobante reste
            // saine (sinon 25P02 masquerait la vraie exception lors du nettoyage du contexte).
            DB::transaction(fn () => DB::table('envoi_journal_commandes')->insert([
                'workspace_id' => $workspaceId,
                'commande' => $commande,
                'auteur' => $auteur,
                'details' => json_encode($details, JSON_THROW_ON_ERROR),
                'jour' => ($jour ?? JourEnvoi::de())->format('Y-m-d'),
            ]));
        });
    }

    /** @return array<string, mixed>|null */
    private function ligne(string $workspaceId): ?array
    {
        return WorkspaceContext::run($workspaceId, function () use ($workspaceId): ?array {
            $ligne = DB::table('envoi_drapeaux')->where('workspace_id', $workspaceId)->first();

            return $ligne === null ? null : (array) $ligne;
        });
    }
}
