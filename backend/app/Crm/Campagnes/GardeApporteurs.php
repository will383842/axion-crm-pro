<?php

namespace App\Crm\Campagnes;

use App\Crm\Opposition\FormesAdresse;
use App\Crm\Opposition\OppositionsDuReseau;
use App\Envoi\Campagnes\RepliGenerique;
use App\Envoi\Gardes\EnvoiAutorise;
use App\Envoi\Sequence\MemeEntreprise;
use App\Http\Controllers\Internal\ReseauApporteurSynchroController;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Un apporteur du réseau n'est jamais démarché, quelle que soit son étape (effacé et « à vérifier » compris).
 * On écarte l'ADRESSE, pas l'entreprise, sauf pour les entreprises ordinaires ({@see self::liees()}). LECTURE SEULE ; aucune exception attrapée : en panne, rien ne part.
 */
final class GardeApporteurs
{
    /** LA règle « apporteur sans aucune empreinte d'adresse » (ligne `a` ; un paramètre : l'espace du réseau). Elle suspend la prospection. */
    private const SANS_ADRESSE = "cardinality(a.empreintes) = 0 AND NOT EXISTS (SELECT 1 FROM envoi_inscriptions i WHERE i.workspace_id = ? AND i.population = 'reseau' AND i.reseau_apporteur_id = a.id)";

    /** Le nombre de ces apporteurs, pour les écrans : un nombre seul, jamais une personne. */
    public static function nonProteges(): int
    {
        $espace = self::espace();

        return $espace === null ? 0 : OppositionsDuReseau::dans($espace, static fn (): int => (int) DB::selectOne(
            'SELECT count(*) AS n FROM reseau_apporteurs a WHERE a.workspace_id = ? AND ' . self::SANS_ADRESSE,
            [$espace, $espace],
        )->n);
    }

    /** Le nombre d'apporteurs connus, toutes étapes comprises ; 0 si leur espace n'existe pas. */
    public static function nombre(): int
    {
        $espace = self::espace();

        return $espace === null ? 0 : OppositionsDuReseau::dans($espace, static fn (): int => DB::table('reseau_apporteurs')->where('workspace_id', $espace)->count());
    }

    /**
     * ENTREPRISES ORDINAIRES seulement : celles d'un apporteur. Le CRM ne garde de lui que l'empreinte de ses adresses ; on le retrouve donc par une
     * adresse de la MÊME ENTREPRISE (une par SIREN, fiches fusionnées comprises ; ses personnes, corbeille comprise, et son adresse générale), ou du
     * même DOMAINE professionnel (personnes et adresses générales de l'espace, et les adresses courantes de ce domaine). Une lecture pour tout le lot.
     *
     * @param  array<int|string, array{entreprise_id: int, email: string}>  $cibles
     * @return array<int|string, true> les clés à écarter
     */
    public static function liees(string $ws, array $cibles): array
    {
        if ($cibles === [] || self::nombre() === 0) {
            return [];
        }
        $domaines = array_map(static fn (array $c): array => self::domaines($c['email']), $cibles);
        $cherches = array_values(array_unique(array_merge([], ...array_values($domaines))));
        // Après une fusion, l'adresse générale et les homonymes de l'absorbée restent sur elle : toute la famille est lue.
        $familles = MemeEntreprise::parMembre($ws, array_values(array_unique(array_column($cibles, 'entreprise_id'))));
        $fiches = '{' . implode(',', array_keys($familles)) . '}';
        $noms = '{' . implode(',', array_map(static fn (string $d): string => '"' . addcslashes($d, '"\\') . '"', $cherches)) . '}';
        $lignes = DB::select(
            "SELECT c.company_id AS entreprise, c.email::text AS adresse FROM contacts c WHERE c.workspace_id = ? AND strpos(c.email::text, '@') > 0
                AND (c.company_id = ANY(?::bigint[]) OR rtrim(btrim(lower(split_part(c.email::text, '@', 2))), '.') = ANY(?::text[]))
             UNION ALL SELECT o.id, o.email_generic::text FROM companies o WHERE o.workspace_id = ? AND strpos(o.email_generic::text, '@') > 0
                AND (o.id = ANY(?::bigint[]) OR rtrim(btrim(lower(split_part(o.email_generic::text, '@', 2))), '.') = ANY(?::text[]))",
            [$ws, $fiches, $noms, $ws, $fiches, $noms],
        );
        $adresses = array_column($lignes, 'adresse');
        foreach ($cherches as $domaine) {
            foreach (RepliGenerique::MOTS as $mot) {
                $adresses[] = $mot . '@' . $domaine;
            }
        }
        $connues = self::lire(array_values(array_unique($adresses)))['connues'];
        $entreprises = [];
        foreach ($lignes as $l) {
            if (isset($connues[$l->adresse])) {
                $entreprises += array_fill_keys($familles[(int) $l->entreprise] ?? [], true);
            }
        }
        $siens = array_fill_keys(array_merge([], ...array_map(static fn (int|string $a): array => self::domaines((string) $a), array_keys($connues))), true);

        return array_fill_keys(array_keys(array_filter($cibles, static fn (array $c, int|string $cle): bool => isset($entreprises[$c['entreprise_id']])
            || array_intersect_key(array_flip($domaines[$cle]), $siens) !== [], ARRAY_FILTER_USE_BOTH)), true);
    }

