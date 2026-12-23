<?php

namespace App\Crm\EspaceApporteur;

use App\Services\Legal\MentionsLegalesScraperService;
use Illuminate\Support\Str;
use stdClass;

/**
 * V4-03 — une société (EURL, SCI…) peut porter le nom d'une personne. Décision du responsable du projet : ce nom est
 * MASQUÉ quand il contient celui d'une personne connue de la fiche ({@see PersonnesDeLaFiche}, et les dirigeants de
 * `signals.legal`). LE DOUTE MASQUE. Aucune lecture en base ici : pour une société dont la boîte porte le nom, l'appelant cherche
 * ce nom dans tout l'espace ({@see NomsConnusDansLEspace}).
 *
 * Nom SAISI ou reçu : une partie du nom suffit. De quatre lettres au moins, elle est cherchée partout, même collée à un autre
 * mot ; de deux ou trois lettres, comme mot entier, hors particules. Un prénom connu comme tel ne masque pas seul (décision
 * du responsable du projet) ; il tient lieu de nom si le nom est vide ou réduit à une initiale.
 *
 * Nom FABRIQUÉ depuis une adresse e-mail (mentions légales) : l'ordre prénom / nom est inconnu, donc tout est cherché. Un
 * bloc (« camillefictivon ») peut coller les deux : six lettres communes, ou un mot de la société (deux lettres au moins)
 * contenu dans le bloc, suffisent ; et s'il est seul, quatre lettres communes à l'un de ses bouts. Seule une boîte dont le nom ENTIER est un mot-clé de
 * service (« contact », « compta »…), ou celui de la société elle-même, n'est pas une personne.
 *
 * Limites : « LIBAT » n'est pas masqué par « Li » ; un prénom et un nom inversés à la saisie ne se voient que si le nom est en capitales.
 */
final class NomsDePersonnes
{
    /** Remplace la dénomination. Le SIREN et le SIRET restent : l'entreprise se retrouve par eux. */
    public const LIBELLE = 'Dénomination masquée';

    private const PARTICULES = ['de', 'du', 'la', 'le', 'el', 'al', 'di', 'da', 'do', 'et', 'en', 'ou', 'st', 'te',
        'des', 'del', 'den', 'der', 'dos', 'von', 'van', 'ter', 'ten', 'les', 'las', 'los', 'ben', 'bin', 'ibn', 'ste', 'della', 'dello', 'degli', 'delle', 'dalla'];

    /** Mots d'une société ou d'une adresse web qui ne disent rien d'une personne : ignorés quand on les cherche DANS un bloc. */
    private const SANS_PERSONNE = ['sci', 'sas', 'sarl', 'sasu', 'eurl', 'snc', 'scp', 'scm', 'sca', 'sa', 'gie', 'ets', 'cie', 'www', 'http', 'https', 'com', 'net', 'org', 'fr', 'eu', 'html', 'php'];

    public const ORIGINE_FABRIQUEE = 'mentions-legales';

    /**
     * @param  list<stdClass>  $personnes  lignes de `PersonnesDeLaFiche`
     * @param  mixed  $dirigeants  `signals.legal.dirigeants`, en JSON
     * @param  string  $societe  dénomination de la fiche ; vide : aucune boîte n'est reconnue comme la sienne
     * @param  string  $forme  code INSEE de sa forme juridique
     * @return list<array{string, bool}> [nom, fabriqué depuis une adresse]
     */
    public static function connus(array $personnes, mixed $dirigeants, string $societe = '', string $forme = ''): array
    {
        $noms = [];
        $dirigeants = json_decode((string) $dirigeants, true);
        foreach (is_array($dirigeants) ? $dirigeants : [] as $d) {
            $noms[] = [is_array($d) ? self::nom($d['first_name'] ?? $d['prenom'] ?? null, implode(' ', array_filter([$d['last_name'] ?? null, $d['nom'] ?? null], is_string(...)))) : (is_string($d) ? $d : ''), false];
        }
        foreach ($personnes as $p) {
            if (self::boiteDeLaSociete($p, $societe, $forme)) {
                continue;
            }
            $fabrique = $p->origine === self::ORIGINE_FABRIQUEE || in_array($p->nature, ['service', 'person'], true);
            if (! $fabrique || $p->nature === 'dirigeant') {
                $noms[] = [self::nom($p->prenom, $p->nom), false];
            } elseif (! self::boiteDeService($p)) {
                $noms[] = [$p->prenom . ' ' . $p->nom, true];
            }
            // Le dirigeant a pu être reconnu à son seul prénom : l'adresse porte alors le nom d'un autre.
            // Personne sans nom saisi (« - », une initiale) : son adresse est tout ce que l'on sait d'elle. La boîte d'un média n'est personne.
            $anonyme = $p->nature !== PersonnesDeLaFiche::MEDIA && preg_match('/[a-z]{2}/', self::mots($p->prenom . ' ' . $p->nom)) !== 1;
            $local = $fabrique || $anonyme ? (string) strstr(mb_strtolower((string) $p->email), '@', true) : '';
            if ($local !== '' && ! in_array($local, self::motsDeService(), true)) {
                $noms[] = [$p->nature === 'dirigeant' && mb_strlen((string) $p->prenom) >= 3 ? str_replace(mb_strtolower((string) $p->prenom), ' ', $local) : $local, true];
            }
        }

        return $noms;
    }

