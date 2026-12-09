<?php

namespace App\Crm\Collecte\Recette;

use Symfony\Component\CssSelector\CssSelectorConverter;
use Throwable;

/**
 * V1-36 — validateur `recette.v2` (rien n'est exécuté). Listes FERMÉES (modes, extracteurs, décodeurs, actions,
 * champs), URL dans le domaine du site, regex bornées. Étape d'action : `moteur = navigateur` ET `clic_autorise`.
 */
final class ValidateurRecette
{
    private const MODES = ['sitemap', 'pagination', 'listes', 'api_json'];

    private const ACTIONS = ['cliquer', 'cliquer_tant_que', 'defiler_tant_que', 'attendre'];

    private const DECODEURS = ['at_texte', 'entites', 'inverse', 'cfemail'];

    private const EXTRACTEURS = ['jsonld', 'microdata', 'css', 'attr', 'regex', 'api_json'];

    private const CHAMPS = ['nom', 'prenom', 'telephone', 'email', 'ville', 'code_postal', 'departement', 'region', 'secteur'];

    private const SONDES = ['a', '0', ' ', '.', '-', 'x'];

    /** @var array<string, array{chemin: string, code: string, message: string}> */
    private array $erreurs = [];

    private string $site = '';

    /**
     * @param  array<string, mixed>  $recette
     * @return list<array{chemin: string, code: string, message: string}> vide = valide ; sinon le serveur répond 422
     */
    public function valider(array $recette, bool $clicAutorise): array
    {
        $this->erreurs = [];
        $this->cles($recette, ['format', 'site', 'moteur', 'decouverte', 'fiche', 'classement', 'controle'], '');
        ($recette['format'] ?? null) === 'recette.v2' || $this->refuser('format', 'format_inconnu', 'Le format doit être « recette.v2 ».');
        $site = $recette['site'] ?? null;
        $this->site = is_string($site) && preg_match('/^(?=.{3,253}$)[a-z0-9-]+(\.[a-z0-9-]+)+$/', $site) && ! preg_match('/^[\d.]+$/', $site) ? $site : '';
        $this->site !== '' || $this->refuser('site', 'site_invalide', 'Le site doit être un nom de domaine (pas une adresse IP).');
        $moteur = $recette['moteur'] ?? null;
        in_array($moteur, ['http', 'navigateur'], true) || $this->refuser('moteur', 'moteur_inconnu', 'Le moteur est « http » ou « navigateur ».');
        $action = [$moteur === 'navigateur', $clicAutorise];
        $this->decouverte($recette['decouverte'] ?? null, $action);
        $this->fiche($recette['fiche'] ?? null, $action);
        $seuil = $recette['controle']['seuil_casse_pct'] ?? 50;
        is_int($seuil) && $seuil >= 1 && $seuil <= 100 || $this->refuser('controle.seuil_casse_pct', 'seuil_invalide', 'Seuil : entre 1 et 100.');
        $this->urlsNoyees($recette, '');

        return array_values($this->erreurs);
    }

    /** @param array{bool, bool} $action [moteur navigateur, clic autorisé] */
    private function decouverte(mixed $d, array $action): void
    {
        if (! is_array($d) || ! in_array($d['mode'] ?? null, self::MODES, true)) {
            $this->refuser('decouverte', 'mode_inconnu', 'Découverte : sitemap, pagination, listes ou api_json.');

            return;
        }
        $this->cles($d, ['mode', 'depart', 'filtre_url', 'pagination', 'etapes_liste'], 'decouverte');
        if (isset($d['depart']) || $d['mode'] !== 'pagination') {
            $this->dansLeDomaine($d['depart'] ?? null) || $this->refuser('decouverte.depart', 'url_hors_domaine', 'L’URL doit rester dans le domaine du site.');
        }
        if (isset($d['filtre_url'])) {
            $this->regex($d['filtre_url'], 'decouverte.filtre_url');
        }
        if ($d['mode'] === 'pagination') {
            $p = is_array($d['pagination'] ?? null) ? $d['pagination'] : [];
            $this->cles($p, ['modele', 'max_pages', 'arret_si_vide'], 'decouverte.pagination');
            $this->dansLeDomaine($p['modele'] ?? null) || $this->refuser('decouverte.pagination.modele', 'url_hors_domaine', 'L’URL doit rester dans le domaine du site.');
            str_contains((string) ($p['modele'] ?? ''), '{n}') || $this->refuser('decouverte.pagination.modele', 'modele_sans_numero', 'Le modèle doit contenir {n}.');
            $this->borne($p['max_pages'] ?? null, 1000, 'decouverte.pagination.max_pages');
        }
        $this->etapes($d['etapes_liste'] ?? [], 'decouverte.etapes_liste', $action);
    }

