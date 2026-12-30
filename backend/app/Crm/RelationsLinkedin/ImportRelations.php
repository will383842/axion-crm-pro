<?php

namespace App\Crm\RelationsLinkedin;

use App\Support\AuditLogger;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Import des relations, sur le seul « oui » du propriétaire : l'empreinte du fichier et les comptes qu'il a vus.
 * Le contrôle est REJOUÉ sous verrou ; s'il ne rend pas les mêmes comptes, rien n'est écrit. Tout ou rien, par paquets
 * de 500. Aucun contact créé, aucune fiche modifiée, aucun envoi. Journal : des comptes seulement, aucun nom.
 *
 * @phpstan-import-type Ligne from ControleRelations
 */
final class ImportRelations
{
    public const PAQUET = 500;

    private const ETATS = ['nouvelle' => 'a_rattacher', 'douteuse' => 'a_trancher', 'deja_crm' => 'rattachee'];

    /**
     * Empreinte du fichier contrôlé : propre à l'espace et au propriétaire, non fabricable hors du serveur.
     *
     * @param  list<Ligne>  $lignes
     */
    public static function empreinte(string $workspaceId, string $utilisateurId, array $lignes): string
    {
        return hash_hmac('sha256', $workspaceId . '|' . $utilisateurId . '|' . json_encode($lignes, JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

    /**
     * @param  list<Ligne>  $lignes
     * @param  array<array-key, mixed>  $comptesVus
     * @return array{etat: 'fait', lot: string, ajoutees: int, reliees: int, comptes: array<string, int>}|array{etat: 'comptes_changes', controle: array<string, mixed>}
     */
    public function importer(string $workspaceId, string $utilisateurId, array $lignes, array $comptesVus): array
    {
        return WorkspaceContext::run($workspaceId, fn (): array => DB::transaction(function () use ($workspaceId, $utilisateurId, $lignes, $comptesVus): array {
            // Deux imports du même propriétaire ne se croisent pas : le second contrôle après le premier.
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ["relations-linkedin|{$workspaceId}|{$utilisateurId}"]);
            $controle = (new ControleRelations)->controler($workspaceId, $utilisateurId, $lignes);
            $vus = array_map(static fn (mixed $n): int => is_numeric($n) ? (int) $n : -1, $comptesVus);
            $comptes = $controle['comptes'];
            ksort($vus);
            ksort($comptes);
            if ($vus !== $comptes) {
                unset($controle['classes']);

                return ['etat' => 'comptes_changes', 'controle' => $controle];
            }

            $lot = (string) Str::uuid();
            $ecrites = ['a_rattacher' => 0, 'a_trancher' => 0, 'rattachee' => 0];
            $revues = [];
            $aEcrire = [];
            foreach ($controle['classes'] as $c) {
                if ($c['classe'] === 'deja_la') {
                    $revues[] = $c['empreinte'];
                }
                $etat = self::ETATS[$c['classe']] ?? null;
                if ($etat === null) {
                    continue;
                }
                $garde = $etat !== 'rattachee'; // rattachée : le nom est sur le contact
                $aEcrire[$etat][] = [
                    'workspace_id' => $workspaceId, 'utilisateur_id' => $utilisateurId, 'profil' => $c['cle'], 'profil_empreinte' => $c['empreinte'],
                    'prenom' => $garde && $c['prenom'] !== '' ? $c['prenom'] : null, 'nom' => $garde && $c['nom'] !== '' ? $c['nom'] : null,
                    'relation_le' => $c['relation_le'], 'etat' => $etat, 'contact_id' => $c['contact_id'], 'lot' => $lot,
                    'vue_le' => now(), 'created_at' => now(), 'updated_at' => now(),
                ];
            }
            foreach ($aEcrire as $etat => $rangs) {
                foreach (array_chunk($rangs, self::PAQUET) as $paquet) {
                    $ecrites[$etat] += DB::table('relations_linkedin')->insertOrIgnore($paquet);
                }
            }
            foreach (array_chunk($revues, self::PAQUET) as $paquet) {
                DB::table('relations_linkedin')->where('workspace_id', $workspaceId)->where('utilisateur_id', $utilisateurId)
                    ->whereIn('profil_empreinte', $paquet)->update(['vue_le' => now()]);
            }

            $ajoutees = $ecrites['a_rattacher'] + $ecrites['a_trancher'];
            // Un journal qui échoue annule la transaction sans le dire : on refuse alors tout l'import.
            $journalise = AuditLogger::log('relations_linkedin.importees', [
                'workspace_id' => $workspaceId, 'resource_type' => 'relations_linkedin', 'par' => $utilisateurId, 'lot' => $lot,
                'ajoutees' => $ajoutees, 'reliees' => $ecrites['rattachee'], 'comptes' => $controle['comptes'],
            ]);
            if (! $journalise) {
                throw new RuntimeException('Import des relations annulé : journal impossible à écrire.');
            }

            return ['etat' => 'fait', 'lot' => $lot, 'ajoutees' => $ajoutees, 'reliees' => $ecrites['rattachee'], 'comptes' => $controle['comptes']];
        }, 3));
    }
}
