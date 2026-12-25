<?php

namespace App\Crm\FileContact;

use App\Crm\Opposition\FormesAdresse;
use App\Crm\Rgpd\MiseAEcart;
use App\Crm\Telephone\NormaliseurTelephone;
use App\Crm\Telephone\NumerosDuChamp;
use App\Support\LinkedinSlug;
use App\Support\ListeSuppression;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * V4-15 — réunit toutes les fiches d'une même PERSONNE dans un espace, corbeille comprise. LECTURE SEULE, par lots.
 *
 * Deux fiches sont la même personne quand elles partagent, de proche en proche, une de ces clés : `person_key`, un numéro,
 * une adresse, un profil LinkedIn, le contact relié par `personnes.contact_id` ou la fusion de deux commerciaux. Lues dans
 * `contacts`, `personnes` ET `commerciaux_collectes` (numéros remplacés ou seulement proposés compris). Refus, plafonds et oppositions se lisent tous
 * sur ce même groupe. Un standard partagé réunit donc ses contacts : on propose trop peu, jamais trop.
 *
 * Aucune erreur de lecture n'est attrapée : l'appelant ferme la file.
 */
final class PersonnesReunies
{
    private const PAR_REQUETE = 1000;

    private const TABLES = ['contacts', 'personnes', 'commerciaux_collectes'];

    private const CHIFFRES = "regexp_replace(phone, '[^0-9]', '', 'g')";

    /** Le profil d'un lien, comme {@see LinkedinSlug} (les liens accentués ou codés sont « irréguliers »). */
    private const PROFIL = "lower(COALESCE(substring(linkedin_url from '(?i)/in/([^/?#]+)'), btrim(linkedin_url)))";

    /** Adresse que l'index ne retrouve pas : plusieurs valeurs, alias, espace, accent, texte. */
    private const ADRESSE_IRREGULIERE = "email::text ~ '[^!-~]|[+;,|/<>:\"()]|[.]$'";

    private const LIEN_IRREGULIER = "~ '[^!-~]|%'";

    /** @var array<string, string> clé => clé parente */
    private array $parents = [];

    /** @var array<string, array<string, array<array-key, true>>> par racine, puis par genre ({@see self::valeurs()}) */
    private array $faits = [];

    /** @var array<string, string> clé à explorer => valeur cherchée */
    private array $aExplorer = [];

    /** @var array<string, true> */
    private array $explorees = [];

    /** @var array<string, true> lignes déjà rangées */
    private array $rangees = [];

    /** @var array<string, list<array{string, stdClass}>>|null clé => lignes à l'écriture irrégulière */
    private ?array $irregulieres = null;

    public function __construct(private readonly string $workspaceId) {}

    /** @param  list<int>  $contacts */
    public function charger(array $contacts): void
    {
        foreach ($contacts as $id) {
            $this->noter("c:{$id}", (string) $id);
        }
        while ($this->aExplorer !== []) {
            $lot = $this->aExplorer;
            $this->aExplorer = [];
            $this->explorees += array_fill_keys(array_keys($lot), true);
            foreach ($this->lignes($lot) as [$table, $ligne]) {
                $this->ranger($table, $ligne);
            }
        }
    }

    /**
     * Parmi ces clés, celles que porte DIRECTEMENT une fiche mise à l'écart, sans suivre la personne plus loin : pour les
     * coordonnées d'une entreprise, que ses contacts partagent sans être une seule personne.
     *
     * @param  array<string, string>  $cles  rendues par {@see self::clesDe()}
     * @return array<string, true>
     */
    public function clesEcartees(array $cles): array
    {
        $ecartees = [];
        foreach ($this->lignes($cles) as [, $ligne]) {
            if ($ligne->ecartee) {
                $ecartees += array_fill_keys(array_keys(array_intersect_key(self::cles($ligne), $cles)), true);
            }
        }

        return $ecartees;
    }

    /** La clé du groupe d'un contact déjà chargé. */
    public function groupe(int $contact): string
    {
        return $this->racine("c:{$contact}");
    }

    /**
     * Les valeurs d'un groupe, telles qu'écrites. Genres : `tels`, `adresses`, `liens` (LinkedIn), `pages` (d'un commercial),
     * `empreintes` (adresses), `societes` (identifiants), `ecartee` (non vide : mise à l'écart ou demande d'effacement).
     *
     * @return list<string>
     */
    public function valeurs(string $groupe, string $genre): array
    {
        return array_map('strval', array_keys($this->faits[$groupe][$genre] ?? []));
    }

