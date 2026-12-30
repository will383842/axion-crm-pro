<?php

namespace App\Envoi\Campagnes;

use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;

/**
 * La cible d'une campagne telle qu'elle était au début de sa préparation (table en ajout seul, une ligne par campagne).
 * Aucune adresse n'y entre : toute chaîne qui porte un « @ » est masquée ici, et la base la refuse.
 */
final class CibleFigee
{
    private const MASQUE = 'adresse masquée';

    /** Écrit la ligne si elle n'existe pas encore ; un second appel ne change rien. */
    public static function figer(string $ws, \stdClass $c): void
    {
        WorkspaceContext::run($ws, function () use ($ws, $c): void {
            $cible = (array) json_decode((string) $c->cible, true);
            $type = (string) ($cible['type'] ?? '');
            $reference = (int) ($cible['reference'] ?? 0);
            $nom = (string) ($cible['libelle'] ?? '');
            [$criteres, $reglage, $calcule, $membres] = [[], [], null, null];
            if ($type === 'audience') {
                $a = DB::selectOne('SELECT name, criteria, destinataires_mode, destinataires_fonctions, destinataires_personnes_listees, refreshed_at, member_count FROM email_audiences WHERE workspace_id = ? AND id = ?', [$ws, $reference]);
                if ($a !== null) {
                    $nom = (string) $a->name;
                    $criteres = (array) json_decode((string) $a->criteria, true);
                    $fonctions = trim((string) $a->destinataires_fonctions, '{}');
                    $reglage = ['mode' => (string) $a->destinataires_mode, 'fonctions' => $fonctions === '' ? [] : str_getcsv($fonctions, ',', '"', '\\'),
                        'personnes_cochees' => (bool) $a->destinataires_personnes_listees];
                    [$calcule, $membres] = [$a->refreshed_at, (int) $a->member_count];
                }
            } elseif ($type === 'liste') {
                $l = DB::selectOne('SELECT nom, (SELECT count(*) FROM listes_manuelles_membres m WHERE m.workspace_id = l.workspace_id AND m.liste_id = l.id AND m.retire_le IS NULL) AS n
                    FROM listes_manuelles l WHERE workspace_id = ? AND id = ?', [$ws, $reference]);
                if ($l !== null) {
                    [$nom, $membres] = [(string) $l->nom, (int) $l->n];
                }
            }
            $saisie = (array) json_decode((string) $c->saisie, true);
            $libres = $saisie['contenu']['cible']['exclusions_libres'] ?? [];
            $exclusions = [
                'saisies' => array_values(array_filter(is_array($libres) ? $libres : [], 'is_string')),
                'exclure_deja_recus' => ($saisie['exclure_deja_recus'] ?? true) !== false,
                'campagnes_exclues' => array_values(array_filter((array) ($saisie['exclure_campagnes'] ?? []), 'is_string')),
                'reseau_d_origine' => ($c->filtre_origine ?? null) !== null || ($c->filtre_origine_contenu ?? null) !== null,
            ];
            [$delaiEntreprise, $delaiPersonne] = ReglesSollicitation::delais($ws);
            $auteur = DB::table('envoi_campagnes_journal')->where('workspace_id', $ws)->where('campagne_id', $c->id)
                ->where('transition', 'a_valider>programmee')->orderByDesc('id')->value('auteur') ?? $c->cree_par;

            DB::table('envoi_campagnes_cibles_figees')->insertOrIgnore([
                'workspace_id' => $ws, 'campagne_id' => $c->id, 'type' => $type, 'nom' => mb_substr(self::sansAdresse($nom), 0, 300),
                'criteres' => self::json($criteres), 'reglage' => self::json($reglage), 'exclusions' => self::json($exclusions),
                'calcule_le' => $calcule, 'membres' => $membres, 'delai_entreprise_jours' => $delaiEntreprise, 'delai_personne_jours' => $delaiPersonne,
                'auteur' => mb_substr(self::sansAdresse((string) $auteur), 0, 100),
            ]);
        });
    }

    /** @return array<string, mixed>|null nul : campagne préparée avant que la cible soit gardée, ou pas encore préparée */
    public static function lire(string $ws, string $campagneId): ?array
    {
        $f = WorkspaceContext::run($ws, fn () => DB::table('envoi_campagnes_cibles_figees')->where('workspace_id', $ws)->where('campagne_id', $campagneId)->first());

        return $f === null ? null : [
            'type' => (string) $f->type, 'nom' => (string) $f->nom, 'membres' => $f->membres === null ? null : (int) $f->membres,
            'delai_entreprise_jours' => (int) $f->delai_entreprise_jours, 'delai_personne_jours' => (int) $f->delai_personne_jours,
            'calcule_le' => $f->calcule_le === null ? null : (new \DateTimeImmutable((string) $f->calcule_le))->format('c'),
            'cree_le' => (new \DateTimeImmutable((string) $f->cree_le))->format('c'),
        ];
    }

    private static function sansAdresse(string $texte): string
    {
        return (string) preg_replace('/[^\s"<>]*@[^\s"<>]*/u', self::MASQUE, $texte);
    }

    /** @param  array<mixed>  $valeur */
    private static function json(array $valeur): string
    {
        $masquer = static function (mixed $v) use (&$masquer): mixed {
            if (is_string($v)) {
                return self::sansAdresse($v);
            }
            if (! is_array($v)) {
                return $v;
            }
            $sortie = [];
            foreach ($v as $k => $x) {
                $sortie[is_string($k) ? self::sansAdresse($k) : $k] = $masquer($x);
            }

            return $sortie;
        };

        return json_encode((object) $masquer($valeur), JSON_THROW_ON_ERROR);
    }
}