    /** @return list<string> le domaine professionnel de cette adresse, sous toutes ses écritures ; vide pour une messagerie grand public */
    private static function domaines(string $adresse): array
    {
        return EnvoiAutorise::estWebmail($adresse) ? [] : FormesAdresse::domaines($adresse);
    }

    /**
     * @param  list<string>  $adresses
     * @return array{connues: array<string, true>, incomplete: bool} `connues` : clés = adresses telles que reçues ;
     *                                                               `incomplete` : un apporteur n'a aucune adresse connue
     */
    public static function lire(array $adresses): array
    {
        $rien = ['connues' => [], 'incomplete' => false];
        if ($adresses === []) {
            return $rien;
        }
        $espace = self::espace();
        if ($espace === null) {
            return $rien;
        }

        $porteurs = []; // empreinte => adresses reçues
        foreach ($adresses as $adresse) {
            foreach (array_unique([...FormesAdresse::variantes($adresse), ...FormesAdresse::sansAlias($adresse)]) as $forme) {
                foreach (FormesAdresse::empreintesEnBase($forme) as $empreinte) {
                    $porteurs[$empreinte][$adresse] = true;
                }
            }
        }
        $cherchees = '{' . implode(',', array_keys($porteurs)) . '}';

        $lignes = OppositionsDuReseau::dans($espace, static fn (): array => DB::select(
            // `= ANY(tableau)` se lit par hachage : le coût suit le nombre d'empreintes plus celui des apporteurs, jamais leur produit.
            "WITH a AS MATERIALIZED (SELECT id, empreintes FROM reseau_apporteurs WHERE workspace_id = ?)
             SELECT 'connue' AS genre, e.v FROM a CROSS JOIN LATERAL unnest(a.empreintes) AS e(v) WHERE e.v = ANY(?::text[])
             UNION SELECT 'connue', i.empreinte_adresse::text FROM envoi_inscriptions i
                    WHERE i.workspace_id = ? AND i.population = 'reseau' AND i.empreinte_adresse = ANY(?::bpchar[])
             UNION SELECT 'incomplete', NULL WHERE EXISTS (SELECT 1 FROM a WHERE " . self::SANS_ADRESSE . ')',
            [$espace, $cherchees, $espace, $cherchees, $espace],
        ));

        $connues = [];
        $incomplete = false;
        foreach ($lignes as $l) {
            if ($l->genre === 'incomplete') {
                $incomplete = true;

                continue;
            }
            foreach (array_keys($porteurs[(string) $l->v] ?? []) as $adresse) {
                $connues[(string) $adresse] = true;
            }
        }
        // Sans ce journal, le gel serait muet. Une fois par jour, sans adresse ni empreinte.
        if ($incomplete && Cache::add('envoi.liste_apporteurs_incomplete', true, now()->addDay())) {
            Log::critical('envoi.liste_apporteurs_incomplete');
        }

        return ['connues' => $connues, 'incomplete' => $incomplete];
    }

    /** Espace à la corbeille compris : ne pas passer par `EcartsReseauApporteur::espace()`, qui ouvrirait l'envoi. */
    private static function espace(): ?string
    {
        $espace = DB::table('workspaces')->where('slug', ReseauApporteurSynchroController::ESPACE_SLUG)->value('id');

        return $espace === null ? null : (string) $espace;
    }
}