    /**
     * Les fiches qui portent ces clés.
     *
     * @param  array<string, string>  $cles
     * @return iterable<array{string, stdClass}> table, ligne
     */
    private function lignes(array $cles): iterable
    {
        $this->irregulieres ??= $this->lireIrregulieres();
        $parGenre = [];
        foreach ($cles as $cle => $valeur) {
            yield from $this->irregulieres[$cle] ?? [];
            if ($valeur !== '') {
                $parGenre[$cle[0]][] = $valeur;
            }
        }
        foreach ($parGenre as $genre => $valeurs) {
            foreach (array_chunk($valeurs, self::PAR_REQUETE) as $morceau) {
                foreach (self::TABLES as $table) {
                    foreach ($this->requetes($table, $genre, $morceau) as $requete) {
                        foreach ($requete->get() as $ligne) {
                            yield [$table, $ligne];
                        }
                    }
                }
            }
        }
    }

    /**
     * @param  list<string>  $valeurs
     * @return list<Builder>
     */
    private function requetes(string $table, string $genre, array $valeurs): array
    {
        $requete = $this->requete($table);
        $chiffres = fn (): string => self::liste(array_merge(...array_map(NumerosDuChamp::chiffres(...), $valeurs)));
        $empreintes = fn (): array => array_map(ListeSuppression::empreinte(...), $valeurs);
        $formes = fn (): array => array_merge(...array_map(NormaliseurTelephone::formesInternationales(...), $valeurs));
        if ($table === 'contacts') {
            return match ($genre) {
                'c' => [$requete->whereIn('id', array_map('intval', $valeurs))],
                'p' => [$requete->whereIn('person_key', $valeurs)],
                'e' => [$requete->whereIn('email', $valeurs)],
                't' => [$requete->whereRaw(self::CHIFFRES . ' = ANY(?::text[])', [$chiffres()])],
                'l' => [$requete->whereNotNull('linkedin_url')->whereRaw(self::PROFIL . ' IN (' . self::places($valeurs) . ')', $valeurs)],
                // En deux lectures : l'index des empreintes ne couvre que les fiches hors corbeille.
                'h' => array_map(fn (string $etat): Builder => $this->requete($table)->whereNotNull('email')->whereRaw($etat)
                    ->whereRaw('public.empreinte_adresse_sql(email::text) IN (' . self::places($valeurs) . ')', $valeurs), ['deleted_at IS NULL', 'deleted_at IS NOT NULL']),
                default => [],
            };
        }
        if ($table === 'personnes') {
            return match ($genre) {
                'c' => [$requete->whereIn('contact_id', array_map('intval', $valeurs))],
                'p' => [$requete->whereIn('person_key', $valeurs)],
                'e' => [$requete->where(static fn (Builder $q) => $q->whereIn('email', $valeurs)->orWhereIn('email_hash', $empreintes()))],
                't' => [$requete->whereRaw(self::CHIFFRES . ' = ANY(?::text[])', [$chiffres()])],
                'h' => [$requete->whereIn('email_hash', $valeurs)],
                default => [],
            };
        }

        return match ($genre) {
            'e' => [$requete->whereIn('email_empreinte', $empreintes())],
            'h' => [$requete->whereIn('email_empreinte', $valeurs)],
            'k' => [$requete->where(static fn (Builder $q) => $q->whereIn('id', $valeurs)->orWhereIn('fusionnee_dans', $valeurs))],
            'l' => [$requete->whereRaw("url ~* 'linkedin[.]com/in/'")->whereRaw("lower(substring(url from '(?i)/in/([^/?#]+)')) IN (" . self::places($valeurs) . ')', $valeurs)],
            't' => [$requete->where(fn (Builder $q) => $q->whereIn('telephone', $formes())->orWhereIn('id', DB::table('commerciaux_collectes_historique')
                ->where('workspace_id', $this->workspaceId)->where('champ', 'telephone')->whereIn('valeur', $formes())->select('commercial_id'))
                ->orWhereIn('id', DB::table('commerciaux_collectes_valeurs')
                    ->where('workspace_id', $this->workspaceId)->where('champ', 'telephone')->whereIn('valeur', $formes())->select('commercial_id')))],
            default => [],
        };
    }

