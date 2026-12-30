<?php

namespace App\Envoi\Campagnes;

use App\Envoi\Chauffe\DepotIps;
use App\Envoi\Chauffe\GardeChauffe;
use App\Envoi\Depot\DepotSocle;
use App\Envoi\JourEnvoi;
use App\Envoi\Sequence\JoursOuvres;
use App\Envoi\Sequence\SourceExpeditionDb;
use App\Providers\Envoi\OrchestrationServiceProvider;
use App\Support\WorkspaceContext;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * La seconde borne de l'étalement : celle du DOMAINE d'une campagne à boîtes, en plus de celle de l'espace. Le quota est lu par
 * {@see GardeChauffe::limites()}, la fonction de la porte d'envoi, au jour d'aujourd'hui (la montée à venir n'est pas anticipée).
 * Lecture seule. Une campagne sans boîte choisie n'a pas de borne de domaine.
 */
final class BorneDomaine
{
    public function __construct(private readonly GardeChauffe $garde, private readonly SourceExpeditionDb $expedition, private readonly DepotSocle $socle) {}

    /**
     * Ce qu'une campagne peut envoyer par jour d'envoi, à partir d'aujourd'hui : le plus petit du plafond de l'espace, du plafond global
     * (tous espaces), du quota du domaine, de celui de son IP et de la somme des quotas des boîtes, la chauffe des boîtes avançant d'un
     * jour à chaque jour d'envoi. Estimation d'écran : les envois des autres campagnes, les freins à venir, les reculs et la montée de
     * l'IP ne sont pas anticipés. Sans boîte choisie : le domaine par défaut.
     *
     * @param  list<string>  $ids
     * @return array{domaine: string, par_jour: int, jours: list<int>}|null null : aucune boîte active, plusieurs domaines, ou lecture en échec
     */
    public function rythme(string $ws, array $ids, DateTimeImmutable $maintenant, int $nombre = 20): ?array
    {
        try {
            // Point de sauvegarde : un échec ne casse pas la transaction de l'appelant.
            return WorkspaceContext::run($ws, fn (): ?array => DB::transaction(fn (): ?array => $this->estimer($ws, $ids, $maintenant, max(1, $nombre))));
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * @param  list<string>  $ids
     * @return array{domaine: string, par_jour: int, jours: list<int>}|null
     */
    private function estimer(string $ws, array $ids, DateTimeImmutable $maintenant, int $nombre): ?array
    {
        if ($ids === []) {
            $ids = array_column($this->expedition->boitesActivesDuDomaine($ws, $this->domaineParDefaut($ws)), 'id');
        }
        $boites = DB::table('envoi_boites')->where('workspace_id', $ws)->whereIn('id', $ids)->where('etat', 'active')->get(['id', 'adresse']);
        $domaines = array_values(array_unique($boites->map(static fn (\stdClass $b): string => self::domaineDe((string) $b->adresse))->all()));
        if (count($domaines) !== 1) {
            return null;
        }
        $freins = $this->garde->freinsDesLimites($ws, $maintenant);
        $jour = JourEnvoi::de($maintenant);
        $global = min((int) config('envoi.plafond_global_jour'), max(1, (int) config('envoi.plafond_global_borne')));
        $bornes = [(int) config('envoi.plafond_jour'), $global, $this->socle->plafondEspace($ws), $this->socle->plafondDur($ws)];
        $ip = (new DepotIps)->ipDuDomaine($ws, $domaines[0]);
        $plafondIp = $ip === null ? null : $this->garde->limiteIp($ws, $ip, $jour, $freins['part']);
        if ($plafondIp !== null) {
            $bornes[] = $plafondIp;
        }
        $avances = range(0, $nombre - 1);
        $memoire = [];
        $limites = array_values($boites->map(function (\stdClass $b) use ($ws, $jour, $freins, $avances, &$memoire): array {
            return $this->garde->limitesSurJours($ws, (string) $b->id, (string) $b->adresse, $jour, $freins['humain'], $freins['part'], $avances, $memoire);
        })->all());
        $jours = [];
        foreach ($avances as $k) {
            $duJour = array_column($limites, $k);
            $jours[] = max(0, min([...$bornes, array_sum(array_column($duJour, 'boite')), ...array_column($duJour, 'domaine')]));
        }

        return ['domaine' => $domaines[0], 'par_jour' => $jours[0], 'jours' => $jours];
    }

    /**
     * Domaine et quota du jour des boîtes choisies (le plus strict d'entre elles) ; null : aucune boîte, ou boîtes qui ne désignent
     * pas un seul domaine de prospection (refusées ailleurs).
     *
     * @return array{domaine: string, quota: int}|null
     */
    public function pour(string $ws, string $boites, DateTimeImmutable $maintenant): ?array
    {
        $ids = SourceExpeditionDb::idsBoites($boites);
        if ($ids === []) {
            return null;
        }

        return WorkspaceContext::run($ws, function () use ($ws, $ids, $maintenant): ?array {
            $faits = SourceExpeditionDb::faitsDesBoites($ws);
            if (SourceExpeditionDb::refusDesBoites($ids, $faits) !== null) {
                return null;
            }
            $lignes = DB::table('envoi_boites')->where('workspace_id', $ws)->whereIn('id', $ids)->get(['id', 'adresse', 'etat']);
            $actives = $lignes->where('etat', 'active');
            $freins = $this->garde->freinsDesLimites($ws, $maintenant);
            $jour = JourEnvoi::de($maintenant);
            $quotas = [];
            foreach ($actives->isEmpty() ? $lignes : $actives as $b) {
                $quotas[] = $this->garde->limites($ws, (string) $b->id, (string) $b->adresse, $jour, $freins['humain'], $freins['part'])['domaine'];
            }

            return $quotas === [] ? null : ['domaine' => self::domaineDe($faits['boites'][mb_strtolower($ids[0])]), 'quota' => max(0, min($quotas))];
        });
    }

    /**
     * Les deux bornes ensemble, sous la forme qu'attend {@see EtalementEcheances} : chaque jour, la place libre est le plus petit de
     * « plafond de l'espace moins prévu dans l'espace » et « quota du domaine moins prévu sur le domaine ».
     *
     * @param  array<string,int>  $espace  jour => inscriptions prévues dans l'espace
     * @param  array<string,int>  $domaine  jour => inscriptions prévues sur le domaine
     * @return array{int, array<string,int>} [plafond par jour, places déjà prises par jour] ; plafond 0 : aucune place
     */
    public static function combiner(int $plafondEspace, int $quota, array $espace, array $domaine): array
    {
        $p = max(0, min($plafondEspace, $quota));
        $deja = [];
        foreach (array_keys($espace + $domaine) as $jour) {
            $libre = max(0, min($plafondEspace - ($espace[$jour] ?? 0), $quota - ($domaine[$jour] ?? 0)));
            $deja[$jour] = max(0, $p - $libre);
        }

        return [$p, $deja];
    }

    /**
     * Départs prévus (inscriptions actives des $jours prochains jours, 60 par défaut, ET leurs relances), par domaine expéditeur puis par jour
     * (Paris). Une relance en retard compte le premier jour. Le domaine d'une inscription : sa boîte figée ; sinon les boîtes de sa campagne ; sinon celui déjà pris par sa séquence ; sinon le premier domaine prêt.
     *
     * @param  list<string>  $exclues  inscriptions à ne pas compter (celles qu'on déplace)
     * @return array<string, array<string, int>>
     */
    public function prevuParDomaine(string $ws, DateTimeImmutable $depuis, array $exclues = [], int $jours = 60): array
    {
        $debut = $depuis->setTimezone(new DateTimeZone(JoursOuvres::FUSEAU))->setTime(0, 0);

        return WorkspaceContext::run($ws, function () use ($ws, $debut, $exclues, $jours): array {
            $lignes = DB::select(
                "SELECT sequence_id, boite_id, to_char(GREATEST(prochaine_echeance, ?::timestamptz) AT TIME ZONE 'Europe/Paris', 'YYYY-MM-DD') AS jour, " . ChargePrevue::SUITE_SQL . ' AS suite, count(*) AS n
                   FROM envoi_inscriptions i WHERE workspace_id = ? AND statut = \'active\' AND prochaine_echeance < ?
                    AND (prochaine_echeance >= ? OR (' . ChargePrevue::RELANCE_VIVE_SQL . ')) AND NOT (id = ANY (?::uuid[])) GROUP BY 1, 2, 3, 4',
                [$debut->format('c'), $ws, $debut->modify("+{$jours} days")->format('c'), $debut->format('c'), '{' . implode(',', $exclues) . '}'],
            );
            $par = [];
            $sequences = [];
            $faits = SourceExpeditionDb::faitsDesBoites($ws);
            $defaut = $this->domaineParDefaut($ws);
            foreach ($lignes as $l) {
                $sequence = (string) $l->sequence_id;
                $domaine = isset($faits['boites'][(string) $l->boite_id])
                    ? self::domaineDe($faits['boites'][(string) $l->boite_id])
                    : ($sequences[$sequence] ??= $this->domaineDeLaSequence($ws, $sequence, $faits) ?? $defaut);
                $duDomaine = $par[$domaine] ?? [];
                ChargePrevue::ajouter($duDomaine, (string) $l->jour, ChargePrevue::delais($l->suite), (int) $l->n);
                $par[$domaine] = $duDomaine;
            }

            return $par;
        });
    }

    /** Domaine qu'utilise une campagne sans boîte choisie (vide : aucun domaine prêt). */
    public function domaineParDefaut(string $ws): string
    {
        return mb_strtolower($this->expedition->domainesPrets($ws, OrchestrationServiceProvider::FLUX)[0] ?? '');
    }

    /** @param  array{boites: array<string, string>, flux: array<string, ?string>}  $faits */
    public function domaineDeLaSequence(string $ws, string $sequence, array $faits): ?string
    {
        $boite = ($this->expedition->boitesDeLaCampagne($ws, $sequence) ?? [])[0]
            ?? DB::table('envoi_inscriptions')->where('workspace_id', $ws)->where('sequence_id', $sequence)->whereNotNull('boite_id')
                ->orderBy('inscrite_le')->orderBy('id')->value('boite_id');
        $adresse = $boite === null ? null : ($faits['boites'][mb_strtolower((string) $boite)] ?? null);

        return $adresse === null ? null : self::domaineDe($adresse);
    }

    private static function domaineDe(string $adresse): string
    {
        return mb_strtolower(substr((string) strrchr($adresse, '@'), 1));
    }
}
