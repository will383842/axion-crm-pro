<?php

namespace App\Crm\CollecteGithub;

/**
 * V4-18 — liste FERMÉE des workflows de collecte que l'écran peut lancer, avec la liste fermée de leurs paramètres.
 * La clé est le nom du fichier sous `.github/workflows/`. Ajouter une entrée = relire le workflow d'abord :
 * jamais un déploiement, un diagnostic, un robot de code, ni un workflow qui supprime ou réécrit la configuration.
 *
 * ⚠️ Plusieurs workflows recopient leurs entrées dans un script shell : la validation d'ici est la barrière.
 * Toute expression est ancrée par `\A…\z` et n'accepte que des caractères sans effet dans un shell.
 *
 * Aucune de ces collectes n'appelle un service payant (`cout_estime` nul). Une collecte payante devra le renseigner.
 *
 * @phpstan-type Parametre array{type: 'departement'|'departements'|'entier'|'booleen'|'choix'|'empreinte'|'categories', libelle: string, defaut: string|null, min?: int, max?: int, choix?: list<string>}
 * @phpstan-type Collecte array{libelle: string, description: string, groupe: string, duree_max_minutes: int, cout_estime: string|null, parametres: array<string, Parametre>}
 */
class Catalogue
{
    private const DEPARTEMENT = '(?:0[1-9]|1[0-9]|2[1-9]|2[AB]|[3-8][0-9]|9[0-5]|97[12346])';

    /** @return array<string, Collecte> */
    public static function tout(): array
    {
        $delai = ['type' => 'entier', 'libelle' => 'Délai entre deux requêtes INSEE (ms)', 'defaut' => '2100', 'min' => 150, 'max' => 60000];
        $mode = ['type' => 'choix', 'libelle' => 'Mode', 'defaut' => 'dry-run', 'choix' => ['dry-run', 'apply']];
        $empreinte = ['type' => 'empreinte', 'libelle' => 'Empreinte SHA-256 de finess.zip (obligatoire en apply)', 'defaut' => ''];
        $limite = ['type' => 'entier', 'libelle' => 'Fiches au plus (0 = toutes)', 'defaut' => '0', 'min' => 0, 'max' => 999999];
        $c = static fn (string $libelle, string $description, string $groupe, int $minutes, array $parametres): array => [
            'libelle' => $libelle, 'description' => $description, 'groupe' => $groupe,
            'duree_max_minutes' => $minutes, 'cout_estime' => null, 'parametres' => $parametres,
        ];

        return [
            'prospection-collect' => $c('Entreprises d’un département', 'Collecte INSEE d’un département.', 'prospection-collect', 180, [
                'department' => ['type' => 'departement', 'libelle' => 'Département (ex. 38, 2A, 971)', 'defaut' => null],
                'limit' => ['type' => 'entier', 'libelle' => 'Entreprises au plus (0 = tout)', 'defaut' => '0', 'min' => 0, 'max' => 999999],
                'req_delay' => $delai,
            ]),
            // Paris et France entière partagent le même groupe de concurrence GitHub.
            'prospection-collect-paris' => $c('Entreprises de Paris', 'Collecte INSEE des 20 arrondissements, puis couverture.', 'prospection-collect-region', 1820, ['req_delay' => $delai]),
            'prospection-collect-region' => $c('Entreprises de la France entière', 'Collecte INSEE de tous les départements (environ 1,5 jour), puis reclassement.', 'prospection-collect-region', 18270, ['req_delay' => $delai]),
            'prospection-find-websites' => $c('Sites web des entreprises', 'Recherche gratuite des sites web manquants.', 'prospection-find-websites', 3740, [
                'departments' => ['type' => 'departements', 'libelle' => 'Départements séparés par une espace (all = tous)', 'defaut' => 'all'],
                'limit' => ['type' => 'entier', 'libelle' => 'Limite par département (0 = tout)', 'defaut' => '0', 'min' => 0, 'max' => 999999],
                'retry' => ['type' => 'booleen', 'libelle' => 'Reprendre les sites non trouvés', 'defaut' => 'false'],
            ]),
            'finess-sante-enrichir' => $c('Établissements de santé (FINESS)', 'Ajoute téléphone, adresse et position sur les champs vides.', 'finess-sante-enrichir', 60, [
                'mode' => $mode,
                'empreinte' => $empreinte,
                'categories' => ['type' => 'categories', 'libelle' => '« toutes » ou codes FINESS séparés par des virgules (620 exclu)', 'defaut' => 'toutes'],
                'classer' => ['type' => 'booleen', 'libelle' => 'Classer les fiches retrouvées', 'defaut' => 'true'],
                'inclure_non_officine' => ['type' => 'booleen', 'libelle' => 'Ne plus écarter les fiches non_officine', 'defaut' => 'false'],
                'max_classer' => ['type' => 'entier', 'libelle' => 'Plafond de fiches à classer', 'defaut' => '6000', 'min' => 0, 'max' => 100000],
            ]),
            'pharmacies-import' => $c('Pharmacies : import FINESS', 'Crée les fiches manquantes seulement.', 'pharmacies-import', 60, ['mode' => $mode, 'empreinte' => $empreinte]),
            'pharmacies-telephones' => $c('Pharmacies : téléphones FINESS', 'Ajoute sur les champs vides seulement.', 'pharmacies-telephones', 60, ['mode' => $mode, 'empreinte' => $empreinte]),
            'pharmacies-contacts-osm' => $c('Pharmacies : contacts OpenStreetMap', 'Ajoute e-mail, site et téléphone sur les champs vides.', 'pharmacies-contacts-osm', 90, ['mode' => $mode]),
            'pharmacies-sites' => $c('Pharmacies : sites web', 'Recherche gratuite des sites web manquants.', 'pharmacies-sites', 340, ['mode' => $mode, 'limite' => $limite]),
            'pharmacies-enrichir' => $c('Pharmacies : enrichissement', 'Enrichisseurs gratuits, en ajout seul.', 'pharmacies-enrichir', 60, [
                'mode' => $mode,
                'limite' => $limite,
                'jours' => ['type' => 'entier', 'libelle' => 'Jours minimum entre deux passages', 'defaut' => '30', 'min' => 0, 'max' => 999],
            ]),
        ];
    }

