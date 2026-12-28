<?php

namespace App\Crm\Propositions;

use App\Crm\Collecte\NumeroOppose;
use App\Crm\Doublons\FusionFiches;
use App\Crm\Opposition\StatutOpposition;
use App\Crm\Telephone\NormaliseurTelephone;
use App\Crm\Telephone\NumerosDuChamp;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * « Cette coordonnée, qu'on s'apprête à écrire sur une fiche, est-elle opposée ? » (V3-15, V3-16). LECTURE SEULE.
 *
 * Même réponse au relevé (`crm:entreprises:telephone-site-verifie`) et à l'acceptation d'une proposition (`Propositions::decider`) : une
 * opposition arrivée entre les deux compte.
 */
final class ValeurOpposee
{
    /** `contacts.metadata` : ce contact refuse les appels, ou s'est opposé à la presse. */
    public const CONTACT_REFUSE = "COALESCE(metadata ->> 'telephone_ecarte_le', metadata ->> 'opposition_presse_le') IS NOT NULL";

    /**
     * Ceux de ces numéros qui sont opposés : `NumeroOppose` (opt_out toutes portées, registres), ou portés par un contact de l'entreprise
     * qui refuse les appels (`EcartTelephone`) ou s'est opposé à la presse (`LienJournalisteContact`), y compris un homonyme resté sur une
     * fiche qu'elle a absorbée. Tous, si l'organisation est opposée.
     *
     * @param  list<string>  $numeros
     * @param  string|null  $siren  celui de l'entreprise à qui le numéro serait rattaché
     * @return list<string>
     *
     * @throws RuntimeException clé d'empreinte absente : on ne sait pas, jamais « non opposé »
     */
    public static function telephones(string $workspaceId, ?int $companyId, array $numeros, ?string $siren): array
    {
        $opposes = NumeroOppose::lesquels($workspaceId, $numeros); // d'abord : sans clé d'empreinte, l'exception l'emporte
        if (self::organisation($workspaceId, $siren)) {
            return $numeros;
        }

        return $companyId === null || $numeros === [] ? $opposes
            : array_values(array_unique([...$opposes, ...self::refusesParContacts($workspaceId, [$companyId], $numeros)]));
    }

    /**
     * Pour une page d'écran : les clés des lignes dont le numéro, ou l'un des numéros du champ, est opposé : au registre, par un contact de
     * l'entreprise, ou parce que l'entreprise l'est par son seul SIREN. Comme à l'acceptation. Un nombre fixe de lectures.
     * Registre illisible (clé absente) : toutes, on ne sait pas.
     *
     * @param  array<string, array{entreprise: ?int, numero: string}>  $lignes
     * @return list<string>
     */
    public static function lignesOpposees(string $workspaceId, array $lignes): array
    {
        if ($lignes === []) {
            return [];
        }
        // Le champ entier aussi : illisible, il ne se sépare pas.
        $numeros = array_map(static fn (array $l): array => array_values(array_unique([$l['numero'], ...NumerosDuChamp::separes($l['numero'])])), $lignes);
        try {
            $opposes = NumeroOppose::lesquels($workspaceId, array_values(array_unique(array_merge(...array_values($numeros)))));
        } catch (QueryException $e) {
            throw $e;
        } catch (RuntimeException) {
            return array_keys($lignes);
        }
        $entreprises = array_values(array_unique(array_filter(array_column($lignes, 'entreprise'))));
        $refus = self::refusesParFiche($workspaceId, $entreprises);
        // Corbeille comprise, exprès : une opposition n'expire pas.
        $sirens = $entreprises === [] ? [] : DB::table('companies')->where('workspace_id', $workspaceId)->whereIn('id', $entreprises)->whereNotNull('siren')
            ->whereRaw('(deleted_at IS NULL OR deleted_at IS NOT NULL)')->pluck('siren', 'id')->all();
        $organisations = $sirens === [] ? [] : array_filter((new StatutOpposition)->pourLignes($workspaceId, array_map(static fn (string $s): array => ['email' => null, 'siren' => $s], $sirens)), static fn (array $s): bool => $s['opposee']);

        return array_keys(array_filter($lignes, static fn (array $l, string $cle): bool => isset($organisations[(int) $l['entreprise']]) || array_filter(
            $numeros[$cle],
            static fn (string $n): bool => in_array($n, $opposes, true) || isset($refus[(int) $l['entreprise']][(string) NormaliseurTelephone::normaliser($n)]),
        ) !== [], ARRAY_FILTER_USE_BOTH));
    }

