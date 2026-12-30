<?php

namespace App\Envoi\Campagnes;

use App\Envoi\Creation\DateDepart;
use App\Envoi\Depot\DepotSocle;
use App\Envoi\Orchestration\PorteEnvoiReelle;
use App\Envoi\Sequence\FenetreHoraire;
use App\Envoi\Sequence\JoursOuvres;
use App\Envoi\Sequence\SourceExpeditionDb;
use App\Support\WorkspaceContext;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;

/**
 * Lot X1-L4-C : le jour où la porte s'ouvre sur un stock. Porte fermée, le cycle ne tourne pas et les échéances des inscriptions nées d'une
 * campagne passent dans le passé ; sans re-étalement tout le stock serait dû d'un coup, puis reporté « le lendemain à la même minute ».
 * On ne déplace que les inscriptions JAMAIS touchées (étape 1, aucun message, aucun report, aucun échec) d'une séquence née d'une campagne.
 * « Changer la date » passe par le même calcul (`suivreLaDate`) : jamais avant la date de la campagne, jours ouvrés, fenêtre, plafonds de
 * l'espace, du domaine et des replis. Une échéance restée avant cette date est reprise ici, même si elle n'est pas encore échue.
 * Seule la colonne `prochaine_echeance` est écrite. Aucune suppression, aucun envoi.
 */
final class ReetalementStock
{
    public const SEUIL_PORTE_OUVERTE_MINUTES = 30;

    public const LIMITE = 500;

    /** Fenêtre du « déjà prévu », en jours civils : le surplus d'une borne de domaine peut aller bien au-delà de l'horizon. */
    private const FENETRE_PREVU_JOURS = 36500;

    public function __construct(private readonly PorteEnvoiReelle $porte, private readonly DepotSocle $socle, private readonly BorneDomaine $bornes) {}

    /** @return int nombre d'échéances déplacées */
    public function reetaler(string $ws, DateTimeImmutable $maintenant): int
    {
        $p = $this->plafond($ws);
        if ($p <= 0) {
            return 0;
        }
        // Porte ouverte : on ne vole jamais au séquenceur une inscription qui vient d'échoir.
        $seuil = $this->porte->ouverte() ? $maintenant->modify('-' . self::SEUIL_PORTE_OUVERTE_MINUTES . ' minutes') : $maintenant;

        return WorkspaceContext::run($ws, fn (): int => DB::transaction(function () use ($ws, $maintenant, $seuil, $p): int {
            DB::statement("SET LOCAL lock_timeout = '5s'");
            DB::statement("SET LOCAL statement_timeout = '15000'");
            $this->verrouiller($ws);

            // GREATEST ignore NULL : sans « Changer la date », seule compte l'échéance passée.
            return $this->deplacer($ws, $maintenant, $p, $this->lignes(
                'i.workspace_id = ? AND i.reports = 0 AND i.echecs = 0 AND i.prochaine_echeance < GREATEST(?::timestamptz, c.envoi_prevu_le)',
                'LIMIT ' . self::LIMITE . ' FOR UPDATE OF i SKIP LOCKED',
                [$ws, $seuil->format('c')],
            ));
        }));
    }

    /**
     * La date de la campagne vient de changer : TOUS ses premiers messages préparés et non partis sont replacés à partir d'elle.
     * À appeler dans la transaction du geste, sous les verrous de l'espace et de la campagne.
     *
     * @return int nombre d'échéances déplacées
     */
    public function suivreLaDate(string $ws, string $sequence, DateTimeImmutable $maintenant): int
    {
        $this->verrouiller($ws);

        return $this->deplacer($ws, $maintenant, max(0, $this->plafond($ws)), $this->lignes('i.workspace_id = ? AND i.sequence_id = ?', 'FOR UPDATE OF i', [$ws, $sequence]));
    }

    private function plafond(string $ws): int
    {
        return min((int) config('envoi.plafond_jour'), $this->socle->plafondEspace($ws), $this->socle->plafondDur($ws));
    }

