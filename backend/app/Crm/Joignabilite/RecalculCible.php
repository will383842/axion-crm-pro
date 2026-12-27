<?php

namespace App\Crm\Joignabilite;

use App\Crm\Opposition\FormesAdresse;
use App\Envoi\Imap\AdresseParEmpreinteCrm;
use App\Jobs\RecalculerJoignabiliteJob;
use App\Support\LinkedinSlug;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * L'ÉTAT ENREGISTRÉ SUIT LE GESTE : une opposition, sa levée, une mise à la corbeille ou une restauration recalcule la joignabilité des seules
 * entreprises concernées, par le calcul de `crm:joignabilite:calculer` ({@see Joignabilite::recalculerSeules()}).
 *
 * Le calcul part par la file existante, APRÈS la validation du geste : annulé, rien ne part ; file injoignable ou calcul en échec, le geste reste
 * acquis (la fiche et la liste relisent les oppositions, et la commande reste le rattrapage). La charge porte des adresses : elle est chiffrée.
 */
final class RecalculCible
{
    /** Les blancs que {@see FormesAdresse} ignore, pour `translate`. */
    private const BLANCS = "E' \\t\\n\\r\\x0B\\f\\u00A0\\u2007\\u202F\\u200B\\u200C\\u200D\\u2060\\uFEFF'";

    /**
     * Une adresse opposée l'est dans chaque espace.
     *
     * @param  array<string>  $adresses
     */
    public static function adresses(array $adresses): void
    {
        self::demander('adresses', $adresses);
    }

    /** L'adresse n'est connue que par son empreinte (lien de désinscription). */
    public static function empreinte(string $empreinte): void
    {
        self::empreintes([$empreinte]);
    }

    /**
     * Comme {@see adresses()}, dans chaque espace. Celui qui retrouve l'adresse la redemande partout, en clair : une entreprise d'un autre espace
     * peut ne la porter qu'en adresse générale, que l'empreinte ne trouve pas.
     *
     * @param  array<string>  $empreintes
     */
    public static function empreintes(array $empreintes): void
    {
        self::demander('empreintes', $empreintes);
    }

    /** @param  array<string>  $sirens */
    public static function sirens(array $sirens, ?string $espace = null): void
    {
        self::demander('sirens', $sirens, $espace);
    }

    /** @param  array<string>  $domaines */
    public static function domaines(array $domaines, string $espace): void
    {
        self::demander('domaines', $domaines, $espace);
    }

    /** Un profil LinkedIn, déjà normalisé. */
    public static function profil(string $slug, string $espace): void
    {
        self::demander('profils', [$slug], $espace);
    }

    /** @param  array<int>  $ids  entreprises */
    public static function fiches(array $ids, string $espace): void
    {
        self::demander('fiches', array_map(strval(...), $ids), $espace);
    }

    /**
     * Les entreprises de ces personnes, qui viennent d'entrer à la corbeille ou d'en sortir. Dans le contexte de leur espace.
     *
     * @param  array<mixed>  $contacts
     */
    public static function fichesDesContacts(array $contacts): void
    {
        self::demander('contacts', array_map(strval(...), $contacts), WorkspaceContext::current());
    }

    /**
     * Les entreprises qui portent l'adresse de ces `personnes`, mises à l'écart dans l'espace du contexte.
     *
     * @param  array<mixed>  $personnes
     */
    public static function personnes(array $personnes): void
    {
        self::demander('personnes', array_map(strval(...), $personnes), WorkspaceContext::current());
    }

    /**
     * Rien n'est lu ici : une lecture en échec annulerait le geste. La tâche cherche, après lui. Sans espace : dans chacun.
     *
     * @param  array<string>  $valeurs
     */
    private static function demander(string $genre, array $valeurs, ?string $espace = null): void
    {
        $valeurs = array_values(array_unique(array_filter($valeurs, static fn (string $v): bool => trim($v) !== '')));
        if ($valeurs === []) {
            return;
        }
        DB::afterCommit(static function () use ($genre, $valeurs, $espace): void {
            try {
                // Les domaines d'un import (5 000 lignes au plus) partent ensemble : chaque tâche lit les tables en entier.
                foreach (array_chunk($valeurs, $genre === 'domaines' ? 5000 : 500) as $lot) {
                    dispatch((new RecalculerJoignabiliteJob($genre, $lot))->pourEspace($espace));
                }
            } catch (Throwable $e) {
                // Jamais au prix du geste. La classe seule : le message peut citer une adresse.
                Log::warning('Joignabilité : recalcul non lancé, `crm:joignabilite:calculer` le rattrapera', ['genre' => $genre, 'exception' => $e::class]);
            }
        });
    }