    private function requete(string $table): Builder
    {
        $requete = DB::table($table)->where('workspace_id', $this->workspaceId)->select('id');

        return match ($table) {
            'contacts' => $requete->addSelect(['person_key', 'phone', 'email', 'company_id', 'linkedin_url'])
                ->selectRaw("id AS contact_id, NULL AS email_hash, NULL AS page, NULL AS fusionnee_dans, (COALESCE(metadata ->> 'mis_a_l_ecart_le', metadata ->> 'telephone_ecarte_le', metadata ->> 'opposition_presse_le', metadata ->> 'presentation_dementie_le') IS NOT NULL OR metadata ->> 'motif' IS NOT DISTINCT FROM ?) AS ecartee", [MiseAEcart::MOTIF_EFFACEMENT]),
            'personnes' => $requete->addSelect(['person_key', 'phone', 'email', 'company_id', 'contact_id', 'email_hash'])
                ->selectRaw('NULL AS linkedin_url, NULL AS page, NULL AS fusionnee_dans, opposition_at IS NOT NULL AS ecartee'),
            // Un canal fermé, quel qu'il soit, ferme la personne.
            default => $requete->addSelect(['fusionnee_dans', 'email_empreinte AS email_hash', 'url AS page'])
                ->selectRaw("NULL AS person_key, NULL AS email, NULL AS company_id, NULL AS contact_id, CASE WHEN url ~* 'linkedin[.]com/in/' THEN url END AS linkedin_url,
                    concat_ws(' ; ', telephone, (SELECT string_agg(h.valeur, ' ; ') FROM commerciaux_collectes_historique h WHERE h.workspace_id = commerciaux_collectes.workspace_id
                        AND h.commercial_id = commerciaux_collectes.id AND h.champ = 'telephone'),
                        (SELECT string_agg(v.valeur, ' ; ') FROM commerciaux_collectes_valeurs v WHERE v.workspace_id = commerciaux_collectes.workspace_id
                        AND v.commercial_id = commerciaux_collectes.id AND v.champ = 'telephone')) AS phone,
                    (oppose_le IS NOT NULL OR efface_le IS NOT NULL OR EXISTS (SELECT 1 FROM commerciaux_collectes_oppositions_canaux o
                        WHERE o.workspace_id = commerciaux_collectes.workspace_id AND o.commercial_id = commerciaux_collectes.id)) AS ecartee"),
        };
    }

    /** @return array<string, list<array{string, stdClass}>> */
    private function lireIrregulieres(): array
    {
        $index = [];
        foreach ([
            'contacts' => '(' . NormaliseurTelephone::irregulierSql('phone') . ' OR ' . self::ADRESSE_IRREGULIERE . ' OR linkedin_url ' . self::LIEN_IRREGULIER . ')',
            'personnes' => '(' . NormaliseurTelephone::irregulierSql('phone') . ' OR ' . self::ADRESSE_IRREGULIERE . ')',
            'commerciaux_collectes' => "(url ~* 'linkedin[.]com/in/' AND url " . self::LIEN_IRREGULIER . ')'
                // Numéro gardé par une lecture ancienne, trop long ou double.
                . ' OR ' . NormaliseurTelephone::irregulierSql('telephone')
                . " OR EXISTS (SELECT 1 FROM commerciaux_collectes_historique h WHERE h.workspace_id = commerciaux_collectes.workspace_id AND h.commercial_id = commerciaux_collectes.id AND h.champ = 'telephone' AND "
                . NormaliseurTelephone::irregulierSql('h.valeur') . ')'
                . " OR EXISTS (SELECT 1 FROM commerciaux_collectes_valeurs v WHERE v.workspace_id = commerciaux_collectes.workspace_id AND v.commercial_id = commerciaux_collectes.id AND v.champ = 'telephone' AND "
                . NormaliseurTelephone::irregulierSql('v.valeur') . ')',
        ] as $table => $condition) {
            foreach ($this->requete($table)->whereRaw("({$condition})")->get() as $ligne) {
                foreach (array_keys(self::cles($ligne)) as $cle) {
                    $index[$cle][] = [$table, $ligne];
                }
            }
        }

        return $index;
    }

    private function ranger(string $table, stdClass $l): void
    {
        if (isset($this->rangees["{$table}:{$l->id}"])) {
            return;
        }
        $this->rangees["{$table}:{$l->id}"] = true;
        $cles = self::cles($l);
        $groupe = null;
        foreach ($cles as $cle => $valeur) {
            $this->noter($cle, $valeur);
            $groupe = $groupe === null ? $this->racine($cle) : $this->unir($groupe, $cle);
        }
        if ($groupe === null) {
            return;
        }
        foreach (['tels' => $l->phone, 'adresses' => $l->email, 'liens' => $l->linkedin_url, 'pages' => $l->page, 'societes' => $l->company_id, 'ecartee' => $l->ecartee ? '1' : null] as $genre => $valeur) {
            if (trim((string) $valeur) !== '') {
                $this->faits[$groupe][$genre][(string) $valeur] = true;
            }
        }
        foreach (array_keys($cles) as $cle) {
            if ($cle[0] === 'h') {
                $this->faits[$groupe]['empreintes'][substr($cle, 2)] = true;
            }
        }
    }

    /** @return array<string, string> clé => valeur à chercher, '' s'il n'y a rien à chercher */
    private static function cles(stdClass $l): array
    {
        $cles = $l->contact_id === null ? [] : ["c:{$l->contact_id}" => (string) $l->contact_id];
        if (trim((string) $l->person_key) !== '') {
            $cles["p:{$l->person_key}"] = (string) $l->person_key;
        }
        if ($l->page !== null) { // un commercial : sa fiche et celle qui l'a absorbée
            foreach (array_filter([$l->id, $l->fusionnee_dans]) as $id) {
                $cles["k:{$id}"] = (string) $id;
            }
        }
        $cles += self::clesDe([(string) $l->phone], [(string) $l->email], [(string) $l->linkedin_url]);
        if ($l->email === null && $l->email_hash !== null) {
            // Une ligne peut n'avoir gardé que l'empreinte de son adresse.
            $cles['h:' . trim((string) $l->email_hash)] = trim((string) $l->email_hash);
        }

        return $cles;
    }

    /**
     * @param  list<string>  $telephones
     * @param  list<string>  $adresses
     * @param  list<string>  $liens
     * @return array<string, string> clé => valeur à chercher
     */
    public static function clesDe(array $telephones, array $adresses, array $liens): array
    {
        $cles = [];
        foreach (array_merge([], ...array_map(self::numeros(...), $telephones)) as $e164) {
            $cles["t:{$e164}"] = $e164;
            $autre = NormaliseurTelephone::equivalente($e164);
            if ($autre !== null) {
                $cles["t:{$autre}"] = $autre;
            }
        }
        foreach (array_merge([], ...array_map(self::decouperAdresses(...), $adresses)) as $adresse) {
            foreach (FormesAdresse::variantes($adresse) as $forme) {
                $cles["e:{$forme}"] = $forme;
                $cles['h:' . ListeSuppression::empreinte($forme)] = ''; // déjà cherchée par l'adresse
            }
        }
        foreach ($liens as $lien) {
            $profil = LinkedinSlug::normalize($lien);
            if ($profil !== null) {
                $cles["l:{$profil}"] = $profil;
            }
        }

        return $cles;
    }

    /**
     * Tous les numéros d'un champ, quel que soit ce qui les sépare.
     *
     * @return list<string> E.164
     */
    public static function numeros(string $brut): array
    {
        return NumerosDuChamp::lire($brut);
    }

    /**
     * Toutes les écritures lisibles d'un numéro : un registre a pu garder n'importe laquelle.
     *
     * @return list<string>
     */
    public static function ecritures(string $e164): array
    {
        return array_map(static fn (string $c): string => str_starts_with($c, '0') ? $c : "+{$c}", NumerosDuChamp::chiffres($e164));
    }

    /** @return list<string> */
    private static function decouperAdresses(string $brut): array
    {
        $morceaux = (array) preg_split(substr_count($brut, '@') > 1 ? '~[\s\p{Z};,|/]+~u' : '~[;,|/]+~u', $brut);
        preg_match_all('~[^\s\p{Z};,|/<>:"()@]+@[^\s\p{Z};,|/<>:"()@]+~u', $brut, $m); // « Nom <adresse> »

        return array_values(array_unique(array_filter(array_map(static fn (mixed $m): string => trim((string) $m), [...$morceaux, ...$m[0]]), static fn (string $m): bool => str_contains($m, '@'))));
    }

    /** @param  list<string>  $valeurs */
    private static function places(array $valeurs): string
    {
        return implode(', ', array_fill(0, count($valeurs), '?'));
    }

    /** @param  list<string>  $chiffres  chiffres seuls : rien à échapper */
    private static function liste(array $chiffres): string
    {
        return '{' . implode(',', $chiffres) . '}';
    }

    private function noter(string $cle, string $valeur): void
    {
        if (! isset($this->parents[$cle])) {
            $this->parents[$cle] = $cle;
            $this->faits[$cle] = [];
        }
        if (! isset($this->explorees[$cle]) && $valeur !== '') {
            $this->aExplorer[$cle] = $valeur;
        }
    }

    private function racine(string $cle): string
    {
        $racine = $cle;
        while (($this->parents[$racine] ?? $racine) !== $racine) {
            $racine = $this->parents[$racine];
        }
        while (($this->parents[$cle] ?? $racine) !== $racine) {
            $suivante = $this->parents[$cle];
            $this->parents[$cle] = $racine;
            $cle = $suivante;
        }

        return $racine;
    }

    /** Réunit deux groupes et rend la racine commune ; le plus petit rejoint le plus grand. */
    private function unir(string $a, string $b): string
    {
        [$a, $b] = [$this->racine($a), $this->racine($b)];
        if ($a === $b) {
            return $a;
        }
        $taille = fn (string $r): int => array_sum(array_map(count(...), $this->faits[$r]));
        [$garde, $joint] = $taille($a) >= $taille($b) ? [$a, $b] : [$b, $a];
        $this->parents[$joint] = $garde;
        foreach ($this->faits[$joint] as $genre => $valeurs) {
            $this->faits[$garde][$genre] = ($this->faits[$garde][$genre] ?? []) + $valeurs;
        }
        unset($this->faits[$joint]);

        return $garde;
    }
}
