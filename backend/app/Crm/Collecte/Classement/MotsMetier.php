<?php

namespace App\Crm\Collecte\Classement;

use App\Crm\Collecte\Recette\MasquePage;
use Illuminate\Support\Str;

/**
 * V3-11 — le SEUL texte d'une fiche qui part vers l'IA : des mots d'une liste FERMÉE, jamais le texte de la page.
 *
 * La page dit seulement QUELS mots de la liste partent. Chaque mot envoyé est recopié de la liste, une fois, dans l'ordre de la
 * liste : ni phrase, ni nom, ni ville, ni chiffre, ni consigne cachée ne peut sortir, même en minuscules ou mal orthographié.
 *
 * Avant la recherche, sur le texte d'ORIGINE et dans cet ordre : téléphones masqués, adresses déguisées contrôlées (au doute, rien
 * ne part), liens et domaines retirés, chiffres en DERNIER. Ainsi « courtier » dans « courtier75.fr » ne compte pas comme un métier.
 *
 * Limite connue : un nom de tiers qui est aussi un mot de la liste (« conseil ») part comme ce mot commun, seul. Les noms de métier
 * qui sont des noms de famille courants (boulanger, marchand, mercier…) sont donc absents de la liste.
 */
final class MotsMetier
{
    /** Mots qui disent un métier ou un secteur : sans l'un d'eux, l'IA n'aurait rien à classer et rien ne part. Sans accent, au singulier. */
    public const METIER = 'negociateur negociatrice agricole agriculture elevage viticole viticulture agroalimentaire alimentaire boisson epicerie '
        . 'industrie industriel industrielle usine machine metallurgie plasturgie chimie emballage maintenance energie energetique electricite '
        . 'photovoltaique solaire gaz chauffage climatisation isolation chaudiere eau dechet recyclage assainissement depollution environnement '
        . 'batiment btp construction renovation travaux chantier toiture menuiserie maconnerie plomberie charpente carrelage terrassement facade fenetre '
        . 'veranda cuisine automobile vehicule carrosserie pneumatique grossiste distribution magasin boutique commerce franchise transport logistique '
        . 'livraison fret demenagement entreposage hotel hotellerie hebergement tourisme camping restauration restaurant traiteur edition presse media '
        . 'audiovisuel imprimerie telecom telephonie fibre internet logiciel informatique numerique web cybersecurite banque bancaire finance financier '
        . 'financiere financement credit pret patrimoine placement epargne investissement assurance assureur mutuelle prevoyance retraite immobilier '
        . 'immobiliere transaction location locative syndic copropriete estimation logement appartement foncier fonciere droit juridique notarial contentieux '
        . 'comptabilite comptable audit fiscalite paie management strategie recrutement architecture ingenierie ingenieur topographie diagnostic recherche '
        . 'laboratoire marketing publicite communication evenementiel design photographie traduction nettoyage securite gardiennage interim secretariat '
        . 'formation formateur formatrice enseignement coaching scolaire sante medical medicale paramedical pharmacie pharmaceutique dentaire optique '
        . 'veterinaire handicap culture sport loisir musique spectacle coiffure esthetique beaute domicile jardinage funeraire collectivite administration';

    /** Mots de fonction et de clientèle : joints aux précédents, jamais suffisants seuls. */
    public const CONTEXTE = 'agent agente commercial commerciale commerciaux conseiller conseillere conseil courtier courtiere courtage consultant consultante '
        . 'mandataire mandat vrp dirigeant dirigeante gerant gerante directeur directrice fondateur fondatrice president presidente responsable representant '
        . 'representante vendeur vendeuse technicien technicienne technique expert experte independant independante clientele client vente achat '
        . 'prospection negociation terrain projet particulier professionnel professionnelle famille menage entreprise societe artisan tpe pme';

    /** Caractère d'un morceau de domaine ou d'adresse. */
    private const C = '[\p{L}\p{M}\p{N}_%+~-]';

    /** Extensions reconnues même après une virgule, un point médian ou « point ». */
    private const EXTENSIONS = '(?:fr|com|net|org|eu|io|biz|pro|immo|info|app|dev|tv|shop|tech|agency|paris|bzh|corsica|alsace|be|ch|lu|test|example)(?![\p{L}\p{N}])';

    private const LONGUEUR = 4000;

    /**
     * @param  array<string, ?string>  $fiche  `intitule`, `texte`, `nom`, `prenom`
     * @return string|null null = la fiche n'est pas envoyée (nom inconnu, contact déguisé, aucun mot de métier)
     */
    public static function extraire(array $fiche): ?string
    {
        $noms = array_filter(explode(' ', self::plier(($fiche['nom'] ?? '') . ' ' . ($fiche['prenom'] ?? ''))), static fn (string $n): bool => strlen($n) > 1);
        if ($noms === []) {
            return null; // sans le nom, on ne peut pas écarter un nom qui serait aussi un mot de la liste
        }
        $sortie = [];
        $utile = false;
        foreach (['Intitulé' => $fiche['intitule'] ?? '', 'Texte' => $fiche['texte'] ?? ''] as $titre => $brut) {
            $texte = self::sansContact((string) $brut);
            if ($texte === null) {
                return null;
            }
            $lus = [];
            foreach (explode(' ', self::plier($texte)) as $mot) {
                if (! self::estLeNom($mot, $noms)) {
                    $lus[$mot] = $lus[rtrim($mot, 's')] = true;
                }
            }
            $metier = array_filter(explode(' ', self::METIER), static fn (string $m): bool => isset($lus[$m]));
            $contexte = array_filter(explode(' ', self::CONTEXTE), static fn (string $m): bool => isset($lus[$m]));
            $utile = $utile || $metier !== [];
            if ($metier !== [] || $contexte !== []) {
                $sortie[] = $titre . ' : ' . implode(' ', [...$metier, ...$contexte]);
            }
        }

        return $utile ? implode("\n", $sortie) : null;
    }

