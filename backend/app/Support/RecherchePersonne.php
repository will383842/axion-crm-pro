<?php

namespace App\Support;

use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * CHERCHER UNE PERSONNE PAR SON NOM : « Prénom Nom », « Nom Prénom », l'un ou l'autre, sans accent ni majuscule.
 *
 * Tous les mots tapés sont exigés, dans n'importe quel ordre. La clé comparée est `cle_nom_personne` (migration `2026_12_27_000895`),
 * appliquée AUSSI à la saisie : la refaire en PHP divergerait au premier changement.
 */
final class RecherchePersonne
{
    private const MOTS_LUS = 8;

    /** Au-delà, le total d'une liste est compté après la réponse : l'écran montre la page tout de suite. */
    public const COMPTEES_TOUT_DE_SUITE = 5000;

    /** @return list<string> les mots de la saisie, tels que la clé les écrit, jokers `LIKE` échappés */
    public static function mots(string $saisie): array
    {
        $cle = (string) DB::scalar('SELECT public.cle_nom_personne(NULL, ?)', [mb_substr($saisie, 0, 200)]);
        $mots = array_filter(preg_split('/\s+/u', $cle) ?: [], static fn (string $m): bool => preg_match('/[\p{L}\p{N}]/u', $m) === 1);

        return array_slice(array_values(array_unique(array_map(static fn (string $m): string => addcslashes($m, '\\%_'), $mots))), 0, self::MOTS_LUS);
    }

    /**
     * La condition écrite en clair, sans index : petites tables, ou relecture de lignes déjà choisies. Aucun mot : ne rend rien.
     *
     * @param  list<string>  $mots
     * @param  bool  $debut  vrai : chaque mot commence un prénom ou un nom ; faux : il y est contenu
     */
    public static function appliquer(Builder $requete, string $table, array $mots, bool $debut): void
    {
        if ($mots === []) {
            $requete->whereRaw('1 = 0');
        }
        foreach ($mots as $mot) {
            $requete->whereRaw("public.cle_nom_personne({$table}.first_name, {$table}.last_name) LIKE ?", [($debut ? '% ' : '%') . $mot . '%']);
        }
    }

    /**
     * Les journalistes de ce nom, choisis AVANT la règle « est-ce une personne ? » (`PersonneReelle`), bien plus longue à juger.
     *
     * @return list<int>
     */
    public static function journalistes(string $saisie, string $espace): array
    {
        $requete = DB::table('journalists')->where('workspace_id', $espace)->whereNull('deleted_at');
        self::appliquer($requete, 'journalists', self::mots($saisie), debut: false);

        return array_values(array_map(static fn (mixed $id): int => (int) $id, $requete->pluck('id')->all()));
    }

    /**
     * Une liste de contacts, réduite aux personnes de ce nom : choisies par l'index, relues sous la sécurité par espace.
     *
     * Les identifiants passent en VALEURS, pas en sous-requête : la page et les deux comptages les partagent (une seule recherche), et
     * PostgreSQL suit alors la clé primaire au lieu de lire toute la table (« martin », 24 000 réponses : 1,9 s contre 0,3).
     *
     * @return int le nombre de personnes trouvées
     */
    public static function appliquerAuxContacts(Builder $requete, string $saisie, string $espace): int
    {
        /** @var \stdClass $choix */
        $choix = DB::selectOne(
            "SELECT coalesce(array_agg(t.id), '{}')::text AS ids, count(*) AS n FROM public.personnes_recherche_ids(?::uuid, ?::text[], true, NULL) AS t(id)",
            [$espace, RechercheEntreprisesParNom::tableauPg(self::mots($saisie))],
        );
        $requete->whereRaw('contacts.id = ANY(?::bigint[])', [$choix->ids]);

        return (int) $choix->n;
    }
}
