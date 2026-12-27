<?php

namespace App\Crm\Joignabilite;

use App\Crm\Opposition\FormesAdresse;
use App\Crm\Rgpd\EffacementCoordonneesFiches;
use App\Envoi\Imap\AdresseParEmpreinteCrm;
use App\Jobs\RecalculerJoignabiliteJob;
use App\Support\LinkedinSlug;
use Closure;
use Illuminate\Database\Query\Builder;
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
    public static function empreinte(string $espace, string $empreinte): void
    {
        self::demander('empreintes', [$empreinte], $espace);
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
     * Les entreprises de ces personnes, qui viennent d'entrer à la corbeille ou d'en sortir.
     *
     * @param  array<mixed>  $contacts
     */
    public static function fichesDesContacts(array $contacts): void
    {
        foreach (DB::table('contacts')->whereIn('id', $contacts)->whereRaw('(deleted_at IS NULL OR deleted_at IS NOT NULL)')->whereNotNull('company_id')
            ->get(['workspace_id', 'company_id'])->groupBy('workspace_id') as $espace => $lignes) {
            self::fiches($lignes->pluck('company_id')->map(intval(...))->all(), (string) $espace);
        }
    }

    /** @param  array<string>  $valeurs */
    private static function demander(string $genre, array $valeurs, ?string $espace = null): void
    {
        $valeurs = array_values(array_unique(array_filter($valeurs, static fn (string $v): bool => trim($v) !== '')));
        if ($valeurs === []) {
            return;
        }
        DB::afterCommit(static function () use ($genre, $valeurs, $espace): void {
            try {
                foreach ($espace === null ? EffacementCoordonneesFiches::espaces() : [$espace] as $ws) {
                    foreach (array_chunk($valeurs, 500) as $lot) {
                        dispatch((new RecalculerJoignabiliteJob($genre, $lot))->pourEspace($ws));
                    }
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
            'fiches' => $valeurs,
            'sirens' => DB::table('companies')->where('workspace_id', $ws)->whereIn('siren', $valeurs)->whereNull('deleted_at')->pluck('id')->all(),
            'adresses' => self::porteuses($ws, $valeurs),
            'empreintes' => [
                ...self::porteuses($ws, [...array_values(AdresseParEmpreinteCrm::trouverLot($ws, $valeurs)),
                    ...DB::table('personnes')->where('workspace_id', $ws)->whereIn('email_hash', $valeurs)->whereNotNull('email')->pluck('email')->all()]),
                ...DB::table('envoi_inscriptions')->where('workspace_id', $ws)->whereIn('empreinte_adresse', $valeurs)->distinct()->pluck('entreprise_id')->all(),
            ],
            // Deux gestes humains et rares, sans index possible : une lecture de la table, dans la file, jamais pendant le geste.
            'domaines' => self::parMotif($ws, 'email', 'email_generic', array_merge([], ...array_map(static fn (string $d): array => ["%@{$d}", "%.{$d}"], $valeurs))),
            'profils' => self::parMotif(
                $ws,
                'linkedin_url',
                null,
                array_map(static fn (string $s): string => '%' . addcslashes($s, '%_\\') . '%', $valeurs),
                static fn (string $lien): bool => in_array(LinkedinSlug::normalize($lien), $valeurs, true),
            ),
            default => throw new \LogicException('Genre inconnu : ' . $genre),
        };

        return array_values(array_unique(array_map(intval(...), $ids)));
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
     * @param  list<string>  $motifs
     * @param  (Closure(string): bool)|null  $garder
     * @return list<int>
     */
    private static function parMotif(string $ws, string $contact, ?string $entreprise, array $motifs, ?Closure $garder = null): array
    {
        $lire = static fn (Builder $q, string $colonne, string $id): array => $q->where('workspace_id', $ws)
            ->whereRaw("{$colonne}::text ILIKE ANY(ARRAY[" . implode(', ', array_fill(0, count($motifs), '?')) . ']::text[])', $motifs)
            ->whereNotNull($id)->get([$id . ' as id', $colonne . ' as valeur'])
            ->filter(static fn (\stdClass $l): bool => $garder === null || $garder((string) $l->valeur))->pluck('id')->map(intval(...))->all();

        return array_values([...$lire(DB::table('contacts')->whereNull('deleted_at'), $contact, 'company_id'), ...($entreprise === null ? [] : $lire(DB::table('companies')->whereNull('deleted_at'), $entreprise, 'id'))]);
    }
}
