<?php

namespace App\Crm\Medias;

use App\Crm\Collecte\NumeroOppose;
use App\Crm\Opposition\StatutOpposition;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * CE QU'ON N'A PAS LE DROIT D'ÉCRIRE SUR UN MÉDIA. Lecture seule.
 *
 *   - tout : l'organisation (SIREN), l'adresse ou le numéro déjà connus du
 *     média ou de sa fiche sont opposés ;
 *   - une adresse : `StatutOpposition` (STOP, art. 21, liste de suppression,
 *     registre), ou celle d'un journaliste opposé ou effacé ;
 *   - un numéro : `NumeroOppose`, celui d'un contact de la fiche qui a refusé,
 *     et celui de TOUT journaliste connu, même non opposé : c'est le numéro
 *     d'une personne, pas celui du média.
 *
 * Les lignes à la corbeille comptent : un refus reste un refus.
 */
final class OppositionsMedia
{
    public function __construct(private readonly StatutOpposition $statut, private readonly string $workspaceId) {}

    /**
     * @param  list<string>  $adresses
     * @param  list<string>  $telephones
     */
    public function mediaOppose(?string $siren, array $adresses, array $telephones): bool
    {
        $lignes = array_map(static fn (?string $a): array => ['email' => $a, 'siren' => $siren], $adresses === [] ? [null] : $adresses);

        return in_array(true, array_column($this->statut->pourLignes($this->workspaceId, $lignes), 'opposee'), true)
            || ($telephones !== [] && NumeroOppose::parmi($this->workspaceId, $telephones));
    }

    public function adresseRefusee(string $adresse): bool
    {
        return $this->statut->pourLignes($this->workspaceId, [['email' => $adresse, 'siren' => null]])[0]['opposee']
            || DB::table('journalists')->where('workspace_id', $this->workspaceId)->whereRaw('lower(btrim(email::text)) = ?', [$adresse])
                ->where(static fn ($q) => $q->where('opt_out', true)->orWhereNotNull('deleted_at'))->exists();
    }

    /**
     * @param  list<string>  $numeros  formes nationales
     * @return list<string> ceux qu'on ne peut pas écrire
     */
    public function numerosRefuses(array $numeros, ?int $companyId): array
    {
        if ($numeros === []) {
            return [];
        }
        // Les 9 derniers chiffres se lisent dans toutes les écritures du numéro, plusieurs numéros dans un champ compris.
        $chiffres = static fn (string $colonne): string => "regexp_replace(COALESCE({$colonne}, ''), '[^0-9]', '', 'g')";
        $portes = array_map(static fn (string $n): string => '%' . substr($n, -9) . '%', $numeros);
        $comme = static fn (string $colonne): string => '(' . implode(' OR ', array_fill(0, count($portes), $chiffres($colonne) . ' LIKE ?')) . ')';
        $lignes = DB::select(
            'SELECT ' . $chiffres('j.phone') . " AS tel FROM journalists j WHERE j.workspace_id = ? AND {$comme('j.phone')}
             UNION ALL
             SELECT " . $chiffres('c.phone') . " FROM contacts c WHERE c.workspace_id = ? AND c.company_id = ? AND {$comme('c.phone')}
                AND (c.metadata ->> 'opposition_presse_le' IS NOT NULL OR c.metadata ->> 'telephone_ecarte_le' IS NOT NULL OR c.metadata ->> 'mis_a_l_ecart_le' IS NOT NULL)",
            [$this->workspaceId, ...$portes, $this->workspaceId, $companyId, ...$portes],
        );
        $personnes = array_filter($numeros, static fn (string $n): bool => array_filter($lignes, static fn (stdClass $l): bool => str_contains((string) $l->tel, substr($n, -9))) !== []);

        return array_values(array_unique([...NumeroOppose::lesquels($this->workspaceId, $numeros), ...$personnes]));
    }
}
