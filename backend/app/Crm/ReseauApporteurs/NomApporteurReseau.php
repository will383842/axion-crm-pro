<?php

namespace App\Crm\ReseauApporteurs;

use App\Support\RecherchePersonne;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Le prénom et le nom d'un apporteur : TOUT ce que le CRM en fait passe par ici (règles, écriture, lecture, recherche, effacement).
 *
 * Isolé exprès : la mise en ligne avec le nom attend une confirmation du responsable du projet. Si la réponse est non, retirer cette classe, ses appels et
 * les deux champs de {@see ContratSynchro::CHAMPS} suffit ; les colonnes restent vides.
 */
final class NomApporteurReseau
{
    /** Ni adresse e-mail, ni téléphone, ni IBAN glissés dans un nom : pas de « @ », pas de caractère de contrôle, pas six chiffres à la suite. */
    public const REGLES = ['nullable', 'string', 'max:100', 'not_regex:/@|\p{Cc}|(?:\d[\s.\/-]*){6}/u'];

    public const COLONNES = ['prenom', 'nom'];

    /**
     * Clé absente : rien ne change ; `null` : à vider. Une personne effacée, ou qui partage une empreinte avec une fiche effacée, reste sans nom.
     * À appeler dans la transaction qui vient d'écrire la fiche et ses empreintes : la ligne est déjà verrouillée.
     *
     * @param  array<string, mixed>  $message
     * @return bool vrai : pris en compte
     */
    public static function appliquer(string $espace, string $id, array $message): bool
    {
        $valeurs = array_intersect_key($message, array_flip(self::COLONNES));

        return $valeurs !== [] && DB::table('reseau_apporteurs')->where('workspace_id', $espace)->where('id', $id)->whereNull('efface_le')
            ->whereRaw('NOT EXISTS (SELECT 1 FROM reseau_apporteurs e WHERE e.workspace_id = reseau_apporteurs.workspace_id
                AND e.efface_le IS NOT NULL AND e.empreintes && reseau_apporteurs.empreintes)')
            ->update($valeurs) === 1;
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
