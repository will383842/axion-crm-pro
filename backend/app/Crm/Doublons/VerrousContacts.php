<?php

namespace App\Crm\Doublons;

use App\Crm\Identite\CleDePersonne;
use App\Support\CodeErreurSql;
use App\Support\ListeSuppression;
use Closure;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * L'ordre de verrous de `FusionFiches`, pour les autres écritures de contacts : leurs fiches, puis eux, par identifiant croissant. À appeler
 * EN PREMIER dans la transaction, avec les contacts qu'elle va écrire. Une fusion en cours sur l'une de ces fiches est alors attendue sans
 * rien tenir qu'elle voudrait : aucune des deux ne tombe en interblocage.
 */
final class VerrousContacts
{
    /** Au-delà, une adresse partagée ne désigne plus une personne : on ne bloque pas tant de fiches. */
    private const DOUBLONS_MAX = 100;

    /** Une opposition que la base annule pour un interblocage est rejouée ici, sans compter sur l'appelant. */
    public const ESSAIS = 5;

    /** Un STOP perdu : par un interblocage, ou par la transaction qu'il a annulée quand une étape l'a avalé (25P02). */
    public const STOP_PERDU = ['40P01', '40001', '25P02'];

    /**
     * Une opposition et l'écriture de la même adresse sur une fiche passent l'une après l'autre : une fiche qui ne désignait pas encore la
     * personne n'a aucun verrou de ligne à faire attendre. À prendre AVANT toute fiche. La seconde voit tout ce que la première a validé.
     * Plusieurs adresses dans une transaction : toutes ensemble, dès le départ, dans un seul ordre.
     */
    public static function adresse(?string ...$adresses): void
    {
        $empreintes = array_map(static fn (?string $a): string => ListeSuppression::empreinte((string) $a), array_filter($adresses, static fn (?string $a): bool => trim((string) $a) !== ''));
        sort($empreintes);
        foreach (array_unique($empreintes) as $empreinte) {
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['contacts.adresse|' . $empreinte]);
        }
    }

    /**
     * Les contacts que désigne une opposition, corbeille comprise, verrouillés par identifiant croissant.
     *
     * Attendre un verrou change ce qu'on lit : une fiche corrigée entre-temps n'a plus l'adresse, une fiche qui vient de la recevoir par une
     * fusion n'était pas dans la liste. On relit donc APRÈS les verrous. Une fiche déjà vue reste retenue, d'un essai à l'autre aussi ({@see FichesVues}) ; une fiche nouvelle fait tout
     * reprendre depuis le point de sauvegarde, qui rend les verrous : ils sont toujours repris ensemble, dans l'ordre.
     *
     * @param  Closure(): array<int>  $lire
     * @return list<int>
     */
    public static function relus(string $ws, Closure $lire): array
    {
        $vus = $lire();
        DB::statement('SAVEPOINT contacts_a_ecarter');
        while (true) {
            DB::select('SELECT id FROM contacts WHERE workspace_id = ? AND id = ANY(?::bigint[]) ORDER BY id FOR NO KEY UPDATE', [$ws, '{' . implode(',', $vus) . '}']);
            $nouveaux = array_diff($lire(), $vus);
            if ($nouveaux === []) {
                return array_values($vus);
            }
            $vus = [...$vus, ...$nouveaux];
            DB::statement('ROLLBACK TO SAVEPOINT contacts_a_ecarter');
        }
    }

    /**
     * Rejoue un geste rejouable que la base a annulé pour un interblocage. Dans la transaction d'un appelant, c'est à lui de le faire.
     *
     * @template T
     *
     * @param  Closure(): T  $geste
     * @param  list<string>  $codes
     * @return T
     */
    public static function rejouer(Closure $geste, array $codes = ['40P01', '40001']): mixed
    {
        for ($essai = 1; ; $essai++) {
            try {
                return $geste();
            } catch (Throwable $e) {
                if ($essai >= self::ESSAIS || DB::transactionLevel() > 0 || ! in_array(CodeErreurSql::de($e), $codes, true)) {
                    throw $e;
                }
            }
        }
    }

    /**
     * Le contact qu'on corrige ET les autres fiches de la personne, avant comme après la correction : `EcartTelephone::suivreCorrection` les
     * marquera si elle refuse les appels. Prises ensemble dès le départ, elles ne croisent ni une fusion, ni une opposition reçue du site.
     */
    public static function dePersonne(string $ws, int $contact, ?string $adresse): void
    {
        self::adresse($adresse);
        $lu = DB::selectOne('SELECT email::text AS email, person_key FROM contacts WHERE workspace_id = ? AND id = ?', [$ws, $contact]);
        $adresses = array_values(array_filter([$lu->email ?? null, $adresse], static fn (?string $a): bool => $a !== null && trim($a) !== ''));
        $cles = array_values(array_filter([$lu->person_key ?? null, ...array_map(CleDePersonne::pour(...), $adresses)]));
        $ids = [];
        foreach (['person_key' => $cles, 'email' => $adresses] as $colonne => $valeurs) {
            if ($valeurs !== []) {
                $ids = [...$ids, ...DB::table('contacts')->where('workspace_id', $ws)->whereIn($colonne, $valeurs)->limit(self::DOUBLONS_MAX + 1)->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all()];
            }
        }
        $ids = array_values(array_unique([$contact, ...$ids])); // trouvée par sa clé et par son adresse, une fiche compte une fois
        self::prendre($ws, count($ids) > self::DOUBLONS_MAX ? [$contact] : $ids);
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
