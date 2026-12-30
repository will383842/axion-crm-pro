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
 * Résultat de la DERNIÈRE sollicitation : `oppose` > `repondu` > `refuse` (adresse rejetée) > `parti`, lu dans la même séquence ; une
 * opposition ou une réponse reçue depuis compte quelle que soit la campagne à laquelle elle répond.
 * Pour une entreprise : tous ses interlocuteurs, fiches fusionnées comprises. Pour une personne : ses inscriptions, sous toutes ses fiches.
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
     * @param  list<string>|null  $campagnes  ne lire que les départs de ces campagnes ; null = tous
     * @return array<int, Sollicitation> fiche demandée => sa dernière sollicitation
     */
    public function pourEntreprises(string $ws, array $entreprises, ?array $campagnes = null): array
    {
        return $this->parPaquets(
            $ws,
            $entreprises,
            'entreprise_id',
            static fn (array $paquet): array => MemeEntreprise::parMembre($ws, $paquet),
            // La dernière ligne du registre de chaque fiche se lit par l'index (espace, entreprise, date).
            'SELECT r.parti_le AS le, r.sequence_id, r.etape FROM envoi_registre_envois r
             WHERE r.workspace_id = ? AND r.entreprise_id = f.id AND r.origine IN ' . self::ORIGINES . ' AND r.sequence_id IS DISTINCT FROM ?',
            $campagnes,
        );
    }

    /**
     * @param  list<int>  $contacts
     * @param  list<string>|null  $campagnes  ne lire que les départs de ces campagnes ; null = tous
     * @return array<int, Sollicitation> contact demandé => sa dernière sollicitation
     */
    public function pourContacts(string $ws, array $contacts, ?array $campagnes = null): array
    {
        return $this->parPaquets(
            $ws,
            $contacts,
            'contact_id',
            static fn (array $paquet): array => self::memePersonne($ws, $paquet),
            // Le registre n'a pas d'index par personne : on passe par ses inscriptions, puis par l'entreprise de chacune.
            'SELECT r.parti_le AS le, r.sequence_id, r.etape FROM envoi_inscriptions i
             JOIN envoi_registre_envois r ON r.workspace_id = i.workspace_id AND r.entreprise_id = i.entreprise_id AND r.inscription_id = i.id
             WHERE i.workspace_id = ? AND i.contact_id = f.id AND r.origine IN ' . self::ORIGINES . ' AND r.sequence_id IS DISTINCT FROM ?',
            $campagnes,
        );
    }

    /**
     * Un premier message vers cette entreprise ou cette personne est-il EN ROUTE par une autre inscription ? Réservé, pas encore conclu : le registre
     * ne le connaît pas. Mêmes rapprochements que les deux lectures ci-dessus.
     */
    public function enRoute(string $ws, int $entreprise, ?int $contact, string $saufInscription): bool
    {
        return WorkspaceContext::run($ws, static fn (): bool => DB::selectOne(
            "SELECT 1 AS x FROM envoi_messages m JOIN envoi_inscriptions i ON i.workspace_id = m.workspace_id AND i.id = m.inscription_id
              WHERE i.workspace_id = ? AND i.statut = 'active' AND i.id <> ?::uuid AND m.etape = 1 AND m.statut = 'reserve'
                AND (i.entreprise_id = ANY(?::bigint[]) OR i.contact_id = ANY(?::bigint[])) LIMIT 1",
            [$ws, $saufInscription, '{' . implode(',', MemeEntreprise::de($ws, $entreprise)) . '}', '{' . implode(',', array_keys(self::memePersonne($ws, $contact === null ? [] : [$contact]))) . '}'],
        ) !== null);
    }

    /**
     * Les fiches de la même personne (même `person_key`, corbeille comprise), comme sur sa fiche (`EnvoisContact`).
     *
     * @param  list<int>  $contacts
     * @return array<int, list<int>> fiche de la personne => les fiches demandées qu'elle vaut
     */
    private static function memePersonne(string $ws, array $contacts): array
    {
        $membres = [];
        foreach ($contacts as $id) {
            $membres[$id][] = $id;
        }
        foreach (DB::select(
            'SELECT c.id AS demandee, j.id FROM contacts c JOIN contacts j ON j.workspace_id = c.workspace_id AND j.person_key = c.person_key AND j.id <> c.id
             WHERE c.workspace_id = ? AND c.id = ANY(?::bigint[])',
            [$ws, '{' . implode(',', $contacts) . '}'],
        ) as $l) {
            $membres[(int) $l->id][] = (int) $l->demandee;
        }

        return $membres;
    }

    /**
     * `famille` : les couples (fiche demandée, fiche de la même entreprise ou personne), résolus AVANT. Dans la même requête, PostgreSQL croyait
     * la famille 200 fois plus grande : il compilait la requête et lisait toutes les inscriptions (0,9 s pour 500 fiches, 20 ms ainsi).
     * À date égale, l'étape puis la séquence départagent : deux lectures rendent toujours la même campagne.
     */
    private static function sql(string $cle, string $partis, bool $filtre): string
    {
        $partis .= $filtre ? ' AND r.sequence_id = ANY(?::uuid[])' : '';
        $incertains = $filtre ? ' AND i.sequence_id = ANY(?::uuid[])' : '';
        $ordre = 'ORDER BY le DESC, etape DESC NULLS LAST, sequence_id DESC';
        // Une opposition ou une réponse reçue depuis le dernier message compte aussi, même faite à une campagne plus ancienne.
        $vu = static fn (string $aussi, string ...$quoi): string => "COALESCE(bool_or(v.quoi IN ('" . implode("', '", $quoi) . "') AND (i.sequence_id = d.sequence_id{$aussi})), false)";
        $depuis = ' OR v.quand >= d.le';

        return "WITH famille AS (SELECT * FROM unnest(?::bigint[], ?::bigint[]) AS f(demandee, id)),
            derniers AS (
                SELECT DISTINCT ON (f.demandee) f.demandee, s.* FROM famille f CROSS JOIN LATERAL (
                    (SELECT * FROM ({$partis}) p {$ordre} LIMIT 1)
                    UNION ALL
                    (SELECT * FROM (
                        SELECT COALESCE(i.arretee_le, i.inscrite_le) AS le, i.sequence_id, i.etape_courante AS etape FROM envoi_inscriptions i
                        WHERE i.workspace_id = ? AND i.{$cle} = f.id AND i.motif_arret = ? AND i.sequence_id <> ?{$incertains}) p {$ordre} LIMIT 1)
                ) s ORDER BY f.demandee, le DESC, etape DESC NULLS LAST, sequence_id DESC
            )
            SELECT d.demandee, d.le, d.etape, sq.campagne_id, COALESCE(ca.nom, sq.nom) AS campagne, t.*
            FROM derniers d
            LEFT JOIN envoi_sequences sq ON sq.workspace_id = ? AND sq.id = d.sequence_id
            LEFT JOIN envoi_campagnes ca ON ca.workspace_id = sq.workspace_id AND ca.id = sq.campagne_id
            LEFT JOIN LATERAL (
                SELECT " . $vu($depuis, Evenement::OPPOSITION, Evenement::STOP, Evenement::MOTIF_GARDE_OPPOSITION) . ' AS oppose,
                       ' . $vu($depuis, Evenement::REPONSE) . ' AS repondu,
                       ' . $vu('', Evenement::REBOND_DUR) . " AS refuse
                FROM famille g JOIN envoi_inscriptions i ON i.workspace_id = ? AND i.{$cle} = g.id
                CROSS JOIN LATERAL ( -- le motif d'arrêt, OU la trace (inscription déjà finie)
                    SELECT i.motif_arret AS quoi, i.arretee_le AS quand
                    UNION ALL
                    SELECT x.evenement, x.recu_le FROM envoi_inscriptions_evenements x WHERE x.workspace_id = i.workspace_id AND x.inscription_id = i.id
                ) v
                WHERE g.demandee = d.demandee
            ) t ON true";
    }

    /**
     * Par paquet de 500 fiches, sous le contexte d'espace : une requête pour les familles, une pour la lecture.
     *
     * @param  list<int>  $demandees
     * @param  'entreprise_id'|'contact_id'  $cle
     * @param  \Closure(list<int>): array<int, list<int>>  $famille  fiche de la famille => les fiches demandées qu'elle vaut
     * @param  list<string>|null  $campagnes
     * @return array<int, Sollicitation>
     */
    private function parPaquets(string $ws, array $demandees, string $cle, \Closure $famille, string $partis, ?array $campagnes): array
    {
        if ($demandees === [] || $campagnes === []) {
            return [];
        }

        return WorkspaceContext::run($ws, static function () use ($ws, $demandees, $cle, $famille, $partis, $campagnes): array {
            $lues = [];
            $sequences = null; // les séquences des campagnes demandées : le registre et les inscriptions se lisent par elles
            if ($campagnes !== null) {
                $trouvees = DB::table('envoi_sequences')->where('workspace_id', $ws)->whereIn('campagne_id', $campagnes)->pluck('id')->all();
                if ($trouvees === []) {
                    return [];
                }
                $sequences = '{' . implode(',', $trouvees) . '}';
            }
            $filtres = $sequences === null ? [] : [$sequences];
            $information = MessageInformation::sequence($ws);
            foreach (array_chunk(array_values(array_unique(array_map(intval(...), $demandees))), self::PAQUET) as $paquet) {
                [$pour, $membres] = [[], []];
                foreach ($famille($paquet) as $membre => $siennes) {
                    foreach ($siennes as $demandee) {
                        [$pour[], $membres[]] = [$demandee, $membre];
                    }
                }
                foreach (DB::select(self::sql($cle, $partis, $sequences !== null), [
                    '{' . implode(',', $pour) . '}', '{' . implode(',', $membres) . '}',
                    $ws, $information, ...$filtres, $ws, Sequenceur::MOTIF_ISSUE_INCERTAINE, $information, ...$filtres, $ws, $ws,
                ]) as $l) {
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
