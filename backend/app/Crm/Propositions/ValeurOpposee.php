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
        if ($companyId === null) {
            return $opposes;
        }
        // Corbeille COMPRISE (deleted_at ignoré exprès) : un refus reste un refus.
        $refus = DB::table('contacts')->where('workspace_id', $workspaceId)->where('company_id', $companyId)
            ->whereNotNull('phone')->whereRaw("COALESCE(metadata ->> 'telephone_ecarte_le', metadata ->> 'opposition_presse_le') IS NOT NULL")->pluck('phone')
            ->map(static fn (mixed $p): ?string => NormaliseurTelephone::normaliser((string) $p))->filter()->all();
        foreach ($numeros as $numero) {
            if (in_array(NormaliseurTelephone::normaliser($numero), $refus, true)) {
                $opposes[] = $numero;
            }
        }

        return array_values(array_unique($opposes));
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
