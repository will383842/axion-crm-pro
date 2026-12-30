<?php

namespace App\Crm\Sollicitations;

use App\Envoi\Information\MessageInformation;
use App\Envoi\Sequence\Evenement;
use App\Envoi\Sequence\MemeEntreprise;
use App\Envoi\Sequence\Sequenceur;
use App\Support\WorkspaceContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Les derniers envois d'UNE entreprise, ligne par ligne, pour sa fiche. Lecture seule, sans route. Même définition d'une
 * sollicitation que {@see DerniereSollicitation} (fiches fusionnées comprises). Aucun objet, texte ni adresse ne sort d'ici ;
 * le nom de la personne, si, comme dans la liste des contacts de la même fiche (un nom n'est pas une coordonnée).
 * Une panne remonte : elle ne se lit jamais comme « aucun envoi ».
 */
final class EnvoisRecus
{
    public const LIMITE = 20;

    /**
     * @return list<array{campagne: string, message: string, statut: string, le: string, reponse: ?string, personne: ?string}>
     */
    public function pourEntreprise(string $ws, int $entreprise): array
    {
        return WorkspaceContext::run($ws, static function () use ($ws, $entreprise): array {
            $information = MessageInformation::sequence($ws);
            // La famille (fusions) est résolue avant la lecture, comme pour le lecteur.
            $famille = '{' . implode(',', array_keys(MemeEntreprise::parMembre($ws, [$entreprise]))) . '}';
            $vu = static fn (string ...$v): string => "COALESCE(bool_or(i.motif_arret IN ('" . implode("', '", $v) . "') OR x.evenement IN ('" . implode("', '", $v) . "')), false)";
            $lignes = DB::select(
                'WITH famille AS (SELECT unnest(?::bigint[]) AS id),
                envois AS (
                    SELECT r.parti_le AS le, r.sequence_id, r.etape, r.inscription_id, r.contact_id, false AS incertain
                    FROM famille f JOIN envoi_registre_envois r ON r.workspace_id = ? AND r.entreprise_id = f.id
                    WHERE r.origine IN (\'campagne\', \'sequence\') AND r.sequence_id IS DISTINCT FROM ?
                    UNION ALL
                    SELECT COALESCE(i.arretee_le, i.inscrite_le), i.sequence_id, i.etape_courante, i.id, i.contact_id, true
                    FROM famille f JOIN envoi_inscriptions i ON i.workspace_id = ? AND i.entreprise_id = f.id
                    WHERE i.motif_arret = ? AND i.sequence_id <> ?
                ),
                derniers AS (
                    SELECT *, row_number() OVER (PARTITION BY inscription_id ORDER BY le DESC) = 1 AS dernier
                    FROM envois ORDER BY le DESC, etape DESC NULLS LAST LIMIT ' . self::LIMITE . '
                )
                SELECT d.le, d.etape, d.incertain, d.dernier, COALESCE(ca.nom, sq.nom) AS campagne, c.first_name, c.last_name, t.*
                FROM derniers d
                LEFT JOIN envoi_sequences sq ON sq.workspace_id = ? AND sq.id = d.sequence_id
                LEFT JOIN envoi_campagnes ca ON ca.workspace_id = sq.workspace_id AND ca.id = sq.campagne_id
                LEFT JOIN contacts c ON c.workspace_id = ? AND c.id = d.contact_id AND c.deleted_at IS NULL
                LEFT JOIN LATERAL (
                    SELECT ' . $vu(Evenement::OPPOSITION, Evenement::STOP, Evenement::MOTIF_GARDE_OPPOSITION) . ' AS oppose,
                           ' . $vu(Evenement::REPONSE) . ' AS repondu,
                           ' . $vu(Evenement::REBOND_DUR) . ' AS refuse
                    FROM envoi_inscriptions i
                    LEFT JOIN envoi_inscriptions_evenements x ON x.workspace_id = i.workspace_id AND x.inscription_id = i.id
                    WHERE i.workspace_id = ? AND i.id = d.inscription_id
                ) t ON true
                ORDER BY d.le DESC, d.etape DESC NULLS LAST',
                [$famille, $ws, $information, $ws, Sequenceur::MOTIF_ISSUE_INCERTAINE, $information, $ws, $ws, $ws],
            );

            return array_values(array_map(static function (\stdClass $l): array {
                $dernier = (bool) $l->dernier;
                $nom = trim($l->first_name . ' ' . $l->last_name);

                return [
                    'campagne' => (string) ($l->campagne ?? 'Envoi'),
                    'message' => (int) $l->etape > 1 ? 'Relance ' . ((int) $l->etape - 1) : 'Premier message',
                    'statut' => match (true) {
                        $dernier && (bool) $l->refuse => 'Adresse rejetée',
                        (bool) $l->incertain => 'Peut-être parti',
                        default => 'Parti',
                    },
                    'le' => Carbon::parse((string) $l->le)->utc()->toIso8601String(),
                    'reponse' => match (true) {
                        $dernier && (bool) $l->oppose => 'opposition à vos envois',
                        $dernier && (bool) $l->repondu => 'reçue',
                        default => null,
                    },
                    'personne' => $nom === '' ? null : $nom,
                ];
            }, $lignes));
        });
    }
}
