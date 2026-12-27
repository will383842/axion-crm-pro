<?php

namespace App\Http\Controllers\Api;

use App\Crm\Referentiels\ReferentielSecteurs;
use App\Crm\Taxonomy;
use App\Http\Controllers\Concerns\VerrouOptimiste;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * V2-05b — Réglages > Secteurs : ajouter, renommer, désactiver. JAMAIS supprimer (aucune route
 * DELETE ; la base refuse aussi). Le code est fabriqué à partir du libellé : personne ne le saisit,
 * et il ne change jamais (les fiches déjà classées le gardent).
 * Référentiel GLOBAL : l'écriture exige `workspaces.manage` (propriétaire).
 */
class SecteursController extends ApiController
{
    use VerrouOptimiste;

    /** Pour les filtres : les secteurs actifs seulement ; `tous=1` ajoute les désactivés (`actif: false`), dont l'écran garde le nom. */
    public function actifs(Request $r): JsonResponse
    {
        if ($r->boolean('tous')) {
            return $this->ok($this->versListe($this->tous(), false));
        }

        return $this->ok($this->versListe(ReferentielSecteurs::liste(true), true));
    }

    /** Pour l'écran de réglage : tous, avec leur état. */
    public function index(): JsonResponse
    {
        // t3 : chaque ligne porte sa `version`, lue en base (comme à l'écriture), à renvoyer en `If-Match`.
        $lignes = DB::table('referentiel_secteurs')->get()->keyBy('code');

        return $this->ok(array_map(function (array $s) use ($lignes): array {
            $ligne = $lignes->get($s['code']);

            return $ligne === null ? $s : ['libelle' => (string) $ligne->libelle, 'actif' => (bool) $ligne->actif] + $s
                + ['version' => $this->jetonDeVersion($this->modeleDeLigne($ligne))];
        }, $this->versListe($this->tous(), false)));
    }

    public function store(Request $r): JsonResponse
    {
        $libelle = trim((string) $r->input('libelle', ''));
        $erreur = $this->erreurLibelle($libelle, null);
        if ($erreur !== null) {
            return response()->json(['message' => $erreur, 'errors' => ['libelle' => [$erreur]]], 422);
        }

        $base = Str::slug($libelle, '_');
        $base = substr(preg_match('/^[a-z]/', $base) === 1 ? $base : 'secteur_' . $base, 0, 45);
        $code = $base;
        for ($i = 2; DB::table('referentiel_secteurs')->where('code', $code)->exists(); $i++) {
            $code = $base . '_' . $i;
        }
        if (preg_match('/^[a-z][a-z0-9_]{1,49}$/', $code) !== 1) {
            return response()->json(['message' => 'Libellé inutilisable.', 'errors' => ['libelle' => ['Libellé inutilisable.']]], 422);
        }

        try {
            // Point de sauvegarde : un ajout simultané (code ou ordre déjà pris) ne casse pas la transaction.
            DB::transaction(fn () => DB::table('referentiel_secteurs')->insert([
                'code' => $code,
                'libelle' => $libelle,
                'actif' => true,
                'ordre' => (int) DB::table('referentiel_secteurs')->max('ordre') + 1,
            ]));
        } catch (UniqueConstraintViolationException) {
            $m = 'Un ajout simultané a pris cette place : réessayez.';

            return response()->json(['message' => $m, 'errors' => ['libelle' => [$m]]], 422);
        }
        ReferentielSecteurs::reinitialiser();

        return $this->ok(['code' => $code, 'libelle' => $libelle, 'actif' => true], 201);
    }