    /** @param array{bool, bool} $action */
    private function fiche(mixed $f, array $action): void
    {
        if (! is_array($f) || ! is_array($f['champs'] ?? null)) {
            $this->refuser('fiche', 'fiche_manquante', 'La fiche doit décrire ses champs.');

            return;
        }
        $this->cles($f, ['etapes', 'champs'], 'fiche');
        $this->etapes($f['etapes'] ?? [], 'fiche.etapes', $action);
        foreach ($f['champs'] as $nom => $liste) {
            in_array($nom, self::CHAMPS, true)
                ? $this->extracteurs($liste, "fiche.champs.$nom")
                : $this->refuser("fiche.champs.$nom", 'champ_inconnu', 'Champ inconnu.');
        }
        isset($f['champs']['nom']) || $this->refuser('fiche.champs.nom', 'nom_manquant', 'Le nom est obligatoire.');
        isset($f['champs']['telephone']) || isset($f['champs']['email']) || $this->refuser('fiche.champs', 'contact_manquant', 'Il faut un téléphone ou un e-mail.');
    }

    private function extracteurs(mixed $liste, string $chemin): void
    {
        if (! is_array($liste) || ! array_is_list($liste) || $liste === []) {
            $this->refuser($chemin, 'liste_attendue', 'Une liste ordonnée d’extracteurs est attendue.');

            return;
        }
        count($liste) <= 8 || $this->refuser($chemin, 'trop_d_extracteurs', 'Au plus 8 extracteurs par champ.');
        foreach ($liste as $i => $e) {
            $c = "$chemin.$i";
            $sources = is_array($e) ? array_values(array_intersect(array_keys($e), self::EXTRACTEURS)) : [];
            $inconnus = is_array($e) ? array_diff(array_keys($e), self::EXTRACTEURS, ['decodeur']) : [1];
            if ($inconnus !== [] || count($sources) !== 1) {
                $this->refuser($c, 'extracteur_inconnu', 'Un extracteur de la liste fermée, un seul par ligne (plus un décodeur éventuel).');

                continue;
            }
            if (isset($e['decodeur']) && ! in_array($e['decodeur'], self::DECODEURS, true)) {
                $this->refuser($c, 'decodeur_inconnu', 'Décodeur hors liste fermée (at_texte, entites, inverse, cfemail).');
            }
            $v = $e[$sources[0]];
            match ($sources[0]) {
                'css' => $this->css($v, "$c.css"),
                'regex' => $this->regex($v, "$c.regex"),
                'attr' => preg_match('/^(.+)@[a-z-]{1,30}$/', (string) (is_string($v) ? $v : ''), $m) ? $this->css($m[1], "$c.attr") : $this->refuser("$c.attr", 'attr_invalide', 'Forme attendue : sélecteur@attribut.'),
                'api_json' => $this->chemin($v, "$c.api_json", 'chemin_json_invalide'),
                default => $this->chemin($v, "$c.{$sources[0]}", 'chemin_invalide'),
            };
        }
    }

    /** @param array{bool, bool} $action */
    private function etapes(mixed $etapes, string $chemin, array $action): void
    {
        if (! is_array($etapes) || ! array_is_list($etapes)) {
            $this->refuser($chemin, 'liste_attendue', 'Une liste d’étapes est attendue.');

            return;
        }
        foreach ($etapes as $i => $etape) {
            $c = "$chemin.$i";
            if (! is_array($etape) || ! in_array($etape['action'] ?? null, self::ACTIONS, true)) {
                $this->refuser($c, 'action_inconnue', 'Action hors liste fermée (cliquer, cliquer_tant_que, defiler_tant_que, attendre).');

                continue;
            }
            $this->cles($etape, ['action', 'selecteur', 'si_present', 'max', 'max_ms'], $c);
            $action[0] || $this->refuser($c, 'moteur_http_sans_action', 'Une étape d’action exige le moteur « navigateur ».');
            $action[1] || $this->refuser($c, 'clic_non_autorise', 'Le clic n’est pas autorisé pour ce site (réglage du site).');
            $this->css($etape['selecteur'] ?? null, "$c.selecteur");
            foreach (['max' => 500, 'max_ms' => 15_000] as $cle => $plafond) {
                isset($etape[$cle]) && $this->borne($etape[$cle], $plafond, "$c.$cle");
            }
        }
    }

