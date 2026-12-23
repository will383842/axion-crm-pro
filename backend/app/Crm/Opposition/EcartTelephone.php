<?php

namespace App\Crm\Opposition;

use App\Crm\Collecte\OppositionParCanal;
use App\Crm\Fiche\CanauxContact;
use App\Crm\Rgpd\EffacementCoordonneesFiches;
use App\Crm\Telephone\NormaliseurTelephone;
use App\Crm\Telephone\NumerosDuChamp;
use App\Support\WorkspaceContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use stdClass;
use Throwable;

/**
 * V4-15 — la marque « cette personne refuse les appels et les SMS », posée sur ses fiches contact (`metadata.telephone_ecarte_le`).
 *
 * Le registre d'opposition ne connaît que des numéros : un numéro tronqué, illisible ou remplacé ensuite y perdrait le refus. La
 * marque suit la fiche. Posée une fois, date gardée, jamais retirée. Corbeille comprise. Filtre d'espace EXPLICITE.
 *
 * Une opposition reçue par son seul numéro (registre, `opt_out`) marque toute personne qui PORTE ce numéro, et toutes ses fiches. Un nom
 * identique ne suffit jamais : un homonyme au numéro différent n'est pas touché.
 */
final class EcartTelephone
{
    private const MARQUEE = "metadata ->> 'telephone_ecarte_le' IS NOT NULL";

    /** Les écritures françaises courantes, déjà trouvées par l'index : écartées d'abord, la lecture des champs irréguliers est bien plus courte. */
    private const SIMPLE = "'^(0|[+]33 ?)[1-9]( ?[0-9]{2}){4}$'";

    /** Marque toutes les fiches de la personne. Rend le nombre de fiches nouvellement marquées. */
    public static function marquerPersonne(string $workspaceId, string $personKey): int
    {
        return self::marquer($workspaceId, 'person_key = ?', [$personKey]);
    }

    /** Marque une seule fiche. Rend vrai si la marque est née. */
    public static function marquerFiche(string $workspaceId, int $contactId): bool
    {
        return self::marquer($workspaceId, 'id = ?', [$contactId]) > 0;
    }

    /** Cette fiche, ou une fiche de l'une de ces personnes, est-elle marquée ? Une seule requête. */
    public static function marquee(string $workspaceId, int $contactId, ?string ...$personKeys): bool
    {
        // Une recherche par index chacune : un OR entre elles lirait tout l'espace.
        $lire = static fn (string $condition): string => "(SELECT 1 AS x FROM contacts WHERE workspace_id = ? AND {$condition} AND " . self::MARQUEE . ' LIMIT 1)';
        $requetes = [$lire('id = ?')];
        $valeurs = [$workspaceId, $contactId];
        foreach (array_unique(array_filter($personKeys, static fn (?string $c): bool => $c !== null && trim($c) !== '')) as $cle) {
            $requetes[] = $lire('person_key = ?');
            array_push($valeurs, $workspaceId, $cle);
        }

        return DB::selectOne(implode(' UNION ALL ', $requetes), $valeurs) !== null;
    }

    /**
     * Une personne qui refuse d'être appelée le reste après une correction, à la main ou par une ingestion : son nouveau numéro entre au
     * registre, et une fiche qui change de personne emporte la marque. À appeler APRÈS l'écriture, dans la même transaction : une
     * opposition arrivée entre-temps est alors vue. Aucune requête si ni le numéro ni la personne ne changent.
     *
     * @param  stdClass  $avant  la fiche lue avant l'écriture (`phone`, `person_key`)
     * @param  array<string, mixed>  $maj  les colonnes écrites
     */
    public static function suivreCorrection(string $workspaceId, int $contactId, stdClass $avant, array $maj, string $auteur): void
    {
        $apres = $maj + (array) $avant;
        $numeroChange = $apres['phone'] !== $avant->phone;
        if ((! $numeroChange && $apres['person_key'] === $avant->person_key)
            || ! self::marquee($workspaceId, $contactId, $avant->person_key, $apres['person_key'])) {
            return;
        }
        $nee = self::marquerFiche($workspaceId, $contactId);
        if (($nee || $numeroChange) && is_string($apres['phone']) && trim($apres['phone']) !== '') {
            self::inscrire($workspaceId, $apres['phone'], $auteur);
        }
    }

    /** Comme {@see self::suivreCorrection()}, pour une fiche qui vient de naître : la personne peut avoir refusé sur une autre fiche. */
    public static function suivreCreation(string $workspaceId, int $contactId, ?string $personKey, ?string $telephone, string $auteur): void
    {
        if ($personKey === null) {
            return;
        }
        self::suivreCorrection($workspaceId, $contactId, (object) ['phone' => null, 'person_key' => null], ['phone' => $telephone, 'person_key' => $personKey], $auteur);
    }