    public function update(Request $r, string $code): JsonResponse
    {
        // Ligne verrouillée de la lecture de la version à l'écriture : deux enregistrements simultanés ne passent pas tous les deux.
        $refus = DB::transaction(function () use ($r, $code): ?JsonResponse {
            $ligne = DB::table('referentiel_secteurs')->where('code', $code)->lockForUpdate()->first();
            if ($ligne === null) {
                return response()->json(['message' => 'Secteur introuvable.'], 404);
            }
            // Verrou optimiste (G43-005) : sans `If-Match`, rien ne change ; avec un jeton périmé, 409 AVANT toute écriture.
            $this->refuserSiVersionPerimee($r, $this->modeleDeLigne($ligne));

            $maj = [];
            if ($r->has('libelle')) {
                $libelle = trim((string) $r->input('libelle'));
                $erreur = $this->erreurLibelle($libelle, $code);
                if ($erreur !== null) {
                    return response()->json(['message' => $erreur, 'errors' => ['libelle' => [$erreur]]], 422);
                }
                $maj['libelle'] = $libelle;
            }
            if ($r->has('actif')) {
                // `null` n'est pas « faux » : filter_var le lirait comme false et désactiverait le secteur.
                $brut = $r->input('actif');
                $actif = $brut === null ? null : filter_var($brut, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                if ($actif === null || ($actif === false && $code === Taxonomy::SECTEUR_NON_CLASSE)) {
                    $m = $actif === null ? 'Valeur invalide.' : '« Non classé » reste toujours actif : c’est le repli du classement.';

                    return response()->json(['message' => $m, 'errors' => ['actif' => [$m]]], 422);
                }
                $maj['actif'] = $actif;
            }
            if ($maj !== []) {
                DB::table('referentiel_secteurs')->where('code', $code)->update($maj);
            }

            return null;
        });
        if ($refus !== null) {
            return $refus;
        }
        // Après la validation en base : le cache ne doit pas se recharger avec l'ancienne valeur.
        ReferentielSecteurs::reinitialiser();

        $ligne = DB::table('referentiel_secteurs')->where('code', $code)->first();
        if ($ligne === null) {
            return response()->json(['message' => 'Secteur introuvable.'], 404);
        }

        // Le jeton de l'état d'APRÈS : pas de `show()` ici, la réponse du PUT est le seul endroit où le remettre.
        return $this->avecJetonDeVersion(
            $this->ok(['code' => $ligne->code, 'libelle' => $ligne->libelle, 'actif' => (bool) $ligne->actif]),
            $this->modeleDeLigne($ligne),
        );
    }

    /** La table n'a pas de modèle Eloquent : on habille la ligne lue pour que le trait calcule son jeton. */
    private function modeleDeLigne(object $ligne): Model
    {
        $modele = new class extends Model
        {
            protected $table = 'referentiel_secteurs';

            protected $primaryKey = 'code';

            public $incrementing = false;

            protected $keyType = 'string';

            public $timestamps = false;
        };

        return $modele->newFromBuilder((array) $ligne);
    }

    /** @return array<string, array{libelle: string, actif: bool}> */
    private function tous(): array
    {
        $actifs = ReferentielSecteurs::liste(true);
        $liste = [];
        foreach (ReferentielSecteurs::liste() as $code => $libelle) {
            $liste[$code] = ['libelle' => $libelle, 'actif' => isset($actifs[$code])];
        }

        return $liste;
    }

    /**
     * @param  array<string, mixed>  $source
     * @return list<array{code: string, libelle: string, actif: bool}>
     */
    private function versListe(array $source, bool $simple): array
    {
        $out = [];
        foreach ($source as $code => $v) {
            $out[] = ['code' => (string) $code, 'libelle' => $simple ? (string) $v : $v['libelle'], 'actif' => $simple ? true : $v['actif']];
        }

        return $out;
    }

    private function erreurLibelle(string $libelle, ?string $codeActuel): ?string
    {
        if ($libelle === '' || mb_strlen($libelle) > 200) {
            return 'Le libellé doit faire de 1 à 200 caractères.';
        }
        $deja = DB::table('referentiel_secteurs')->whereRaw('lower(libelle) = ?', [mb_strtolower($libelle)])
            ->when($codeActuel !== null, fn ($q) => $q->where('code', '!=', $codeActuel))->exists();

        return $deja ? 'Ce secteur existe déjà.' : null;
    }
}
