<?php

namespace App\Envoi\Campagnes;

use App\Crm\Emails\QualificationEmail;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * « Exclure aussi » (`saisie.contenu.cible.exclusions_libres`) : organisations ou domaines à écarter en plus. Règle UNIQUE, pure, lue par
 * `SelectionDestinataires`, donc par l'estimation, les contrôles, l'aperçu et la matérialisation.
 *  - Organisation : ses mots se suivent, entiers, dans la dénomination ou l'enseigne (sans accents, casse ni ponctuation ; « S.N.C.F. » = « SNCF »).
 *  - Domaine (`exemple.fr`, `*.exemple.fr`, `.exemple.fr`, `exemple.fr.`, adresse web) : lui et ses sous-domaines, dans l'adresse du destinataire,
 *    le site ou l'adresse générale de la fiche. Il est AUSSI essayé comme nom.
 * Illisible = exception, jamais ignoré : adresse e-mail, moins de 2 lettres ou chiffres, étoile ailleurs qu'en tête, domaine mal écrit, ou domaine
 * mêlé à d'autres mots. Seule exception : un nom de société qui contient un domaine et des mots de `MOTS_SOCIETE` (« Essai.com SAS »).
 */
final class ExclusionsLibres
{
    public const MAX = 100;

    public const LONGUEUR_MAX = 200;

    public const MESSAGE = 'Un élément de « Exclure aussi » est illisible : écrivez des noms d\'organisation (2 caractères au moins) ou des domaines comme exemple.fr, séparés par une virgule, jamais une adresse e-mail (' . self::MAX . ' éléments au plus).';

    private const REFUS_ETOILE = 'l\'étoile ne s\'écrit que devant un domaine, comme *.exemple.fr. Les sous-domaines sont déjà compris : exemple.fr suffit.';

    private const REFUS_DOMAINE = 'ce domaine est mal écrit. Écrivez-le comme exemple.fr ; pour une organisation, écrivez son nom sans point.';

    private const REFUS_MELANGE = 'il mêle un domaine et d\'autres mots. Écrivez le domaine seul (exemple.fr) et séparez les éléments par une virgule.';

    /** Mots admis à côté d'un domaine dans un nom de société ; tout autre mot (« siège », un second domaine) est refusé. */
    private const MOTS_SOCIETE = ['sa', 'sas', 'sasu', 'sarl', 'eurl', 'selarl', 'sci', 'snc', 'scop', 'scp', 'sca', 'gie', 'ei', 'eirl', 'ltd', 'llc', 'inc', 'plc',
        'gmbh', 'ag', 'bv', 'nv', 'srl', 'spa', 'groupe', 'group', 'holding', 'france', 'europe', 'international'];

    /** Fin d'adresse web qui n'est pas un second domaine (« exemple.fr/index.html »). */
    private const EXTENSIONS_PAGE = '/\.(html?|php|aspx?|jsp|pdf)$/i';

    /**
     * @param  list<array{texte: string, noms: list<string>, domaine: string|null}>  $elements
     */
    private function __construct(private readonly array $elements) {}

    /** @param mixed $saisie colonne `saisie` décodée */
    public static function deSaisie(mixed $saisie): self
    {
        $cible = is_array($saisie) && is_array($saisie['contenu'] ?? null) ? ($saisie['contenu']['cible'] ?? null) : null;

        return self::depuisListe(is_array($cible) ? ($cible['exclusions_libres'] ?? null) : null);
    }

    /** @throws InvalidArgumentException message affichable, sans la valeur saisie (elle peut être une adresse) */
    public static function depuisListe(mixed $liste): self
    {
        $liste ??= [];
        if (! is_array($liste) || ! array_is_list($liste) || count($liste) > self::MAX) {
            throw new InvalidArgumentException(self::MESSAGE);
        }
        $elements = [];
        foreach ($liste as $i => $e) {
            $texte = is_string($e) && mb_strlen($e) <= self::LONGUEUR_MAX ? self::propre($e) : '';
            if (str_contains($texte, '@') || strlen(str_replace(' ', '', self::nom($texte))) < 2) {
                throw new InvalidArgumentException(str_contains($texte, '*') ? self::refus($i, self::REFUS_ETOILE) : self::MESSAGE);
            }
            $elements[] = ['texte' => $texte, 'noms' => self::formes($texte), 'domaine' => self::domaineSaisi($texte, $i)];
        }

        return new self($elements);
    }

