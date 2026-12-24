<?php

namespace App\Console\Commands;

use App\Services\Audit\AuditHashChain;
use App\Services\Audit\EchecsJournal;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Diagnostic du journal des actions, en LECTURE SEULE (transaction `READ ONLY`). Un constat, pas un test : code 0 si la
 * base répond. La sortie ne porte que des nombres, des dates, des numéros de ligne et des types d'événement : jamais une
 * adresse, un nom, un chemin ni un identifiant d'espace ou de compte.
 */
class AuditDiagnostic extends Command
{
    protected $signature = 'audit:diagnostic';

    protected $description = 'Diagnostic en lecture seule du journal des actions (écritures, chaîne, cause probable)';

    public function handle(AuditHashChain $chaine): int
    {
        try {
            $lignes = DB::transaction(function () use ($chaine): array {
                DB::statement('SET TRANSACTION READ ONLY');

                return $this->constat($chaine);
            });
        } catch (Throwable $e) {
            // Pas de message : il pourrait citer l'hôte.
            $this->line('DIAGNOSTIC=impossible (' . class_basename($e) . ' ' . $e->getCode() . ')');

            return self::FAILURE;
        }

        foreach ($lignes as $cle => $valeur) {
            $this->line($cle . '=' . match (true) {
                is_bool($valeur) => $valeur ? 'oui' : 'non',
                $valeur === null => 'aucun',
                default => (string) $valeur,
            });
        }

        return self::SUCCESS;
    }

    /** @return array<string, scalar|null> */
    private function constat(AuditHashChain $chaine): array
    {
        $t = DB::selectOne(<<<'SQL'
            SELECT current_user AS role, row_security_active('audit_logs') AS cachees, count(*) AS n, max(id) AS max_id,
                   count(*) FILTER (WHERE workspace_id IS NULL) AS sans_espace,
                   count(*) FILTER (WHERE workspace_id IS NULL AND user_id IS NOT NULL) AS sans_espace_auteur,
                   min(created_at) AS premiere, max(created_at) AS derniere,
                   max(created_at) FILTER (WHERE workspace_id IS NOT NULL) AS derniere_avec,
                   max(created_at) FILTER (WHERE workspace_id IS NULL) AS derniere_sans
            FROM audit_logs
        SQL);
        $suite = (int) DB::scalar('SELECT last_value FROM audit_logs_id_seq');
        $bilan = $chaine->controler();
        $echecs = EchecsJournal::bilan();
        $premier = $bilan['premier_maillon'];
        $enRetard = $suite < (int) $t->max_id;

        $sortie = [
            'ROLE' => $t->role, 'LIGNES_CACHEES_PAR_UNE_REGLE' => (bool) $t->cachees, 'LIGNES' => $t->n,
            'LIGNES_SANS_ESPACE' => $t->sans_espace, 'LIGNES_SANS_ESPACE_AVEC_AUTEUR' => $t->sans_espace_auteur,
            'PREMIERE_ECRITURE' => $t->premiere, 'DERNIERE_ECRITURE' => $t->derniere,
            'DERNIERE_ECRITURE_AVEC_ESPACE' => $t->derniere_avec, 'DERNIERE_ECRITURE_SANS_ESPACE' => $t->derniere_sans,
        ];
        foreach (DB::table('audit_logs')->selectRaw('event_type, max(created_at) AS le')->groupBy('event_type')->orderByRaw('2 DESC')->limit(60)->get() as $type) {
            $sortie['DERNIERE_ECRITURE[' . $type->event_type . ']'] = $type->le;
        }

        return $sortie + [
            'NUMEROTATION_EN_RETARD' => $enRetard,
            'ECHECS_ECRITURE_7J' => $echecs['echecs_7j'] ?? 'illisible', 'DERNIER_ECHEC' => $echecs['dernier_echec_le'], 'CAUSE_DERNIER_ECHEC' => $echecs['cause'],
            'ETAT' => $bilan['etat'], 'LIENS_ROMPUS' => $bilan['liens_rompus'], 'CONTENUS_ROMPUS' => $bilan['contenus_rompus'],
            'NON_PROUVEES' => $bilan['non_verifiables'], 'REPERES' => $bilan['reperes'],
            'PREMIER_MAILLON' => $premier === null ? null : "n° {$premier['id']} du {$premier['date']} ({$premier['nature']})",
            'CAUSE_PROBABLE' => match (true) {
                $bilan['etat'] === 'intacte' => null,
                $bilan['etat'] !== 'rompue' => $bilan['raison'],
                $enRetard => 'numérotation repartie en arrière : les nouvelles lignes ne sont plus à la suite (à confirmer)',
                $bilan['cle_probable'] => 'secret de la chaîne changé après les premières lignes, ou début du journal modifié',
                $premier !== null && $premier['nature'] === 'repere' => 'une ligne d’avant ce repère a changé, manque ou a été insérée depuis qu’il est posé',
                $premier !== null && $premier['nature'] === 'lien' => 'ligne manquante, insérée ou écrite hors du service à cet endroit',
                default => 'contenu de la ligne différent de celui qui a été écrit',
            },
        ];
    }
}