    /**
     * Les entreprises vivantes que ces valeurs désignent dans l'espace du contexte.
     *
     * @param  list<string>  $valeurs
     * @return list<int>
     */
    public static function trouver(string $ws, string $genre, array $valeurs): array
    {
        $ids = match ($genre) {
            RecalculerJoignabiliteJob::DEJA_TROUVEES => $valeurs,
            'fiches' => self::avecLesMemesAdresses($ws, $valeurs),
            'contacts' => self::avecLesMemesAdresses($ws, DB::table('contacts')->where('workspace_id', $ws)->whereIn('id', $valeurs)
                ->whereRaw('(deleted_at IS NULL OR deleted_at IS NOT NULL)')->whereNotNull('company_id')->pluck('company_id')->all()),
            'sirens' => self::avecLesMemesAdresses($ws, DB::table('companies')->where('workspace_id', $ws)->whereIn('siren', $valeurs)->whereNull('deleted_at')->pluck('id')->all()),
            'adresses' => self::porteuses($ws, $valeurs),
            'personnes' => self::porteuses($ws, DB::table('personnes')->where('workspace_id', $ws)->whereIn('id', $valeurs)->whereNotNull('email')->pluck('email')->all()),
            'empreintes' => self::auxEmpreintes($ws, $valeurs),
            'domaines' => self::auxDomaines($ws, $valeurs),
            'profils' => self::avecLesMemesAdresses($ws, self::auxProfils($ws, $valeurs)),
            default => throw new \LogicException('Genre inconnu : ' . $genre),
        };

        return array_values(array_unique(array_map(intval(...), $ids)));
    }

    /**
     * Les adresses retrouvées ici repartent par {@see adresses()} ; rendues tout de suite, les seules inscriptions d'envoi.
     *
     * @param  list<string>  $empreintes
     * @return array<mixed>
     */
    private static function auxEmpreintes(string $ws, array $empreintes): array
    {
        // UNE lecture des contacts pour tout le lot : sous la RLS, l'index des empreintes ne sert pas, et chaque recherche relit la table.
        $contacts = DB::table('contacts')->where('workspace_id', $ws)->whereNull('deleted_at')->whereNotNull('email')
            ->whereRaw(AdresseParEmpreinteCrm::EXPRESSION_SQL . ' = ANY(?::text[])', ['{' . implode(',', $empreintes) . '}'])->pluck('email')
            ->map(strval(...))->filter(static fn (string $e): bool => in_array(ListeSuppression::empreinte($e), $empreintes, true))->all(); // la fonction PHP fait foi
        self::adresses(array_map(strval(...), [...$contacts,
            ...DB::table('personnes')->where('workspace_id', $ws)->whereIn('email_hash', $empreintes)->whereNotNull('email')->pluck('email')->all()]));

        return DB::table('envoi_inscriptions')->where('workspace_id', $ws)->whereIn('empreinte_adresse', $empreintes)->distinct()->pluck('entreprise_id')->all();
    }

    /**
     * @param  array<mixed>  $adresses
     * @return list<int>
     */
    private static function porteuses(string $ws, array $adresses): array
    {
        $lues = self::lignesAuxAdresses($ws, array_values(array_map(strval(...), $adresses)));

        return array_values([...$lues['companies'], ...array_map(intval(...), DB::table('contacts')->where('workspace_id', $ws)->whereIntegerInRaw('id', $lues['contacts'])->whereNull('deleted_at')->pluck('company_id')->all())]);
    }

    /**
     * Les lignes qui portent ces adresses, alias compris (jamais moins que l'égalité stricte), par l'index que la RLS interdit à une requête ordinaire.
     *
     * @param  list<string>  $adresses
     * @return array{contacts: list<int>, companies: list<int>}
     */
    public static function lignesAuxAdresses(string $ws, array $adresses): array
    {
        $lues = ['contacts' => [], 'companies' => []];
        $formes = array_values(array_unique(array_merge([], ...array_map(FormesAdresse::sansAlias(...), $adresses))));
        foreach (array_chunk($formes, 1000) as $lot) {
            $places = implode(', ', array_fill(0, count($lot), '?'));
            foreach (DB::select("SELECT genre, id FROM public.fiches_a_l_adresse(?::uuid, ARRAY[{$places}]::text[])", [$ws, ...$lot]) as $l) {
                $lues[$l->genre === 'companies' ? 'companies' : 'contacts'][] = (int) $l->id;
            }
        }

        return $lues;
    }

