<?php

namespace App\Crm\Presse;

use App\Crm\Collecte\NumeroOppose;
use App\Crm\Opposition\EcartTelephone;
use App\Crm\Opposition\JournalTelephone;
use App\Crm\Opposition\StatutOpposition;
use App\Crm\Opposition\StatutTelephone;
use App\Crm\Telephone\EtatAppel;
use App\Models\Journalist;
use Illuminate\Support\Facades\DB;
use stdClass;
use Throwable;

/**
 * « Peut-on appeler ce journaliste ? », LECTURE SEULE, par lots, comme son export : sa fiche ou son adresse est opposée, son numéro est dans une liste ou
 * porté par qui a refusé, ou son contact relié est fermé. Un numéro opposé par un confrère se lit ici : sa fiche, elle, n'est pas marquée.
 * Lecture impossible : `inconnu`, jamais `ouvert`.
 */
final class TelephonePresse
{
    /**
     * @param  iterable<Journalist|stdClass>  $journalistes  id, email, phone, contact_id, opt_out
     * @return array<int, string> état de {@see StatutTelephone}, par journaliste
     */
    public static function etats(string $workspaceId, iterable $journalistes): array
    {
        $etats = $numeros = $contacts = $adresses = [];
        foreach ($journalistes as $j) {
            $etats[(int) $j->id] = $j->opt_out ? StatutTelephone::OPPOSE : StatutTelephone::OUVERT;
            if (! $j->opt_out && trim((string) $j->phone) !== '') {
                $numeros[(int) $j->id] = (string) $j->phone;
            }
            if (! $j->opt_out && trim((string) $j->email) !== '') {
                $adresses[(int) $j->id] = ['email' => (string) $j->email, 'siren' => null];
            }
            if (! $j->opt_out && $j->contact_id !== null) {
                $contacts[(int) $j->id] = (int) $j->contact_id;
            }
        }
        try {
            // Point de sauvegarde : une lecture en échec ne casse pas la transaction de l'appelant.
            $refus = DB::transaction(static fn (): array => array_filter((new StatutOpposition)->pourLignes($workspaceId, $adresses, sansRebondsDurs: true), static fn (array $s): bool => $s['opposee']));
            $fermes = $numeros === [] ? [] : DB::transaction(static fn (): array => [
                ...NumeroOppose::lesquels($workspaceId, array_values($numeros)),
                ...EcartTelephone::refusAuMemeNumero($workspaceId, [0 => array_values(array_unique($numeros))])['portes'],
            ]);
        } catch (Throwable $e) {
            JournalTelephone::erreur('opposition.telephone: état du téléphone presse illisible, aucun appel proposé', ['workspace_id' => $workspaceId], $e);

            return array_fill_keys(array_keys($numeros + $contacts + $adresses), StatutTelephone::INCONNU) + $etats;
        }
        $relies = (new EtatAppel)->pourContacts($workspaceId, array_values(array_unique($contacts)));
        foreach ($contacts as $id => $contact) {
            $etats[$id] = $relies[$contact];
        }

        return array_fill_keys([...array_map(intval(...), array_keys($refus)), ...array_keys(array_intersect($numeros, $fermes))], StatutTelephone::OPPOSE) + $etats;
    }

    /**
     * Pose `etat_telephone` sur des modèles qui partent dans une réponse, jamais enregistrés ensuite.
     *
     * @param  iterable<Journalist>  $journalistes
     */
    public static function completer(string $workspaceId, iterable $journalistes): void
    {
        $etats = self::etats($workspaceId, $journalistes);
        foreach ($journalistes as $j) {
            $j->setAttribute('etat_telephone', $etats[(int) $j->id]);
        }
    }
}
