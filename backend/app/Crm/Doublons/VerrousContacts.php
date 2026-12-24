<?php

namespace App\Crm\Doublons;

use App\Crm\Identite\CleDePersonne;
use Illuminate\Support\Facades\DB;

/**
 * L'ordre de verrous de `FusionFiches`, pour les autres écritures de contacts : leurs fiches, puis eux, par identifiant croissant. À appeler
 * EN PREMIER dans la transaction, avec les contacts qu'elle va écrire. Une fusion en cours sur l'une de ces fiches est alors attendue sans
 * rien tenir qu'elle voudrait : aucune des deux ne tombe en interblocage.
 */
final class VerrousContacts
{
    /** Au-delà, une adresse partagée ne désigne plus une personne : on ne bloque pas tant de fiches. */
    private const DOUBLONS_MAX = 100;

    /**
     * Le contact qu'on corrige ET les autres fiches de la personne, avant comme après la correction : `EcartTelephone::suivreCorrection` les
     * marquera si elle refuse les appels. Prises ensemble dès le départ, elles ne croisent ni une fusion, ni une opposition reçue du site.
     */
    public static function dePersonne(string $ws, int $contact, ?string $adresse): void
    {
        $lu = DB::selectOne('SELECT email::text AS email, person_key FROM contacts WHERE workspace_id = ? AND id = ?', [$ws, $contact]);
        $adresses = array_values(array_filter([$lu->email ?? null, $adresse], static fn (?string $a): bool => $a !== null && trim($a) !== ''));
        $cles = array_values(array_filter([$lu->person_key ?? null, ...array_map(CleDePersonne::pour(...), $adresses)]));
        $ids = [];
        foreach (['person_key' => $cles, 'email' => $adresses] as $colonne => $valeurs) {
            if ($valeurs !== []) {
                $ids = [...$ids, ...DB::table('contacts')->where('workspace_id', $ws)->whereIn($colonne, $valeurs)->limit(self::DOUBLONS_MAX + 1)->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all()];
            }
        }
        self::prendre($ws, count($ids) > self::DOUBLONS_MAX ? [$contact] : array_values(array_unique([$contact, ...$ids])));
    }

    /** @param  list<int>  $contacts */
    public static function prendre(string $ws, array $contacts): void
    {
        $ids = '{' . implode(',', $contacts) . '}';
        $tenues = [];
        // Une fusion validée pendant l'attente a pu les déplacer : leur nouvelle fiche est prise aussi.
        for ($i = 0; $i < 5; $i++) {
            $nouvelles = array_diff(array_map('intval', array_column(DB::select(
                'SELECT DISTINCT company_id FROM contacts WHERE workspace_id = ? AND id = ANY(?::bigint[])',
                [$ws, $ids],
            ), 'company_id')), $tenues);
            if ($nouvelles === []) {
                break;
            }
            DB::select('SELECT id FROM companies WHERE workspace_id = ? AND id = ANY(?::bigint[]) ORDER BY id FOR NO KEY UPDATE', [$ws, '{' . implode(',', $nouvelles) . '}']);
            $tenues = [...$tenues, ...$nouvelles];
        }
        DB::select('SELECT id FROM contacts WHERE workspace_id = ? AND id = ANY(?::bigint[]) ORDER BY id FOR NO KEY UPDATE', [$ws, $ids]);
    }
}
