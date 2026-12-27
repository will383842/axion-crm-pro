<?php

namespace App\Envoi\ListesNoires;

use App\Support\WorkspaceContext;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;

final class DepotControlesDb implements DepotControles
{
    /** Un « listé » ou un « non fiable » inchangé n'est réécrit qu'une fois par heure. */
    private const RAFRAICHISSEMENT_S = 3600;

    /** Un « non listé » réussi retient sa date : au plus 7 min de retard sur le dernier contrôle, sous les 15 min de la batterie fraîche. */
    private const RAFRAICHISSEMENT_REUSSI_S = 420;

    public function enregistrer(Ressource $r, StatutListe $statut, string $zone, ?string $reponse, bool $pause, DateTimeImmutable $controleLe, ?DateTimeImmutable $pauseLe = null): bool
    {
        return WorkspaceContext::run($r->workspaceId, fn (): bool => DB::transaction(function () use ($r, $statut, $zone, $reponse, $pause, $controleLe, $pauseLe): bool {
            $this->verrouiller($r);
            $dernier = $this->dernier($r);
            // Un « listé » dont la pause est déjà posée n'est pas réécrit chaque minute (1 440 lignes/jour).
            if ($dernier !== null && $dernier->statut === $statut->value && $dernier->zone === $zone
                && (! $pause || (bool) $dernier->pause)
                && $controleLe->getTimestamp() - strtotime((string) $dernier->controle_le) < ($statut === StatutListe::NonListe ? self::RAFRAICHISSEMENT_REUSSI_S : self::RAFRAICHISSEMENT_S)) {
                return false;
            }
            // La pause reste active tant qu'un humain ne l'a pas levée (`envoi:domaine-lever-pause`) : on la reporte.
            $pauseActive = $pause || ($dernier !== null && (bool) $dernier->pause);
            DB::table('envoi_controles_listes')->insert([
                'workspace_id' => $r->workspaceId, 'type' => $r->type, 'ressource' => $r->valeur,
                'statut' => $statut->value, 'zone' => $zone, 'reponse' => $reponse, 'pause' => $pauseActive,
                'pause_le' => $pauseLe?->format('c') ?? ($pauseActive ? $dernier?->pause_le : null),
                'controle_le' => $controleLe->format('c'),
            ]);

            return true;
        }));
    }

    /** Verrou de la ressource jusqu'à la fin de la transaction : une levée et un contrôle se suivent, un « listé » n'est jamais recouvert par une levée. */
    public function verrouiller(Ressource $r): void
    {
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['envoi_controles_listes|' . strtolower($r->workspaceId) . "|{$r->type}:{$r->valeur}"]);
    }

    /**
     * Levée HUMAINE de la pause, à appeler sous {@see self::verrouiller()} et une fois le retrait constaté. Table en ajout seul : le dernier
     * contrôle est recopié sans sa pause. Sa DATE est gardée, car une levée n'est pas un contrôle et ne doit pas en rajeunir un.
     */
    public function leverPause(Ressource $r): void
    {
        WorkspaceContext::run($r->workspaceId, fn () => DB::insert(
            "INSERT INTO envoi_controles_listes (workspace_id, type, ressource, statut, zone, reponse, pause, controle_le)
             SELECT workspace_id, type, ressource, statut, zone, 'pause_levee', false, controle_le FROM envoi_controles_listes
             WHERE workspace_id = ? AND type = ? AND ressource = ? ORDER BY id DESC LIMIT 1",
            [$r->workspaceId, $r->type, $r->valeur],
        ));
    }

    public function dernierStatut(Ressource $r): ?StatutListe
    {
        return WorkspaceContext::run($r->workspaceId, function () use ($r): ?StatutListe {
            $d = $this->dernier($r);

            return $d === null ? null : StatutListe::from($d->statut);
        });
    }

    public function enPause(Ressource $r): bool
    {
        return WorkspaceContext::run($r->workspaceId, function () use ($r): bool {
            $dernier = $this->dernier($r);
            if ($dernier === null) {
                return false;
            }
            if ((bool) $dernier->pause) {
                return true;
            }
            if ($dernier->statut !== StatutListe::NonFiable->value) {
                return false;
            }

            // Début de la série « non fiable » : premier contrôle après le dernier état non « non fiable ».
            $borne = (int) (DB::table('envoi_controles_listes')->where('workspace_id', $r->workspaceId)
                ->where('type', $r->type)->where('ressource', $r->valeur)
                ->where('statut', '<>', StatutListe::NonFiable->value)->max('id') ?? 0);
            $debut = DB::table('envoi_controles_listes')->where('workspace_id', $r->workspaceId)
                ->where('type', $r->type)->where('ressource', $r->valeur)->where('id', '>', $borne)->min('controle_le');
            $minutes = max(0, (int) config('envoi.listes_noires.non_fiable_bloque_apres_minutes', 30));

            return $debut !== null && (time() - strtotime((string) $debut)) >= $minutes * 60;
        });
    }

    /** @return object{statut: string, zone: string, controle_le: string, pause: bool, pause_le: ?string}|null */
    private function dernier(Ressource $r): ?object
    {
        /** @var object{statut: string, zone: string, controle_le: string, pause: bool, pause_le: ?string}|null $ligne */
        $ligne = DB::table('envoi_controles_listes')->where('workspace_id', $r->workspaceId)
            ->where('type', $r->type)->where('ressource', $r->valeur)->orderByDesc('id')->first();

        return $ligne;
    }
}