    /**
     * Ceux de ces numéros que refuse un contact de l'une de ces fiches ({@see self::refusesParFiche()}).
     *
     * @param  list<int>  $companyIds
     * @param  list<string>  $numeros
     * @return list<string>
     */
    public static function refusesParContacts(string $workspaceId, array $companyIds, array $numeros): array
    {
        $refus = $numeros === [] ? [] : array_replace([], ...array_values(self::refusesParFiche($workspaceId, $companyIds)));

        return array_values(array_filter($numeros, static fn (string $n): bool => isset($refus[(string) NormaliseurTelephone::normaliser($n)])));
    }

    /**
     * Pour les paquets, qui lisent déjà `NumeroOppose` en une fois : les fiches dont l'un des numéros est refusé par un contact. Un nombre fixe de lectures.
     *
     * @param  array<int, list<string|null>>  $numeros  par fiche
     * @return array<int, true>
     */
    public static function fichesRefusees(string $workspaceId, array $numeros): array
    {
        $numeros = array_filter(array_map(static fn (array $portes): array => array_filter(array_map(
            static fn (?string $n): ?string => $n === null ? null : NormaliseurTelephone::normaliser($n),
            $portes,
        )), $numeros));
        $refus = self::refusesParFiche($workspaceId, array_keys($numeros));

        return array_map(static fn (): bool => true, array_filter($numeros, static fn (array $portes, int $id): bool => array_intersect_key(array_flip($portes), $refus[$id] ?? []) !== [], ARRAY_FILTER_USE_BOTH));
    }

    /**
     * Les numéros refusés, par fiche. Comptent les contacts de la fiche et des fiches qu'elle a absorbées (fusions en cours, en chaîne), ceux qu'une
     * annulation n'a pas pu leur rendre, et tous leurs homonymes connus par une fusion, même annulée : que l'un refuse les appels ou se soit opposé
     * à la presse, les numéros de tous sont refusés. Au doute on ferme un NUMÉRO, on ne marque personne.
     *
     * @param  list<int>  $companyIds
     * @return array<int, array<string, true>> fiche → numéros normalisés
     */
    private static function refusesParFiche(string $workspaceId, array $companyIds): array
    {
        if ($companyIds === []) {
            return [];
        }
        $liste = static fn (array $ids): string => '{' . implode(',', $ids) . '}';
        $liens = static fn (mixed $json): array => array_map('intval', (array) json_decode((string) $json, true));
        $chaine = DB::select(
            'WITH RECURSIVE ch(racine, fiche) AS (SELECT f, f FROM unnest(?::bigint[]) f
                UNION SELECT ch.racine, ff.absorbee_id FROM fusions_fiches ff JOIN ch ON ff.garde_id = ch.fiche WHERE ff.workspace_id = ? AND ff.annulee_at IS NULL)
             SELECT racine, fiche FROM ch',
            [$liste($companyIds), $workspaceId],
        );
        $fiches = $liste(array_unique(array_column($chaine, 'fiche')));