    private function borne(mixed $v, int $max, string $chemin): void
    {
        is_int($v) && $v >= 1 && $v <= $max || $this->refuser($chemin, 'plafond_invalide', "Entier entre 1 et $max attendu.");
    }

    private function chemin(mixed $v, string $chemin, string $code): void
    {
        if (! is_string($v) || ! preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\.([A-Za-z_][A-Za-z0-9_]*|\d{1,3}))*$/', $v)) {
            $this->refuser($chemin, $code, 'Chemin simple attendu (ex. address.postalCode, data.0.nom).');
        }
    }

    private function css(mixed $selecteur, string $chemin): void
    {
        try {
            if (! is_string($selecteur) || $selecteur === '' || strlen($selecteur) > 200) {
                throw new \InvalidArgumentException;
            }
            (new CssSelectorConverter)->toXPath($selecteur);
        } catch (Throwable) {
            $this->refuser($chemin, 'css_invalide', 'Sélecteur CSS attendu, lisible, 200 caractères au plus.');
        }
    }

    private function regex(mixed $motif, string $chemin): void
    {
        if (! is_string($motif) || $motif === '' || @preg_match('~' . str_replace('~', '\~', $motif) . '~u', '') === false) {
            $this->refuser($chemin, 'regex_invalide', 'Regex attendue et lisible.');
        } elseif (strlen($motif) > RegexSure::LONGUEUR_MAX) {
            $this->refuser($chemin, 'regex_trop_longue', 'Regex : ' . RegexSure::LONGUEUR_MAX . ' caractères au plus.');
        } elseif (preg_match('/\((?:[^()\\\\]|\\\\.)*(?:[*+]|\{\d+,\})(?:[^()\\\\]|\\\\.)*\)(?:[*+]|\{\d+,\d*\})/', $motif)) {
            // Quantificateur non borné imbriqué : (a+)+, (a*)*, (.+){2,}…
            $this->refuser($chemin, 'regex_dangereuse', 'Quantificateurs imbriqués interdits (risque de blocage).');
        } else {
            $lettres = implode('', array_unique(str_split(preg_replace('/[^A-Za-z0-9]/', '', $motif) ?? '')));
            foreach (self::SONDES as $c) {
                if (in_array(RegexSure::executer($motif, str_repeat($c, 40) . '#' . $lettres)['erreur'], [PREG_BACKTRACK_LIMIT_ERROR, PREG_JIT_STACKLIMIT_ERROR], true)) {
                    $this->refuser($chemin, 'regex_dangereuse', 'Cette regex dépasse la limite au banc d’essai (risque de blocage).');

                    return;
                }
            }
        }
    }

    /** http(s), sans identifiants ni port, hôte = le site ou un sous-domaine (jamais une adresse IP). */
    private function dansLeDomaine(mixed $url): bool
    {
        $p = is_string($url) ? parse_url(str_replace('{n}', '1', trim($url))) : false;
        $hote = strtolower((string) ($p['host'] ?? ''));

        return $p !== false && $hote !== '' && $this->site !== '' && in_array($p['scheme'] ?? '', ['http', 'https'], true)
            && array_intersect_key($p, ['user' => 1, 'pass' => 1, 'port' => 1]) === []
            && ($hote === $this->site || str_ends_with($hote, '.' . $this->site));
    }

    /** Toute chaîne qui ressemble à une URL absolue, où qu'elle soit dans la recette, reste dans le domaine. */
    private function urlsNoyees(mixed $noeud, string $chemin): void
    {
        if (is_array($noeud)) {
            foreach ($noeud as $k => $v) {
                $this->urlsNoyees($v, $chemin === '' ? (string) $k : "$chemin.$k");
            }
        } elseif (is_string($noeud) && preg_match('~^\s*(?:[a-z][a-z0-9+.-]*://|//[a-z0-9-]+\.)~i', $noeud) && ! $this->dansLeDomaine($noeud)) {
            $this->refuser($chemin, 'url_hors_domaine', 'L’URL doit rester dans le domaine du site.');
        }
    }

    /**
     * @param  array<array-key, mixed>  $noeud
     * @param  list<string>  $permises
     */
    private function cles(array $noeud, array $permises, string $chemin): void
    {
        foreach (array_diff(array_keys($noeud), $permises) as $cle) {
            $this->refuser($chemin === '' ? (string) $cle : "$chemin.$cle", 'cle_inconnue', "Clé « $cle » inconnue.");
        }
    }

    private function refuser(string $chemin, string $code, string $message): bool
    {
        $this->erreurs[$chemin . '|' . $code] ??= ['chemin' => $chemin, 'code' => $code, 'message' => $message];

        return false;
    }
}
