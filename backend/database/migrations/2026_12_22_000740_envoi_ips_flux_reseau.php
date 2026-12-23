<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * V2-36d — `envoi_ips.flux` admet « reseau » (IP propre au réseau d'apporteurs), comme `envoi_domaines.flux` depuis V2-36dm.
 * Sans elle, un domaine « reseau » ne peut recevoir aucune IP (`envoi_domaine_ip_poser` exige le même flux des deux côtés).
 *
 * ÉLARGISSEMENT seul : « prospection » et « lettre » restent admis, aucune ligne n'est réécrite ni effacée. Table minuscule :
 * pose et validation dans la même transaction, verrou borné (lock_timeout) ; aucun index, donc aucun CONCURRENTLY.
 * `up()` rejouable. `down()` réel : repose l'ancienne liste, mais REFUSE dès qu'une IP « reseau » existe (jamais d'effacement).
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->poser("'prospection', 'lettre', 'reseau'");
    }

    public function down(): void
    {
        $lignes = (int) DB::table('envoi_ips')->where('flux', 'reseau')->count();
        if ($lignes > 0) {
            throw new RuntimeException("Retour arrière refusé : envoi_ips contient {$lignes} IP du flux reseau.");
        }
        $this->poser("'prospection', 'lettre'");
    }

    private function poser(string $liste): void
    {
        DB::statement("SET LOCAL lock_timeout = '5s'");
        DB::statement('ALTER TABLE envoi_ips DROP CONSTRAINT IF EXISTS envoi_ips_flux_check');
        DB::statement("ALTER TABLE envoi_ips ADD CONSTRAINT envoi_ips_flux_check CHECK (flux IN ({$liste})) NOT VALID");
        DB::statement('ALTER TABLE envoi_ips VALIDATE CONSTRAINT envoi_ips_flux_check');
    }
};
