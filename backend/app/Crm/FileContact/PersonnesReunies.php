<?php

namespace App\Crm\FileContact;

use App\Crm\Opposition\FormesAdresse;
use App\Crm\Rgpd\MiseAEcart;
use App\Crm\Telephone\NormaliseurTelephone;
use App\Support\ListeSuppression;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * V4-15 — réunit toutes les fiches d'une même PERSONNE dans un espace, corbeille comprise. LECTURE SEULE, par lots.
 *
 * Deux fiches sont la même personne quand elles partagent, de proche en proche, une de ces clés : `person_key`, un numéro,
 * une adresse, ou le contact relié par `personnes.contact_id`. Lues dans `contacts` ET dans `personnes`. Refus, plafonds et
 * oppositions se lisent tous sur ce même groupe. Un standard partagé réunit donc ses contacts : on propose trop peu, jamais trop.
 *
 * Aucune erreur de lecture n'est attrapée : l'appelant ferme la file.
 */
final class PersonnesReunies
{
    private const PAR_REQUETE = 1000;

    private const CHIFFRES = "regexp_replace(phone, '[^0-9]', '', 'g')";

    /** Écritures que ni l'index des adresses ni la comparaison des chiffres ne retrouvent : plusieurs valeurs, alias, espace, accent, texte. */
    private const IRREGULIERE = "(phone ~ '[^0-9+ ().-]' OR length(regexp_replace(phone, '[^0-9]', '', 'g')) > 15 OR email::text ~ '[^!-~]|[+;,|/]|[.]$')";

    /** @var array<string, string> clé => clé parente */
    private array $parents = [];

