<?php

namespace App\Envoi\Message;

use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Lit UNIQUEMENT les colonnes des noms demandés (table de correspondance fermée : jamais de nom de colonne venu de
 * l'appelant). Mêmes jointures que `LecteurFicheDb`. Sous `WorkspaceContext::run` : RLS sous le rôle applicatif,
 * filtre explicite des deux côtés sous le propriétaire. Un gabarit sans variable ne déclenche AUCUNE requête.
 */
final class LecteurVariablesDb implements LecteurVariables
{
    /** @var array<string, string> expressions SQL FIXES */
    private const COLONNES = [
        'prenom' => 'c.first_name',
        'nom' => 'c.last_name',
        'fonction' => 'c.title',
        'organisation' => "COALESCE(NULLIF(btrim(o.enseigne), ''), o.denomination)",
        'ville' => 'o.city',
        // La signature de l'espace (la dernière version de l'identité fait foi), la même pour tous.
        'signature' => '(SELECT i.signature FROM envoi_identite_versions i WHERE i.workspace_id = c.workspace_id ORDER BY i.id DESC LIMIT 1)',
    ];

    /**
     * Sans personne (adresse générale) : les noms qui parlent d'une personne restent absents, leur repli s'applique.
     *
     * @param  list<string>  $noms
     * @return array<string, ?string>
     */
    public function pourEntreprise(string $ws, int $entrepriseId, array $noms): array
    {
        return $this->pourEntreprises($ws, [$entrepriseId], $noms)[$entrepriseId] ?? [];
    }

    /**
     * La même lecture pour plusieurs fiches à la fois. Aucun nom lisible sans personne : aucune requête.
     *
     * @param  list<int>  $entrepriseIds
     * @param  list<string>  $noms
     * @return array<int, array<string, ?string>>
     */
    public function pourEntreprises(string $ws, array $entrepriseIds, array $noms): array
    {
        $noms = array_values(array_intersect(array_unique($noms), ['organisation', 'ville', 'signature']));
        if ($noms === [] || $entrepriseIds === []) {
            return [];
        }

        $lignes = WorkspaceContext::run($ws, function () use ($ws, $entrepriseIds, $noms): array {
            $q = DB::table('companies as o')->where('o.workspace_id', $ws)->whereIn('o.id', $entrepriseIds)->whereNull('o.deleted_at')->selectRaw('o.id AS _id');
            foreach ($noms as $nom) { // la signature est celle de l'espace : lue par le même sous-texte, sur la fiche
                $q->selectRaw(str_replace('c.workspace_id', 'o.workspace_id', self::COLONNES[$nom]) . ' AS ' . $nom);
            }

            return $q->get()->all();
        });

        $sortie = [];
        foreach ($lignes as $l) {
            $ligne = (array) $l;
            $sortie[(int) $ligne['_id']] = array_map(static fn (mixed $v): ?string => $v === null ? null : (string) $v, array_diff_key($ligne, ['_id' => true]));
        }

        return $sortie;
    }

    public function pourContacts(string $ws, array $contactIds, array $noms): array
    {
        $noms = array_values(array_unique($noms));
        foreach ($noms as $nom) {
            if (! isset(self::COLONNES[$nom])) {
                throw new InvalidArgumentException('Variable hors liste fermée.');
            }
        }
        $ids = array_values(array_unique(array_map('intval', $contactIds)));
        if ($noms === [] || $ids === []) {
            return [];
        }

        $lignes = WorkspaceContext::run($ws, function () use ($ws, $ids, $noms): array {
            $q = DB::table('contacts as c')
                ->join('companies as o', 'o.id', '=', 'c.company_id')
                ->where('c.workspace_id', $ws)
                ->where('o.workspace_id', $ws)
                ->whereIn('c.id', $ids)
                ->whereNull('c.deleted_at')
                ->selectRaw('c.id AS _id');
            foreach ($noms as $nom) {
                $q->selectRaw(self::COLONNES[$nom] . ' AS ' . $nom);
            }

            return $q->get()->all();
        });

        $sortie = [];
        foreach ($lignes as $l) {
            $ligne = (array) $l;
            $id = (int) $ligne['_id'];
            $sortie[$id] = [];
            foreach ($noms as $nom) {
                $sortie[$id][$nom] = $ligne[$nom] === null ? null : (string) $ligne[$nom];
            }
        }

        return $sortie;
    }
}
