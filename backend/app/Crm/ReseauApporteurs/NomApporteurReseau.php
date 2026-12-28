<?php

namespace App\Crm\ReseauApporteurs;

use App\Crm\Rgpd\CauseEffacement;
use App\Support\RecherchePersonne;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Le prénom et le nom d'un apporteur : TOUT ce que le CRM en fait passe par ici (règles, écriture, lecture, recherche, effacement).
 *
 * Isolé exprès : la mise en ligne avec le nom attend une confirmation du responsable du projet. Si la réponse est non, retirer cette classe, ses appels et
 * les deux champs de {@see ContratSynchro::CHAMPS} suffit ; les colonnes restent vides.
 */
final class NomApporteurReseau
{
    /** Lettres et marques, espace, apostrophes, point, tiret : ni adresse, ni numéro, ni code ne passent. */
    private const FORME = "/^(?=.*\p{L})[\p{L}\p{M} '’.-]{1,100}$/Du";

    public const COLONNES = ['prenom', 'nom'];

    /**
     * Le code est servi avant que la migration soit jouée : sans cette colonne, il n'y a ni nom à lire ni nom à effacer.
     */
    public static function enBase(): bool
    {
        return Schema::hasColumn('reseau_apporteurs', 'nom');
    }

    /**
     * Clé absente : rien ne change ; `null` : à vider, toujours accepté. Une valeur n'est écrite que si la fiche porte une empreinte (sinon un effacement ne
     * la retrouverait pas), si la personne n'est pas effacée ({@see self::taire()}, à appeler avant) et si aucun humain ne doit d'abord trancher.
     * Un champ refusé écarte aussi l'autre : un prénom neuf à côté d'un ancien nom serait faux.
     *
     * @param  array<string, mixed>  $message
     * @return array{pris: bool, refuses: list<string>} `refuses` : les champs mal formés, jamais leur valeur
     */
    public static function appliquer(string $espace, string $id, array $message): array
    {
        $recus = array_intersect_key($message, array_flip(self::COLONNES));
        $vides = array_filter($recus, is_null(...));
        $valeurs = array_diff_key($recus, $vides);
        $refuses = array_keys(array_filter($valeurs, static fn (mixed $v): bool => ! is_string($v) || preg_match(self::FORME, $v) !== 1));
        $fiche = static fn (): \Illuminate\Database\Query\Builder => DB::table('reseau_apporteurs')->where('workspace_id', $espace)->where('id', $id);
        if ($vides !== []) {
            $fiche()->update($vides);
        }
        $ecrit = $valeurs === [] || ($refuses === [] && $fiche()->whereNull('efface_le')->whereNull('a_verifier_le')->whereRaw('cardinality(empreintes) > 0')->update($valeurs) === 1);

        return ['pris' => $recus !== [] && $ecrit, 'refuses' => $refuses];
    }

    /**
     * Un nom effacé ne revient jamais : si une empreinte de cette fiche est aussi celle d'une fiche effacée, ou d'une opposition née d'un effacement, son nom
     * est vidé et elle est marquée effacée, que le message porte un nom ou non.
     */
    public static function taire(string $espace, string $id): void
    {
        DB::update('UPDATE reseau_apporteurs r SET prenom = NULL, nom = NULL, efface_le = now()
            WHERE r.workspace_id = ? AND r.id = ? AND r.efface_le IS NULL AND r.a_verifier_le IS NULL AND (
                EXISTS (SELECT 1 FROM reseau_apporteurs e WHERE e.workspace_id = r.workspace_id AND e.efface_le IS NOT NULL AND e.empreintes && r.empreintes)
                OR EXISTS (SELECT 1 FROM opt_out WHERE email_hash = ANY(r.empreintes) AND ' . CauseEffacement::LIGNE . '))', [$espace, $id]);
    }

    /**
     * Vide le nom pour de bon (effacement).
     *
     * @return array<string, null>
     */
    public static function vide(): array
    {
        return array_fill_keys(self::COLONNES, null);
    }

    public static function chercher(Builder $requete, string $saisie): void
    {
        $mots = RecherchePersonne::mots($saisie);
        if ($mots === []) {
            return;
        }
        $requete->orWhere(static function (Builder $q) use ($mots): void {
            foreach ($mots as $mot) {
                $q->whereRaw(RecherchePersonne::cle('prenom', 'nom') . ' LIKE ?', ['%' . $mot . '%']);
            }
        });
    }
}
