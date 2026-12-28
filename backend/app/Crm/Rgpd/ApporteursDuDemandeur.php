<?php

namespace App\Crm\Rgpd;

use App\Crm\Console\ConsoleAccess;
use App\Crm\Ingest\EcartsReseauApporteur;
use App\Crm\Opposition\FormesAdresse;
use App\Crm\ReseauApporteurs\Etape;
use App\Crm\ReseauApporteurs\NomApporteurReseau;
use App\Support\WorkspaceContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Copie et effacement des données d'un apporteur (`reseau_apporteurs`), retrouvé par l'empreinte de son adresse : celle reçue du site, ou celle d'une
 * inscription à une campagne du réseau.
 *
 * L'effacement vide le prénom et le nom et GARDE l'empreinte, qui bloque tout envoi. Aucune ligne n'est supprimée ; l'étape et les dates du contrat restent.
 */
final class ApporteursDuDemandeur
{
    public const VIDE = ['a_verifier' => 0, 'lignes' => []];

    /**
     * Le réseau n'est pas l'espace où la demande est traitée. Un autre espace que le principal ne doit pas apprendre qu'une personne est apporteur.
     *
     * @param  ?string  $espace  null : tous (demande venue du site, ou commande)
     */
    public static function lisibleDepuis(?string $espace): bool
    {
        return $espace === null || in_array($espace, [ConsoleAccess::espacePrincipalId(), EcartsReseauApporteur::espace()], true);
    }

    /**
     * Ni l'empreinte ni la référence : elles ne lui apprennent rien. Deux noms à la même adresse : on ne sait pas qui demande, rien n'est montré.
     *
     * @return array{a_verifier: int, lignes: list<array<string, mixed>>}
     */
    public static function copie(string $email): array
    {
        return self::dansLeReseau(static function (string $espace) use ($email): array {
            $lignes = self::siennes($espace, $email)->orderBy('cree_le')->orderBy('id')
                ->select([...NomApporteurReseau::COLONNES, 'etape_le', 'type', 'statut', 'contrat_signe_le', 'contrat_fin_le', 'cree_le', 'derniere_synchro_le'])
                ->selectRaw(Etape::SQL . ' AS etape, cardinality(empreintes) AS adresses_bloquees')->get();
            $noms = $lignes->map(static fn ($l): string => mb_strtolower(trim("{$l->prenom} {$l->nom}")))->filter()->unique();

            return $noms->count() > 1 ? ['a_verifier' => $lignes->count(), 'lignes' => []]
                : ['a_verifier' => 0, 'lignes' => array_values($lignes->map(static fn ($l): array => (array) $l)->all())];
        }) ?? self::VIDE;
    }

    /**
     * À appeler dans la transaction de l'effacement. Au doute (adresse partagée), tous les noms à cette adresse sont vidés : la fiche garde sa référence.
     * `modifie_le` ne bouge pas : ce n'est pas une correction du CRM, la synchro suivante reste acceptée.
     *
     * @return int fiches nouvellement effacées
     */
    public static function effacer(string $email): int
    {
        return self::dansLeReseau(static fn (string $espace): int => self::siennes($espace, $email)->whereNull('efface_le')->update(NomApporteurReseau::vide() + [
            'efface_le' => now(),
            'empreintes' => DB::raw("CASE WHEN empreintes @> ARRAY['" . FormesAdresse::empreintesEnBase($email)[0] . "'] THEN empreintes ELSE array_append(empreintes, '" . FormesAdresse::empreintesEnBase($email)[0] . "') END"),
        ])) ?? 0;
    }

    private static function siennes(string $espace, string $email): Builder
    {
        $empreintes = '{' . implode(',', FormesAdresse::empreintesEnBase($email)) . '}';

        return DB::table('reseau_apporteurs')->where('workspace_id', $espace)->where(static fn (Builder $q): Builder => $q
            ->whereRaw('empreintes && ?::text[]', [$empreintes])
            ->orWhereRaw('id IN (SELECT i.reseau_apporteur_id FROM envoi_inscriptions i WHERE i.workspace_id = ? AND i.population = \'reseau\' AND i.empreinte_adresse = ANY(?::bpchar[]))', [$espace, $empreintes]));
    }

    /**
     * @template T
     *
     * @param  \Closure(string): T  $geste
     * @return T|null null : ni espace, ni colonnes (le code est servi avant que la migration soit jouée)
     */
    private static function dansLeReseau(\Closure $geste): mixed
    {
        $espace = EcartsReseauApporteur::espace();

        return $espace === null || ! Schema::hasColumn('reseau_apporteurs', 'efface_le') ? null : WorkspaceContext::run($espace, static fn (): mixed => $geste($espace));
    }
}
