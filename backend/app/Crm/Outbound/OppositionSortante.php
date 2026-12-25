<?php

namespace App\Crm\Outbound;

use App\Crm\Opposition\PersonneDuRefus;
use App\Exceptions\ErreurDeLaBase;
use App\Support\CodeErreurSql;
use Closure;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use PDOException;
use RuntimeException;
use stdClass;
use Throwable;

/**
 * Point UNIQUE par lequel une opposition NÉE AU CRM part vers le site (STOP-T4-CRM).
 *
 * Règles :
 *  - le « stop » gagne toujours, rien n'est jamais supprimé : on ne fait qu'AJOUTER une ligne
 *    d'outbox (`crm_outbound_events`), après l'écriture `opt_out`, dans la même transaction ;
 *  - ANTI-BOUCLE en liste BLANCHE : on n'émet que si la ligne `opt_out` (empreinte, portée) porte une
 *    source de {@see self::SOURCES_CRM}. Opposition venue du site (`site-sync:*`,
 *    `gdpr_erasure_bisystem`, `gdpr_erasure_demande_site`), source inconnue ou ancienne : rien ne part ;
 *  - rejeu = une seule ligne : si un événement `consent_optout` existe déjà (en attente, à reprendre ou
 *    envoyé) pour (empreinte, portée), rien de plus n'est écrit ;
 *  - le payload reste LOCAL et n'a jamais d'adresse : motif et canal seulement, plus `subject_ref` pour le réseau ;
 *  - portée `reseau` (V2-26) : un événement par apporteur connu de l'adresse ({@see ApporteursConnus}), et le changement
 *    d'abonnement `newsletter_reseau` avec lui (V2-30), une fois par opposition : l'apporteur a pu se réinscrire avec une autre
 *    adresse, une lettre fermée pour la première ne vaut pas pour la seconde. Référence inconnue : l'opposition est mise en file quand même,
 *    l'émission attend la référence ({@see self::completerReseau()}) ;
 *  - une opposition GÉNÉRALE vaut aussi pour le réseau ({@see self::etendreAuReseau()}). C'est le GESTE en cours qui le dit, jamais
 *    la première ligne `opt_out` : elle peut venir d'une prospection, d'une campagne ou du site, et `opt_out` ne la double pas.
 *
 * Ne pas appeler depuis le code d'ingestion venu du site (`app/Crm/Ingest/`, `SiteGdprService`) : une
 * garde de structure le vérifie.
 */
final class OppositionSortante
{
    /** Sources `opt_out` écrites par un geste CRM (`campagne:` est traité en préfixe). */
    public const SOURCES_CRM = [
        'desinscription_lien',
        'console:journalists',
        'gdpr_art21_console',
        'gdpr_erasure',
        'campagne:*',
        'registre_manuel',
    ];

    /** Source posée quand la demande RGPD a été créée par le site : jamais émise. */
    public const SOURCE_DEMANDE_SITE = 'gdpr_erasure_demande_site';

    /**
     * Une AUTRE adresse de la personne qui s'oppose, connue par une transmission corrigée à la main. Fermée au CRM ; hors liste blanche : la correction n'est
     * jamais émise (contrat des transmissions), et le site est déjà prévenu pour la transmission elle-même.
     */
    public const SOURCE_ADRESSE_LIEE = 'gdpr_art21_adresse_liee';

    /** Motifs autorisés : texte court, jamais d'adresse. */
    public const MOTIFS = [
        'desinscription_lien',
        'opposition_presse',
        'effacement_presse',
        'rgpd_art21',
        'rgpd_art17',
        'retour_campagne_desinscription',
        'retour_campagne_plainte',
        'registre_manuel',
        'rattrapage',
    ];

    private const PORTEES = ['business', 'vivier', 'reseau'];

    /** Oppositions à TOUTE communication, lettre du réseau comprise. Un lien de prospection ou une plainte n'en est pas une. */
    public const SOURCES_GENERALES = ['gdpr_art21_console', 'gdpr_erasure', 'registre_manuel'];

    /** Gestes généraux => source de la ligne `reseau` qu'ils posent. */
    private const GESTES_GENERAUX = ['rgpd_art21' => 'gdpr_art21_console', 'rgpd_art17' => 'gdpr_erasure', 'registre_manuel' => 'registre_manuel'];

    /** Une source est-elle née au CRM (liste blanche) ? */
    public static function sourceEstCrm(?string $source): bool
    {
        if ($source === null || $source === '') {
            return false;
        }
        if (str_starts_with($source, 'campagne:')) {
            return true;
        }

        return in_array($source, self::SOURCES_CRM, true);
    }