    /**
     * Pose la marque sur toute personne qui porte l'un de ces numéros, dans un espace ou, pour `opt_out` qui est global, dans tous. Ne
     * lève jamais : l'opposition, elle, est déjà inscrite. Un échec est journalisé sans aucune coordonnée.
     *
     * @param  list<string>  $numeros  tels qu'inscrits
     */
    public static function marquerPorteurs(array $numeros, ?string $workspaceId = null): void
    {
        try {
            foreach ($numeros === [] ? [] : ($workspaceId === null ? EffacementCoordonneesFiches::espaces() : [$workspaceId]) as $espace) {
                // Point de sauvegarde DANS le contexte : un échec est annulé avant que le contexte précédent soit rendu.
                WorkspaceContext::run($espace, static fn () => DB::transaction(static fn (): int => self::marquerNumeros($espace, $numeros)));
            }
        } catch (Throwable $e) {
            Log::error('opposition.telephone: marque non posée sur les fiches', ['workspace_id' => $workspaceId, 'exception' => $e::class, 'code' => (string) $e->getCode()]);
        }
    }

    /** @param  list<string>  $numeros */
    private static function marquerNumeros(string $workspaceId, array $numeros): int
    {
        $cherches = $chiffres = [];
        foreach ($numeros as $numero) {
            $lus = NumerosDuChamp::lire($numero);
            foreach ($lus as $e164) {
                $cherches += array_fill_keys(array_filter([$e164, NormaliseurTelephone::equivalente($e164)]), true);
            }
            if ($lus === []) { // illisible : la même suite de chiffres, rien d'autre
                $chiffres[] = (string) preg_replace('/\D/', '', $numero);
            }
        }
        array_push($chiffres, ...array_merge([], ...array_map(NumerosDuChamp::chiffres(...), array_map('strval', array_keys($cherches)))));
        $chiffres = array_values(array_unique(array_filter($chiffres, static fn (string $c): bool => $c !== '')));
        if ($chiffres === []) {
            return 0;
        }
        // Corbeille comprise. L'index des chiffres trouve les écritures simples ; les autres champs (deux numéros, texte) sont lus un à un.
        $porteurs = DB::select("SELECT id, person_key FROM contacts WHERE workspace_id = ? AND regexp_replace(phone, '[^0-9]', '', 'g') = ANY(?::text[])", [$workspaceId, '{' . implode(',', $chiffres) . '}']);
        foreach ($cherches === [] ? [] : DB::select('SELECT id, person_key, phone FROM contacts WHERE workspace_id = ? AND phone !~ ' . self::SIMPLE . ' AND ' . NormaliseurTelephone::irregulierSql('phone'), [$workspaceId]) as $l) {
            if (array_intersect_key($cherches, array_flip(NumerosDuChamp::lire((string) $l->phone))) !== []) {
                $porteurs[] = $l;
            }
        }
        $marquees = 0;
        foreach (array_chunk($porteurs, 1000) as $lot) {
            $cles = array_values(array_unique(array_filter(array_map(static fn (stdClass $l): string => trim((string) $l->person_key), $lot), static fn (string $c): bool => $c !== '')));
            $places = $cles === [] ? 'NULL' : implode(', ', array_fill(0, count($cles), '?'));
            $marquees += self::marquer($workspaceId, "(id = ANY(?::bigint[]) OR person_key IN ({$places}))", ['{' . implode(',', array_map(static fn (stdClass $l): int => (int) $l->id, $lot)) . '}', ...$cles]);
        }

        return $marquees;
    }

    /** Sans clé d'empreinte, rien ne s'inscrit : la marque, elle, est posée. Une correction ou une ingestion n'est pas refusée pour autant. */
    private static function inscrire(string $workspaceId, string $champ, string $auteur): void
    {
        try {
            (new OppositionParCanal)->inscrireChamp($workspaceId, $champ, CanauxContact::MOTIF, $auteur);
        } catch (RuntimeException $e) {
            if ($e instanceof QueryException) {
                throw $e;
            }
            Log::error('opposition.telephone: numéro corrigé non inscrit au registre, clé d’empreinte indisponible', ['workspace_id' => $workspaceId]);
        }
    }

    /** @param  list<int|string>  $valeurs */
    private static function marquer(string $workspaceId, string $condition, array $valeurs): int
    {
        // Un contenu qui n'est pas un objet (« [] ») ne garderait pas la clé.
        return DB::update(
            "UPDATE contacts SET metadata = CASE WHEN jsonb_typeof(metadata) = 'object' THEN metadata ELSE '{}'::jsonb END || jsonb_build_object('telephone_ecarte_le', ?::text), updated_at = now()
             WHERE workspace_id = ? AND {$condition} AND metadata ->> 'telephone_ecarte_le' IS NULL",
            [now('Europe/Paris')->toDateString(), $workspaceId, ...$valeurs],
        );
    }
}
