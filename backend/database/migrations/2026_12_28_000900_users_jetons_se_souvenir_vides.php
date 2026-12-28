<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Connexion : vide une seule fois `users.remember_token` des comptes qui ont déjà une date `sessions_valides_depuis`, corbeille comprise.
 * Ces comptes se reconnectent une fois ; « déconnecter partout » renouvelle désormais ce jeton lui-même (`DeconnexionPartout`).
 *
 * Aucune ligne supprimée, aucune autre colonne écrite : le déclencheur `users_updated_at` est suspendu dans la transaction, pour que
 * la date de modification reste celle d'avant. Verrou court : en cas d'attente, la migration échoue en entier et se rejoue.
 * `users` n'a pas de règle d'accès par ligne et la migration est jouée par le rôle propriétaire : tous les comptes sont vus.
 * `up()` rejouable ; `down()` inerte (un jeton vidé ne se retrouve pas).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            DB::statement("SET LOCAL lock_timeout = '5s'");
            DB::statement('ALTER TABLE users DISABLE TRIGGER users_updated_at');
            DB::statement('UPDATE users SET remember_token = NULL WHERE sessions_valides_depuis IS NOT NULL AND remember_token IS NOT NULL');
            DB::statement('ALTER TABLE users ENABLE TRIGGER users_updated_at');
        });
    }

    public function down(): void
    {
        // Inerte : rien à remettre.
    }
};
