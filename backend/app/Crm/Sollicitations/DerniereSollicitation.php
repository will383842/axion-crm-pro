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
 * SEUL lecteur de « déjà contactée : quelle campagne, quand, quel résultat ». Lecture seule, sans route.
 *
 * Sollicitation = un départ du registre d'origine `campagne` ou `sequence`, OU une inscription arrêtée au sort incertain (le
 * message est peut-être parti). Jamais le message d'information, ni un envoi écrit à la main, ni la presse.
 * Résultat de la DERNIÈRE sollicitation, lu dans la même séquence : `oppose` > `repondu` > `refuse` (adresse rejetée) > `parti`.
 * Pour une entreprise : tous ses interlocuteurs, fiches fusionnées comprises. Pour une personne : ses seules inscriptions.
 * Une fiche jamais sollicitée est ABSENTE du tableau rendu. Une panne remonte : elle ne se lit jamais comme « jamais contactée ».
 *
 * @phpstan-type Sollicitation array{date: string, campagne_id: ?string, campagne: ?string, etape: int, resultat: string}
 */
final class DerniereSollicitation
{
    public const PARTI = 'parti';

    public const REPONDU = 'repondu';

    public const REFUSE = 'refuse';

    public const OPPOSE = 'oppose';

    private const PAQUET = 500;

    private const ORIGINES = "('campagne', 'sequence')";

    /**
     * @param  list<int>  $entreprises
     * @return array<int, Sollicitation> fiche demandée => sa dernière sollicitation
     */
    public function pourEntreprises(string $ws, array $entreprises): array
    {
        return $this->parPaquets($ws, $entreprises, static function (string $ids, string $information) use ($ws): array {
            // La dernière ligne du registre de chaque fiche de la famille se lit par l'index (espace, entreprise, date).
            $sql = 'WITH RECURSIVE ' . MemeEntreprise::SQL_FAMILLE . ',
                envois AS (
                    SELECT f.demandee, s.* FROM famille f CROSS JOIN LATERAL (
                        SELECT r.parti_le AS le, r.sequence_id, r.etape FROM envoi_registre_envois r
                        WHERE r.workspace_id = ? AND r.entreprise_id = f.id AND r.origine IN ' . self::ORIGINES . ' AND r.sequence_id IS DISTINCT FROM ?
                        ORDER BY r.parti_le DESC LIMIT 1
                    ) s
                    UNION ALL
                    SELECT f.demandee, COALESCE(i.arretee_le, i.inscrite_le), i.sequence_id, i.etape_courante FROM famille f
                    JOIN envoi_inscriptions i ON i.workspace_id = ? AND i.entreprise_id = f.id
                    WHERE i.motif_arret = ? AND i.sequence_id <> ?
                )';

            return [$sql . self::suite('famille g JOIN envoi_inscriptions i ON i.entreprise_id = g.id', 'g.demandee'), [
                $ids, $ws, $ws,
                $ws, $information, $ws, Sequenceur::MOTIF_ISSUE_INCERTAINE, $information,
            ]];
        });
    }