    /**
     * « tolex@tolex.example » pour « TOLEX SAS » : la boîte de la société, pas une personne. Seulement si tout concorde : boîte de
     * service, nom de la société ENTIER (hors forme juridique), domaine au même nom. LE DOUTE MASQUE : une société à associé unique
     * (EURL, SASU), une société civile ou une société d'exercice porte souvent le nom d'une personne ; et une personne connue,
     * sur la fiche ou ailleurs dans l'espace, masque toujours.
     */
    private static function boiteDeLaSociete(stdClass $p, string $societe, string $forme): bool
    {
        $morceaux = explode('@', mb_strtolower((string) $p->email));
        $mots = array_diff(explode(' ', self::mots($societe)), self::SANS_PERSONNE);
        $nom = implode('', $mots);
        $colle = static fn (mixed $t): string => str_replace(' ', '', self::mots((string) $t));

        return $p->nature === 'service' && $p->origine === self::ORIGINE_FABRIQUEE && trim((string) $p->prenom) === '' && count($morceaux) === 2 && strlen($nom) >= 2
            && preg_match('/^(5498|5720|5485|5785|5585|5685|5385|65)/', $forme) !== 1 && preg_match('/\b(sci|eurl|sasu|scp|scm|selarl|selas|selafa|selca)\b/', self::mots($societe)) !== 1
            && $colle($p->nom) === $nom && $colle($morceaux[0]) === $nom && $colle(preg_replace('/\.[^.]+$/', '', $morceaux[1])) === $nom;
    }

    /**
     * Les mots à chercher dans tout l'espace avant de laisser sortir le nom : le nom entier collé, ses noms à particule collés, et
     * chacun de ses mots. Vides si aucune boîte n'est tenue pour la sienne.
     *
     * @param  list<stdClass>  $personnes
     * @return array{mots: list<string>, boites: list<string>}
     */
    public static function aVerifier(array $personnes, string $societe, string $forme): array
    {
        $boites = array_filter($personnes, static fn (stdClass $p): bool => self::boiteDeLaSociete($p, $societe, $forme));
        if ($boites === []) {
            return ['mots' => [], 'boites' => []];
        }
        $mots = array_values(array_diff(explode(' ', self::mots($societe)), self::SANS_PERSONNE));
        $seuls = array_filter($mots, static fn (string $m): bool => strlen($m) >= 2 && ! in_array($m, self::PARTICULES, true));

        return ['mots' => array_values(array_unique([implode('', $mots), ...NomsConnusDansLEspace::formesCollees($mots), ...$seuls])), 'boites' => array_values(array_unique(array_map(static fn (stdClass $p): string => mb_strtolower(trim((string) $p->email)), $boites)))];
    }

    /** Une boîte que le classement n'a pas su ranger (rôle « Service ») reste un doute. */
    private static function boiteDeService(stdClass $p): bool
    {
        return $p->nature === 'service' && ($p->role ?? 'Service') !== 'Service' && trim((string) $p->prenom) === ''
            && in_array(mb_strtolower(trim((string) $p->nom)), self::motsDeService(), true);
    }

