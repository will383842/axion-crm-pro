<?php

namespace App\Console\Commands;

use App\Envoi\Chauffe\ToutArreter;
use App\Envoi\Restauration\TemoinBase;
use Carbon\Carbon;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Première étape de docs/envoi/runbook-restauration.md : ferme l'envoi AVANT de restaurer. Commande LOCALE, jamais par l'API. */
class EnvoiRestaurationDeclarer extends Command
{
    protected $signature = 'envoi:restauration-declarer
        {--sauvegarde-le= : date et heure UTC de la sauvegarde restaurée (ex. 2026-01-31T03:00:00Z)}
        {--auteur= : qui déclare}';

    protected $description = 'Déclare une restauration de la base : l’envoi se ferme jusqu’au rattrapage';

    public function handle(TemoinBase $temoin, ToutArreter $arret): int
    {
        $date = self::date((string) $this->option('sauvegarde-le'));
        $auteur = self::auteur((string) $this->option('auteur'));
        if ($date === null || $auteur === null) {
            $this->error('--sauvegarde-le (date passée, en UTC) et --auteur (sans adresse) sont obligatoires.');

            return self::FAILURE;
        }
        $temoin->declarer($date, $auteur); // hors base d'abord : vaut même si la base est déjà injoignable
        $this->warn('Restauration déclarée : l’envoi est FERMÉ jusqu’à la réussite de envoi:restauration-rattraper.');
        try {
            $echecs = 0;
            foreach (DB::table('workspaces')->whereNull('deleted_at')->pluck('id') as $ws) {
                try {
                    $arret->armer((string) $ws, $auteur);
                } catch (Throwable) { // un espace ou un serveur en panne n'empêche pas d'arrêter les autres
                    $echecs++;
                }
            }
            $echecs > 0 && $this->warn("« Tout arrêter » ou la pause du serveur d’envoi en échec pour {$echecs} espace(s) : aucun nouveau message ne part (déclaration), le rattrapage recommencera.");
        } catch (Throwable $e) {
            $this->warn('« Tout arrêter » non armé (' . class_basename($e) . ') : l’envoi reste fermé par la déclaration, le rattrapage l’armera.');
        }

        return self::SUCCESS;
    }

    public static function date(string $texte): ?DateTimeImmutable
    {
        try {
            $d = trim($texte) === '' ? null : new DateTimeImmutable($texte, new DateTimeZone('UTC'));
        } catch (Throwable) {
            return null;
        }

        return $d !== null && $d <= Carbon::now() ? $d : null;
    }

    /** Date de reprise : aujourd'hui ou plus tard. */
    public static function reprise(string $texte): ?DateTimeImmutable
    {
        try {
            $d = trim($texte) === '' ? null : new DateTimeImmutable($texte, new DateTimeZone('UTC'));
        } catch (Throwable) {
            return null;
        }

        return $d !== null && $d >= Carbon::now('UTC')->startOfDay() ? $d : null;
    }

    public static function auteur(string $texte): ?string
    {
        $texte = trim($texte);

        return $texte === '' || str_contains($texte, '@') ? null : $texte;
    }
}