    /**
     * Met en file `consent_optout` pour (empreinte, portée). LÈVE en cas d'erreur.
     *
     * @param  bool  $reprendreAbandonnes  portée `reseau` : reprendre aussi un événement abandonné (`gave_up`)
     * @param  ?PersonneDuRefus  $personne  MC-08 : qui s'oppose, si l'appelant en sait plus que l'empreinte (jamais gardé)
     * @param  bool  $transmissions  faux : l'appelant signale lui-même les transmissions d'apporteur
     * @return ?string l'`event_id`, ou null si rien ne part (origine site, source inconnue, déjà signalé)
     */
    public function signaler(string $empreinte, string $portee, string $motif, string $canal, bool $reprendreAbandonnes = true, ?PersonneDuRefus $personne = null, bool $transmissions = true): ?string
    {
        if (preg_match('/^[0-9a-f]{64}$/', $empreinte) !== 1) {
            throw new InvalidArgumentException('Empreinte invalide : 64 caractères hexadécimaux minuscules attendus.');
        }
        if (! in_array($portee, self::PORTEES, true)) {
            throw new InvalidArgumentException('Portée hors business/vivier/reseau.');
        }
        if (! in_array($motif, self::MOTIFS, true)) {
            throw new InvalidArgumentException('Motif inconnu.');
        }
        if ($transmissions && $portee === 'business' && $motif !== 'rattrapage' && TransmissionsSortantes::actives()) {
            // MC-08 : les transmissions d'apporteur de cette personne. Le geste décide, comme pour le réseau ; un échec ne retient rien.
            (new TransmissionsSortantes)->signalerSansBloquer($personne ?? PersonneDuRefus::parEmpreinte($empreinte), $motif, $canal);
        }

        return DB::transaction(function () use ($empreinte, $portee, $motif, $canal, $reprendreAbandonnes): ?string {
            self::verrouiller($empreinte, $portee);

            $source = self::source($empreinte, $portee);
            if ($portee === 'business') {
                // AVANT l'anti-boucle : l'origine de la ligne `business` ne dit rien du réseau. Un échec ici ne retient pas `business`.
                $generale = self::GESTES_GENERAUX[$motif] ?? ($motif !== 'rattrapage' && in_array($source, self::SOURCES_GENERALES, true) ? $source : null);
                if ($generale !== null) {
                    $this->sansBloquer($empreinte, 'reseau', $motif, fn (): ?string => $this->etendreAuReseau($empreinte, $generale, $motif, $canal));
                }
            }

            if (! self::sourceEstCrm($source)) {
                return null; // anti-boucle : absente ou venue du site
            }
            if ($portee === 'reseau') {
                return $this->emettreReseau($empreinte, $motif, $canal, $reprendreAbandonnes);
            }

            $dejaSignale = DB::table('crm_outbound_events')
                ->where('event_type', 'consent_optout')
                ->where('email_hash', $empreinte)
                ->where('scope', $portee)
                ->whereIn('status', ['pending', 'failed', 'sent'])
                ->exists();
            if ($dejaSignale) {
                return null;
            }

            return (new ConsentOutboundRecorder)->record(
                'consent_optout',
                $empreinte,
                $portee,
                null,
                ['motif' => $motif, 'canal' => $canal],
            );
        });
    }

    /** Source de la première ligne `opt_out` : c'est elle qui dit qui a posé l'opposition. */
    private static function source(string $empreinte, string $portee): ?string
    {
        $source = DB::table('opt_out')->where('scope', $portee)->where('email_hash', $empreinte)->orderBy('created_at')->orderBy('id')->value('source');

        return is_string($source) ? $source : null;
    }

