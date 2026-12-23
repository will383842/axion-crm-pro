<?php

namespace App\Crm\Outbound;

use App\Crm\Opposition\PersonneDuRefus;
use App\Crm\ProvenanceTiers\EmpreinteTelephone;
use App\Crm\Telephone\NumerosDuChamp;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;
use stdClass;
use Throwable;

/**
 * MC-08 — une personne transmise par un apporteur (`site:transmission:<uuid>`) s'oppose, ou est effacée, DANS LE CRM : le site, qui garde
 * la transmission, reçoit `consent_optout` ou `erasure` pour CHACUNE de ses transmissions.
 *
 * ÉTEINT : sans `crm.outbound.transmissions_enabled` (faux par défaut), rien n'est cherché, écrit ni émis ; le rattrapage reprendra.
 *
 *  - Écrit dans la mini-outbox, dans la transaction du geste. Un échec ne défait jamais le geste ({@see self::signalerSansBloquer()}).
 *  - Une seule fois par transmission et par type ; un effacement déjà parti vaut opposition.
 *  - C'est le GESTE fait au CRM qui part, jamais une ligne d'opposition lue : une opposition venue du site n'appelle pas cette classe.
 *  - Aucune adresse, aucun numéro, aucun nom : l'empreinte de l'adresse, le HMAC du numéro (sans clé : absent), et la référence.
 *
 * Contraintes de la table, sans migration : `email_hash` est NOT NULL et sert d'anti-doublon aux oppositions ordinaires. Elle porte ici
 * l'empreinte de la RÉFÉRENCE ; les vraies empreintes sont dans `payload`. `scope` vaut `business`, la seule portée qui convienne.
 */
final class TransmissionsSortantes
{
    public const PREFIXE = 'site:transmission:';

    public const MOTIF_REFUS_APPEL = 'refus_appel';

    public const MOTIF_REFUS_EMAIL = 'refus_email';

    /** Gestes qui effacent la personne ; tous les autres sont des oppositions. */
    private const EFFACEMENTS = ['rgpd_art17', 'effacement_presse'];

    private const POINT = 'mc08_transmissions';

    public static function actives(): bool
    {
        return filter_var(config('crm.outbound.transmissions_enabled', false), FILTER_VALIDATE_BOOLEAN);
    }

    /** Clé d'anti-doublon d'une transmission : l'empreinte de sa référence, qui n'est pas une donnée de personne. */
    public static function cle(string $ref): string
    {
        return hash('sha256', $ref);
    }

    /** @return 'consent_optout'|'erasure' */
    public static function typeDuMotif(string $motif): string
    {
        return in_array($motif, self::EFFACEMENTS, true) ? 'erasure' : 'consent_optout';
    }

    /** Les oppositions de transmissions de l'outbox. L'accusé neutre n'en est pas une ({@see AccuseTransmissions}). */
    public static function lignes(Builder $q): Builder
    {
        return $q->whereIn('event_type', ['consent_optout', 'erasure'])->whereRaw("payload ->> 'subject_ref' LIKE ?", [self::PREFIXE . '%']);
    }

    public static function estUneLigne(stdClass $row): bool
    {
        $p = json_decode((string) $row->payload, true);

        return in_array($row->event_type, ['consent_optout', 'erasure'], true) && is_array($p) && str_starts_with((string) ($p['subject_ref'] ?? ''), self::PREFIXE);
    }

    /**
     * Met en file un événement par transmission de cette personne. LÈVE en cas d'erreur.
     *
     * @param  list<string>  $numeros  ses numéros déjà connus de l'appelant
     * @param  ?string  $espace  refus limité à un espace (appel) ; null : partout
     * @param  bool  $reprendreAbandonnes  reprendre un événement abandonné ; un geste neuf le fait, le rattrapage sur demande
     * @return int nombre d'événements créés
     */
    public function signaler(PersonneDuRefus $personne, string $motif, string $canal, array $numeros = [], ?string $espace = null, ?DateTimeInterface $gesteLe = null, bool $reprendreAbandonnes = true): int
    {
        if (! in_array($motif, [...OppositionSortante::MOTIFS, self::MOTIF_REFUS_APPEL, self::MOTIF_REFUS_EMAIL], true)) {
            throw new InvalidArgumentException('Motif inconnu.');
        }
        if (! self::actives()) {
            return 0;
        }

        return $this->mettreEnFile((new TransmissionsDeLaPersonne)->chercher($personne, $numeros, $espace), self::typeDuMotif($motif), $motif, $canal, $gesteLe, $reprendreAbandonnes);
    }

