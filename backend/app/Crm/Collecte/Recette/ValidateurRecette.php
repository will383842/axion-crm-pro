<?php

namespace App\Crm\Collecte\Recette;

use App\Crm\Taxonomy;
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

    private const SONDES = ['a', '0', ' ', '-', '.', 'x'];

    private const OCTETS_MAX = 32_768;

    private const ETAPES_MAX = 10;

    private const REGEX_MAX = 12;

    private const PAGES_MAX = 1000;

    private const SUFFIXES_INTERDITS = ['localhost', 'local', 'localdomain', 'internal', 'lan', 'home.arpa', 'intranet'];

    /** @var array<string, array{chemin: string, code: string, message: string}> */
    private array $erreurs = [];

    private string $site = '';

    private int $nbRegex = 0;

    /**
     * @param  array<string, mixed>  $recette
     * @param  string  $domaineSite  `collecte_sites.domaine` : seul domaine qui fait foi (jamais celui de la recette)
     * @return list<array{chemin: string, code: string, message: string}> vide = valide ; sinon le serveur répond 422
     */
    public function valider(array $recette, string $domaineSite, bool $clicAutorise): array
    {
        $this->erreurs = [];
        $this->nbRegex = 0;
        $json = json_encode($recette);
        if ($json === false || strlen($json) > self::OCTETS_MAX) {
            $this->refuser('', 'recette_trop_grosse', 'Recette lisible de 32 Ko au plus attendue.');

            return array_values($this->erreurs);
        }
        $this->cles($recette, ['format', 'site', 'moteur', 'decouverte', 'fiche', 'classement', 'controle'], '');
        ($recette['format'] ?? null) === 'recette.v2' || $this->refuser('format', 'format_inconnu', 'Le format doit être « recette.v2 ».');
        $this->site = $this->domaineAcceptable($domaineSite) ? $domaineSite : '';
        $this->site !== '' || $this->refuser('site', 'site_invalide', 'Le site doit être un nom de domaine public (pas une adresse IP).');
        ($recette['site'] ?? null) === $domaineSite || $this->refuser('site', 'site_different', 'Le site de la recette n’est pas celui enregistré.');
        $moteur = $recette['moteur'] ?? null;
        in_array($moteur, ['http', 'navigateur'], true) || $this->refuser('moteur', 'moteur_inconnu', 'Le moteur est « http » ou « navigateur ».');
        $action = [$moteur === 'navigateur', $clicAutorise];
        $this->decouverte($recette['decouverte'] ?? null, $action);
        $this->fiche($recette['fiche'] ?? null, $action);
        if (array_key_exists('classement', $recette)) {
            $this->classement($recette['classement']);
        }
        $this->controle($recette['controle'] ?? null, $recette['fiche']['champs'] ?? null);
        $this->urlsNoyees($recette, '', $this->cheminsNumerotes($recette['decouverte'] ?? null));

        return array_values($this->erreurs);
    }

    private function classement(mixed $c): void
    {
        if (! is_array($c)) {
            $this->refuser('classement', 'classement_invalide', 'Classement : un objet est attendu.');

            return;
        }
        $this->cles($c, ['secteur', 'cible', 'reseau'], 'classement');
        if (array_key_exists('secteur', $c) && ! (is_string($c['secteur']) && array_key_exists($c['secteur'], Taxonomy::SECTEURS))) {
            $this->refuser('classement.secteur', 'secteur_inconnu', 'Secteur hors liste fermée.');
        }
        if (array_key_exists('cible', $c) && ! (is_string($c['cible']) && in_array($c['cible'], Taxonomy::CIBLES_CLIENTELE, true))) {
            $this->refuser('classement.cible', 'cible_inconnue', 'Cible hors liste fermée (b2b, b2c, mixte, inconnue).');
        }
        if (array_key_exists('reseau', $c) && ! (is_string($c['reseau']) && trim($c['reseau']) !== '' && mb_strlen($c['reseau']) <= 120)) {
            $this->refuser('classement.reseau', 'reseau_invalide', 'Réseau : texte non vide de 120 caractères au plus.');
        }
    }

    private function controle(mixed $c, mixed $champs): void
    {
        if (! is_array($c)) {
            $this->refuser('controle', 'controle_invalide', 'Contrôle : un objet est attendu.');

            return;
        }
        $this->cles($c, ['champs_attendus', 'seuil_casse_pct'], 'controle');
        $seuil = $c['seuil_casse_pct'] ?? 50;
        is_int($seuil) && $seuil >= 1 && $seuil <= 100 || $this->refuser('controle.seuil_casse_pct', 'seuil_invalide', 'Seuil : entre 1 et 100.');
        $attendus = $c['champs_attendus'] ?? null;
        $valides = is_array($attendus) && array_is_list($attendus) && $attendus !== [] && count($attendus) <= count(self::CHAMPS);
        foreach ($valides ? $attendus : [] as $champ) {
            $valides = $valides && in_array($champ, self::CHAMPS, true) && is_array($champs) && array_key_exists($champ, $champs);
        }
        $valides || $this->refuser('controle.champs_attendus', 'champs_attendus_invalides', 'De 1 à 9 champs décrits dans la fiche.');
    }

    /**
     * Seuls endroits où « {n} » (numéro de page) est permis.
     *
     * @return list<string>
     */
    private function cheminsNumerotes(mixed $d): array
    {
        $max = is_array($d) ? ($d['pagination']['max_pages'] ?? null) : null;
        $api = is_array($d) && ($d['mode'] ?? null) === 'api_json' && is_int($max) && $max >= 1 && $max <= self::PAGES_MAX;

        return $api ? ['decouverte.pagination.modele', 'decouverte.depart'] : ['decouverte.pagination.modele'];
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
            $modele = $p['modele'] ?? null;
            $this->dansLeDomaine($modele) || $this->refuser('decouverte.pagination.modele', 'url_hors_domaine', 'L’URL doit rester dans le domaine du site.');
            is_string($modele) && str_contains($modele, '{n}') || $this->refuser('decouverte.pagination.modele', 'modele_sans_numero', 'Le modèle doit contenir {n}.');
            $this->borne($p['max_pages'] ?? null, self::PAGES_MAX, 'decouverte.pagination.max_pages');
            $this->booleen($p, 'arret_si_vide', 'decouverte.pagination');
        } elseif ($d['mode'] === 'api_json' && array_key_exists('pagination', $d)) {
            $p = is_array($d['pagination']) ? $d['pagination'] : [];
            $this->cles($p, ['max_pages', 'arret_si_vide'], 'decouverte.pagination');
            $this->borne($p['max_pages'] ?? null, self::PAGES_MAX, 'decouverte.pagination.max_pages');
            $this->booleen($p, 'arret_si_vide', 'decouverte.pagination');
        } elseif (array_key_exists('pagination', $d)) {
            $this->refuser('decouverte.pagination', 'cle_inconnue', 'Clé « pagination » inconnue pour ce mode.');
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
                'attr' => preg_match('/^(.+)@[a-z-]{1,30}$/D', (string) (is_string($v) ? $v : ''), $m) ? $this->css($m[1], "$c.attr") : $this->refuser("$c.attr", 'attr_invalide', 'Forme attendue : sélecteur@attribut.'),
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
        if (count($etapes) > self::ETAPES_MAX) {
            $this->refuser($chemin, 'trop_d_etapes', 'Au plus 10 étapes par liste.');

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
            $this->booleen($etape, 'si_present', $c);
            if (in_array($etape['action'], ['cliquer_tant_que', 'defiler_tant_que'], true) && ! isset($etape['max'])) {
                $this->refuser("$c.max", 'max_obligatoire', 'Une répétition exige un nombre maximal (max).');
            }
            foreach (['max' => 500, 'max_ms' => 15_000] as $cle => $plafond) {
                isset($etape[$cle]) && $this->borne($etape[$cle], $plafond, "$c.$cle");
            }
        }
    }

    private function borne(mixed $v, int $max, string $chemin): void
    {
        is_int($v) && $v >= 1 && $v <= $max || $this->refuser($chemin, 'plafond_invalide', "Entier entre 1 et $max attendu.");
    }

    /** @param array<array-key, mixed> $noeud */
    private function booleen(array $noeud, string $cle, string $chemin): void
    {
        if (array_key_exists($cle, $noeud) && ! is_bool($noeud[$cle])) {
            $this->refuser("$chemin.$cle", 'booleen_attendu', 'Vrai ou faux attendu.');
        }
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
        // Budget global : chaque regex coûte jusqu'à ~1 s de banc d'essai.
        if (++$this->nbRegex > self::REGEX_MAX) {
            $this->refuser($chemin, 'trop_de_regex', 'Recette : ' . self::REGEX_MAX . ' regex au plus (filtre_url compris).');

            return;
        }
        if (! is_string($motif) || $motif === '' || str_contains($motif, RegexSure::DELIMITEUR)) {
            $this->refuser($chemin, 'regex_invalide', 'Regex attendue et lisible.');

            return;
        }
        if (strlen($motif) > RegexSure::LONGUEUR_MAX) {
            $this->refuser($chemin, 'regex_trop_longue', 'Regex : ' . RegexSure::LONGUEUR_MAX . ' caractères au plus.');

            return;
        }
        // Compilation vérifiée par RegexSure lui-même (sans JIT) : jamais de compilation ailleurs.
        if (RegexSure::executer($motif, '')['erreur'] === PREG_INTERNAL_ERROR) {
            $this->refuser($chemin, 'regex_invalide', 'Regex attendue et lisible.');

            return;
        }
        $lettres = implode('', array_unique(str_split(preg_replace('/[^A-Za-z0-9]/', '', $motif) ?? '')));
        $caracteres = array_unique(array_merge(array_diff(mb_str_split($motif), ['\\']), self::SONDES));
        foreach ($caracteres as $c) {
            foreach ([str_repeat($c, 40) . '!', str_repeat($c, 40) . '#' . $lettres] as $sonde) {
                if (in_array(RegexSure::executer($motif, $sonde)['erreur'], [PREG_BACKTRACK_LIMIT_ERROR, PREG_JIT_STACKLIMIT_ERROR], true)) {
                    $this->refuser($chemin, 'regex_dangereuse', 'Cette regex dépasse la limite au banc d’essai (risque de blocage).');

                    return;
                }
            }
        }
    }

    /** Nom de domaine public : ni adresse IP, ni nom interne. */
    private function domaineAcceptable(string $domaine): bool
    {
        if (! preg_match('/^(?=.{4,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+(?:[a-z]{2,63}|xn--[a-z0-9-]{1,59})$/D', $domaine)) {
            return false;
        }
        foreach (self::SUFFIXES_INTERDITS as $suffixe) {
            if ($domaine === $suffixe || str_ends_with($domaine, '.' . $suffixe)) {
                return false;
            }
        }

        return true;
    }

    /**
     * http(s), sans identifiants ni port, hôte = le site ou un sous-domaine. Lecture stricte, sans `parse_url`
     * (dont la lecture diffère de celle des clients HTTP et des navigateurs) : ASCII visible, sans antislash.
     */
    private function dansLeDomaine(mixed $url): bool
    {
        if ($this->site === '' || ! is_string($url)) {
            return false;
        }
        $u = str_replace('{n}', '1', $url);
        if (! preg_match('/^[\x21-\x5b\x5d-\x7e]+$/D', $u) || ! preg_match('~^https?://([a-z0-9.-]+)(?:[/?#]|$)~D', $u, $m)) {
            return false;
        }

        return $this->domaineAcceptable($m[1]) && ($m[1] === $this->site || str_ends_with($m[1], '.' . $this->site));
    }

    /**
     * Toute chaîne qui ressemble à une URL absolue, où qu'elle soit dans la recette, reste dans le domaine,
     * et « {n} » n'apparaît qu'aux endroits prévus.
     *
     * @param  list<string>  $numerotes
     */
    private function urlsNoyees(mixed $noeud, string $chemin, array $numerotes): void
    {
        if (is_array($noeud)) {
            foreach ($noeud as $k => $v) {
                $this->urlsNoyees($v, $chemin === '' ? (string) $k : "$chemin.$k", $numerotes);
            }

            return;
        }
        if (! is_string($noeud)) {
            return;
        }
        if (str_contains($noeud, '{n}') && ! in_array($chemin, $numerotes, true)) {
            $this->refuser($chemin, 'numero_interdit', '« {n} » n’est pas permis ici.');
        }
        if (preg_match('~^\s*(?:[a-z][a-z0-9+.-]*://|https?:|//[a-z0-9-]+\.|\\\\\\\\|/\\\\)~i', $noeud) && ! $this->dansLeDomaine($noeud)) {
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
