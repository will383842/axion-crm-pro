<?php

namespace App\Crm\Collecte;

use Illuminate\Support\Facades\DB;

/**
 * V3-12 — LISTE BLANCHE FERMÉE des collectes lançables depuis l'écran.
 *
 * Seuls entrent ici les imports de registres publics GRATUITS qui ne contactent personne. Est exclue toute collecte
 * qui dépense (Google Places, Brave, Claude…) ou qui écrit à une personne. La commande et ses arguments sont fixés
 * ici : l'écran ne transmet qu'un identifiant. Chaque entrée nomme son interrupteur (`scraping_sources.enabled`).
 */
final class LancementCollecte
{
    /** Durée maximale d'un passage lancé à l'écran ; sous le `retry_after` de la file (`config/queue.php`). */
    public const DUREE_MAX_S = 540;

    /** Au-delà, un passage encore « en cours » est tenu pour mort et ne bloque plus un nouveau lancement. */
    public const VERROU_S = 900;

    /** @var array<string, array{systeme: string, libelle: string, commande: list<string>, source: string}> */
    public const LISTE = [
        'cppap' => ['systeme' => 'presse', 'libelle' => 'Publications de presse (registre CPPAP)', 'commande' => ['media:import-opendatasoft', 'cppap'], 'source' => 'presse-2026'],
        'spel' => ['systeme' => 'presse', 'libelle' => 'Presse en ligne reconnue (registre CPPAP)', 'commande' => ['media:import-opendatasoft', 'spel'], 'source' => 'presse-2026'],
        'agences' => ['systeme' => 'presse', 'libelle' => 'Agences de presse agréées', 'commande' => ['media:import-opendatasoft', 'agences'], 'source' => 'presse-2026'],
        'arcom' => ['systeme' => 'presse', 'libelle' => 'Radios et télévisions (ARCOM)', 'commande' => ['media:import-arcom'], 'source' => 'presse-2026'],
        'emissions' => ['systeme' => 'presse', 'libelle' => 'Émissions TV et radio (Wikidata)', 'commande' => ['media:import-emissions-wikidata'], 'source' => 'presse-2026'],
    ];

    /** Motif de refus, ou null. Fermé si l'interrupteur de la source est coupé ou absent. */
    public static function refus(string $collecte): ?string
    {
        return (bool) DB::table('scraping_sources')->where('slug', self::LISTE[$collecte]['source'])->value('enabled') ? null : 'interrupteur_ferme';
    }

    /** Un passage lancé à l'écran est-il encore ouvert pour ce système ? (à appeler dans le contexte de l'espace) */
    public static function enCours(string $espace, string $systeme): bool
    {
        return DB::table('collecte_passages')->where('workspace_id', $espace)->where('systeme', $systeme)
            ->where('declencheur', 'ecran')->where('issue', 'en_cours')
            ->where('debut_le', '>', now()->subSeconds(self::VERROU_S)->toIso8601String())->exists();
    }

    /** @return list<array{id: string, libelle: string, duree_max_s: int, refus: ?string}> */
    public static function duSysteme(string $systeme): array
    {
        $liste = [];
        foreach (self::LISTE as $id => $entree) {
            if ($entree['systeme'] === $systeme) {
                $liste[] = ['id' => $id, 'libelle' => $entree['libelle'], 'duree_max_s' => self::DUREE_MAX_S, 'refus' => self::refus($id)];
            }
        }

        return $liste;
    }
}
