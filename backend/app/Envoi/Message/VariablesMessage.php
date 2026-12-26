<?php

namespace App\Envoi\Message;

use Illuminate\Support\Str;

/**
 * SEULE liste des champs de fusion d'un message, et seule syntaxe : `{{nom|repli}}` (cahier F2a §2.2). L'écran la lit par
 * `/envoi/creation/contexte` : il n'en écrit aucune copie. Aucune lecture en base ici.
 * Un texte mal écrit est refusé à l'écriture, à la validation, à l'aperçu ET au départ (`ComposeurMessage`) : jamais un texte brut à une personne.
 */
final class VariablesMessage
{
    /** @var array<string, array{libelle: string, repli: string}> `repli` : la phrase reste correcte quand la valeur manque */
    public const CHAMPS = [
        'prenom' => ['libelle' => 'Prénom', 'repli' => 'Madame, Monsieur'],
        'nom' => ['libelle' => 'Nom', 'repli' => 'Madame, Monsieur'],
        'organisation' => ['libelle' => 'Entreprise', 'repli' => 'votre entreprise'],
        'ville' => ['libelle' => 'Ville', 'repli' => 'votre ville'],
        'fonction' => ['libelle' => 'Fonction', 'repli' => 'votre fonction'],
        'signature' => ['libelle' => 'Signature', 'repli' => 'L’équipe'],
    ];

    /** Début de chaque motif : l'écran et le journal reconnaissent un champ à corriger. */
    public const MOTIF = 'Champ à corriger : ';

    /** Accolades simples, et leurs jumelles pleine chasse ou réduites. */
    private const ACCOLADES = '{}\x{FF5B}\x{FF5D}\x{FE5B}\x{FE5C}';

    /** Mots courants (sans accent) => champ de l'envoi. */
    private const PROCHES = ['entreprise' => 'organisation', 'societe' => 'organisation'];

    /** @return list<string> */
    public static function noms(): array
    {
        return array_keys(self::CHAMPS);
    }

    /** Le champ tel que l'envoi le lit, repli compris. */
    public static function insertion(string $nom): string
    {
        return '{{' . $nom . '|' . self::CHAMPS[$nom]['repli'] . '}}';
    }

    /** @return list<array{nom: string, libelle: string, insertion: string}> */
    public static function pourEcran(): array
    {
        return array_map(static fn (string $n): array => ['nom' => $n, 'libelle' => self::CHAMPS[$n]['libelle'], 'insertion' => self::insertion($n)], self::noms());
    }

    /** Texte proposé d'office pour un nouveau message. */
    public static function corpsPropose(): string
    {
        return 'Bonjour ' . self::insertion('prenom') . ",\n\n\n\n" . self::insertion('signature');
    }

    /** @return list<string> noms trouvés dans les gabarits (triés, sans doublon), connus ou non */
    public static function utilisees(string ...$gabarits): array
    {
        preg_match_all('/\{\{(.*?)\}\}/s', implode("\n", $gabarits), $m);
        $noms = [];
        foreach ($m[1] as $interieur) {
            $nom = trim(explode('|', $interieur, 2)[0]);
            if ($nom !== '') {
                $noms[$nom] = true;
            }
        }
        $noms = array_map('strval', array_keys($noms));
        sort($noms);

        return $noms;
    }

    /**
     * Ce qu'il faut corriger : champ inconnu, ou accolade qui ne forme pas un champ (elle partirait telle quelle). Le repli absent
     * est refusé par `ControleurContenu`.
     *
     * @return list<string>
     */
    public static function refus(string ...$gabarits): array
    {
        $motifs = [];
        foreach ($gabarits as $gabarit) {
            $reste = preg_replace_callback('/\{\{([^{}]*)\}\}/u', static function (array $m) use (&$motifs): string {
                $morceaux = explode('|', $m[1]);
                if (! isset(self::CHAMPS[trim($morceaux[0])])) {
                    $motifs[] = self::motif('{{' . trim($morceaux[0]) . '}}', $morceaux[0]);
                } elseif (count($morceaux) > 2) {
                    $motifs[] = self::motif($m[0], $morceaux[0]);
                }

                return ' ';
            }, $gabarit);
            $n = $reste === null ? false : preg_match_all('/[' . self::ACCOLADES . ']+(?:[^' . self::ACCOLADES . '\r\n]{0,60}[' . self::ACCOLADES . ']+)?/u', $reste, $restes);
            if ($n === false) {
                $motifs[] = self::MOTIF . 'le texte est illisible, écrivez-le de nouveau.';

                continue;
            }
            foreach ($restes[0] as $extrait) {
                $motifs[] = self::motif($extrait, $extrait);
            }
        }

        return array_values(array_unique($motifs));
    }

    /** Vrai si le texte porte la moindre accolade : textes sans fusion (identité, mentions). */
    public static function aUneAccolade(string $texte): bool
    {
        return preg_match('/[' . self::ACCOLADES . ']/u', $texte) !== 0; // illisible : au doute, refus
    }

    /** Ni « » ni « ; » dans l'extrait : ils séparent les motifs notés au départ. */
    private static function motif(string $extrait, string $mot): string
    {
        $extrait = mb_substr(trim((string) preg_replace('/[\s\p{C};«»“”]+/u', ' ', $extrait)), 0, 60);
        $cle = (string) preg_replace('/[^a-z_]/', '', Str::lower(Str::ascii(explode('|', $mot)[0])));
        $cle = self::PROCHES[$cle] ?? $cle;
        $aide = match (true) {
            isset(self::CHAMPS[$cle]) => 'Écrivez ' . self::insertion($cle) . ' à la place.',
            $cle === 'lien_rdv' => 'Ce champ n’existe pas : écrivez l’adresse du rendez-vous en entier.',
            default => 'Retirez les accolades, ou choisissez un champ : ' . implode(', ', self::noms()) . '.',
        };

        return self::MOTIF . "“{$extrait}”. {$aide}";
    }
}
