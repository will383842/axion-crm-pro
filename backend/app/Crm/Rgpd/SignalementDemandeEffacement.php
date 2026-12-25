<?php

namespace App\Crm\Rgpd;

use App\Events\NotificationCreated;
use App\Http\Controllers\Api\Crm\ATraiterController;
use App\Socle\Alertes\Alerte;
use App\Support\DelaiRequeteSql;
use App\Support\WorkspaceContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * L3c-0 (ADR contrat v3 § 6, B2) — SIGNALER à Will une demande d'effacement.
 *
 * Une demande d'effacement (venue du site ou de la console) ne supprime rien :
 * elle met la personne à l'écart et PRÉVIENT le propriétaire, qui décide. Le
 * signal est double :
 *  - une notification in-app (`notifications`) pour chaque compte `owner` de
 *    l'espace, diffusée par l'événement `NotificationCreated` ;
 *  - la pastille de l'entrée « Demandes RGPD » du menu (compteur
 *    `demandes_rgpd` de `ATraiterController`, demandes `pending`).
 *
 * S'y ajoute l'alerte #411 (cloche générale + e-mail), quand elle est allumée. Ce qui n'est pas parti (un propriétaire, l'e-mail)
 * est repris par `rattraper()`, sans déranger ceux qui sont déjà prévenus.
 *
 * Le texte ne porte JAMAIS l'adresse de la personne. Une panne du signal ne
 * fait jamais échouer la mise à l'écart déjà actée : journalisée, jamais avalée.
 *
 * `notifications` porte une RLS stricte : `signaler()` pose LUI-MÊME le contexte
 * de l'espace reçu, puis rend celui de l'appelant (le site l'appelle hors contexte).
 */
final class SignalementDemandeEffacement
{
    public const TYPE = 'rgpd.demande_effacement';

    public const LIEN = '/rgpd/requests?statut=ouverte';

    /** Clé de `rgpd_requests.metadata` : `attendu` tant que l'e-mail n'est pas parti, puis sa date. Jamais posée alertes éteintes. */
    public const MARQUE = 'signalement_courriel';

    /** Une demande plus récente est peut-être en cours de signalement : le rattrapage ne la dit pas « oubliée ». */
    private const DELAI_RATTRAPAGE_MINUTES = 10;

    /**
     * Le signalement, une fois la réponse rendue : un serveur d'e-mail muet ne retarde ni l'opposition ni celui qui la demande.
     * Même si la requête finit en erreur (`always`). Si le processus s'arrête avant, ou si la base dépasse le délai des écrans (remis ici, la
     * réponse l'a retiré), `rattraper()` reprend le lendemain : l'opposition, elle, est déjà écrite.
     */
    public static function signalerApresReponse(string $workspaceId, string $origine): void
    {
        defer(static function () use ($workspaceId, $origine): void {
            try {
                DelaiRequeteSql::borner(static fn () => self::signaler($workspaceId, $origine));
            } catch (\Throwable $e) {
                self::journaliser('signalement en échec', $workspaceId, $e);
            }
        }, always: true);
    }

    public static function signaler(string $workspaceId, string $origine): void
    {
        try {
            WorkspaceContext::run($workspaceId, static function () use ($workspaceId, $origine): void {
                self::attendreCourriel($workspaceId, now());
                $proprietaires = self::proprietaires($workspaceId);
                if ($proprietaires === []) {
                    Log::warning('rgpd.demande_effacement: aucun propriétaire à prévenir', ['workspace_id' => $workspaceId]);
                }
                self::prevenir($workspaceId, $origine, $proprietaires);
                self::alerter($workspaceId, $origine);
            });
        } catch (\Throwable $e) {
            self::journaliser('signalement en échec', $workspaceId, $e);
        }
    }

    /**
     * Rattrapage (passage du matin, `rgpd:verifications-en-attente`), pour les demandes `pending` (`true` = relance tentée) :
     *  - chaque propriétaire qu'aucun signalement n'a atteint depuis la dernière demande est prévenu, et lui seul ;
     *    la notification écrite sert de marque (jamais purgée) ;
     *  - l'e-mail repart s'il est resté `attendu`, ou si la demande n'a jamais été signalée à personne.
     * Sans propriétaire actif, une demande jamais signalée n'alerte pas (rien ne marquerait le passage, elle se répéterait chaque
     * matin) : une ligne au journal technique le dit, sans donnée de personne.
     * Deux passages simultanés : verrou de session par espace, le second passe son tour.
     */
    public static function rattraper(string $workspaceId): bool
    {
        try {
            return WorkspaceContext::run($workspaceId, static function () use ($workspaceId): bool {
                $cle = self::TYPE . ':rattrapage:' . $workspaceId;
                if (! (bool) DB::selectOne('SELECT pg_try_advisory_lock(hashtextextended(?, 0)) AS ok', [$cle])->ok) {
                    return false;
                }
                try {
                    return self::rattraperSousVerrou($workspaceId);
                } finally {
                    DB::select('SELECT pg_advisory_unlock(hashtextextended(?, 0))', [$cle]);
                }
            });
        } catch (\Throwable $e) {
            self::journaliser('rattrapage en échec', $workspaceId, $e);

            return false;
        }
    }

    private static function rattraperSousVerrou(string $workspaceId): bool
    {
        $avant = now()->subMinutes(self::DELAI_RATTRAPAGE_MINUTES);
        $derniere = self::ouvertes($workspaceId, $avant)->max('d.requested_at');
        if ($derniere === null) {
            return false;
        }

        $proprietaires = self::proprietaires($workspaceId);
        if ($proprietaires === []) {
            Log::warning('rgpd.demande_effacement: demande ouverte, aucun propriétaire actif à prévenir', ['workspace_id' => $workspaceId]);
        }
        $dejaPrevenus = DB::table('notifications')->where('workspace_id', $workspaceId)->where('type', self::TYPE)
            // Les deux dates viennent de l'application ; à la seconde, pour ne pas dépendre de leur précision.
            ->whereRaw("created_at >= date_trunc('second', ?::timestamptz)", [$derniere])
            ->distinct()->pluck('user_id')->map(static fn ($id): string => (string) $id)->all();
        $oublies = array_values(array_diff($proprietaires, $dejaPrevenus));

        $jamais = $proprietaires !== [] && self::jamaisSignalees($workspaceId, $avant)->exists();
        if ($jamais) {
            self::attendreCourriel($workspaceId, $avant);
        }
        $courriel = $jamais || (self::alertesAllumees()
            && self::ouvertes($workspaceId, $avant)->whereRaw('d.metadata->>? = ?', [self::MARQUE, 'attendu'])->exists());

        if ($oublies === [] && ! $courriel) {
            return false;
        }
        $origine = 'rattrapage d’un signalement manqué';
        if ($oublies !== []) {
            self::prevenir($workspaceId, $origine, $oublies);
        }
        if ($courriel) {
            // Seul l'e-mail manquait : la cloche ne sonne pas une seconde fois.
            self::alerter($workspaceId, $origine, $jamais ? null : Carbon::parse((string) $derniere));
        }

        return true;
    }

    /** Demandes d'effacement `pending` de l'espace, arrivées avant `$avant`. */
    private static function ouvertes(string $workspaceId, \DateTimeInterface $avant): Builder
    {
        return DB::table('rgpd_requests as d')->where('d.workspace_id', $workspaceId)->where('d.type', 'erasure')
            ->where('d.status', 'pending')->where('d.requested_at', '<=', $avant);
    }

    /** Parmi elles, celles qu'aucun signalement n'a suivies : ni notification dans l'espace, ni marque d'e-mail. */
    private static function jamaisSignalees(string $workspaceId, \DateTimeInterface $avant): Builder
    {
        return self::ouvertes($workspaceId, $avant)
            ->whereRaw('d.metadata->>? IS NULL', [self::MARQUE])
            ->whereNotExists(static fn (Builder $q) => $q->selectRaw('1')->from('notifications as n')
                ->whereColumn('n.workspace_id', 'd.workspace_id')->where('n.type', self::TYPE)
                ->whereRaw("n.created_at >= date_trunc('second', d.requested_at)"));
    }

    /**
     * Note, AVANT toute écriture, que l'e-mail de ces demandes reste à partir : même un processus interrompu laisse la marque.
     * Une panne ici n'empêche pas le signalement.
     */
    private static function attendreCourriel(string $workspaceId, \DateTimeInterface $avant): void
    {
        if (self::alertesAllumees()) {
            self::marquer($workspaceId, static fn (): array => self::jamaisSignalees($workspaceId, $avant)->pluck('d.id')->all(), 'attendu');
        }
    }

    /** @param  \Closure(): array<int, mixed>  $demandes identifiants à marquer */
    private static function marquer(string $workspaceId, \Closure $demandes, string $valeur): void
    {
        try {
            DB::transaction(static fn () => DB::table('rgpd_requests')->where('workspace_id', $workspaceId)->whereIn('id', $demandes())
                // Une demande de la console sans note porte `[]`. Une vraie liste n'est pas touchée : rien de saisi n'est réécrit.
                ->whereRaw("(jsonb_typeof(metadata) = 'object' OR metadata = '[]'::jsonb)")
                ->update(['metadata' => DB::raw("(CASE WHEN metadata = '[]'::jsonb THEN '{}'::jsonb ELSE metadata END) || jsonb_build_object('"
                    . self::MARQUE . "', '" . $valeur . "')")]));
        } catch (\Throwable $e) {
            self::journaliser('suivi de l’e-mail en échec', $workspaceId, $e);
        }
    }

    /**
     * Chaque destinataire est isolé : un refus ou une diffusion en panne n'arrête ni les suivants ni l'e-mail.
     *
     * @param  list<string>  $proprietaires
     */
    private static function prevenir(string $workspaceId, string $origine, array $proprietaires): void
    {
        $titre = 'Demande d’effacement RGPD à traiter';
        $corps = 'Une personne a demandé l’effacement de ses données (origine : ' . $origine
            . '). Elle est mise à l’écart, rien n’est supprimé : ouvrez « Demandes RGPD » pour décider.';

        foreach ($proprietaires as $userId) {
            try {
                // Point de sauvegarde : un refus n'avorte pas la transaction de l'appelant.
                $id = DB::transaction(static fn () => DB::table('notifications')->insertGetId([
                    'workspace_id' => $workspaceId,
                    'user_id' => $userId,
                    'type' => self::TYPE,
                    'title' => $titre,
                    'body' => $corps,
                    'action_url' => self::LIEN,
                    'created_at' => now(),
                ]));
            } catch (\Throwable $e) {
                self::journaliser('notification refusée pour un propriétaire', $workspaceId, $e);

                continue;
            }

            try {
                event(new NotificationCreated($workspaceId, $id, self::TYPE, $titre, $corps, 'warning', self::LIEN, $userId));
            } catch (\Throwable $e) {
                // La notification est écrite : elle s'affichera au prochain chargement de la cloche.
                self::journaliser('diffusion en échec pour un propriétaire', $workspaceId, $e);
            }
        }

        ATraiterController::oublier($workspaceId);
    }

    /** Jamais `getMessage()` ni `report()` : une erreur SQL recopie sa requête et ses valeurs. La classe et le code suffisent. */
    private static function journaliser(string $quoi, string $workspaceId, \Throwable $e): void
    {
        Log::error('rgpd.demande_effacement: ' . $quoi, ['workspace_id' => $workspaceId, 'exception' => $e::class, 'code' => $e->getCode()]);
    }

    private static function alertesAllumees(): bool
    {
        return filter_var(config('alertes.actif', false), FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Comptes `owner` de l'espace qui existent et ne sont pas supprimés. Les autres ne liront jamais rien : ils sont comptés
     * dans le journal, sans identifiant.
     *
     * @return list<string>
     */
    private static function proprietaires(string $workspaceId): array
    {
        $roles = array_values(DB::table('model_has_roles as mhr')
            ->join('roles as r', 'r.id', '=', 'mhr.role_id')
            ->where('r.name', 'owner')
            ->where('mhr.model_type', 'App\\Models\\User')
            ->where(function ($q) use ($workspaceId): void {
                $q->where('mhr.team_id', $workspaceId)->orWhereNull('mhr.team_id');
            })
            ->distinct()
            ->pluck('mhr.model_id')
            ->map(static fn ($id): string => (string) $id)
            ->all());
        $actifs = array_values(DB::table('users')->whereIn('id', $roles)->whereNull('deleted_at')->pluck('id')
            ->map(static fn ($id): string => (string) $id)->all());
        if (count($actifs) < count($roles)) {
            Log::warning('rgpd.demande_effacement: propriétaires sans compte actif, non prévenus', [
                'workspace_id' => $workspaceId, 'nombre' => count($roles) - count($actifs),
            ]);
        }

        return $actifs;
    }

    /**
     * Alerte #411 (cloche + e-mail, éteinte par défaut). Corps SANS donnée de personne : l'origine, le nom de l'espace et le nombre
     * de demandes ouvertes. L'espace est nommé et a son propre regroupement : la cloche de cette alerte s'écrit dans l'espace où
     * se trouve son destinataire, pas forcément celui de la demande. Une panne ici ne remet jamais en cause la mise à l'écart.
     */
    private static function alerter(string $workspaceId, string $origine, ?\DateTimeInterface $clocheDepuis = null): void
    {
        try {
            $ouvertes = DB::table('rgpd_requests')
                ->where('workspace_id', $workspaceId)->where('type', 'erasure')
                ->whereIn('status', ['pending', 'processing'])->pluck('id')->all();

            // `Notifier` peut laisser le contexte sur l'espace du destinataire : `run()` rend le nôtre.
            $partie = WorkspaceContext::run($workspaceId, static fn (): bool => app(Alerte::class)->envoyerJusquAuCourriel(
                'Demande d’effacement à traiter',
                'Une demande d’effacement est arrivée (origine : ' . $origine . '). Espace : '
                . DB::table('workspaces')->where('id', $workspaceId)->value('name') . '. Demandes ouvertes : ' . count($ouvertes)
                . '. La personne est mise à l’écart, rien n’est supprimé.',
                'crm',
                'attention',
                self::LIEN,
                ['workspace_id' => $workspaceId],
                $clocheDepuis,
                $workspaceId,
            ));
            if ($partie) {
                // Seulement les demandes COMPTÉES dans cet e-mail : une demande arrivée entre-temps reste attendue.
                self::marquer($workspaceId, static fn (): array => DB::table('rgpd_requests')->whereIn('id', $ouvertes)
                    ->whereRaw('metadata->>? = ?', [self::MARQUE, 'attendu'])->pluck('id')->all(), now()->toIso8601String());
            }
        } catch (\Throwable $e) {
            self::journaliser('alerte en échec', $workspaceId, $e);
        }
    }
}