    /**
     * Ces fiches d'abord, puis celles qui partagent une de leurs adresses : son état est le même partout ({@see Joignabilite::etatsAdresses()}). Corbeille
     * comprise pour les adresses : celle qu'une personne retirée condamnait change aussi d'état chez les autres.
     *
     * @param  array<mixed>  $fiches
     * @return list<int>
     */
    private static function avecLesMemesAdresses(string $ws, array $fiches): array
    {
        $fiches = array_values(array_unique(array_map(intval(...), $fiches)));
        $adresses = static fn (string $table, string $cle, string $colonne): array => DB::table($table)->where('workspace_id', $ws)->whereIntegerInRaw($cle, $fiches)
            ->whereRaw('(deleted_at IS NULL OR deleted_at IS NOT NULL)')->pluck($colonne)->filter()->unique()->all(); // vides retirés ici : dans la requête, l'index des adresses serait lu en entier
        $autres = array_values(array_unique(array_diff(self::porteuses($ws, [...$adresses('companies', 'id', 'email_generic'), ...$adresses('contacts', 'company_id', 'email')]), $fiches)));
        if (count($autres) > Joignabilite::EXTENSION_MAX) {
            Log::warning(
                'Joignabilité : recalcul des autres fiches à la même adresse plafonné, `crm:joignabilite:calculer` fera le reste',
                ['fiches' => count($fiches), 'autres' => count($autres), 'plafond' => Joignabilite::EXTENSION_MAX],
            );
            sort($autres);
        }

        return [...$fiches, ...array_slice($autres, 0, Joignabilite::EXTENSION_MAX)];
    }

    /**
     * Un import en porte des centaines : le domaine de chaque adresse, puis ses parents, sont comparés par égalité à toute la liste, en une lecture par
     * table (aucun index possible sous la RLS). Mêmes écritures que le registre ({@see FormesAdresse::domaines()}) : accents, blancs, point final.
     *
     * @param  list<string>  $domaines
     * @return list<int>
     */
    private static function auxDomaines(string $ws, array $domaines): array
    {
        $cherches = []; // nombre de parties => domaines
        foreach ($domaines as $d) {
            foreach (FormesAdresse::domaines('x@' . $d) as $forme) {
                $cherches[substr_count($forme, '.') + 1][] = $forme;
            }
        }
        $conditions = [];
        foreach (array_keys($cherches) as $parties) {
            $conditions[] = implode(" || '.' || ", array_map(static fn (int $n): string => "split_part(domaine, '.', -{$n})", range($parties, 1))) . ' = ANY(?::text[])';
        }
        $listes = array_map(static fn (array $l): string => '{"' . implode('","', $l) . '"}', array_values($cherches));
        $lire = static fn (string $table, string $colonne, string $id): array => $conditions === [] ? [] : array_column(DB::select(
            "SELECT DISTINCT fiche FROM (SELECT {$id} AS fiche, rtrim(translate(lower(split_part({$colonne}::text, '@', -1)), " . self::BLANCS . ", ''), '.') AS domaine
              FROM {$table} WHERE workspace_id = ? AND deleted_at IS NULL AND {$colonne} IS NOT NULL AND {$id} IS NOT NULL) l WHERE " . implode(' OR ', $conditions),
            [$ws, ...$listes],
        ), 'fiche');

        return array_map(intval(...), [...$lire('contacts', 'email', 'company_id'), ...$lire('companies', 'email_generic', 'id')]);
    }

    /**
     * Un profil à la fois, opposé à la main : une lecture de la table.
     *
     * @param  list<string>  $slugs
     * @return list<int>
     */
    private static function auxProfils(string $ws, array $slugs): array
    {
        $motifs = array_map(static fn (string $s): string => '%' . addcslashes($s, '%_\\') . '%', $slugs);

        return array_values(DB::table('contacts')->where('workspace_id', $ws)->whereNull('deleted_at')->whereNotNull('company_id')
            ->whereRaw('linkedin_url::text ILIKE ANY(ARRAY[' . implode(', ', array_fill(0, count($motifs), '?')) . ']::text[])', $motifs)
            ->get(['company_id', 'linkedin_url'])->filter(static fn (\stdClass $l): bool => in_array(LinkedinSlug::normalize((string) $l->linkedin_url), $slugs, true))
            ->pluck('company_id')->map(intval(...))->all());
    }
}
