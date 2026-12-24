<?php

namespace App\Crm\Sites;

use Illuminate\Support\Str;

/**
 * CE QUI PART À CLAUDE POUR L'EXTRACTION C : les seules lignes qui portent une
 * adresse générique ou un numéro, avec un contexte court (V3-17).
 *
 * Le contexte ne garde que des mots d'une LISTE FERMÉE (« tél », « standard »,
 * « hébergeur », « fax »…) ; tout le reste devient « […] » : un nom de personne
 * ne peut pas partir, même inconnu de nous. Un numéro présenté comme celui d'une
 * personne (« M. », « Mme », « directeur »…), une adresse nominative, et toute
 * valeur de `$retirees` (opposées) deviennent « [retiré] ».
 */
final class ExtraitCoordonnees
{
    public const MAX = 2000;

    /** Contexte gardé avant et après une valeur, en caractères. */
    private const CONTEXTE = 80;

    private const NUMERO = '(?<!\d)(?:(?:\+|00)\d{2,3} ?(?:\(0\))?|0)[ .\-]?[1-9](?:[ .\/\-]{0,3}\d){8}(?!\d)';

    private const EMAIL = '[a-zA-Z0-9][a-zA-Z0-9._%+\-]*@[a-zA-Z0-9.\-]+\.[a-zA-Z]{2,24}';

    /** Une personne est annoncée juste avant le numéro. */
    private const PERSONNE = '/\bM\.|\bMM\.|\b(?:mr|mme|mlle|dr|monsieur|madame|mademoiselle|maitre|docteur|gerante?|presidente?|directeur|directrice|responsable|fondateur|fondatrice|associee?)\b/i';

    private const MOTS = [
        'tel', 'telephone', 'telephones', 'phone', 'fixe', 'mobile', 'portable', 'standard', 'accueil', 'contact', 'contacts', 'contacter', 'contactez', 'appelez', 'appeler', 'appel', 'joindre', 'joignable',
        'numero', 'fax', 'telecopie', 'telecopieur', 'mail', 'mails', 'email', 'emails', 'e-mail', 'courriel', 'adresse', 'ecrire', 'ecrivez', 'nous', 'hebergeur', 'hebergement', 'heberge', 'hebergee', 'par',
        'siege', 'social', 'agence', 'web', 'service', 'services', 'client', 'clients', 'commercial', 'sav', 'urgence', 'urgences', 'astreinte', 'secretariat', 'reception', 'reservation', 'reservations', 'devis',
        'information', 'informations', 'renseignement', 'renseignements', 'entreprise', 'societe', 'bureau', 'bureaux', 'magasin', 'atelier', 'depot', 'site', 'internet', 'editeur', 'edite', 'publication',
        'siret', 'siren', 'rcs', 'tva', 'realisation', 'conception', 'creation', 'prestataire', 'webmaster', 'dpo', 'cnil', 'mediateur', 'ou', 'et', 'de', 'du', 'des', 'la', 'le', 'les', 'au', 'en', 'notre', 'nos', 'votre',
    ];

    /**
     * Les valeurs de la page, à juger avant l'envoi.
     *
     * @return array{adresses: list<string>, numeros: list<string>}
     */
    public static function valeurs(string $texte): array
    {
        preg_match_all('/' . self::EMAIL . '/', $texte, $adresses);
        preg_match_all('/' . self::NUMERO . '/', $texte, $numeros);

        return [
            'adresses' => array_values(array_unique(array_filter($adresses[0], static fn (string $a): bool => EmailSiteVerifie::type($a) === EmailSiteVerifie::GENERIQUE))),
            'numeros' => array_values(array_unique($numeros[0])),
        ];
    }

    /**
     * L'extrait, vide s'il n'y a rien à relever.
     *
     * @param  list<string>  $retirees  valeurs (telles qu'écrites) qui ne doivent pas partir
     */
    public static function rediger(string $texte, array $retirees = []): string
    {
        $lignes = [];
        $longueur = 0;
        $precedente = '';
        foreach (explode("\n", $texte) as $ligne) {
            $morceaux = (array) preg_split('/(' . self::EMAIL . '|' . self::NUMERO . ')/', $ligne, -1, PREG_SPLIT_DELIM_CAPTURE);
            $gardees = $sorties = [];
            // Morceaux impairs : les valeurs ; pairs : le texte autour.
            foreach ($morceaux as $i => $morceau) {
                $morceau = (string) $morceau;
                if ($i % 2 === 0) {
                    $sorties[$i] = self::contexte($morceau, $i > 0, $i < count($morceaux) - 1);

                    continue;
                }
                $estAdresse = str_contains($morceau, '@');
                $retiree = in_array($morceau, $retirees, true)
                    || ($estAdresse ? EmailSiteVerifie::type($morceau) !== EmailSiteVerifie::GENERIQUE : preg_match(self::PERSONNE, Str::ascii(mb_substr((string) $morceaux[$i - 1], -self::CONTEXTE))) === 1);
                $sorties[$i] = $retiree ? '[retiré]' : $morceau;
                if (! $retiree) {
                    $gardees[] = $i;
                }
            }
            if ($gardees !== []) {
                // L'étiquette est souvent seule sur la ligne d'avant (« Téléphone », puis le numéro).
                $avant = trim($precedente) === '' || trim((string) $morceaux[0]) !== '' ? '' : self::contexte($precedente, false, true) . ' / ';
                $sorties[0] = $avant . $sorties[0];
                $sortie = self::tronquer($sorties, $gardees[0], self::MAX - $longueur);
                if ($sortie !== '') {
                    $longueur += mb_strlen($sortie) + 1;
                    $lignes[] = $sortie;
                }
            }
            $precedente = count($morceaux) === 1 ? $ligne : '';
        }

        return implode("\n", $lignes);
    }

    /**
     * La ligne, dans la limite de `$place` caractères. Trop longue, elle commence au contexte de sa première valeur gardée et s'arrête
     * entre deux morceaux : jamais au milieu d'un numéro ni d'une adresse. Vide si cette valeur ne tient pas.
     *
     * @param  array<int, string>  $sorties  morceaux impairs : les valeurs
     */
    private static function tronquer(array $sorties, int $premiere, int $place): string
    {
        $entiere = trim(implode('', $sorties));
        if (mb_strlen($entiere) <= $place) {
            return $entiere;
        }
        $texte = '';
        for ($i = $premiere - 1; isset($sorties[$i]) && mb_strlen($texte . $sorties[$i]) <= $place; $i++) {
            $texte .= $sorties[$i];
        }

        return $i > $premiere ? trim($texte) : '';
    }

    /** Le texte autour d'une valeur, réduit aux mots de la liste fermée. */
    private static function contexte(string $texte, bool $apres, bool $avant): string
    {
        if (mb_strlen($texte) > 2 * self::CONTEXTE) {
            $texte = ($apres ? mb_substr($texte, 0, self::CONTEXTE) : '') . ' … ' . ($avant ? mb_substr($texte, -self::CONTEXTE) : '');
        }
        $texte = (string) preg_replace_callback(
            '/[^\s:;,()|\/.…]+/u',
            static fn (array $m): string => in_array(Str::lower(Str::ascii($m[0])), self::MOTS, true) || preg_match('/^\P{L}*$/u', $m[0]) === 1 && preg_match('/\d/', $m[0]) !== 1 ? $m[0] : '[…]',
            $texte,
        );

        return (string) preg_replace('/\[…\](?:[\s.,;…]*\[…\])+/u', '[…]', $texte);
    }
}
