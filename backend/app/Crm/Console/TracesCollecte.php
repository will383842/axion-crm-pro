<?php

namespace App\Crm\Console;

use App\Crm\Collecte\RegistreCollectes;
use App\Support\ChiffreLent;
use Illuminate\Support\Facades\DB;

/**
 * CE QUE L'ON SAIT D'UN SYSTÈME DE COLLECTE QUI N'A AUCUN PASSAGE JOURNALISÉ.
 *
 * Le journal des passages (`collecte_passages`) date de décembre 2026 : les imports faits AVANT n'y sont pas, et l'écran
 * « Vue d'ensemble » en concluait « Jamais lancé » pour des systèmes qui avaient pourtant rempli la base. Certaines
 * commandes laissaient déjà une ligne dans le journal des actions (`audit_logs`, chemin « artisan <commande> ») : c'est
 * une date RÉELLE, écrite à la fin de l'import. On la rend ; sans elle, on ne dit rien.
 *
 * Lecture seule, une date par système, aucune donnée personnelle.
 */
final class TracesCollecte
{
    private const FRAIS_SECONDES = 600;

    public static function cle(string $espace): string
    {
        return 'crm:collecte:traces:v1:' . $espace;
    }

    /** @return array<string, string> clé du système => date (ISO 8601) de la dernière trace */
    public static function parSysteme(string $espace): array
    {
        $traces = ChiffreLent::lire(self::cle($espace), $espace, self::FRAIS_SECONDES, static function () use ($espace): array {
            $parSysteme = [];
            // `audit_logs` n'a pas de sécurité par espace : la condition est obligatoire.
            $lignes = DB::table('audit_logs')
                ->where('workspace_id', $espace)
                ->where('path', 'like', 'artisan %')
                ->where('status_code', 200)
                ->selectRaw("split_part(path, ' ', 2) AS commande, max(created_at) AS le")
                ->groupByRaw('1')
                ->get();
            foreach ($lignes as $ligne) {
                $systeme = RegistreCollectes::systemeDeLaCommande((string) $ligne->commande);
                if ($systeme === null) {
                    continue;
                }
                $le = (new \DateTimeImmutable((string) $ligne->le))->setTimezone(new \DateTimeZone('UTC'))->format(DATE_ATOM);
                $parSysteme[$systeme] = max($parSysteme[$systeme] ?? '', $le);
            }

            return $parSysteme;
        });

        $propres = [];
        foreach (is_array($traces) ? $traces : [] as $systeme => $le) {
            if (is_string($le)) {
                $propres[(string) $systeme] = $le;
            }
        }

        return $propres;
    }
}
