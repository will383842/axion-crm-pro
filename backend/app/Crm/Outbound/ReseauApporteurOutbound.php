<?php

namespace App\Crm\Outbound;

use Carbon\CarbonImmutable;
use stdClass;

/**
 * V2-29 — PRODUCTEUR du retour CRM → console pour le réseau d'apporteurs.
 *
 * Périmètre volontairement ÉTROIT : seul l'abonnement à la lettre réseau (`newsletter_reseau`) revient à la
 * console. Le téléphone et l'e-mail de l'apporteur restent côté console seule : ni le producteur, ni le corps
 * émis n'en portent. Aucune commission n'est calculée ici (garde V2-19).
 *
 * Réutilise la mini-outbox (`crm_outbound_events`, type `reseau_apporteur_changed`) : `person_key` porte
 * `subject_ref` (`site:apporteur:<uuid>`), `email_hash` n'est que la clé d'anti-doublon (sha256 du subject_ref,
 * aucune adresse). L'émission reste gatée par `CRM_OUTBOUND_ENABLED` et part vers `SITE_CRM_RESEAU_WEBHOOK_URL`.
 */
final class ReseauApporteurOutbound
{
    public const EVENT_TYPE = 'reseau_apporteur_changed';

    public const PREFIXE_REF = 'site:apporteur:';

    public function __construct(private readonly ConsentOutboundRecorder $recorder) {}

    /** L'uuid d'une référence `site:apporteur:<uuid>`, en minuscules ; null pour toute autre forme. */
    public static function uuidDe(string $reference): ?string
    {
        return preg_match('/^site:apporteur:([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})$/D', strtolower($reference), $m) === 1 ? $m[1] : null;
    }

    /**
     * Appelé par {@see OppositionSortante}, dans la transaction de l'opposition : c'est le SEUL changement d'abonnement que le CRM
     * sache faire (aucun écran n'abonne, et une opposition ne se lève jamais ici). Une réception du site ne passe jamais par là.
     *
     * @param  ?string  $opposition  empreinte de l'adresse opposée : trace LOCALE, jamais émise ({@see self::corps()})
     * @return string l'event_id (le même pour deux changements encore en attente : le plus récent gagne) */
    public function abonnementLettreChange(string $apporteurUuid, bool $abonne, ?string $opposition = null): string
    {
        $uuid = self::uuidDe(self::PREFIXE_REF . trim($apporteurUuid));
        if ($uuid === null) {
            throw new OutboundRejection('invalid_apporteur_ref', 'Identifiant d\'apporteur invalide (uuid attendu).');
        }
        $ref = self::PREFIXE_REF . $uuid;

        return $this->recorder->record(
            self::EVENT_TYPE,
            hash('sha256', $ref),
            'business',
            $ref,
            ['newsletter_reseau' => $abonne] + ($opposition === null ? [] : [self::cleOpposition($opposition) => true]),
        );
    }

    /** Une clé par opposition : le recorder fusionne les clés d'un message en attente, qui porte alors toutes les oppositions qu'il sert. */
    public static function cleOpposition(string $empreinte): string
    {
        return 'opposition:' . $empreinte;
    }

    /** @return array<string, mixed> corps émis : aucune adresse, aucun téléphone. */
    public static function corps(stdClass $row): array
    {
        $payload = json_decode((string) $row->payload, true);

        return [
            'schema_version' => ConsentOutboundRecorder::SCHEMA_VERSION,
            'event_id' => (string) $row->event_id,
            'event_type' => self::EVENT_TYPE,
            'subject_ref' => (string) $row->person_key,
            'newsletter_reseau' => is_array($payload) && ($payload['newsletter_reseau'] ?? false) === true,
            'origin' => (string) $row->origin,
            'occurred_at' => CarbonImmutable::parse((string) $row->created_at)->toIso8601String(),
        ];
    }
}