    /**
     * @param  list<int>  $contacts
     * @return array<int, Sollicitation> contact demandé => sa dernière sollicitation
     */
    public function pourContacts(string $ws, array $contacts): array
    {
        return $this->parPaquets($ws, $contacts, static function (string $ids, string $information) use ($ws): array {
            // Le registre n'a pas d'index par personne : on passe par ses inscriptions, puis par l'entreprise de chacune.
            $sql = 'WITH envois AS (
                    SELECT i.contact_id AS demandee, r.parti_le AS le, r.sequence_id, r.etape FROM envoi_inscriptions i
                    JOIN envoi_registre_envois r ON r.workspace_id = i.workspace_id AND r.entreprise_id = i.entreprise_id AND r.inscription_id = i.id
                    WHERE i.workspace_id = ? AND i.contact_id = ANY(?::bigint[]) AND r.origine IN ' . self::ORIGINES . ' AND r.sequence_id IS DISTINCT FROM ?
                    UNION ALL
                    SELECT i.contact_id, COALESCE(i.arretee_le, i.inscrite_le), i.sequence_id, i.etape_courante FROM envoi_inscriptions i
                    WHERE i.workspace_id = ? AND i.contact_id = ANY(?::bigint[]) AND i.motif_arret = ? AND i.sequence_id <> ?
                )';

            return [$sql . self::suite('envoi_inscriptions i', 'i.contact_id'), [
                $ws, $ids, $information,
                $ws, $ids, Sequenceur::MOTIF_ISSUE_INCERTAINE, $information,
            ]];
        });
    }

    /** La dernière par fiche demandée, son nom de campagne et son résultat, lu dans les `$inscriptions` dont `$cle` est la fiche. */
    private static function suite(string $inscriptions, string $cle): string
    {
        // Une réponse ou un refus se lit au motif d'arrêt OU à la trace (inscription déjà finie).
        $vu = static fn (string $liste): string => "COALESCE(bool_or(i.motif_arret IN ({$liste}) OR x.evenement IN ({$liste})), false)";
        $cite = static fn (string ...$v): string => "'" . implode("', '", $v) . "'";

        return ',
            derniers AS (SELECT DISTINCT ON (demandee) * FROM envois ORDER BY demandee, le DESC, etape DESC NULLS LAST)
            SELECT d.demandee, d.le, d.etape, sq.campagne_id, COALESCE(ca.nom, sq.nom) AS campagne, t.*
            FROM derniers d
            LEFT JOIN envoi_sequences sq ON sq.workspace_id = ? AND sq.id = d.sequence_id
            LEFT JOIN envoi_campagnes ca ON ca.workspace_id = sq.workspace_id AND ca.id = sq.campagne_id
            LEFT JOIN LATERAL (
                SELECT ' . $vu($cite(Evenement::OPPOSITION, Evenement::STOP, Evenement::MOTIF_GARDE_OPPOSITION)) . ' AS oppose,
                       ' . $vu($cite(Evenement::REPONSE)) . ' AS repondu,
                       ' . $vu($cite(Evenement::REBOND_DUR)) . ' AS refuse
                FROM ' . $inscriptions . '
                LEFT JOIN envoi_inscriptions_evenements x ON x.workspace_id = i.workspace_id AND x.inscription_id = i.id
                WHERE ' . $cle . ' = d.demandee AND i.workspace_id = ? AND i.sequence_id = d.sequence_id
            ) t ON true';
    }

    /**
     * Une requête par paquet de 500 fiches, sous le contexte d'espace.
     *
     * @param  list<int>  $demandees
     * @param  \Closure(string, string): array{0: string, 1: list<string>}  $requete  (identifiants `{1,2}`, séquence d'information)
     * @return array<int, Sollicitation>
     */
    private function parPaquets(string $ws, array $demandees, \Closure $requete): array
    {
        if ($demandees === []) {
            return [];
        }

        return WorkspaceContext::run($ws, static function () use ($ws, $demandees, $requete): array {
            $lues = [];
            foreach (array_chunk(array_values(array_unique($demandees)), self::PAQUET) as $paquet) {
                [$sql, $parametres] = $requete('{' . implode(',', array_map(intval(...), $paquet)) . '}', MessageInformation::sequence($ws));
                foreach (DB::select($sql, [...$parametres, $ws, $ws]) as $l) {
                    $lues[(int) $l->demandee] = [
                        'date' => Carbon::parse((string) $l->le)->utc()->toIso8601String(),
                        'campagne_id' => $l->campagne_id === null ? null : (string) $l->campagne_id,
                        'campagne' => $l->campagne === null ? null : (string) $l->campagne,
                        'etape' => (int) $l->etape,
                        'resultat' => match (true) {
                            (bool) $l->oppose => self::OPPOSE,
                            (bool) $l->repondu => self::REPONDU,
                            (bool) $l->refuse => self::REFUSE,
                            default => self::PARTI,
                        },
                    ];
                }
            }

            return $lues;
        });
    }
}