    public function vide(): bool
    {
        return $this->elements === [];
    }

    /** @return list<string> éléments tels que saisis, dans l'ordre (rangs de `touches`) */
    public function elements(): array
    {
        return array_column($this->elements, 'texte');
    }

    /**
     * @param  list<string|null>  $noms  dénomination, enseigne
     * @param  list<string|null>  $sites  site de la fiche, domaine de son adresse générale
     */
    public function touche(array $noms, array $sites, ?string $email): bool
    {
        return $this->touches($noms, $sites, $email) !== [];
    }

    /**
     * Rangs des éléments qui écartent cette personne (aucun = elle reste).
     *
     * @param  list<string|null>  $noms  dénomination, enseigne
     * @param  list<string|null>  $sites  site de la fiche, domaine de son adresse générale
     * @return list<int>
     */
    public function touches(array $noms, array $sites, ?string $email): array
    {
        if ($this->elements === []) {
            return [];
        }
        $fiche = '';   // toutes les formes de nom, séparées : un nom exclu ne chevauche jamais deux noms de la fiche
        foreach ($noms as $n) {
            $fiche .= '| ' . implode(' | ', self::formes((string) $n)) . ' ';
        }
        $hotes = array_filter([...array_map(static fn (?string $s): ?string => self::hote((string) $s), $sites), QualificationEmail::domaine((string) $email)]);
        $rangs = [];
        foreach ($this->elements as $i => $e) {
            foreach ($e['noms'] as $nom) {
                if (str_contains($fiche, ' ' . $nom . ' ')) {
                    $rangs[] = $i;

                    continue 2;
                }
            }
            foreach ($e['domaine'] === null ? [] : $hotes as $h) {
                if ($h === $e['domaine'] || str_ends_with($h, '.' . $e['domaine'])) {
                    $rangs[] = $i;

                    continue 2;
                }
            }
        }

        return $rangs;
    }

    /** Domaine que l'élément désigne ; null : c'est un nom. Ce qui n'est ni l'un ni l'autre est refusé : gardé comme nom, il n'écarterait personne. */
    private static function domaineSaisi(string $texte, int $rang): ?string
    {
        $t = (string) preg_replace('#^((?:[a-z]+://)?)\*\.#i', '$1', $texte);
        if (str_contains($t, '*')) {
            throw new InvalidArgumentException(self::refus($rang, self::REFUS_ETOILE));
        }
        if (! str_contains($t, ' ')) {
            if ($t === $texte && self::sigle($t)) {
                return null;
            }
            $hote = self::hote($t);
            if ($hote === null) {
                if ($t !== $texte || str_starts_with($t, '.') || str_contains($t, '://') || self::pointInterieur($t)) {
                    throw new InvalidArgumentException(self::refus($rang, self::REFUS_DOMAINE));
                }

                return null;
            }
            // « exemple.fr/essai.fr » : le second domaine serait perdu sans le dire. Une adresse web complète, elle, a une page.
            if (! str_contains($t, '://') && preg_match('~^[^/?#:]+[/?#:]+(.+)$~', $t, $m) === 1 && self::hote($m[1]) !== null && preg_match(self::EXTENSIONS_PAGE, $m[1]) !== 1) {
                throw new InvalidArgumentException(self::refus($rang, self::REFUS_MELANGE));
            }

            return $hote;
        }

        // Plusieurs mots : un nom. « exemple .fr » et « exemple. fr » sont des domaines coupés en deux.
        if (str_contains($t, '://') || preg_match('/\s\.\S|\s\.\s|\.\s(fr|com|net|org|eu|info|io|be|ch|biz|pro)$/i', $t) === 1) {
            throw new InvalidArgumentException(self::refus($rang, self::REFUS_MELANGE));
        }
        $domaines = 0;
        $autres = [];
        foreach (explode(' ', $t) as $mot) {
            $mot = (string) preg_replace('/^[^\p{L}\p{N}]+|[^\p{L}\p{N}.]+$/u', '', $mot);
            if (self::sigle($mot) || preg_match('/^(\p{L}\.)+\p{L}{4,}$/u', $mot) === 1) { // « S.A.S. », « J.-C. », « E.Fictif »
                $autres[] = self::formes($mot)[1] ?? self::nom($mot);
            } elseif (self::hote($mot) !== null) {
                $domaines++;
            } elseif (self::pointInterieur($mot)) {
                throw new InvalidArgumentException(self::refus($rang, self::REFUS_DOMAINE));
            } elseif ($mot !== '') {
                $autres[] = self::nom($mot);
            }
        }
        if ($domaines > 1 || ($domaines === 1 && ($autres === [] || array_diff($autres, self::MOTS_SOCIETE) !== []))) {
            throw new InvalidArgumentException(self::refus($rang, self::REFUS_MELANGE));
        }

        return null;
    }