    /** Ferme la course « deux gestes lisent rien puis insèrent deux fois » : le verrou de ligne du recorder ne couvre pas une ligne absente. */
    private static function verrouiller(string $empreinte, string $portee): void
    {
        DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['crm_outbound|consent_optout|' . $portee . '|' . $empreinte]);
    }

    /**
     * Une opposition générale ferme aussi la lettre du réseau : pose la ligne `reseau` si elle manque, puis signale. Rien pour une adresse
     * qui n'est celle d'aucun apporteur connu (le rattrapage y revient), ni si la ligne `reseau` vient du site (anti-boucle).
     */
    public function etendreAuReseau(string $empreinte, string $sourceGenerale, string $motif, string $canal, bool $reprendreAbandonnes = true): ?string
    {
        if (ApporteursConnus::references($empreinte) === []) {
            return null;
        }

        return DB::transaction(function () use ($empreinte, $sourceGenerale, $motif, $canal, $reprendreAbandonnes): ?string {
            self::verrouiller($empreinte, 'reseau');
            $source = self::source($empreinte, 'reseau');
            if ($source === null) {
                DB::table('opt_out')->insert(['email' => null, 'email_hash' => $empreinte, 'scope' => 'reseau', 'source' => $sourceGenerale, 'created_at' => now()]);
                $source = $sourceGenerale;
            }

            return self::sourceEstCrm($source) ? $this->emettreReseau($empreinte, $motif, $canal, $reprendreAbandonnes) : null;
        });
    }

    /**
     * Où en est le signalement de cette opposition ? `a_emettre`, `fini`, `abandonne` (`gave_up`), `refuse` (refus 422 du site). Portée
     * `reseau` : apporteur par apporteur, lettre comprise ; ce qui reste à servir l'emporte.
     */
    public static function etatSignalement(string $empreinte, string $portee): string
    {
        $refs = $portee === 'reseau' ? ApporteursConnus::references($empreinte) : [];
        $etats = array_merge(
            array_map(static fn (?string $ref): string => self::etatConsentement($empreinte, $portee, $ref), $refs ?: [null]),
            array_map(static fn (string $ref): string => self::etatLettre($empreinte, $ref), $refs),
        );

        return array_values(array_intersect(['a_emettre', 'abandonne', 'refuse'], $etats))[0] ?? 'fini';
    }

    private static function etatConsentement(string $empreinte, string $portee, ?string $ref): string
    {
        return self::etat(DB::table('crm_outbound_events')->where('event_type', 'consent_optout')->where('email_hash', $empreinte)->where('scope', $portee)
            ->when($ref !== null, fn ($q) => $q->whereRaw("payload ->> 'subject_ref' = ?", [$ref]))->get(['status', 'last_error']));
    }

    /** Lettre fermée POUR cette opposition : celle d'une autre adresse du même apporteur ne compte pas. */
    private static function etatLettre(string $empreinte, string $ref): string
    {
        return self::etat(DB::table('crm_outbound_events')->where('event_type', ReseauApporteurOutbound::EVENT_TYPE)->where('person_key', $ref)->whereRaw("payload ->> 'newsletter_reseau' = 'false'")
            ->whereRaw('payload ->> ? = ?', [ReseauApporteurOutbound::cleOpposition($empreinte), 'true'])->get(['status', 'last_error']));
    }

    /** @param  Collection<int, stdClass>  $evenements */
    private static function etat(Collection $evenements): string
    {
        return match (true) {
            $evenements->isEmpty() => 'a_emettre',
            $evenements->contains(fn ($e): bool => in_array($e->status, ['pending', 'failed', 'sent'], true)) => 'fini',
            $evenements->contains(fn ($e): bool => str_starts_with((string) $e->last_error, 'HTTP 422')) => 'refuse',
            default => 'abandonne',
        };
    }

    /**
     * Un événement par apporteur de cette adresse, sauf ceux déjà signalés, et la désinscription de la lettre avec lui. Un geste neuf
     * reprend ce qui a été abandonné ; le rattrapage, seulement si on le lui demande, et jamais un refus 422.
     *
     * @return ?string le premier `event_id` créé
     */
    private function emettreReseau(string $empreinte, string $motif, string $canal, bool $reprendreAbandonnes = true): ?string
    {
        $aEmettre = array_merge(['a_emettre'], $reprendreAbandonnes ? ['abandonne'] : [], $motif === 'rattrapage' ? [] : ['refuse']);
        $premier = null;
        foreach (ApporteursConnus::references($empreinte) ?: [null] as $ref) {
            if (in_array(self::etatConsentement($empreinte, 'reseau', $ref), $aEmettre, true)) {
                $id = (new ConsentOutboundRecorder)->record('consent_optout', $empreinte, 'reseau', null, ['motif' => $motif, 'canal' => $canal] + ($ref === null ? [] : ['subject_ref' => $ref]));
                $premier ??= $id;
            }
            // Chacun son état : l'un a pu partir et l'autre être abandonné.
            if ($ref !== null && in_array(self::etatLettre($empreinte, $ref), $aEmettre, true)) {
                $id = (new ReseauApporteurOutbound(new ConsentOutboundRecorder))->abonnementLettreChange((string) ReseauApporteurOutbound::uuidDe($ref), false, $empreinte);
                $premier ??= $id;
            }
        }

        return $premier;
    }

    /**
     * Référence d'une opposition réseau mise en file avant que l'apporteur ne soit connu : cherchée de nouveau à l'émission, écrite
     * sur la ligne en attente. null : toujours inconnue, l'événement reste dû.
     */
    public function completerReseau(string $eventId, string $empreinte): ?string
    {
        if (ApporteursConnus::references($empreinte) !== []) {
            DB::transaction(fn (): ?string => $this->emettreReseau($empreinte, 'rattrapage', 'rattrapage', false));
        }
        $ref = DB::table('crm_outbound_events')->where('event_id', $eventId)->selectRaw("payload ->> 'subject_ref' AS ref")->value('ref');

        return is_string($ref) ? $ref : null;
    }

    /** Idem {@see self::signaler()} à partir de l'adresse (l'empreinte est calculée ici, l'adresse n'est pas gardée). */
    public function signalerAdresse(string $email, string $portee, string $motif, string $canal): ?string
    {
        return $this->signaler(ConsentOutboundRecorder::hashEmail($email), $portee, $motif, $canal, personne: PersonneDuRefus::parAdresse($email));
    }

    /**
     * Comme {@see self::signaler()} mais ne fait JAMAIS échouer l'appelant : point de sauvegarde (transaction
     * imbriquée) + journal sans adresse. L'opposition de l'appelant est toujours validée ; le rattrapage
     * (`crm:outbound-rattraper`) reprend ce qui n'est pas parti.
     *
     * Seule exception : un interblocage dans la transaction d'un appelant l'a déjà annulée tout entière, opposition comprise. Le taire la
     * perdrait : il remonte, et l'appelant rejoue ou échoue.
     */
    public function signalerSansBloquer(string $empreinte, string $portee, string $motif, string $canal, ?PersonneDuRefus $personne = null, bool $transmissions = true): ?string
    {
        return $this->sansBloquer($empreinte, $portee, $motif, fn (): ?string => $this->signaler($empreinte, $portee, $motif, $canal, personne: $personne, transmissions: $transmissions));
    }

    /** @param  Closure(): ?string  $emission  dans sa propre transaction (point de sauvegarde) */
    private function sansBloquer(string $empreinte, string $portee, string $motif, Closure $emission): ?string
    {
        try {
            return $emission();
        } catch (Throwable $e) {
            if ($e instanceof DeadlockException && DB::transactionLevel() > 0) {
                throw $e;
            }
            // JAMAIS l'exception brute : voir exceptionSansFuite().
            $court = substr($empreinte, 0, 12);
            Log::error('crm.outbound.record_failed', [
                'empreinte' => $court,
                'portee' => $portee,
                'motif' => $motif,
            ]);
            report(self::exceptionSansFuite($e, $empreinte));

            return null;
        }
    }

    /**
     * Exception neuve, sans précédente, à donner à `report()` à la place de celle d'un signalement raté : le message
     * d'une QueryException embarque le SQL et les valeurs liées (empreinte complète, clé de verrou advisory) et
     * `report()` les enverrait au journal, à stderr et à Sentry, y compris via getPrevious(). Message fixe : SQLSTATE
     * et empreinte tronquée à 12 caractères seulement.
     */
    public static function exceptionSansFuite(Throwable $e, string $empreinte): RuntimeException
    {
        if ($empreinte === '') {
            return new ErreurDeLaBase(sprintf('Rattrapage sortant impossible (SQLSTATE %s).', self::sqlstateDe($e)), CodeErreurSql::de($e));
        }

        return new ErreurDeLaBase(sprintf(
            'Signalement sortant impossible (SQLSTATE %s, empreinte %s).',
            self::sqlstateDe($e),
            substr($empreinte, 0, 12),
        ), CodeErreurSql::de($e));
    }

    /** Vrai si l'exception ou l'une de ses précédentes est une QueryException ou une PDOException (SQL et valeurs liées dans le message). */
    public static function porteUneRequete(Throwable $e): bool
    {
        for ($c = $e; $c !== null; $c = $c->getPrevious()) {
            if ($c instanceof QueryException || $c instanceof PDOException) {
                return true;
            }
        }

        return false;
    }

    /** SQLSTATE (5 caractères) de l'exception ou de sa chaîne, « inconnu » sinon ; jamais de texte libre. */
    private static function sqlstateDe(Throwable $e): string
    {
        for ($c = $e; $c !== null; $c = $c->getPrevious()) {
            $code = ($c instanceof QueryException || $c instanceof PDOException) ? ($c->errorInfo[0] ?? $c->getCode()) : $c->getCode();
            if (is_string($code) && preg_match('/^[0-9A-Z]{5}$/', $code) === 1) {
                return $code;
            }
        }

        return 'inconnu';
    }

    public function signalerAdresseSansBloquer(string $email, string $portee, string $motif, string $canal): ?string
    {
        return $this->signalerSansBloquer(ConsentOutboundRecorder::hashEmail($email), $portee, $motif, $canal, PersonneDuRefus::parAdresse($email));
    }
}