    /** @var array<string, array{tels: array<string, true>, adresses: array<string, true>, ecartee: bool}> par racine */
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
            $this->irregulieres ??= $this->lireIrregulieres();
            $lot = $this->aExplorer;
            $this->aExplorer = [];
            $this->explorees += array_fill_keys(array_keys($lot), true);
            $parGenre = ['c' => [], 'p' => [], 'e' => [], 't' => [], 'h' => []];
            foreach ($lot as $cle => $valeur) {
                $parGenre[$cle[0]][] = $valeur;
                foreach ($this->irregulieres[$cle] ?? [] as [$table, $ligne]) {
                    $this->ranger($table, $ligne);
                }
            }
            foreach ($parGenre as $genre => $valeurs) {
                foreach (array_chunk($valeurs, self::PAR_REQUETE) as $morceau) {
                    $this->chercher($genre, $morceau);
                }
            }
        }
    }

    /** La clé du groupe d'un contact déjà chargé. */
    public function groupe(int $contact): string
    {
        return $this->racine("c:{$contact}");
    }

    /** @return list<string> numéros tels qu'écrits */
    public function telephones(string $groupe): array
    {
        return array_map('strval', array_keys($this->faits[$groupe]['tels'] ?? []));
    }

    /** @return list<string> adresses, une par valeur */
    public function adresses(string $groupe): array
    {
        return array_map('strval', array_keys($this->faits[$groupe]['adresses'] ?? []));
    }

    /** Mise à l'écart ou demande d'effacement sur l'une des fiches. */
    public function ecartee(string $groupe): bool
    {
        return $this->faits[$groupe]['ecartee'] ?? false;
    }

    /** @param  list<string>  $valeurs */
    private function chercher(string $genre, array $valeurs): void
    {
        if ($genre === 'h') {
            // En deux lectures : l'index des empreintes ne couvre que les fiches hors corbeille.
            foreach (['deleted_at IS NULL', 'deleted_at IS NOT NULL'] as $etat) {
                $requete = $this->requete('contacts')->whereNotNull('email')->whereRaw($etat)
                    ->whereRaw('public.empreinte_adresse_sql(email::text) IN (' . implode(', ', array_fill(0, count($valeurs), '?')) . ')', $valeurs);
                foreach ($requete->get() as $ligne) {
                    $this->ranger('contacts', $ligne);
                }
            }

            return;
        }
        foreach (['contacts', 'personnes'] as $table) {
            $requete = $this->requete($table);
            match ($genre) {
                'c' => $requete->whereIn($table === 'contacts' ? 'id' : 'contact_id', array_map('intval', $valeurs)),
                'p' => $requete->whereIn('person_key', $valeurs),
                't' => $requete->whereRaw(self::CHIFFRES . ' = ANY(?::text[])', ['{' . implode(',', array_merge(...array_map(self::chiffres(...), $valeurs))) . '}']),
                default => $table === 'contacts' ? $requete->whereIn('email', $valeurs)
                    : $requete->where(static fn (Builder $q) => $q->whereIn('email', $valeurs)->orWhereIn('email_hash', array_map(ListeSuppression::empreinte(...), $valeurs))),
            };
            foreach ($requete->get() as $ligne) {
                $this->ranger($table, $ligne);
            }
        }
    }

    private function requete(string $table): Builder
    {
        $requete = DB::table($table)->where('workspace_id', $this->workspaceId)->select(['id', 'person_key', 'phone', 'email']);

        return $table === 'contacts'
            ? $requete->selectRaw("id AS contact_id, NULL AS email_hash, (metadata ->> 'mis_a_l_ecart_le' IS NOT NULL OR metadata ->> 'motif' IS NOT DISTINCT FROM ?) AS ecartee", [MiseAEcart::MOTIF_EFFACEMENT])
            : $requete->selectRaw('contact_id, email_hash, opposition_at IS NOT NULL AS ecartee');
    }

    /** @return array<string, list<array{string, stdClass}>> */
    private function lireIrregulieres(): array
    {
        $index = [];
        foreach (['contacts', 'personnes'] as $table) {
            foreach ($this->requete($table)->whereRaw(self::IRREGULIERE)->get() as $ligne) {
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
        if (trim((string) $l->phone) !== '') {
            $this->faits[$groupe]['tels'][(string) $l->phone] = true;
        }
        foreach (self::decouperAdresses((string) $l->email) as $adresse) {
            $this->faits[$groupe]['adresses'][$adresse] = true;
        }
        $this->faits[$groupe]['ecartee'] = $this->faits[$groupe]['ecartee'] || (bool) $l->ecartee;
    }

    /** @return array<string, string> clé => valeur à chercher, '' s'il n'y a rien à chercher */
    private static function cles(stdClass $l): array
    {
        $cles = $l->contact_id === null ? [] : ["c:{$l->contact_id}" => (string) $l->contact_id];
        if (trim((string) $l->person_key) !== '') {
            $cles["p:{$l->person_key}"] = (string) $l->person_key;
        }
        foreach (self::numeros((string) $l->phone) as $e164) {
            $cles["t:{$e164}"] = $e164;
        }
        foreach (self::decouperAdresses((string) $l->email) as $adresse) {
            foreach (FormesAdresse::variantes($adresse) as $forme) {
                $cles["e:{$forme}"] = $forme;
                $cles['h:' . ListeSuppression::empreinte($forme)] = ''; // déjà cherchée par l'adresse
            }
        }
        if ($l->email === null && $l->email_hash !== null) {
            // Une ligne `personnes` peut n'avoir gardé que l'empreinte de son adresse.
            $cles['h:' . trim((string) $l->email_hash)] = trim((string) $l->email_hash);
        }

        return $cles;
    }

    /** @return list<string> E.164 ; plusieurs quand le champ en porte plusieurs */
    private static function numeros(string $brut): array
    {
        $entier = NormaliseurTelephone::internationale($brut);
        $morceaux = $entier !== null ? [$entier] : (array) preg_split('/[^\d+\s.\-()\x{00A0}]+/u', $brut);

        return array_values(array_unique(array_filter(array_map(static fn (mixed $m): ?string => NormaliseurTelephone::internationale((string) $m), $morceaux))));
    }

    /** @return list<string> */
    private static function decouperAdresses(string $brut): array
    {
        $morceaux = (array) preg_split(substr_count($brut, '@') > 1 ? '~[\s\p{Z};,|/]+~u' : '~[;,|/]+~u', $brut);

        return array_values(array_filter(array_map(static fn (mixed $m): string => trim((string) $m), $morceaux), static fn (string $m): bool => str_contains($m, '@')));
    }

    /** @return list<string> les chiffres d'un numéro E.164 sous toutes ses écritures */
    private static function chiffres(string $e164): array
    {
        $national = NormaliseurTelephone::normaliser($e164);
        if ($national === null) {
            return [substr($e164, 1), '00' . substr($e164, 1)];
        }
        $abonne = substr($national, 1);
        $formes = [$national];
        foreach (array_unique(['33', substr($e164, 1, -9)]) as $indicatif) {
            array_push($formes, $indicatif . $abonne, "00{$indicatif}{$abonne}", "{$indicatif}0{$abonne}", "00{$indicatif}0{$abonne}");
        }

        return $formes;
    }

    private function noter(string $cle, string $valeur): void
    {
        if (! isset($this->parents[$cle])) {
            $this->parents[$cle] = $cle;
            $this->faits[$cle] = ['tels' => [], 'adresses' => [], 'ecartee' => false];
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
        $taille = fn (string $r): int => count($this->faits[$r]['tels']) + count($this->faits[$r]['adresses']);
        [$garde, $joint] = $taille($a) >= $taille($b) ? [$a, $b] : [$b, $a];
        $this->parents[$joint] = $garde;
        [$g, $j] = [$this->faits[$garde], $this->faits[$joint]];
        $this->faits[$garde] = ['tels' => $g['tels'] + $j['tels'], 'adresses' => $g['adresses'] + $j['adresses'], 'ecartee' => $g['ecartee'] || $j['ecartee']];
        unset($this->faits[$joint]);

        return $garde;
    }
}
