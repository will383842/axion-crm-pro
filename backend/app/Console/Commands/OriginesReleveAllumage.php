<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * V1-13 — RELEVÉ d'allumage des origines v3. LECTURE SEULE : aucun INSERT, UPDATE,
 * DELETE ni DDL. Il n'imprime que des booléens et des comptes, JAMAIS une valeur
 * de secret (dépôt et journaux publics). Il n'allume rien : il dit où l'on en est.
 *
 * À lancer par le responsable du projet ou par le CI, dans le conteneur api :
 *   php artisan origines:releve-allumage
 *
 * Verdicts : ETEINT (v3 éteint, état d'origine), ALLUME (v3 allumé et cohérent),
 * INCOHERENT (lecture ou masquage allumés alors que v3 est éteint : ils restent
 * inertes, mais le réglage est à corriger ; OU v3 allumé alors que la colonne
 * `personnes.origines` ou la table d'archive est absente ou illisible : migration
 * non passée). Sortie 0 pour toute erreur de LECTURE de la base (relevé).
 *
 * Cloisonnement : les comptes sont donnés TOUS ESPACES CONFONDUS, sans aucun
 * identifiant ; un relevé d'exploitation lancé par le responsable du projet. Si la
 * sécurité par ligne devenait stricte sans variable de session, ces comptes
 * tomberaient à 0 : le relevé ne filtre donc pas par espace, et c'est voulu.
 */
class OriginesReleveAllumage extends Command
{
    public const SIGNATURE = 'origines:releve-allumage';

    protected $signature = self::SIGNATURE;

    protected $description = 'Relevé en lecture seule de l\'allumage des origines v3 (booléens et comptes, aucun secret)';

    public function handle(): int
    {
        $v3 = (bool) config('origines.v3_enabled', false);
        $lecture = (bool) config('origines.lecture_enabled', false);
        $masquage = (bool) config('origines.masquage_commentaire_ref_enabled', false);
        $cle = config('origines.cle_hmac');
        $clePosee = is_string($cle) && $cle !== '';

        $this->line('VARIABLE | effectif');
        $this->line('ORIGINES_V3_ENABLED | ' . ($v3 ? 'true' : 'false'));
        $this->line('ORIGINES_LECTURE_ENABLED | ' . ($lecture ? 'true' : 'false'));
        $this->line('ORIGINES_MASQUAGE_COMMENTAIRE_REF_ENABLED | ' . ($masquage ? 'true' : 'false'));
        $this->line('ORIGINES_HMAC_KEY | ' . ($clePosee ? 'pose' : 'absent (repli APP_KEY)'));

        $this->line('## Base (comptes seulement)');
        $colonne = $this->ligne('colonne personnes.origines', fn () => Schema::hasColumn('personnes', 'origines') ? 'presente' : 'ABSENTE');
        $table = $this->ligne('table personne_origines_archive', fn () => Schema::hasTable('personne_origines_archive') ? 'presente' : 'ABSENTE');
        $this->ligne('personnes avec origines', fn () => Schema::hasColumn('personnes', 'origines')
            ? (string) DB::table('personnes')->whereNotNull('origines')->count() : 'colonne absente');
        $this->ligne("lignes d'archive", fn () => Schema::hasTable('personne_origines_archive')
            ? (string) DB::table('personne_origines_archive')->count() : 'table absente');
        $this->ligne('espaces ouverts a origines.lecture', fn () => Schema::hasTable('fonctions_espace')
            ? (string) DB::table('fonctions_espace')->where('fonction', 'origines.lecture')->where('ouverte', true)->count() : 'table absente');

        if ($v3 && ! $clePosee) {
            $this->warn('ATTENTION : ORIGINES_HMAC_KEY absente, repli sur APP_KEY (poser une clé dédiée avant l\'allumage).');
        }

        $baseComplete = $colonne === 'presente' && $table === 'presente';
        if ($v3 && ! $baseComplete) {
            $this->warn('ATTENTION : v3 allumé mais la colonne ou la table d\'archive n\'est pas confirmée présente (migration non passée ?).');
        }

        $verdict = match (true) {
            ! $v3 && ($lecture || $masquage) => 'INCOHERENT',
            $v3 && ! $baseComplete => 'INCOHERENT',
            $v3 => 'ALLUME',
            default => 'ETEINT',
        };
        $this->line("VERDICT={$verdict}");

        return self::SUCCESS;
    }

    /** @param callable():string $mesure */
    private function ligne(string $nom, callable $mesure): string
    {
        try {
            $valeur = $mesure();
        } catch (Throwable) {
            $valeur = 'lecture impossible';
        }
        $this->line("{$nom} : {$valeur}");

        return $valeur;
    }
}
