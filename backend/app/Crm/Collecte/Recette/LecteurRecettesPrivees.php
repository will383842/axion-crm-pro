<?php

namespace App\Crm\Collecte\Recette;

use InvalidArgumentException;

/**
 * V1-45 — lecture et contrôle (sans base ni réseau) d'un JSON PRIVÉ de recettes de collecte.
 *
 * Le fichier vit HORS du dépôt public (ou dans `_PRIVE/`, ignoré par git) : ce code ne contient aucun vrai site.
 * Format : voir `docs/collecte/recettes-privees.schema.json`. Chaque entrée est jugée seule ; une entrée fausse
 * n'empêche pas les autres.
 */
final class LecteurRecettesPrivees
{
    public const OCTETS_MAX = 2_000_000;

    public const ENTREES_MAX = 200;

    /**
     * @return list<array{domaine: string, clic_autorise: bool, recette: array<string, mixed>}>
     *
     * @throws InvalidArgumentException fichier illisible, trop gros, ou hors format global
     */
    public function lire(string $chemin): array
    {
        if (! is_file($chemin) || ! is_readable($chemin)) {
            throw new InvalidArgumentException('Fichier introuvable ou illisible.');
        }
        if ((int) filesize($chemin) > self::OCTETS_MAX) {
            throw new InvalidArgumentException('Fichier trop gros (2 Mo au plus).');
        }
        $json = json_decode((string) file_get_contents($chemin), true);
        if (! is_array($json) || ($json['format'] ?? null) !== 'recettes-privees.v1' || ! is_array($json['sites'] ?? null) || ! array_is_list($json['sites'])) {
            throw new InvalidArgumentException('Format attendu : « recettes-privees.v1 » avec une liste « sites ».');
        }
        if (count($json['sites']) > self::ENTREES_MAX) {
            throw new InvalidArgumentException('Trop de sites (200 au plus).');
        }
        $sortie = [];
        foreach ($json['sites'] as $e) {
            $recette = is_array($e) ? ($e['recette'] ?? null) : null;
            $domaine = is_array($e) ? ($e['domaine'] ?? null) : null;
            $sortie[] = [
                'domaine' => is_string($domaine) ? $domaine : '',
                'clic_autorise' => is_array($e) && ($e['clic_autorise'] ?? false) === true,
                'recette' => is_array($recette) ? self::alias($recette) : [],
            ];
        }

        return $sortie;
    }

    /**
     * Le fichier d'exemple versionné n'a pas le droit de porter la clé « nom » (garde données personnelles) :
     * la clé « identite » y désigne le champ de fiche « nom » du contrat recette.v2. Un fichier privé qui écrit
     * « nom » reste lu tel quel.
     *
     * @param  array<array-key, mixed>  $recette
     * @return array<array-key, mixed>
     */
    private static function alias(array $recette): array
    {
        $champs = $recette['fiche']['champs'] ?? null;
        if (is_array($champs) && array_key_exists('identite', $champs) && ! array_key_exists('nom', $champs)) {
            $renomme = [];
            foreach ($champs as $cle => $valeur) {
                $renomme[$cle === 'identite' ? 'nom' : $cle] = $valeur;
            }
            $recette['fiche']['champs'] = $renomme;
        }
        $attendus = $recette['controle']['champs_attendus'] ?? null;
        if (is_array($attendus) && array_is_list($attendus) && in_array('identite', $attendus, true) && ! in_array('nom', $attendus, true)) {
            $recette['controle']['champs_attendus'] = array_map(static fn ($c) => $c === 'identite' ? 'nom' : $c, $attendus);
        }

        return $recette;
    }

    /**
     * Erreurs de validation d'une entrée (liste vide = valide). Le domaine qui fait foi est celui de l'entrée.
     *
     * @param  array{domaine: string, clic_autorise: bool, recette: array<array-key, mixed>}  $entree
     * @return list<string> « chemin : message »
     */
    public function erreurs(array $entree): array
    {
        if ($entree['recette'] === [] || array_is_list($entree['recette'])) {
            return ['recette : objet JSON attendu'];
        }
        $res = [];
        foreach ((new ValidateurRecette)->valider($entree['recette'], $entree['domaine'], $entree['clic_autorise']) as $e) {
            $res[] = ($e['chemin'] === '' ? 'recette' : $e['chemin']) . ' : ' . $e['message'];
        }

        return $res;
    }

    /**
     * Les erreurs pour l'AFFICHAGE : jamais le nom d'une clé inconnue ni le texte cité entre guillemets (ils viennent du fichier privé).
     *
     * @param  array{domaine: string, clic_autorise: bool, recette: array<array-key, mixed>}  $entree
     * @return list<string>
     */
    public function erreursAffichables(array $entree): array
    {
        if ($entree['recette'] === [] || array_is_list($entree['recette'])) {
            return ['recette : objet JSON attendu'];
        }
        $res = [];
        foreach ((new ValidateurRecette)->valider($entree['recette'], $entree['domaine'], $entree['clic_autorise']) as $e) {
            $chemin = (string) $e['chemin'];
            if (in_array($e['code'], ['cle_inconnue', 'champ_inconnu'], true)) {
                $chemin = ($p = strrpos($chemin, '.')) === false ? '…' : substr($chemin, 0, $p) . '.…';
            }
            $message = (string) preg_replace('/«[^»]*»/u', '« … »', (string) $e['message']);
            $res[] = ($chemin === '' ? 'recette' : $chemin) . ' : ' . $message;
        }

        return $res;
    }
}
