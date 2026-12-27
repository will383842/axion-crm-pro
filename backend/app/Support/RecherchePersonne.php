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

    /** Identifiants remis à une liste, au plus : saisie dont un mot a trois caractères (« martin »), puis saisie plus courte (« ma »). */
    private const CHOISIES = 50000;

    private const CHOISIES_SAISIE_COURTE = 5000;

    /** Trop de personnes, ou pas d'index : `appliquerAuxContacts` a posé la condition elle-même. */
    public const NON_CHOISIES = PHP_INT_MAX;

    /**
     * Les fonctions de `2026_12_27_000895` existent et sont accordées ? Le déploiement sert ce code AVANT de jouer les migrations :
     * d'ici là, chaque recherche passe par la condition écrite, sans index. Regardé, jamais tenté : une erreur annulerait la transaction.
     */
    public static function disponible(): bool
    {
        return once(static fn (): bool => (bool) DB::scalar(
            "SELECT has_function_privilege(to_regprocedure('public.fiches_recherche_ids(uuid,text,text[],boolean,integer)')::oid, 'EXECUTE')",
        ));
    }

    /** La clé de recherche, en SQL. Second membre : le corps de `cle_nom_personne`, le temps que la migration soit jouée. */
    private static function cle(string $prenom, string $nom): string
    {
        return self::disponible()
            ? "public.cle_nom_personne({$prenom}, {$nom})"
            : "(' ' || translate(lower(public.unaccent(normalize(coalesce({$prenom}, '') || ' ' || coalesce({$nom}, ''), NFC))), '-''.,_’', '      '))";
    }

    /** @return list<string> les mots de la saisie, tels que la clé les écrit, jokers `LIKE` échappés */
    public static function mots(string $saisie): array
    {
        $cle = (string) DB::scalar('SELECT ' . self::cle('NULL', '?::text'), [mb_substr($saisie, 0, 200)]);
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
            $requete->whereRaw(self::cle("{$table}.first_name", "{$table}.last_name") . ' LIKE ?', [($debut ? '% ' : '%') . $mot . '%']);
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

    /** @param list<string> $mots */
    private static function unMotDeTroisCaracteres(array $mots): bool
    {
        return array_filter($mots, static fn (string $m): bool => mb_strlen($m) >= 3) !== [];
    }

    /**
     * Les premières personnes de ce nom pour Ctrl K, lues sans index : le temps du déploiement seulement (`disponible`).
     *
     * @return list<int>
     */
    public static function contactsSansIndex(string $saisie, string $espace, int $limite): array
    {
        $mots = self::mots($saisie);
        if (! self::unMotDeTroisCaracteres($mots)) {
            return [];
        }
        $requete = DB::table('contacts')->where('workspace_id', $espace)->whereNull('deleted_at');
        self::appliquer($requete, 'contacts', $mots, debut: false);

        return array_values(array_map(static fn (mixed $id): int => (int) $id, $requete->orderBy('last_name')->orderBy('id')->limit($limite)->pluck('id')->all()));
    }

    /**
     * Une liste de contacts, réduite aux personnes de ce nom : choisies par l'index, relues sous la sécurité par espace.
     *
     * Les identifiants passent en VALEURS, pas en sous-requête : la page et les deux comptages les partagent (une seule recherche), et
     * PostgreSQL suit alors la clé primaire au lieu de lire toute la table (« martin », 24 000 réponses : 1,9 s contre 0,3).
     *
     * Au-delà du plafond (« m », « ma ») : la condition elle-même. Rien n'est coupé, donc rien n'est caché à l'écran.
     *
     * @return int le nombre de personnes trouvées, ou `NON_CHOISIES`
     */
    public static function appliquerAuxContacts(Builder $requete, string $saisie, string $espace): int
    {
        $mots = self::mots($saisie);
        $plafond = self::unMotDeTroisCaracteres($mots) ? self::CHOISIES : self::CHOISIES_SAISIE_COURTE;
        if (! self::disponible()) {
            self::appliquer($requete, 'contacts', $mots, debut: true);

            return self::NON_CHOISIES;
        }
        /** @var \stdClass $choix */
        $choix = DB::selectOne(
            "SELECT coalesce(array_agg(t.id), '{}')::text AS ids, count(*) AS n FROM public.personnes_recherche_ids(?::uuid, ?::text[], true, ?) AS t(id)",
            [$espace, RechercheEntreprisesParNom::tableauPg($mots), $plafond + 1],
        );
        if ((int) $choix->n > $plafond) {
            self::appliquer($requete, 'contacts', $mots, debut: true);

            return self::NON_CHOISIES;
        }
        $requete->whereRaw('contacts.id = ANY(?::bigint[])', [$choix->ids]);

        return (int) $choix->n;
    }
}