    /** @return Collecte|null */
    public static function trouver(string $cle): ?array
    {
        return self::tout()[$cle] ?? null;
    }

    /** Le workflow attend-il l'entrée `confirmer = OUI` en apply ? Le serveur la pose, jamais l'écran. */
    public static function exigeConfirmer(string $cle): bool
    {
        return str_starts_with($cle, 'pharmacies-') || str_starts_with($cle, 'finess-');
    }

    /**
     * @param  Collecte  $collecte
     * @param  array<mixed>  $recus
     * @return array{entrees: array<string, string>, erreurs: array<string, string>}
     */
    public static function valider(array $collecte, array $recus): array
    {
        $entrees = [];
        $erreurs = [];
        foreach (array_keys($recus) as $nom) {
            if (! array_key_exists($nom, $collecte['parametres'])) {
                $erreurs[(string) $nom] = 'paramètre inconnu';
            }
        }
        foreach ($collecte['parametres'] as $nom => $p) {
            $v = $recus[$nom] ?? $p['defaut'];
            if (is_bool($v)) {
                $v = $v ? 'true' : 'false';
            } elseif (is_int($v)) {
                $v = (string) $v;
            }
            if ($v === null) {
                $erreurs[$nom] = 'valeur obligatoire';
            } elseif (! is_string($v) || ! self::acceptee($p, $v)) {
                $erreurs[$nom] = 'valeur refusée';
            } else {
                $entrees[$nom] = $v;
            }
        }
        if (($entrees['mode'] ?? null) === 'apply' && ($entrees['empreinte'] ?? null) === '') {
            $erreurs['empreinte'] = 'obligatoire en apply (l’essai l’affiche dans son journal)';
        }

        return ['entrees' => $entrees, 'erreurs' => $erreurs];
    }

    /** @param Parametre $p */
    private static function acceptee(array $p, string $v): bool
    {
        $d = self::DEPARTEMENT;

        return match ($p['type']) {
            'departement' => preg_match("/\\A{$d}\\z/", $v) === 1,
            'departements' => preg_match("/\\A(?:all|{$d}(?: {$d}){0,100})\\z/", $v) === 1,
            'entier' => preg_match('/\A(?:0|[1-9][0-9]{0,8})\z/', $v) === 1 && (int) $v >= ($p['min'] ?? 0) && (int) $v <= ($p['max'] ?? PHP_INT_MAX),
            'booleen' => $v === 'true' || $v === 'false',
            'choix' => in_array($v, $p['choix'] ?? [], true),
            'empreinte' => preg_match('/\A(?:[0-9a-f]{64})?\z/', $v) === 1,
            'categories' => preg_match('/\A(?:toutes|[0-9]{3}(?:,[0-9]{3}){0,100})\z/', $v) === 1 && ! in_array('620', explode(',', $v), true),
        };
    }
}
