<?php

namespace App\Services\Rgpd;

use App\Crm\Rgpd\EffacementCoordonneesFiches;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Les fiches de personne qui portent l'adresse d'une demande, et lesquelles peuvent être remises.
 *
 * Une adresse n'est pas toujours à une seule personne (secrétariat, couple, boîte d'équipe). Si ces fiches portent PLUSIEURS NOMS, aucune n'est livrée
 * tant qu'une personne habilitée n'a pas désigné celles du demandeur ; les autres sont comptées, jamais tues. Une fiche sans nom ne crée pas de doute
 * à elle seule, mais elle le suit.
 *
 * @phpstan-type FicheLue array{ref: string, table: string, id: int, nom: ?string, precision: ?string, a_la_corbeille: bool, cle: ?string, person_key: ?string}
 */
final class FichesDuDemandeur
{
    /** Table => [colonne du prénom, du nom, d'une précision qui aide à reconnaître la personne]. */
    private const TABLES = [
        'contacts' => ['first_name', 'last_name', 'role'],
        'candidates' => ['first_name', 'last_name', 'relation_type'],
        'personnes' => ['first_name', 'last_name', 'premiere_source'],
        'journalists' => ['first_name', 'last_name', 'role'],
        'health_practitioners' => ['prenom', 'nom', 'specialite'],
    ];

    /** @var array<string, true> refs désignées */
    private array $designees = [];

    /** @param  list<FicheLue>  $fiches */
    private function __construct(private readonly array $fiches) {}

    /** Les tables portent toutes la RLS ; le filtre d'espace s'y ajoute. Une fiche à la corbeille est encore détenue : elle compte. */
    public static function lire(string $email, ?string $espace): self
    {
        $fiches = [];
        foreach (self::TABLES as $table => [$prenom, $nom, $precision]) {
            // Même empreinte que partout (`CLE_NOM`), mais un prénom seul est déjà un nom.
            $cle = strtr(EffacementCoordonneesFiches::CLE_NOM, ['last_name' => "coalesce({$nom}, '')", 'first_name' => $prenom]);
            $entier = "nullif(btrim(coalesce({$prenom}, '') || ' ' || coalesce({$nom}, '')), '')";
            $lignes = DB::table($table)
                ->when($espace !== null, fn ($q) => $q->where('workspace_id', $espace))
                ->where(fn ($q) => $table === 'personnes'
                    ? $q->where('email', $email)->orWhere('email_hash', hash('sha256', $email))
                    : $q->where('email', $email))
                ->orderBy('id')
                ->selectRaw("id, {$entier} AS entier, {$precision} AS precision_lue, CASE WHEN {$entier} IS NULL THEN NULL ELSE {$cle} END AS cle")
                ->selectRaw($table === 'personnes' ? 'false AS a_la_corbeille' : 'deleted_at IS NOT NULL AS a_la_corbeille')
                ->selectRaw(in_array($table, ['contacts', 'candidates', 'personnes'], true) ? 'person_key' : 'NULL AS person_key')
                ->get();
            foreach ($lignes as $l) {
                $fiches[] = [
                    'ref' => "{$table}:{$l->id}", 'table' => $table, 'id' => (int) $l->id, 'nom' => $l->entier, 'precision' => $l->precision_lue,
                    'a_la_corbeille' => (bool) $l->a_la_corbeille, 'cle' => $l->cle, 'person_key' => $l->person_key,
                ];
            }
        }

        return new self($fiches);
    }

    /** L'adresse porte-t-elle plusieurs noms ? */
    public function partagee(): bool
    {
        return count(array_unique(array_filter(array_column($this->fiches, 'cle'), 'is_string'))) > 1;
    }

    /** Ce que l'écran a lu : les fiches de l'adresse et leurs noms. Une fiche renommée, ajoutée ou retirée la change. */
    public function empreinte(): string
    {
        return hash('sha256', json_encode(array_map(static fn (array $f): array => [$f['ref'], $f['nom']], $this->fiches), JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /** Ce nom n'est celui d'aucune fiche, alors qu'au moins une en porte un : l'adresse a servi à quelqu'un d'autre. Sans nom : pas de doute à lui seul. */
    public function inconnu(?string $nom): bool
    {
        $connus = array_filter(array_map(self::mots(...), array_column($this->fiches, 'nom')));
        $mots = self::mots($nom);

        return $mots !== [] && $connus !== [] && ! in_array($mots, $connus, true);
    }

    /** @return list<string> les mots d'un nom, sans casse, accents ni ordre */
    private static function mots(?string $nom): array
    {
        $ascii = Str::ascii((string) $nom);
        preg_match_all('/[\p{L}\p{N}]+/u', mb_strtolower(trim($ascii) === '' ? (string) $nom : $ascii), $m);
        sort($m[0]);

        return $m[0];
    }

    /**
     * @param  list<string>  $refs
     * @param  ?string  $empreinte  celle que l'écran a lue avant de désigner
     *
     * @throws FicheHorsDemande une référence n'est pas parmi ces fiches, ou elles ont changé depuis la lecture
     */
    public function designer(array $refs, ?string $empreinte = null): void
    {
        if (($empreinte !== null && ! hash_equals($this->empreinte(), $empreinte)) || array_diff($refs, array_column($this->fiches, 'ref')) !== []) {
            throw new FicheHorsDemande;
        }
        $this->designees = array_fill_keys($refs, true);
    }

    /** @return list<int> identifiants livrables de cette table */
    public function livrees(string $table): array
    {
        return array_column(array_filter($this->fiches, fn (array $f): bool => $f['table'] === $table && $this->livree($f)), 'id');
    }

    public function retenues(): int
    {
        return count($this->fiches) - count(array_filter($this->fiches, $this->livree(...)));
    }

    /**
     * Clés de personne qui prouvent qu'une activité est à lui. Aucune dès qu'une fiche est retenue : la clé est calculée sur l'adresse, elle est commune.
     *
     * @return list<string>
     */
    public function cles(): array
    {
        return $this->retenues() > 0 ? [] : $this->toutesLesCles();
    }

    /** @return list<string> toutes, pour compter ce qui est retenu */
    public function toutesLesCles(): array
    {
        return array_values(array_unique(array_filter(array_column($this->fiches, 'person_key'), static fn (?string $c): bool => $c !== null && $c !== '')));
    }

    /** @return list<int> tous les contacts de l'adresse */
    public function tousLesContacts(): array
    {
        return array_column(array_filter($this->fiches, static fn (array $f): bool => $f['table'] === 'contacts'), 'id');
    }

    /**
     * Pour l'écran, avant la remise : de quoi reconnaître la personne, sans ses coordonnées.
     *
     * @return list<array{ref: string, table: string, nom: ?string, precision: ?string, a_la_corbeille: bool}>
     */
    public function aDesigner(): array
    {
        return $this->partagee() ? array_map(static fn (array $f): array => [
            'ref' => $f['ref'], 'table' => $f['table'], 'nom' => $f['nom'], 'precision' => $f['precision'], 'a_la_corbeille' => $f['a_la_corbeille'],
        ], $this->fiches) : [];
    }

    /** @param  FicheLue  $f */
    private function livree(array $f): bool
    {
        return ! $this->partagee() || isset($this->designees[$f['ref']]);
    }
}
