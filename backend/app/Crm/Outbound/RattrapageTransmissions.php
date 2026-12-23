<?php

namespace App\Crm\Outbound;

use App\Crm\Opposition\EcartTelephone;
use App\Crm\Opposition\PersonneDuRefus;
use App\Crm\Rgpd\EffacementCoordonneesFiches;
use App\Support\WorkspaceContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * MC-08 — ce que la file a manqué : pour chaque transmission connue, la trace d'un geste fait AU CRM depuis une date. Appelé par
 * `crm:outbound-rattraper`.
 *
 * Traces lues : `opt_out` d'une source née au CRM, demande RGPD traitée en console, registre d'adresses, marque « ne pas appeler » d'une
 * fiche, refus posé sur un prospect. Une trace qui peut venir du site n'est jamais reprise : pour les sources anciennes et la marque
 * (l'effacement demandé par le site la pose aussi), la moindre demande du site pour cette personne suffit à l'écarter.
 *
 * Limites : une file vidée après le geste ne dit plus de qui il s'agit ; un effacement de presse est repris comme une opposition.
 */
final class RattrapageTransmissions
{
    /**
     * @param  array{console: array<string, true>, site: array<string, true>, traitees: array<string, array{source: string, le: string}>}  $demandes
     * @param  list<string>  $sourcesAProuver
     * @return array{a_rattraper: int, rattrapes: int, exclues_origine_douteuse: int, erreurs: int}
     */
    public function executer(CarbonImmutable $depuis, array $demandes, array $sourcesAProuver, bool $appliquer, bool $inclureAbandonnes, int $limite): array
    {
        $bilan = ['a_rattraper' => 0, 'rattrapes' => 0, 'exclues_origine_douteuse' => 0, 'erreurs' => 0];
        $vues = [];
        foreach (EffacementCoordonneesFiches::espaces() as $ws) {
            foreach ((new TransmissionsDeLaPersonne)->toutes($ws) as ['personne' => $depart, 'numeros' => $numeros]) {
                try {
                    $p = EcartTelephone::personneEntiere($depart, $numeros);
                    $trace = $this->trace($ws, $p, $numeros, $depuis, $demandes, $sourcesAProuver);
                    if ($trace === null) {
                        continue;
                    }
                    if ($trace['douteuse']) {
                        $bilan['exclues_origine_douteuse']++;

                        continue;
                    }
                    $transmissions = array_filter(
                        (new TransmissionsDeLaPersonne)->chercher($p, $numeros),
                        static fn (string $ref): bool => ! isset($vues[$trace['type'] . $ref]) && TransmissionsSortantes::aEmettre($ref, $trace['type'], $inclureAbandonnes, false),
                        ARRAY_FILTER_USE_KEY,
                    );
                    $transmissions = array_slice($transmissions, 0, max(0, $limite - $bilan['a_rattraper']), true);
                    $vues += array_fill_keys(array_map(static fn (string $ref): string => $trace['type'] . $ref, array_keys($transmissions)), true);
                    $bilan['a_rattraper'] += count($transmissions);
                    if ($appliquer && $transmissions !== []) {
                        $bilan['rattrapes'] += (new TransmissionsSortantes)->mettreEnFile($transmissions, $trace['type'], 'rattrapage', 'rattrapage', $trace['le'], $inclureAbandonnes);
                    }
                } catch (Throwable $e) {
                    $bilan['erreurs']++;
                    report(OppositionSortante::exceptionSansFuite($e, 'transmission'));
                }
            }
        }

        return $bilan;
    }

    /**
     * Le geste le plus récent de cette personne ; un effacement l'emporte. `null` : aucun depuis la date.
     *
     * @param  list<string>  $numeros
     * @param  array{console: array<string, true>, site: array<string, true>, traitees: array<string, array{source: string, le: string}>}  $demandes
     * @param  list<string>  $sourcesAProuver
     * @return ?array{type: 'consent_optout'|'erasure', le: CarbonImmutable, douteuse: bool}
     */
    private function trace(string $ws, PersonneDuRefus $p, array $numeros, CarbonImmutable $depuis, array $demandes, array $sourcesAProuver): ?array
    {
        $empreintes = $p->empreintes();
        $duSite = array_intersect_key($demandes['site'], array_flip($empreintes)) !== [];
        $sures = $douteuses = [];
        foreach ($empreintes === [] ? [] : DB::table('opt_out')->where('scope', 'business')->whereIn('email_hash', $empreintes)->get(['email_hash', 'source', 'created_at']) as $l) {
            if (! OppositionSortante::sourceEstCrm((string) $l->source)) {
                $duSite = true;

                continue;
            }
            $prouvee = ! in_array($l->source, $sourcesAProuver, true) || (isset($demandes['console'][$l->email_hash]) && ! isset($demandes['site'][$l->email_hash]));
            $trace = [$l->source === 'gdpr_erasure' ? 'erasure' : 'consent_optout', (string) $l->created_at];
            $prouvee ? $sures[] = $trace : $douteuses[] = $trace;
        }
        foreach (array_intersect_key($demandes['traitees'], array_flip($empreintes)) as $d) {
            $sures[] = [$d['source'] === 'gdpr_erasure' ? 'erasure' : 'consent_optout', $d['le']];
        }
        // `deleted_at` nommé : un espace à la corbeille garde son registre.
        foreach ($empreintes === [] ? [] : DB::table('workspaces')->get(['id', 'deleted_at']) as $espace) {
            foreach (WorkspaceContext::run((string) $espace->id, static fn (): array => DB::table('envoi_oppositions_registre')->where('workspace_id', (string) $espace->id)
                ->where('portee', 'adresse')->whereIn('empreinte', $empreintes)->pluck('cree_le')->all()) as $le) {
                $sures[] = ['consent_optout', (string) $le];
            }
        }
        [$marques, $prospects] = WorkspaceContext::run($ws, fn (): array => [$this->marques($ws, $p), $this->prospects($ws, $p, $numeros)]);
        foreach ($marques as $le) {
            $duSite ? $douteuses[] = ['consent_optout', $le] : $sures[] = ['consent_optout', $le];
        }
        foreach ($prospects as $le) {
            $sures[] = ['consent_optout', $le];
        }
        $recentes = static fn (array $traces): array => array_values(array_filter($traces, static fn (array $t): bool => CarbonImmutable::parse($t[1])->gte($depuis)));
        [$sures, $douteuses] = [$recentes($sures), $recentes($douteuses)];
        if ($sures === []) {
            return $douteuses === [] ? null : ['type' => 'consent_optout', 'le' => CarbonImmutable::parse($douteuses[0][1]), 'douteuse' => true];
        }
        $effacements = array_values(array_filter($sures, static fn (array $t): bool => $t[0] === 'erasure'));
        $retenues = $effacements !== [] ? $effacements : $sures;

        return ['type' => $retenues[0][0], 'le' => min(CarbonImmutable::now(), max(array_map(static fn (array $t): CarbonImmutable => CarbonImmutable::parse($t[1]), $retenues))), 'douteuse' => false];
    }

    /** @return list<string> dates de la marque « ne pas appeler » (au jour près, heure de Paris) */
    private function marques(string $ws, PersonneDuRefus $p): array
    {
        return array_values(array_map(
            static fn (\stdClass $l): string => $l->le . ' 23:59:59 Europe/Paris',
            DB::select("SELECT metadata ->> 'telephone_ecarte_le' AS le FROM contacts WHERE workspace_id = ? AND id = ANY(?::bigint[]) AND metadata ->> 'telephone_ecarte_le' IS NOT NULL", [$ws, '{' . implode(',', $p->ids()) . '}']),
        ));
    }

    /**
     * Refus posés à la main sur un prospect qui est cette personne : même adresse, ou même nom au même numéro.
     *
     * @param  list<string>  $numeros
     * @return list<string>
     */
    private function prospects(string $ws, PersonneDuRefus $p, array $numeros): array
    {
        $numeros = array_values(array_unique([...$numeros, ...$p->numeros()]));
        $lignes = DB::select(
            'SELECT NULL AS id, NULL AS person_key, NULL AS email, f.email_empreinte AS empreinte, ' . PersonneDuRefus::nomSql('f.nom') . ' AS nom, max(o.cree_le) AS le
            FROM commerciaux_collectes f JOIN commerciaux_collectes_oppositions_canaux o ON o.workspace_id = f.workspace_id AND o.commercial_id = f.id
            WHERE f.workspace_id = ? AND o.source = ? AND (f.email_empreinte = ANY(?::text[]) OR f.telephone = ANY(?::text[])) GROUP BY f.id, f.email_empreinte, f.nom',
            [$ws, 'fiche', '{' . implode(',', $p->empreintes()) . '}', '{' . implode(',', array_filter($numeros, static fn (string $n): bool => preg_match('/^\+[0-9]+$/', $n) === 1)) . '}'],
        );

        return array_values(array_map(static fn (\stdClass $l): string => (string) $l->le, array_filter($lignes, static fn (\stdClass $l): bool => $p->estSienne($l))));
    }
}
