<?php

namespace App\Crm\Rgpd;

use App\Crm\Console\ConsoleAccess;
use App\Crm\Ingest\EcartsReseauApporteur;
use App\Crm\Opposition\FormesAdresse;
use App\Crm\ReseauApporteurs\Etape;
use App\Crm\ReseauApporteurs\NomApporteurReseau;
use App\Crm\ReseauApporteurs\ReferencesApporteur;
use App\Support\WorkspaceContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Copie et effacement des données d'un apporteur (`reseau_apporteurs`), retrouvé par l'empreinte de son adresse : celle reçue du site, ou celle d'une
 * inscription à une campagne du réseau.
 *
 * L'effacement vide le prénom et le nom et GARDE l'empreinte, qui bloque tout envoi. Aucune ligne n'est supprimée ; l'étape et les dates du contrat restent.
 *
 * ADRESSE PARTAGÉE : plusieurs fiches, de noms différents ou dont une est sans nom. Rien ne dit laquelle est au demandeur : la copie ne montre rien,
 * l'effacement ne vide rien, et un humain regarde. Le nom de ces fiches ne bouge alors plus, sauf vidé par le site.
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
     * Ni l'empreinte ni la référence : elles n'apprennent rien à la personne.
     *
     * @return array{a_verifier: int, lignes: list<array<string, mixed>>}
     */
    public static function copie(string $email): array
    {
        return self::dansLeReseau(static function (string $espace) use ($email): array {
            $lignes = self::siennes($espace, $email)->orderBy('cree_le')->orderBy('id')
                ->select([...NomApporteurReseau::COLONNES, 'etape_le', 'type', 'statut', 'contrat_signe_le', 'contrat_fin_le', 'cree_le', 'derniere_synchro_le'])
                ->selectRaw(Etape::SQL . ' AS etape, cardinality(empreintes) AS adresses_bloquees')->get();

            return self::partagee($lignes) ? ['a_verifier' => $lignes->count(), 'lignes' => []]
                : ['a_verifier' => 0, 'lignes' => array_values($lignes->map(static fn (stdClass $l): array => (array) $l)->all())];
        }) ?? self::VIDE;
    }

    /**
     * Mis en file avec les réceptions : une adresse ajoutée au même instant est vue. `modifie_le` ne bouge pas : ce n'est pas une correction du CRM, la
     * synchro suivante reste acceptée.
     *
     * @return array{effaces: int, a_verifier: int, nouveaux: int} fiches effacées ; fiches qu'un humain doit départager, dont celles que rien ne signalait encore
     */
    public static function effacer(string $email): array
    {
        return self::dansLeReseau(static fn (string $espace): array => DB::transaction(static function () use ($espace, $email): array {
            ReferencesApporteur::verrouiller($espace);
            // L'adresse était peut-être déjà opposée : `opt_out` ne reçoit alors aucune ligne, et rien ne dirait l'effacement à un message du site arrivé plus tard.
            DB::table('reseau_effacements')->insertOrIgnore(array_map(
                static fn (string $e): array => ['workspace_id' => $espace, 'empreinte' => $e, 'efface_le' => now()],
                FormesAdresse::empreintesEnBase($email),
            ));
            $lignes = self::siennes($espace, $email)->lockForUpdate()->get(['id', 'efface_le', 'a_verifier_le', ...NomApporteurReseau::COLONNES]);
            $aVider = $lignes->whereNull('efface_le');
            $fiches = static fn (Collection $l): Builder => DB::table('reseau_apporteurs')->where('workspace_id', $espace)->whereIn('id', $l->pluck('id')->all());
            if ($aVider->isNotEmpty() && self::partagee($lignes)) {
                return ['effaces' => 0, 'a_verifier' => $lignes->count(), 'nouveaux' => $fiches($aVider)->whereNull('a_verifier_le')->update(['a_verifier_le' => now()])];
            }
            foreach ($aVider as $l) {
                ReferencesApporteur::bloquer($espace, (string) $l->id, [FormesAdresse::empreintesEnBase($email)[0]]);
            }

            return ['effaces' => $fiches($aVider)->update(NomApporteurReseau::vide() + ['efface_le' => now()]), 'a_verifier' => 0, 'nouveaux' => 0];
        })) ?? ['effaces' => 0, 'a_verifier' => 0, 'nouveaux' => 0];
    }

    /**
     * L'opérateur a regardé et clos la demande : ces fiches ne sont plus figées. Celles qui ont encore un nom le gardent.
     */
    public static function verifiees(string $email): void
    {
        self::dansLeReseau(static fn (string $espace): int => self::siennes($espace, $email)->whereNotNull('a_verifier_le')->update(['a_verifier_le' => null]));
    }

    /** @param  Collection<int, stdClass>  $lignes */
    private static function partagee(Collection $lignes): bool
    {
        $noms = $lignes->map(static fn (stdClass $l): string => mb_strtolower(trim("{$l->prenom} {$l->nom}")))->unique();

        return $lignes->count() > 1 && ($noms->count() > 1 || $noms->first() === '');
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

        return $espace === null || ! NomApporteurReseau::enBase() ? null : WorkspaceContext::run($espace, static fn (): mixed => $geste($espace));
    }
}
