<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * MC-08 — la mini-outbox accepte le type `reseau_enrichissement_pris_en_compte` (retour neutre : « transmission arrivée »). AJOUT SEUL : la liste
 * fermée gagne un type, les quatre existants restent, aucune ligne n'est touchée, la table n'est pas réécrite.
 *
 * Sans verrou long, donc hors transaction : la nouvelle contrainte est posée `NOT VALID` à côté de l'ancienne (verrou exclusif, un instant), puis
 * relue par `VALIDATE` (lectures et écritures continuent), et seulement alors l'ancienne part et la nouvelle prend son nom, dans une même
 * transaction : la table n'est jamais sans contrainte.
 *
 * `up()` rejouable, même après une interruption. `down()` réel : il repose l'ancienne liste, mais REFUSE dès qu'une ligne du nouveau type existe
 * (jamais d'effacement pour pouvoir revenir).
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const TYPE = 'reseau_enrichissement_pris_en_compte';

    private const CONTRAINTE = 'crm_outbound_events_event_type_check';

    private const PROVISOIRE = 'crm_outbound_events_event_type_check_v2';

    private const AVANT = ['consent_optout', 'consent_optin', 'erasure', 'reseau_apporteur_changed'];

    public function up(): void
    {
        $this->poser([...self::AVANT, self::TYPE]);
    }

    public function down(): void
    {
        if (DB::table('crm_outbound_events')->where('event_type', self::TYPE)->exists()) {
            throw new RuntimeException('Retour arrière refusé : crm_outbound_events contient des lignes ' . self::TYPE . '.');
        }
        $this->poser(self::AVANT);
    }

    /** @param  list<string>  $types */
    private function poser(array $types): void
    {
        DB::statement("SET lock_timeout = '30s'");
        try {
            DB::statement('ALTER TABLE crm_outbound_events DROP CONSTRAINT IF EXISTS ' . self::PROVISOIRE);
            DB::statement('ALTER TABLE crm_outbound_events ADD CONSTRAINT ' . self::PROVISOIRE . " CHECK (event_type IN ('" . implode("', '", $types) . "')) NOT VALID");
            DB::statement('ALTER TABLE crm_outbound_events VALIDATE CONSTRAINT ' . self::PROVISOIRE);
            DB::transaction(static function (): void {
                DB::statement('ALTER TABLE crm_outbound_events DROP CONSTRAINT IF EXISTS ' . self::CONTRAINTE);
                DB::statement('ALTER TABLE crm_outbound_events RENAME CONSTRAINT ' . self::PROVISOIRE . ' TO ' . self::CONTRAINTE);
            });
        } finally {
            DB::statement('RESET lock_timeout');
        }
    }
};
