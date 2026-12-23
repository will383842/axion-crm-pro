<?php

namespace App\Crm\Ingest;

use DateTimeImmutable;
use Illuminate\Support\Facades\DB;

/**
 * V3-05 — une entreprise ou une personne déclarée par un apporteur dément la présentation (canal Partners signé).
 *
 *  - La déclaration est retrouvée par sa trace (`contacts_provenances_tiers`), la même clé que `DeclarationApporteurIngest`.
 *  - Le contact déclaré reçoit la marque `metadata.presentation_dementie_le`. Elle l'exclut de toute campagne d'e-mails
 *    (`ProvenanceTiers::informationInsuffisanteSql`, `SelectionDestinataires`) et de la file d'appels (`PersonnesReunies`).
 *  - L'historique reçoit UNE ligne « Présentation démentie » par déclaration ; c'est elle qui rend un second signalement sans effet.
 *  - Rien n'est supprimé, et aucune opposition n'est écrite : démentir une présentation n'est pas s'opposer (art. 21).
 */
final class DementiPresentation
{
    public const MARQUE = 'presentation_dementie_le';

    public const MOTIF = 'presentation_dementie';

    public const TITRE = 'Présentation démentie';

    /** Contact de cette déclaration ; null : déclaration inconnue, ou reçue sans contact enregistré. */
    public function contactDe(string $workspaceId, string $apporteur, string $declaration): ?int
    {
        $id = DB::table('contacts_provenances_tiers')->where('workspace_id', $workspaceId)->where('origine', DeclarationApporteurIngest::ORIGINE)
            ->where('reference_externe', DeclarationApporteurIngest::referenceExterne($apporteur, $declaration))->value('contact_id');

        return $id === null ? null : (int) $id;
    }

    /** @return string `presentation_dementie` ou `deja_dementie` */
    public function enregistrer(string $workspaceId, int $contactId, string $apporteur, string $declaration, string $par, DateTimeImmutable $quand): string
    {
        // Corbeille comprise : la marque doit survivre à une restauration.
        $contact = DB::selectOne('SELECT company_id, person_key FROM contacts WHERE workspace_id = ? AND id = ? FOR UPDATE', [$workspaceId, $contactId]);
        $ecrite = DB::table('activities')->insertOrIgnore([
            'workspace_id' => $workspaceId,
            'contact_id' => $contactId,
            'type' => 'stage_changed',
            'kind' => 'stage_changed',
            'occurred_at' => $quand->format('Y-m-d H:i:s.uP'),
            'person_key' => $contact->person_key,
            // Empreinte : la référence d'un tiers ne se lit qu'avec le rôle owner (`ProvenanceTiers`).
            'external_ref' => 'reseau:dementi:' . hash('sha256', DeclarationApporteurIngest::referenceExterne($apporteur, $declaration)),
            'subject_type' => 'company',
            'subject_id' => $contact->company_id,
            'title' => self::TITRE,
            'payload' => json_encode(['surface' => 'reseau:dementi', 'dementi_par' => $par], JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);
        if ($ecrite === 0) {
            return 'deja_dementie';
        }
        DB::update(
            "UPDATE contacts SET metadata = CASE WHEN jsonb_typeof(metadata) = 'object' THEN metadata ELSE '{}'::jsonb END || jsonb_build_object('" . self::MARQUE . "', ?::text)
             WHERE workspace_id = ? AND id = ? AND metadata ->> '" . self::MARQUE . "' IS NULL",
            [$quand->format('Y-m-d'), $workspaceId, $contactId],
        );

        return self::MOTIF;
    }
}