    /**
     * @param  array<string, array{email: ?string, telephone: ?string}>  $transmissions  par référence
     * @param  'consent_optout'|'erasure'  $type
     */
    public function mettreEnFile(array $transmissions, string $type, string $motif, string $canal, ?DateTimeInterface $gesteLe = null, bool $reprendreAbandonnes = true): int
    {
        ksort($transmissions); // même ordre de verrous pour deux gestes simultanés

        return DB::transaction(function () use ($transmissions, $type, $motif, $canal, $gesteLe, $reprendreAbandonnes): int {
            $crees = 0;
            foreach ($transmissions as $ref => $coordonnees) {
                DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['crm_outbound|transmission|' . $ref]);
                if (! self::aEmettre($ref, $type, $reprendreAbandonnes, $motif !== 'rattrapage')) {
                    continue;
                }
                (new ConsentOutboundRecorder)->record($type, self::cle($ref), 'business', null, [
                    'subject_ref' => $ref, 'motif' => $motif, 'canal' => $canal, 'geste_le' => CarbonImmutable::parse($gesteLe ?? now())->toIso8601String(),
                    'personne_email_hash' => self::empreinteEmail($coordonnees['email']), 'personne_telephone_hash' => self::empreinteTelephone($coordonnees['telephone']),
                ]);
                $crees++;
            }

            return $crees;
        });
    }

    /** Reste-t-il à dire cela au site ? En file ou reçu : non. Abandonné : selon l'appelant. Refusé (422) : seulement un geste neuf. */
    public static function aEmettre(string $ref, string $type, bool $reprendreAbandonnes, bool $reprendreRefus): bool
    {
        $deja = DB::table('crm_outbound_events')->whereIn('event_type', $type === 'erasure' ? ['erasure'] : ['consent_optout', 'erasure'])
            ->where('email_hash', self::cle($ref))->where('scope', 'business')->get(['status', 'last_error']);
        if ($deja->contains(static fn (stdClass $e): bool => $e->status !== 'gave_up')) {
            return false;
        }
        $refuse = $deja->contains(static fn (stdClass $e): bool => str_starts_with((string) $e->last_error, 'HTTP 422'));

        return $deja->isEmpty() || ($reprendreAbandonnes && (! $refuse || $reprendreRefus));
    }

    /**
     * Comme {@see self::signaler()}, sans JAMAIS faire échouer le geste : tout ce qui rate ici est annulé, journalisé sans aucune
     * coordonnée, et repris par `crm:outbound-rattraper`.
     *
     * @param  list<string>  $numeros
     */
    public function signalerSansBloquer(PersonneDuRefus $personne, string $motif, string $canal, array $numeros = [], ?string $espace = null): int
    {
        return self::sansBloquer($motif, fn (): int => $this->signaler($personne, $motif, $canal, $numeros, $espace));
    }

    /**
     * Import d'un registre (jusqu'à 5 000 adresses) : deux lectures disent d'abord lesquelles peuvent toucher une transmission.
     *
     * @param  list<string>  $empreintes
     */
    public function signalerLotSansBloquer(array $empreintes, string $motif, string $canal): int
    {
        return self::sansBloquer($motif, function () use ($empreintes, $motif, $canal): int {
            $crees = 0;
            foreach (self::actives() ? (new TransmissionsDeLaPersonne)->empreintesConcernees($empreintes) : [] as $e) {
                $crees += $this->signaler(PersonneDuRefus::parEmpreinte($e), $motif, $canal);
            }

            return $crees;
        });
    }

    /**
     * Le corps émis : les champs d'une opposition ordinaire, plus `telephone_hash` et `subject_ref`. Motif, canal et surface restent ici.
     *
     * @return array<string, mixed>
     */
    public static function corps(stdClass $row): array
    {
        $p = json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR);

        return [
            'schema_version' => ConsentOutboundRecorder::SCHEMA_VERSION,
            'event_id' => (string) $row->event_id,
            'event_type' => (string) $row->event_type,
            'person_key' => null,
            'email_hash' => $p['personne_email_hash'] ?? null,
            'telephone_hash' => $p['personne_telephone_hash'] ?? null,
            'scope' => (string) $row->scope,
            'origin' => (string) $row->origin,
            'occurred_at' => CarbonImmutable::parse((string) ($p['geste_le'] ?? $row->created_at))->toIso8601String(),
            'subject_ref' => (string) $p['subject_ref'],
        ];
    }

    private static function empreinteEmail(?string $email): ?string
    {
        return $email === null || trim($email) === '' ? null : ListeSuppression::empreinte($email);
    }

    /** HMAC du numéro E.164, jamais un sha256 nu (il s'inverse en quelques minutes). Sans clé ou illisible : absent, `subject_ref` suffit au site. */
    private static function empreinteTelephone(?string $telephone): ?string
    {
        $e164 = NumerosDuChamp::lire((string) $telephone)[0] ?? null;
        try {
            return $e164 === null ? null : EmpreinteTelephone::de($e164);
        } catch (RuntimeException) {
            return null;
        }
    }

    /**
     * Point de sauvegarde écrit à la main : une transaction imbriquée de Laravel ne revient pas en arrière sur un interblocage, et la
     * transaction du geste resterait inutilisable.
     *
     * @param  \Closure(): int  $travail
     */
    private static function sansBloquer(string $motif, \Closure $travail): int
    {
        if (! self::actives()) {
            return 0;
        }
        $dansUneTransaction = DB::transactionLevel() > 0;
        $espace = WorkspaceContext::current();
        try {
            if ($dansUneTransaction) {
                DB::statement('SAVEPOINT ' . self::POINT);
            }
            $crees = $travail();
            if ($dansUneTransaction) {
                DB::statement('RELEASE SAVEPOINT ' . self::POINT);
            }

            return $crees;
        } catch (Throwable $e) {
            if ($dansUneTransaction) {
                DB::statement('ROLLBACK TO SAVEPOINT ' . self::POINT);
            }
            WorkspaceContext::set($espace);
            Log::error('crm.outbound.transmission_non_signalee', ['motif' => $motif]);
            report(OppositionSortante::exceptionSansFuite($e, 'transmission')); // jamais l'exception brute : SQL et valeurs liées

            return 0;
        }
    }
}
