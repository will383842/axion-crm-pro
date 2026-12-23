<?php

namespace App\Crm\EspaceApporteur;

use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

/**
 * V4-03 — une société (EURL, SCI…) peut porter le nom d'une personne. Décision du responsable du projet : ce nom est
 * MASQUÉ quand il contient celui d'une personne connue de la fiche. LECTURE SEULE, par lots.
 *
 * Personnes connues : contacts de la fiche (corbeille comprise), contacts reliés par une affaire, personnes rattachées,
 * dirigeants de `signals.legal`. Nom vide : le champ prénom est lu à sa place. Un prénom connu comme tel ne masque pas seul
 * (décision du responsable du projet).
 * Une boîte de service RECONNUE (« contact », « compta »…) n'est pas une personne ; une boîte non reconnue l'est peut-être.
 * Le doute masque : une partie du nom suffit. De quatre lettres au moins, elle est cherchée partout, même collée à un autre
 * mot ; de deux ou trois lettres, comme mot entier, hors particules. Limite : « LIBAT » n'est pas masqué par « Li ».
 */
final class NomsDePersonnes
{
    /** Remplace la dénomination. Le SIREN et le SIRET restent : l'entreprise se retrouve par eux. */
    public const LIBELLE = 'Dénomination masquée';

    private const PARTICULES = ['de', 'du', 'la', 'le', 'el', 'al', 'di', 'da', 'do', 'et', 'en', 'ou', 'st', 'te',
        'des', 'del', 'den', 'der', 'dos', 'von', 'van', 'ter', 'ten', 'les', 'las', 'los', 'ben', 'bin', 'ibn', 'ste', 'della', 'dello', 'degli', 'delle', 'dalla'];

    /**
     * @param  list<stdClass>  $lignes  fiches portant id et dirigeants (JSON)
     * @return array<int, list<string>> id => noms connus
     */
    public function connus(string $workspaceId, array $lignes): array
    {
        $noms = [];
        foreach ($lignes as $l) {
            $dirigeants = json_decode((string) $l->dirigeants, true);
            foreach (is_array($dirigeants) ? $dirigeants : [] as $d) {
                $noms[(int) $l->id][] = is_array($d) ? self::nom($d['first_name'] ?? $d['prenom'] ?? null, implode(' ', array_filter([$d['last_name'] ?? null, $d['nom'] ?? null], is_string(...)))) : (is_string($d) ? $d : '');
            }
        }
        $ids = array_map(static fn (stdClass $l): int => (int) $l->id, $lignes);
        $sansBoitesDeService = "NOT (COALESCE(c.metadata ->> 'kind', '') = 'service' AND COALESCE(c.role, 'Service') <> 'Service')";
        $lectures = [
            DB::table('contacts as c')->whereIn('c.company_id', $ids)->whereRaw($sansBoitesDeService)->select(['c.company_id']),
            DB::table('deals as d')->join('contacts as c', static fn (JoinClause $j) => $j->on('c.id', '=', 'd.primary_contact_id')->on('c.workspace_id', '=', 'd.workspace_id'))
                ->whereIn('d.company_id', $ids)->whereRaw($sansBoitesDeService)->select(['d.company_id']),
            DB::table('personnes as c')->whereIn('c.company_id', $ids)->select(['c.company_id']),
        ];
        foreach ($lectures as $lecture) {
            foreach ($lecture->where('c.workspace_id', $workspaceId)->addSelect(['c.first_name', 'c.last_name'])->distinct()->get() as $p) {
                $noms[(int) $p->company_id][] = self::nom($p->first_name, $p->last_name);
            }
        }

        return $noms;
    }

    /** Le nom ; à défaut le champ prénom. Le prénom répété en tête ou en fin du champ nom est retiré : seul, il ne masque pas. */
    private static function nom(mixed $prenom, mixed $nom): string
    {
        $prenom = is_string($prenom) ? trim($prenom) : '';
        $nom = is_string($nom) ? trim($nom) : '';
        if (self::mots($nom) === '') {
            return $prenom;
        }
        $motif = preg_quote($prenom, '/');

        return $prenom === '' ? $nom : (string) preg_replace("/^{$motif}\\s+(?=\\S)|(?<=\\S)\\s+{$motif}$/iu", '', $nom, 1);
    }

    /**
     * Le site tel qu'on le lit : octets codés et domaine accentué décodés, sinon un nom y passerait sous une autre écriture.
     *
     * @param  list<string>  $noms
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

    /** @param  list<string>  $noms */
    public static function contient(?string $texte, array $noms): bool
    {
        $texte = self::mots((string) $texte);
        $colle = str_replace(' ', '', $texte);
        foreach ($texte === '' ? [] : $noms as $nom) {
            $nom = self::mots($nom);
            if ($nom === '') {
                continue;
            }
            if (str_contains(" {$texte} ", " {$nom} ")) {
                return true;
            }
            foreach ([str_replace(' ', '', $nom), ...explode(' ', $nom)] as $partie) {
                $trouvee = strlen($partie) >= 4 ? str_contains($colle, $partie) : strlen($partie) >= 2 && str_contains(" {$texte} ", " {$partie} ");
                if ($trouvee && ! in_array($partie, self::PARTICULES, true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Minuscules sans accents ; tout le reste sépare les mots. */
    private static function mots(string $texte): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', strtolower(Str::ascii($texte))));
    }
}
