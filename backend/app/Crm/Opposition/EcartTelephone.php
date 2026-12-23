<?php

namespace App\Crm\Opposition;

use App\Crm\Collecte\OppositionParCanal;
use App\Crm\Fiche\CanauxContact;
use App\Crm\Rgpd\EffacementCoordonneesFiches;
use App\Crm\Telephone\NormaliseurTelephone;
use App\Crm\Telephone\NumerosDuChamp;
use App\Support\WorkspaceContext;
use Closure;
use Illuminate\Database\DetectsConcurrencyErrors;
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
 * Un numéro partagé (standard) ne désigne personne : le refus de l'un ne marque jamais ses collègues ({@see self::marquerPorteurs()}).
 */
final class EcartTelephone
{
    use DetectsConcurrencyErrors;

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
     * Pose la marque après une opposition par numéro, dans un espace ou, pour `opt_out` qui est global, dans tous.
     *
     * `$personne`, celle qui refuse : toutes ses fiches sont marquées, même sans numéro ; les AUTRES porteurs du numéro jamais. Inconnue, ou
     * sans fiche : la marque n'est posée que si une seule personne porte ce numéro et qu'il n'est le standard d'aucune entreprise, dans
     * chaque espace où on le trouve. Dans tous les cas le numéro, lui, reste inscrit et fermé.
     *
     * L'opposition est déjà inscrite : un échec est journalisé sans aucune coordonnée, sauf une erreur de concurrence, qui est relancée. Elle
     * a annulé toute la transaction de l'appelant : la taire perdrait l'opposition elle-même.
     *
     * @param  list<string>  $numeros  tels qu'inscrits
     */
    public static function marquerPorteurs(array $numeros, ?string $workspaceId = null, ?PersonneDuRefus $personne = null): void
    {
        if ($numeros === [] && $personne === null) {
            return;
        }
        try {
            $espaces = $workspaceId === null ? EffacementCoordonneesFiches::espaces() : [$workspaceId];
            sort($espaces); // même ordre pour tous : deux oppositions simultanées ne se bloquent pas l'une l'autre
            $personnes = self::personnesAMarquer($espaces, $numeros, $personne);
            $ids = array_merge([], ...array_map(static fn (PersonneDuRefus $p): array => $p->ids(), $personnes));
            $cles = array_merge([], ...array_map(static fn (PersonneDuRefus $p): array => $p->cles(), $personnes));
            $places = $cles === [] ? 'NULL' : implode(', ', array_fill(0, count($cles), '?'));
            foreach ($ids === [] && $cles === [] ? [] : $espaces as $espace) {
                self::dans($espace, static fn (): int => self::marquer($espace, "(id = ANY(?::bigint[]) OR person_key IN ({$places}))", ['{' . implode(',', $ids) . '}', ...$cles]));
            }
        } catch (Throwable $e) {
            for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
                if ((new self)->causedByConcurrencyError($cause)) {
                    throw $cause;
                }
            }
            Log::error('opposition.telephone: marque non posée sur les fiches', ['workspace_id' => $workspaceId, 'exception' => $e::class, 'code' => (string) $e->getCode()]);
        }
    }

    /**
     * Parmi ces numéros, ceux qui ne désignent pas une personne : portés par plusieurs, ou standard d'une entreprise de l'espace. Un champ
     * qui porte plusieurs numéros n'est jamais rendu : on ne sait pas lequel est refusé.
     *
     * @param  list<string>  $numeros
     * @return list<string>
     */
    public static function partages(string $workspaceId, array $numeros): array
    {
        $porteurs = $numeros === [] ? [] : self::porteurs($workspaceId, $numeros);

        return array_values(array_filter($numeros, static fn (string $n): bool => count(NumerosDuChamp::separes($n)) === 1 && self::seulePersonne([$workspaceId], $n, $porteurs[$n] ?? []) === null));
    }

    /**
     * @param  list<string>  $espaces
     * @param  list<string>  $numeros
     * @return list<PersonneDuRefus>
     */
    private static function personnesAMarquer(array $espaces, array $numeros, ?PersonneDuRefus $personne): array
    {
        $numeros = array_values(array_unique(array_merge([], ...array_map(NumerosDuChamp::separes(...), $numeros))));
        $connue = false;
        $porteurs = array_fill_keys($numeros, []);
        foreach ($espaces as $espace) {
            self::dans($espace, static function () use ($espace, $numeros, $personne, &$connue, &$porteurs): void {
                $connue = $personne?->chercher($espace) || $connue;
                foreach ($numeros === [] ? [] : self::porteurs($espace, $numeros) as $numero => $fiches) {
                    array_push($porteurs[$numero], ...$fiches);
                }
            });
        }
        $tous = array_merge([], ...array_values($porteurs));
        if ($personne !== null && (count($personne->reconnaitre($tous)) < count($tous) || $connue)) {
            return [$personne];
        }

        return array_values(array_filter(array_map(static fn (string $n): ?PersonneDuRefus => self::seulePersonne($espaces, $n, $porteurs[$n]), $numeros)));
    }

    /**
     * La seule personne qui porte ce numéro ; null s'il n'y en a pas, s'il y en a plusieurs, ou si c'est le standard d'une entreprise.
     *
     * @param  list<string>  $espaces
     * @param  list<stdClass>  $fiches
     */
    private static function seulePersonne(array $espaces, string $numero, array $fiches): ?PersonneDuRefus
    {
        if ($fiches === []) {
            return null;
        }
        $personne = PersonneDuRefus::deLaFiche($fiches[0]);
        if ($personne->reconnaitre($fiches) !== []) {
            return null;
        }
        foreach ($espaces as $espace) {
            if (! self::dans($espace, static fn (): bool => EffacementCoordonneesFiches::numeroDUnePersonne($numero, $espace))) {
                return null;
            }
        }

        return $personne;
    }

    /**
     * Les fiches de l'espace qui portent chacun de ces numéros, corbeille comprise. Deux lectures : l'index des chiffres trouve les écritures
     * simples ; les autres champs (deux numéros, texte) sont lus un à un.
     *
     * @param  list<string>  $numeros
     * @return array<string, list<stdClass>> par numéro demandé
     */
    private static function porteurs(string $workspaceId, array $numeros): array
    {
        $parForme = $parChiffres = []; // écriture → numéros demandés
        foreach ($numeros as $numero) {
            $lus = NumerosDuChamp::lire($numero);
            foreach ($lus as $e164) {
                foreach (array_filter([$e164, NormaliseurTelephone::equivalente($e164)]) as $forme) {
                    $parForme[$forme][$numero] = true;
                    foreach (NumerosDuChamp::chiffres($forme) as $c) {
                        $parChiffres[$c][$numero] = true;
                    }
                }
            }
            $chiffres = (string) preg_replace('/\D/', '', $numero);
            if ($lus === [] && $chiffres !== '') { // illisible : la même suite de chiffres, rien d'autre
                $parChiffres[$chiffres][$numero] = true;
            }
        }
        $porteurs = [];
        $ajouter = static function (stdClass $fiche, array $trouves) use (&$porteurs): void {
            foreach (array_keys($trouves) as $numero) {
                $porteurs[$numero][(int) $fiche->id] = $fiche;
            }
        };
        foreach ($parChiffres === [] ? [] : PersonneDuRefus::lire($workspaceId, "regexp_replace(phone, '[^0-9]', '', 'g') = ANY(?::text[])", ['{' . implode(',', array_keys($parChiffres)) . '}']) as $f) {
            $ajouter($f, $parChiffres[(string) preg_replace('/[^0-9]/', '', (string) $f->phone)] ?? []);
        }
        foreach ($parForme === [] ? [] : PersonneDuRefus::lire($workspaceId, 'phone !~ ' . self::SIMPLE . ' AND ' . NormaliseurTelephone::irregulierSql('phone'), []) as $f) {
            foreach (NumerosDuChamp::lire((string) $f->phone) as $e164) {
                $ajouter($f, $parForme[$e164] ?? []);
            }
        }

        return array_map(array_values(...), $porteurs);
    }

    /**
     * Point de sauvegarde DANS le contexte : un échec est annulé avant que le contexte précédent soit rendu.
     *
     * @template T
     *
     * @param  Closure(): T  $travail
     * @return T
     */
    private static function dans(string $espace, Closure $travail): mixed
    {
        return WorkspaceContext::run($espace, static fn (): mixed => DB::transaction($travail));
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

    /**
     * Verrouille d'abord les fiches par identifiant croissant : deux marques simultanées s'attendent, elles ne se bloquent pas.
     *
     * @param  list<int|string>  $valeurs
     */
    private static function marquer(string $workspaceId, string $condition, array $valeurs): int
    {
        return DB::transaction(static function () use ($workspaceId, $condition, $valeurs): int {
            $ids = array_map(static fn (stdClass $l): int => (int) $l->id, DB::select("SELECT id FROM contacts WHERE workspace_id = ? AND {$condition} AND metadata ->> 'telephone_ecarte_le' IS NULL ORDER BY id FOR NO KEY UPDATE", [$workspaceId, ...$valeurs]));

            // Un contenu qui n'est pas un objet (« [] ») ne garderait pas la clé.
            return $ids === [] ? 0 : DB::update(
                "UPDATE contacts SET metadata = CASE WHEN jsonb_typeof(metadata) = 'object' THEN metadata ELSE '{}'::jsonb END || jsonb_build_object('telephone_ecarte_le', ?::text), updated_at = now()
                 WHERE workspace_id = ? AND id = ANY(?::bigint[]) AND metadata ->> 'telephone_ecarte_le' IS NULL",
                [now('Europe/Paris')->toDateString(), $workspaceId, '{' . implode(',', $ids) . '}'],
            );
        });
    }
}
