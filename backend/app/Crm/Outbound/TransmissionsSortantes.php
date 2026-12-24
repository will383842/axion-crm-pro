<?php

namespace App\Crm\Outbound;

use App\Crm\Opposition\EcartTelephone;
use App\Crm\Opposition\PersonneDuRefus;
use App\Support\WorkspaceContext;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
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
 *  - Aucune adresse, aucun numéro, aucun nom : le site reçoit la référence et l'empreinte de l'adresse. La ligne garde EN PLUS, sans jamais les
 *    émettre, les empreintes de la personne : c'est par elles qu'un effacement retrouve une transmission vidée entre-temps.
 *
 * Contraintes de la table, sans migration : `email_hash` est NOT NULL et sert d'anti-doublon aux oppositions ordinaires. Elle porte ici
 * l'empreinte de la RÉFÉRENCE ; les vraies empreintes sont dans `payload`. `scope` vaut `business`, la seule portée qui convienne.
 *
 * @phpstan-import-type Traces from TransmissionsDeLaPersonne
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

        $transmissions = (new TransmissionsDeLaPersonne)->chercher($personne, $numeros, $espace);
        self::direLeDoute($transmissions, self::typeDuMotif($motif), $motif);

        return $this->mettreEnFile($transmissions, self::typeDuMotif($motif), $motif, $canal, $gesteLe, $reprendreAbandonnes);
    }

    /**
     * Un effacement ne se reprend pas : à une adresse que plusieurs personnes partagent, il devient une opposition.
     *
     * @param  Traces  $traces
     * @param  'consent_optout'|'erasure'  $type
     * @return 'consent_optout'|'erasure'
     */
    public static function typePour(array $traces, string $type): string
    {
        return $traces['doute'] ? 'consent_optout' : $type;
    }

    /**
     * L'effacement demandé n'est pas parti : un humain doit dire de qui il s'agit. Aucune coordonnée au journal.
     *
     * @param  array<string, Traces>  $transmissions
     */
    public static function direLeDoute(array $transmissions, string $type, string $motif): void
    {
        $doutes = count(array_filter(array_column($transmissions, 'doute')));
        if ($type === 'erasure' && $doutes > 0) {
            Log::warning('crm.outbound.transmission_effacement_a_traiter', ['motif' => $motif, 'transmissions' => $doutes]);
        }
    }

    /**
     * @param  array<string, Traces>  $transmissions  par référence, voir {@see TransmissionsDeLaPersonne::chercher()}
     * @param  'consent_optout'|'erasure'  $type
     */
    public function mettreEnFile(array $transmissions, string $type, string $motif, string $canal, ?DateTimeInterface $gesteLe = null, bool $reprendreAbandonnes = true): int
    {
        ksort($transmissions); // même ordre de verrous pour deux gestes simultanés

        return DB::transaction(function () use ($transmissions, $type, $motif, $canal, $gesteLe, $reprendreAbandonnes): int {
            $crees = 0;
            foreach ($transmissions as $ref => $traces) {
                $avis = self::typePour($traces, $type);
                DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['crm_outbound|transmission|' . $ref]);
                if (! self::aEmettre($ref, $avis, $reprendreAbandonnes, $motif !== 'rattrapage')) {
                    continue;
                }
                (new ConsentOutboundRecorder)->record($avis, self::cle($ref), 'business', null, [
                    'subject_ref' => $ref, 'motif' => $motif, 'canal' => $canal, 'geste_le' => CarbonImmutable::parse($gesteLe ?? now())->toIso8601String(),
                    'personne_email_hash' => $traces['email_hash'], 'personne_empreintes' => $traces['empreintes'], 'personne_au_numero' => $traces['au_numero'], 'personne_a_l_adresse' => $traces['a_l_adresse'],
                ] + ($traces['deux_noms'] ? ['personne_deux_noms' => true] : []));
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
     * @param  PersonneDuRefus|\Closure(): array{PersonneDuRefus, list<string>}  $personne  à lire en base : une fonction, qui rend aussi ses
     *                                                                                      numéros. Elle n'est appelée qu'ouvert, et son échec est couvert ici
     * @param  list<string>  $numeros
     */
    public function signalerSansBloquer(PersonneDuRefus|\Closure $personne, string $motif, string $canal, array $numeros = [], ?string $espace = null): int
    {
        return self::sansBloquer($motif, function () use ($personne, $motif, $canal, $numeros, $espace): int {
            [$qui, $lus] = $personne instanceof PersonneDuRefus ? [$personne, []] : $personne();

            return $this->signaler($qui, $motif, $canal, [...$numeros, ...$lus], $espace);
        });
    }

    /**
     * Refus d'appel sur une fiche. La clé est calculée sur l'adresse : deux fiches de noms différents peuvent la porter. La marque « ne pas appeler »
     * est posée sur chacune ({@see EcartTelephone::marquerPersonne()}), l'avis part donc pour chacune, sous son propre nom.
     *
     * @param  list<string>  $numeros  pour qui n'a pas de fiche contact
     */
    public function signalerCleSansBloquer(string $espace, string $personKey, array $numeros, string $canal): int
    {
        return self::sansBloquer(self::MOTIF_REFUS_APPEL, function () use ($espace, $personKey, $numeros, $canal): int {
            $fiches = array_map(static fn (stdClass $f): int => (int) $f->id, PersonneDuRefus::lire($espace, 'person_key = ? ORDER BY id', [$personKey]));
            $crees = $fiches === [] ? $this->signaler(PersonneDuRefus::parAdresse(null, $personKey), self::MOTIF_REFUS_APPEL, $canal, $numeros, $espace) : 0;
            foreach ($fiches as $id) {
                $crees += $this->signaler(PersonneDuRefus::parFiche($id), self::MOTIF_REFUS_APPEL, $canal, [], $espace);
            }

            return $crees;
        });
    }

    /**
     * Opposition par numéro seul : elle ne vaut que dans cet espace, et ne part que si UNE personne y porte le numéro, ou est la seule à l'avoir sur une
     * fiche (le CRM vient alors de la fermer aux appels) sans que la file donne ce numéro à un autre nom.
     *
     * @param  list<string>  $numeros
     */
    public function signalerNumerosSansBloquer(string $espace, array $numeros, string $canal): int
    {
        return self::sansBloquer(self::MOTIF_REFUS_APPEL, function () use ($espace, $numeros, $canal): int {
            $crees = 0;
            foreach ($numeros as $n) {
                $personne = (new TransmissionsDeLaPersonne)->seuleAuNumero($espace, $n) ?? (new TransmissionsDeLaPersonne)->seuleEnFiche($espace, $n);
                $crees += $personne === null ? 0 : $this->signaler($personne, self::MOTIF_REFUS_APPEL, $canal, [$n], $espace);
            }

            return $crees;
        });
    }

    /**
     * Import d'un registre (jusqu'à 5 000 adresses) : deux lectures disent d'abord lesquelles peuvent toucher une transmission.
     *
     * @param  list<string>  $empreintes
     * @param  array<string, string>  $adresses  empreinte → adresse en clair, pour retrouver aussi une fiche à la corbeille
     */
    public function signalerLotSansBloquer(array $empreintes, string $motif, string $canal, array $adresses = []): int
    {
        return self::sansBloquer($motif, function () use ($empreintes, $motif, $canal, $adresses): int {
            $crees = 0;
            foreach ((new TransmissionsDeLaPersonne)->empreintesConcernees($empreintes, array_values($adresses)) as $e) {
                $crees += $this->signaler(isset($adresses[$e]) ? PersonneDuRefus::parAdresse($adresses[$e]) : PersonneDuRefus::parEmpreinte($e), $motif, $canal);
            }

            return $crees;
        });
    }

    /**
     * Le corps émis : les champs d'une opposition ordinaire, plus `subject_ref`. Motif, canal et empreintes de la personne restent ici.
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
            'scope' => (string) $row->scope,
            'origin' => (string) $row->origin,
            'occurred_at' => CarbonImmutable::parse((string) ($p['geste_le'] ?? $row->created_at))->toIso8601String(),
            'subject_ref' => (string) $p['subject_ref'],
        ];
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
