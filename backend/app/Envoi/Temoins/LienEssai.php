<?php

namespace App\Envoi\Temoins;

use App\Envoi\Desinscription\InscriptionsEnvoi;
use App\Envoi\Desinscription\VerrouDuRefus;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * Lien de désinscription d'un essai aux témoins : le POST est réel, sa réception est notée au journal, et RIEN d'autre n'est écrit (ni opposition,
 * ni liste de suppression, ni retrait, ni événement sortant). Sans cela, un témoin serait opposé dès le premier jour.
 *
 * Un vrai lien ne peut pas être pris pour un essai. Il faut les DEUX : la marque du journal (ajout seul) pour cette référence, ET que le lien
 * porte l'empreinte de l'adresse fictive tirée de cette marque, en `.invalid` (domaine réservé, qui ne reçoit rien) : aucune adresse servie n'a
 * cette empreinte. Au moindre doute, lecture impossible comprise, le geste est un vrai refus.
 */
final class LienEssai
{
    private const MARQUE = 'temoins_lien';

    private const RECUE = 'temoins_desinscription';

    private const CLE = '/^temoin-\d{4}-\d{2}-\d{2}-[0-9a-f]{32}(-[0-9a-f]{16})?$/D';

    /** @return string la référence du lien ; le lien et sa marque vont ensemble ou pas du tout */
    public static function creer(string $ws, string $cle): string
    {
        if (preg_match(self::CLE, $cle) !== 1) {
            throw new InvalidArgumentException('Clé d’essai invalide.');
        }

        return DB::transaction(function () use ($ws, $cle): string {
            $reference = InscriptionsEnvoi::creer($ws, self::adresseFictive($cle));
            self::journaliser($ws, self::MARQUE, ['cle' => $cle, 'reference' => $reference]);

            return $reference;
        });
    }

    /** Clé de l'essai si ce lien en est un, sinon null (vrai lien). */
    public static function cle(string $ws, string $reference, string $empreinte): ?string
    {
        try {
            // Point de sauvegarde : un échec n'abîme pas la transaction d'un appelant.
            $cle = DB::transaction(fn () => WorkspaceContext::run($ws, fn () => DB::table('envoi_journal_commandes')->where('workspace_id', $ws)->where('commande', self::MARQUE)
                ->whereRaw("details::jsonb ->> 'reference' = ?", [$reference])->selectRaw("details::jsonb ->> 'cle' AS cle")->value('cle')));
        } catch (Throwable $e) {
            Log::error('envoi.lien_essai_illisible : tenu pour un vrai refus.', ['workspace_id' => $ws, 'erreur' => $e::class]);

            return null;
        }

        return is_string($cle) && preg_match(self::CLE, $cle) === 1 && hash_equals(ListeSuppression::empreinte(self::adresseFictive($cle)), trim($empreinte)) ? $cle : null;
    }

    /** Une seule réception par essai, même si deux gestes se croisent. */
    public static function noterReception(string $ws, string $cle, string $canal): void
    {
        DB::transaction(function () use ($ws, $cle, $canal): void {
            VerrouDuRefus::prendre(self::RECUE . '|' . $ws . '|' . $cle);
            if (self::recueA($ws, $cle) === null) {
                self::journaliser($ws, self::RECUE, ['cle' => $cle, 'canal' => $canal]);
            }
        });
    }

    /** Heure de Paris de la réception, ou null. */
    public static function recueA(string $ws, string $cle): ?string
    {
        $l = WorkspaceContext::run($ws, fn () => DB::selectOne(
            "SELECT to_char(min(cree_le) AT TIME ZONE 'Europe/Paris', 'HH24:MI:SS') AS le FROM envoi_journal_commandes WHERE workspace_id = ? AND commande = ? AND details::jsonb ->> 'cle' = ?",
            [$ws, self::RECUE, $cle],
        ));

        return $l?->le;
    }

    private static function adresseFictive(string $cle): string
    {
        return $cle . '@temoins.invalid';
    }

    /** @param  array<string, string>  $details */
    private static function journaliser(string $ws, string $commande, array $details): void
    {
        WorkspaceContext::run($ws, fn () => DB::table('envoi_journal_commandes')->insert([
            'workspace_id' => $ws, 'commande' => $commande, 'auteur' => 'systeme', 'details' => json_encode($details, JSON_THROW_ON_ERROR),
        ]));
    }
}