    private function verrouiller(string $ws): void
    {
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['envoi_etalement:' . $ws]);
    }

    /**
     * Inscriptions d'une campagne vivante dont le premier message n'est pas parti, dans l'ordre des échéances.
     *
     * @param  list<string>  $valeurs
     * @return list<\stdClass>
     */
    private function lignes(string $condition, string $fin, array $valeurs): array
    {
        return array_values(DB::select(
            "SELECT i.id, i.sequence_id, i.repli_generique, i.version_figee->'fenetre' AS fenetre, i.version_figee->'etapes'->0->>'delai_jours_ouvres' AS delai, " . ChargePrevue::SUITE_SQL . " AS suite
               FROM envoi_inscriptions i
               JOIN envoi_sequences s ON s.workspace_id = i.workspace_id AND s.id = i.sequence_id AND s.campagne_id IS NOT NULL
               JOIN envoi_campagnes c ON c.workspace_id = s.workspace_id AND c.id = s.campagne_id AND c.statut IN ('programmee', 'en_cours', 'en_pause')
              WHERE i.statut = 'active' AND i.etape_courante = 1 AND {$condition}
                AND NOT EXISTS (SELECT 1 FROM envoi_messages m WHERE m.workspace_id = i.workspace_id AND m.inscription_id = i.id)
              ORDER BY i.prochaine_echeance, i.id {$fin}",
            $valeurs,
        ));
    }

    /** @param list<\stdClass> $lignes */
    private function deplacer(string $ws, DateTimeImmutable $maintenant, int $p, array $lignes): int
    {
        if ($lignes === []) {
            return 0;
        }
        $parSequence = [];
        $replis = false;
        foreach ($lignes as $l) {
            $parSequence[(string) $l->sequence_id][(int) ! $l->repli_generique][] = $l;   // 0 : replis, placés d'abord comme à la préparation
            $replis = $replis || $l->repli_generique;
        }
        $deplaces = array_map(static fn ($l): string => (string) $l->id, $lignes);
        $deja = $this->dejaParJour($ws, $maintenant, $deplaces);
        $dejaRepli = $replis ? $this->dejaParJour($ws, $maintenant, $deplaces, true) : [];
        $plafondRepli = $replis ? RepliGenerique::plafondJour($ws, $p) : 0;
        $parDomaine = $this->bornes->prevuParDomaine($ws, $maintenant, $deplaces, self::FENETRE_PREVU_JOURS);
        $faits = SourceExpeditionDb::faitsDesBoites($ws);
        $ecritures = [];
        foreach ($parSequence as $sequence => $groupes) {
            ksort($groupes);
            $campagne = $this->campagneDeLaSequence($ws, $sequence);
            $date = DateDepart::deCampagne($campagne);
            $borne = $this->bornes->pour($ws, (string) $campagne->boites, $maintenant);
            $domaine = $borne['domaine'] ?? $this->bornes->domaineDeLaSequence($ws, $sequence, $faits) ?? $this->bornes->domaineParDefaut($ws);
            foreach ($groupes as $nominatifs => $inscriptions) {
                $f = json_decode((string) $inscriptions[0]->fenetre, true);
                $fenetre = new FenetreHoraire((int) ($f['debut'] ?? 9), (int) ($f['fin'] ?? 17));
                $aVenir = $date !== null && $date > $maintenant;
                $depart = $aVenir ? JoursOuvres::ajouter($date, (int) $inscriptions[0]->delai) : $maintenant;   // comme à la préparation
                $apresHorizon = $this->premierJourApresHorizon($depart);
                $ids = array_map(static fn ($l): string => (string) $l->id, $inscriptions);
                $relances = ChargePrevue::delais($inscriptions[0]->suite);
                [$parJour, $prises] = $borne === null ? [$p, $deja] : BorneDomaine::combiner($p, $borne['quota'], $deja, $parDomaine[$domaine] ?? []);
                if ($nominatifs === 0) {
                    [$parJour, $prises] = BorneDomaine::combiner($parJour, $plafondRepli, $prises, $dejaRepli);
                }
                $nouvelles = $parJour <= 0 ? [] : EtalementEcheances::repartir($fenetre, $maintenant, $depart, $parJour, $prises, $ids, $sequence, $relances);
                // Borne de domaine, date à venir ou replis : le surplus continue, horizon après horizon, sous les mêmes bornes (chaque tour avance : la boucle finit).
                $depuis = $apresHorizon;
                while (($borne !== null || $aVenir || $nominatifs === 0) && $parJour > 0 && count($nouvelles) < count($ids)) {
                    $restantes = array_values(array_diff($ids, array_keys($nouvelles)));
                    $pris = $prises;
                    foreach ($nouvelles as $deja_placee) { // les places déjà données à ce groupe, relances comprises, ne sont pas reprises
                        ChargePrevue::ajouter($pris, $deja_placee->setTimezone(new DateTimeZone(JoursOuvres::FUSEAU))->format('Y-m-d'), $relances, 1);
                    }
                    $nouvelles += EtalementEcheances::repartir($fenetre, $maintenant, $depuis, $parJour, $pris, $restantes, $sequence, $relances);
                    $depuis = $this->premierJourApresHorizon($depuis);
                }
                foreach ($ids as $id) {
                    // Hors horizon : premier jour ouvré APRÈS l'horizon, à une heure irrégulière (elles seront reprises).
                    $quand = $nouvelles[$id] ?? $this->heureIrreguliere($fenetre, $apresHorizon, $sequence . '|' . $id);
                    $ecritures[] = ['id' => $id, 'echeance' => $quand->format('c')];
                    $jour = $quand->setTimezone(new DateTimeZone(JoursOuvres::FUSEAU))->format('Y-m-d');
                    ChargePrevue::ajouter($deja, $jour, $relances, 1);
                    $duDomaine = $parDomaine[$domaine] ?? [];
                    ChargePrevue::ajouter($duDomaine, $jour, $relances, 1);
                    $parDomaine[$domaine] = $duDomaine;
                    if ($nominatifs === 0) {
                        $dejaRepli[$jour] = ($dejaRepli[$jour] ?? 0) + 1;
                    }
                }
            }
        }

        return DB::update(
            "UPDATE envoi_inscriptions i SET prochaine_echeance = x.echeance FROM jsonb_to_recordset(?::jsonb) AS x(id uuid, echeance timestamptz)
              WHERE i.workspace_id = ? AND i.id = x.id AND i.statut = 'active'",
            [json_encode($ecritures, JSON_THROW_ON_ERROR), $ws],
        );
    }

    private function campagneDeLaSequence(string $ws, string $sequence): \stdClass
    {
        return DB::table('envoi_sequences as s')->join('envoi_campagnes as c', fn ($j) => $j->on('c.id', '=', 's.campagne_id')->on('c.workspace_id', '=', 's.workspace_id'))
            ->where('s.workspace_id', $ws)->where('s.id', $sequence)->first(['c.boites', 'c.envoi_prevu_le', 'c.saisie']) ?? throw new \LogicException('Séquence sans campagne.');
    }

    /**
     * Départs déjà prévus par jour (Paris), relances à venir comprises, toutes séquences, SAUF les inscriptions qu'on déplace. Une relance en
     * retard compte aujourd'hui.
     *
     * @param  list<string>  $exclues
     * @return array<string, int>
     */
    private function dejaParJour(string $ws, DateTimeImmutable $maintenant, array $exclues, bool $repliSeul = false): array
    {
        $debut = $maintenant->setTimezone(new DateTimeZone(JoursOuvres::FUSEAU))->setTime(0, 0);
        $par = [];
        $lignes = DB::select(
            "SELECT to_char(GREATEST(prochaine_echeance, ?::timestamptz) AT TIME ZONE 'Europe/Paris', 'YYYY-MM-DD') AS jour, " . ChargePrevue::SUITE_SQL . ' AS suite, count(*) AS n
               FROM envoi_inscriptions i WHERE workspace_id = ? AND statut = \'active\' AND prochaine_echeance < ?
                AND (prochaine_echeance >= ? OR (' . ChargePrevue::RELANCE_VIVE_SQL . ')) AND NOT (id = ANY (?::uuid[]))' . ($repliSeul ? ' AND repli_generique' : '') . ' GROUP BY 1, 2',
            [$debut->format('c'), $ws, $debut->modify('+' . self::FENETRE_PREVU_JOURS . ' days')->format('c'), $debut->format('c'), '{' . implode(',', $exclues) . '}'],
        );
        foreach ($lignes as $l) {
            ChargePrevue::ajouter($par, (string) $l->jour, $repliSeul ? [] : ChargePrevue::delais($l->suite), (int) $l->n);
        }

        return $par;
    }

    private function premierJourApresHorizon(DateTimeImmutable $maintenant): DateTimeImmutable
    {
        $jour = $maintenant->modify('+' . EtalementEcheances::MARGE_MINUTES . ' minutes')->setTimezone(new DateTimeZone(JoursOuvres::FUSEAU))->setTime(0, 0);
        for ($ouvres = 0; $ouvres < EtalementEcheances::HORIZON_JOURS_OUVRES; $jour = $jour->modify('+1 day')) {
            $ouvres += JoursOuvres::estOuvre($jour) ? 1 : 0;
        }
        while (! JoursOuvres::estOuvre($jour)) {
            $jour = $jour->modify('+1 day');
        }

        return $jour;
    }

    private function heureIrreguliere(FenetreHoraire $fenetre, DateTimeImmutable $jour, string $cle): DateTimeImmutable
    {
        $fraction = EtalementEcheances::ALEA_MIN + (EtalementEcheances::ALEA_MAX - EtalementEcheances::ALEA_MIN) * (hexdec(substr(hash('sha256', $cle), 0, 12)) / (16 ** 12));
        $secondes = (int) floor($fenetre->debut * 3600 + ($fenetre->fin - $fenetre->debut) * 3600 * $fraction);

        return $jour->setTime(intdiv($secondes, 3600), intdiv($secondes % 3600, 60), $secondes % 60);
    }
}
