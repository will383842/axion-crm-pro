<?php

namespace App\Envoi\Campagnes;

use App\Crm\Emails\QualificationEmail;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * « Exclure aussi » (`saisie.contenu.cible.exclusions_libres`) : organisations ou domaines à écarter en plus. Règle UNIQUE, pure, lue par
 * `SelectionDestinataires`, donc par l'estimation, les contrôles, l'aperçu et la matérialisation.
 *  - Organisation : ses mots se suivent, entiers, dans la dénomination ou l'enseigne (sans accents, casse ni ponctuation).
 *  - Domaine (`exemple.fr`, adresse web acceptée) : lui et ses sous-domaines, dans l'adresse du destinataire, le site ou l'adresse générale
 *    de la fiche. Il est AUSSI essayé comme nom (« Essai.com SAS »).
 * Illisible (adresse e-mail, moins de 2 lettres ou chiffres, mauvais type) = exception : l'ignorer écrirait à des personnes exclues.
 */
final class ExclusionsLibres
{
    public const MAX = 100;

    public const LONGUEUR_MAX = 200;

    public const MESSAGE = 'Un élément de « Exclure aussi » est illisible : écrivez des noms d\'organisation (2 caractères au moins) ou des domaines comme exemple.fr, séparés par une virgule, jamais une adresse e-mail (' . self::MAX . ' éléments au plus).';

    /**
     * @param  list<string>  $noms  normalisés
     * @param  list<string>  $domaines  en ASCII
     */
    private function __construct(private readonly array $noms, private readonly array $domaines) {}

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
        $noms = [];
        $domaines = [];
        foreach ($liste as $e) {
            $nom = is_string($e) ? self::nom($e) : '';
            if (! is_string($e) || str_contains($e, '@') || mb_strlen($e) > self::LONGUEUR_MAX || strlen(str_replace(' ', '', $nom)) < 2) {
                throw new InvalidArgumentException(self::MESSAGE);
            }
            $noms[] = $nom;
            $domaine = self::hote($e);
            if ($domaine !== null) {
                $domaines[] = $domaine;
            }
        }

        return new self($noms, $domaines);
    }

    public function vide(): bool
    {
        return $this->noms === [];
    }

    /**
     * @param  list<string|null>  $noms  dénomination, enseigne
     * @param  list<string|null>  $sites  site de la fiche, domaine de son adresse générale
     */
    public function touche(array $noms, array $sites, ?string $email): bool
    {
        foreach ($noms as $n) {
            $n = ' ' . self::nom((string) $n) . ' ';
            foreach ($this->noms as $exclu) {
                if (str_contains($n, ' ' . $exclu . ' ')) {
                    return true;
                }
            }
        }
        if ($this->domaines === []) {
            return false;
        }
        foreach ([...array_map(static fn (?string $s): ?string => self::hote((string) $s), $sites), QualificationEmail::domaine((string) $email)] as $d) {
            foreach ($this->domaines as $exclu) {
                if ($d !== null && ($d === $exclu || str_ends_with($d, '.' . $exclu))) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function nom(string $s): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', strtolower(Str::ascii($s))));
    }

    /** Hôte en ASCII d'un domaine ou d'une adresse web (sans `www.`) ; null si ce n'en est pas un. */
    private static function hote(string $s): ?string
    {
        $h = (string) preg_replace(['#^[a-z]+://#', '#[/?\#:].*$#s', '#^www\.#'], '', mb_strtolower(trim($s)));

        return preg_match('/^[\p{L}\p{N}-]+(\.[\p{L}\p{N}-]+)*\.[\p{L}\p{N}-]{2,}$/u', $h) === 1 ? QualificationEmail::domaine('x@' . $h) : null;
    }
}