    /** @return list<string> */
    private static function motsDeService(): array
    {
        static $mots = null;

        return $mots ??= array_merge(...array_values(MentionsLegalesScraperService::SERVICE_ROLE_MAP));
    }

    /** Le nom ; à défaut le champ prénom. Le prénom répété en tête ou en fin du champ nom est retiré : seul, il ne masque pas. */
    private static function nom(mixed $prenom, mixed $nom): string
    {
        $prenom = is_string($prenom) ? trim($prenom) : '';
        $nom = is_string($nom) ? trim($nom) : '';
        $capitales = static fn (string $t): bool => preg_match('/^\P{L}*\p{Lu}[\P{L}\p{Lu}]*\p{Lu}\P{L}*$/u', $t) === 1;
        if (preg_match('/[a-z]{2}/', self::mots($nom)) !== 1 || ($capitales($prenom) && ! $capitales($nom))) {
            return trim($prenom . ' ' . $nom);
        }
        $motif = preg_quote($prenom, '/');

        return $prenom === '' ? $nom : (string) preg_replace("/^{$motif}\\s+(?=\\S)|(?<=\\S)\\s+{$motif}$/iu", '', $nom, 1);
    }

    /**
     * Le site tel qu'on le lit : octets codés et domaine accentué décodés, sinon un nom y passerait sous une autre écriture.
     *
     * @param  list<array{string, bool}>  $noms
     */
    public static function siteContient(?string $site, array $noms): bool
    {
        $lisible = (string) $site;
        for ($i = 0; $i < 3; $i++) {
            $lisible = rawurldecode($lisible);
        }
        $lisible = (string) preg_replace_callback('/xn--[a-z0-9-]+/i', static fn (array $m): string => idn_to_utf8($m[0], IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) ?: $m[0], $lisible);

        return self::contient($site, $noms) || self::contient($lisible, $noms);
    }

    /** @param  list<array{string, bool}>  $noms */
    public static function contient(?string $texte, array $noms): bool
    {
        $texte = self::mots((string) $texte);
        $colle = str_replace(' ', '', $texte);
        foreach ($texte === '' ? [] : $noms as [$nom, $fabrique]) {
            $nom = self::mots($nom);
            if ($nom === '') {
                continue;
            }
            if (str_contains(" {$texte} ", " {$nom} ")) {
                return true;
            }
            $parties = explode(' ', $nom);
            foreach ([str_replace(' ', '', $nom), ...$parties] as $partie) {
                $trouvee = strlen($partie) >= 4 ? str_contains($colle, $partie) : strlen($partie) >= 2 && str_contains(" {$texte} ", " {$partie} ");
                if ($trouvee && ! in_array($partie, self::PARTICULES, true)) {
                    return true;
                }
            }
            $blocs = $fabrique ? array_diff($parties, self::motsDeService()) : [];
            foreach ($blocs as $bloc) {
                if (self::blocCommun($bloc, count($blocs) === 1, $texte, $colle)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Un bloc tiré d'une adresse (« camillefictivon », « jxu ») et une société ont-ils un nom en commun ? */
    private static function blocCommun(string $bloc, bool $seul, string $texte, string $colle): bool
    {
        if ($seul && strlen($bloc) >= 4 && (str_contains($colle, substr($bloc, 0, 4)) || str_contains($colle, substr($bloc, -4)))) {
            return true;
        }
        for ($i = 0; $i + 6 <= strlen($bloc); $i++) {
            if (str_contains($colle, substr($bloc, $i, 6))) {
                return true;
            }
        }
        foreach (array_diff(explode(' ', $texte), self::PARTICULES, self::SANS_PERSONNE) as $mot) {
            if (strlen($mot) >= 2 && str_contains($bloc, $mot)) {
                return true;
            }
        }

        return false;
    }

    /** Minuscules sans accents ; tout le reste, chiffres compris, sépare les mots. */
    public static function mots(string $texte): string
    {
        return trim((string) preg_replace('/[^a-z]+/', ' ', strtolower(Str::ascii($texte))));
    }
}