    private static function refus(int $rang, string $motif): string
    {
        return 'L\'élément n° ' . ($rang + 1) . ' de « Exclure aussi » est refusé : ' . $motif;
    }

    /** Copier-coller nettoyé : formes larges, caractères invisibles et espaces multiples ; un texte mal encodé devient vide (donc refusé). */
    private static function propre(string $s): string
    {
        $s = str_replace(['。', '｡'], '.', (string) \Normalizer::normalize($s, \Normalizer::FORM_KC));

        return trim((string) preg_replace(['/\p{Cf}+/u', '/\s+/u'], ['', ' '], $s));
    }

    /** Initiales séparées par des points (« S.N.C.F. », « J.-C. », « R.&D. ») : jamais un domaine. */
    private static function sigle(string $mot): bool
    {
        return preg_match('/^(\p{L}+[\'’])?\p{L}(\.[-&]?\p{L})+\.?$/u', $mot) === 1;
    }

    private static function pointInterieur(string $mot): bool
    {
        return preg_match('/[^.]\.+[^.]/', $mot) === 1;
    }

    private static function nom(string $s): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', strtolower(Str::ascii($s))));
    }

    /**
     * Le nom, puis sa forme aux sigles réunis si elle diffère (« S.N.C.F. » et « S N C F » deviennent « sncf »). Les deux sont comparées : réunir
     * des initiales n'ôte jamais une correspondance.
     *
     * @return list<string>
     */
    private static function formes(string $s): array
    {
        $ascii = strtolower(Str::ascii($s));
        $reuni = (string) preg_replace_callback('/(?<![a-z0-9])[a-z](?:[. ]+[a-z])+(?![a-z0-9])/', static fn (array $m): string => str_replace(['.', ' '], '', $m[0]), $ascii);

        return array_values(array_unique([self::nom($ascii), self::nom($reuni)]));
    }

    /** Hôte en ASCII d'un domaine ou d'une adresse web (sans `www.`, ni point de tête ou final) ; null si ce n'en est pas un. */
    private static function hote(string $s): ?string
    {
        $h = (string) preg_replace(['#^[a-z]+://#', '#[/?\#:].*$#s', '#^www\.#'], '', mb_strtolower(trim($s)));
        $label = '[\p{L}\p{N}](?:[\p{L}\p{N}-]*[\p{L}\p{N}])?';

        return preg_match('/^(?:' . $label . '\.)+(?=[^.]*\p{L})[\p{L}\p{N}-]*[\p{L}\p{N}]{2}$/u', $h = trim($h, '.')) === 1 ? QualificationEmail::domaine('x@' . $h) : null;
    }
}