    /** Texte sans téléphone, adresse, lien, domaine ni chiffre ; null au moindre doute sur une adresse. */
    private static function sansContact(string $brut): ?string
    {
        if (trim($brut) === '') {
            return '';
        }
        if (! mb_check_encoding($brut, 'UTF-8')) {
            return null;
        }
        // Deux passes : « &amp;#64; » cache une arobase. Puis caractères pleine largeur ramenés à l'ordinaire, invisibles retirés.
        $t = mb_substr($brut, 0, 5 * self::LONGUEUR);
        for ($i = 0; $i < 2; $i++) {
            $t = html_entity_decode($t, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        $t = self::remplacer(['/\p{Cf}+/u' => ''], (string) \Normalizer::normalize($t, \Normalizer::FORM_KC));
        if ($t === null || $t === '' || self::trouve('/<\s*(?:at|arobase?|dot|point|@|\.)\s*>/iu', $t)) {
            return null;
        }
        $t = self::remplacer(['/<[^>]*>|[<>]/u' => ' '], $t);
        if ($t !== null && mb_strlen($t) > self::LONGUEUR) {
            $t = self::remplacer(['/\S*$/u' => ''], mb_substr($t, 0, self::LONGUEUR)); // pas de mot ni d'adresse coupés en deux
        }

        $c = self::C;
        $ext = self::EXTENSIONS;
        $chemin = '[^\s\/]*(?:\s*\/\s*[^\s\/]*)*';
        $t = $t === null ? null : self::remplacer([
            // 1. Téléphones, sauf collés à un mot ou à un lien (ceux-là partent entiers plus bas).
            '/(?<![\p{L}\p{N}\/=_@-])(?:\+|00)?\d(?:[\s.\-\/()]*+\d){6,}+(?![\p{L}_@-])/u' => ' ',
            // Liens et adresses écrits normalement, pseudos.
            "/[a-z][a-z0-9+.-]*\\s*:\\s*\\/\\s*\\/\\s*[^\\s\\/]*(?:\\s+\\.\\s*{$c}++)*{$chemin}/iu" => ' ',
            "/[^\\s@]++@{$c}++(?:\\.{$c}++)++(?!\\S*@|\\s+\\.)\\S*/u" => ' ',
            '/(?<!\S)@[\p{L}\p{N}_]++(?!\.[\p{L}\p{N}]|\s+\.|\S*@)/u' => ' ',
        ], $t);
        // 2. Ce qui ressemble encore à une adresse est déguisé : « x (at) y », « x @ y . fr », « x arobase y point fr ».
        if ($t === null || ! MasquePage::propre($t)
            || self::trouve('/%40|(?<!\p{L})(?:at|dot|arobas|arobase)(?!\p{L})|[\[({*|_-]\s*(?:point|\.)\s*[\])}*|_-]|(?<!\p{L})point\s+' . $ext . '/iu', $t)) {
            return null;
        }

        return self::remplacer([
            // 3. Domaines et « prenom.nom », espaces autour du point compris, avec leur chemin.
            "/\\s*[·•∙⋅。,;|]\\s*(?={$ext})/iu" => '.',
            "/(?<!{$c}){$c}++(?:(?:\\.|\\s++\\.\\s*+|\\.\\s++(?=(?:(?-i:\\p{Ll}{2,3})(?!{$c})|{$ext}))){$c}++)++{$chemin}/iu" => ' ',
            '/(?<!\S)\/?(?:in|pub|company|profile|pages)\/\S+/iu' => ' ',
            // 4. Chiffres en dernier, avec le mot auquel ils sont collés (« marc75 »).
            '/[\p{L}\p{M}_-]*\p{N}[\p{L}\p{M}\p{N}_-]*/u' => ' ',
        ], $t);
    }

    /** @param array<string, string> $regles motif => remplacement ; null si un motif échoue (texte illisible) : au doute, rien ne part */
    private static function remplacer(array $regles, string $t): ?string
    {
        return preg_replace(array_keys($regles), array_values($regles), $t);
    }

    /** Un motif qui échoue compte comme trouvé. */
    private static function trouve(string $motif, string $t): bool
    {
        return preg_match($motif, $t) !== 0;
    }

    /** @param array<string> $noms */
    private static function estLeNom(string $mot, array $noms): bool
    {
        foreach ($noms as $n) {
            if (rtrim($mot, 's') === rtrim($n, 's') || (strlen($n) > 3 && str_contains($mot, $n))) {
                return true;
            }
        }

        return false;
    }

    /** Minuscules sans accents, mots séparés par une espace. */
    private static function plier(string $t): string
    {
        return trim((string) preg_replace('/[^a-z]+/', ' ', Str::ascii(mb_strtolower($t))));
    }
}