        // Corbeille COMPRISE (deleted_at ignoré exprès) : un refus reste un refus. Les contacts sans numéro sont écartés APRÈS la lecture :
        // demandé à Postgres, « phone non nul » lui ferait lire en entier l'index des numéros au lieu de chercher par fiche.
        $contacts = $deFiche = [];
        $lire = static function (string $condition, string $ids) use ($workspaceId, $liens, &$contacts): array {
            $lus = DB::select('SELECT id, company_id, phone, ' . self::CONTACT_REFUSE . " AS refuse, metadata ->> '" . FusionFiches::CLE_HOMONYMES . "' AS homonymes
                FROM contacts WHERE workspace_id = ? AND {$condition}", [$workspaceId, $ids]);
            foreach ($lus as $c) {
                $contacts[(int) $c->id] = ['numero' => NormaliseurTelephone::normaliser((string) $c->phone), 'refuse' => (bool) $c->refuse, 'liens' => $liens($c->homonymes)];
            }

            return $lus;
        };
        foreach ($lire('company_id = ANY(?::bigint[]) AND (' . self::CONTACT_REFUSE . " OR metadata -> '" . FusionFiches::CLE_HOMONYMES . "' IS NOT NULL)", $fiches) as $c) {
            $deFiche[(int) $c->company_id][] = (int) $c->id;
        }
        foreach (DB::select("SELECT id, metadata ->> '" . FusionFiches::CLE_NON_RENDUS . "' AS partis FROM companies WHERE workspace_id = ? AND id = ANY(?::bigint[])
            AND metadata -> '" . FusionFiches::CLE_NON_RENDUS . "' IS NOT NULL", [$workspaceId, $fiches]) as $f) {
            $deFiche[(int) $f->id] = [...$deFiche[(int) $f->id] ?? [], ...$liens($f->partis)];
        }
        // De proche en proche ; un contact effacé depuis est noté vide, pour ne pas être redemandé.
        while (($manquants = array_diff(array_unique(array_merge([], ...array_values($deFiche), ...array_column($contacts, 'liens'))), array_keys($contacts))) !== []) {
            $contacts += array_fill_keys($manquants, ['numero' => null, 'refuse' => false, 'liens' => []]);
            $lire('id = ANY(?::bigint[])', $liste($manquants));
        }

        $refus = $duGroupe = []; // contact → numéros que son groupe refuse, calculés une fois par groupe
        foreach ($chaine as $l) {
            foreach ($deFiche[(int) $l->fiche] ?? [] as $contact) {
                if (! isset($duGroupe[$contact])) {
                    $groupe = [$contact => true];
                    for ($aVoir = [$contact]; $aVoir !== [];) {
                        $nouveaux = array_diff_key(array_flip($contacts[array_pop($aVoir)]['liens']), $groupe);
                        $groupe += $nouveaux;
                        $aVoir = [...$aVoir, ...array_keys($nouveaux)];
                    }
                    $membres = array_intersect_key($contacts, $groupe);
                    $duGroupe += array_fill_keys(array_keys($groupe), in_array(true, array_column($membres, 'refuse'), true)
                        ? array_fill_keys(array_filter(array_column($membres, 'numero')), true) : []);
                }
                if ($duGroupe[$contact] !== []) {
                    $refus[(int) $l->racine] = ($refus[(int) $l->racine] ?? []) + $duGroupe[$contact];
                }
            }
        }

        return $refus;
    }

    /** L'adresse (sous n'importe laquelle de ses formes), son domaine ou l'organisation (`$siren`) sont-ils opposés (`StatutOpposition`) ? */
    public static function email(string $workspaceId, string $email, ?string $siren): bool
    {
        return (new StatutOpposition)->pourLignes($workspaceId, [['email' => $email, 'siren' => $siren]])[0]['opposee'];
    }

    /** L'organisation est-elle opposée par son seul SIREN ? Alors aucune de ses coordonnées (téléphone, adresse, site) n'est relevée, proposée ni acceptée. */
    public static function organisation(string $workspaceId, ?string $siren): bool
    {
        return $siren !== null && (new StatutOpposition)->pourLignes($workspaceId, [['email' => null, 'siren' => $siren]])[0]['opposee'];
    }
}
