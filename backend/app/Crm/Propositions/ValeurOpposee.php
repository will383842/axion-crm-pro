<?php

namespace App\Crm\Propositions;

use App\Crm\Collecte\NumeroOppose;
use App\Crm\Opposition\StatutOpposition;
use App\Crm\Telephone\NormaliseurTelephone;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * « Cette coordonnée, qu'on s'apprête à écrire sur une fiche, est-elle opposée ? » (V3-15, V3-16). LECTURE SEULE.
 *
 * Même réponse au relevé (`crm:entreprises:telephone-site-verifie`) et à l'acceptation d'une proposition (`Propositions::decider`) : une
 * opposition arrivée entre les deux compte.
 */
final class ValeurOpposee
{
    /**
     * Ceux de ces numéros qui sont opposés : `NumeroOppose` (opt_out toutes portées, registres), ou portés par un contact de l'entreprise
     * qui refuse les appels (`EcartTelephone`) ou s'est opposé à la presse (`LienJournalisteContact`). Tous, si l'organisation est opposée.
     *
     * @param  list<string>  $numeros
     * @param  string|null  $siren  celui de l'entreprise à qui le numéro serait rattaché
     * @return list<string>
     *
     * @throws RuntimeException clé d'empreinte absente : on ne sait pas, jamais « non opposé »
     */
    public static function telephones(string $workspaceId, ?int $companyId, array $numeros, ?string $siren): array
    {
        $opposes = NumeroOppose::lesquels($workspaceId, $numeros); // d'abord : sans clé d'empreinte, l'exception l'emporte
        if (self::organisation($workspaceId, $siren)) {
            return $numeros;
        }

        return $companyId === null ? $opposes : array_values(array_unique([...$opposes, ...self::refusesParContacts($workspaceId, [$companyId], $numeros)]));
    }

    /**
     * Ceux de ces numéros que porte un contact de l'une de ces fiches qui refuse les appels ou s'est opposé à la presse.
     *
     * @param  list<int>  $companyIds
     * @param  list<string>  $numeros
     * @return list<string>
     */
    public static function refusesParContacts(string $workspaceId, array $companyIds, array $numeros): array
    {
        // Corbeille COMPRISE (deleted_at ignoré exprès) : un refus reste un refus. Les fiches sans numéro sont écartées APRÈS la lecture :
        // demandé à Postgres, « phone non nul » lui ferait lire en entier l'index des numéros au lieu de chercher par fiche.
        $refus = DB::table('contacts')->where('workspace_id', $workspaceId)->whereIn('company_id', $companyIds)
            ->whereRaw("COALESCE(metadata ->> 'telephone_ecarte_le', metadata ->> 'opposition_presse_le') IS NOT NULL")->pluck('phone')
            ->map(static fn (mixed $p): ?string => NormaliseurTelephone::normaliser((string) $p))->filter()->all();

        return array_values(array_filter($numeros, static fn (string $n): bool => in_array(NormaliseurTelephone::normaliser($n), $refus, true)));
    }

    /** L'adresse (sous n'importe laquelle de ses formes), son domaine ou l'organisation (`$siren`) sont-ils opposés (`StatutOpposition`) ? */
    public static function email(string $workspaceId, string $email, ?string $siren): bool
    {
        return (new StatutOpposition)->pourLignes($workspaceId, [['email' => $email, 'siren' => $siren]])[0]['opposee'];
    }

    /** L'organisation est-elle opposée par son seul SIREN ? Alors aucune de ses coordonnées (téléphone, adresse, site) n'est relevée, proposée ni acceptée. */
    public static function organisation(string $workspaceId, ?string $siren): bool
    {
        return $siren !== null && (new StatutOpposition)->pourLignes($workspaceId, [['email' => null, 'siren' => $siren]])[0]['opposee'];
    }
}
