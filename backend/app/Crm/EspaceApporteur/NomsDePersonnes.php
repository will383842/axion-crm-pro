<?php

namespace App\Crm\EspaceApporteur;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

/**
 * V4-03 — une société (EURL, SCI…) peut porter le nom d'une personne. Décision du responsable du projet : ce nom est
 * MASQUÉ quand il contient celui d'une personne connue de la fiche. LECTURE SEULE, par lots.
 *
 * Personnes connues : contacts de la fiche (corbeille comprise), personnes rattachées, dirigeants de `signals.legal`.
 * Une boîte de service RECONNUE (« contact », « compta »…) n'est pas une personne ; une boîte non reconnue l'est peut-être.
 * Le doute masque : une partie du nom (trois lettres au moins, hors particules) présente comme mot suffit, ou le nom
 * entier collé à un autre mot (quatre lettres au moins).
 */
final class NomsDePersonnes
{
    /** Remplace la dénomination. Le SIREN et le SIRET restent : l'entreprise se retrouve par eux. */
    public const LIBELLE = 'Dénomination masquée';

    private const PARTICULES = ['des', 'del', 'den', 'der', 'dos', 'von', 'van', 'les', 'las', 'los', 'ben', 'bin', 'ibn'];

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
                $noms[(int) $l->id][] = is_array($d) ? implode(' ', array_filter([$d['last_name'] ?? null, $d['nom'] ?? null], is_string(...))) : (is_string($d) ? $d : '');
            }
        }
        $ids = array_map(static fn (stdClass $l): int => (int) $l->id, $lignes);
        foreach (['contacts', 'personnes'] as $table) {
            $requete = DB::table($table)->where('workspace_id', $workspaceId)->whereIn('company_id', $ids)->whereNotNull('last_name');
            if ($table === 'contacts') {
                $requete->whereRaw("NOT (COALESCE(metadata ->> 'kind', '') = 'service' AND COALESCE(role, 'Service') <> 'Service')");
            }
            foreach ($requete->distinct()->get(['company_id', 'last_name']) as $p) {
                $noms[(int) $p->company_id][] = (string) $p->last_name;
            }
        }

        return $noms;
    }

    /** @param  list<string>  $noms */
    public static function contient(?string $texte, array $noms): bool
    {
        $texte = self::mots((string) $texte);
        foreach ($texte === '' ? [] : $noms as $nom) {
            $nom = self::mots($nom);
            if ($nom === '') {
                continue;
            }
            $colle = str_replace(' ', '', $nom);
            if (str_contains(" {$texte} ", " {$nom} ") || (strlen($colle) >= 4 && str_contains(str_replace(' ', '', $texte), $colle))) {
                return true;
            }
            foreach (explode(' ', $nom) as $mot) {
                if (strlen($mot) >= 3 && ! in_array($mot, self::PARTICULES, true) && str_contains(" {$texte} ", " {$mot} ")) {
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
