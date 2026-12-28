<?php

namespace App\Crm\Campagnes;

use App\Crm\Opposition\FormesAdresse;
use App\Crm\Opposition\OppositionsDuReseau;
use App\Http\Controllers\Internal\ReseauApporteurSynchroController;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Un apporteur du réseau n'est jamais démarché, quelle que soit son étape (effacé et « à vérifier » compris).
 * On écarte l'ADRESSE, pas l'entreprise. LECTURE SEULE ; aucune exception attrapée : en panne, rien ne part.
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
            "WITH c AS (SELECT DISTINCT v FROM unnest(?::text[]) AS u(v)),
                  a AS MATERIALIZED (SELECT id, empreintes FROM reseau_apporteurs WHERE workspace_id = ?)
             SELECT 'connue' AS genre, c.v FROM a CROSS JOIN LATERAL unnest(a.empreintes) AS e(v) JOIN c ON c.v = e.v
             UNION SELECT 'connue', c.v FROM envoi_inscriptions i JOIN c ON i.empreinte_adresse = c.v::bpchar
                    WHERE i.workspace_id = ? AND i.population = 'reseau'
             UNION SELECT 'incomplete', NULL WHERE EXISTS (SELECT 1 FROM a WHERE " . self::SANS_ADRESSE . ')',
            [$cherchees, $espace, $espace, $espace],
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
