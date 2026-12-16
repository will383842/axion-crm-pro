<?php

namespace App\Crm\Collecte;

use App\Services\Audit\AuditHashChain;
use Illuminate\Support\Facades\DB;

/**
 * V1-40 — RÉGLAGES PAR SITE (remplace le `PorteJuridique` prévu).
 *
 * Lit et modifie les réglages d'une ligne `collecte_sites` (table V1-35, déjà migrée).
 *
 *   - Aucun verdict « rouge » : un site n'est jamais refusé en bloc. Une valeur hors
 *     bornes rend `invalide` avec le motif PAR CHAMP ; rien n'est écrit dans ce cas.
 *   - robots.txt respecté par défaut (`respect_robots = true`, défaut SQL et `DEFAUTS`).
 *   - Tout changement réel écrit, dans la MÊME transaction, une ligne `audit_logs`
 *     (chaîne de hachage) avec l'avant et l'après de chaque champ modifié. Si l'audit
 *     échoue, le changement est annulé.
 *
 * NON FAIT (colonnes/tables absentes, aucune migration autorisée dans ce lot) :
 *   - `decision_ref` (citation des décisions D1/D2 du 09/12) : absent de `collecte_sites` ;
 *   - journal de décision et journal PAR SITE : aucune table. Voir la description de la PR.
 */
final class ReglagesSite
{
    public const STATUTS = ['brouillon', 'essai', 'actif', 'en_pause', 'archive'];

    /** Défauts d'un site neuf (miroir des DEFAULT SQL de V1-35). */
    public const DEFAUTS = [
        'statut' => 'brouillon',
        'clic_autorise' => false,
        'respect_robots' => true,
        'plafond_jour' => null,
        'plafond_passage' => 2000,
        'delai_ms' => 3000,
        'concurrence' => 1,
        'plage_horaire' => '09:00-19:00',
        'jours' => [1, 2, 3, 4, 5],
    ];

    /** Seules colonnes modifiables ici (les colonnes calculées et l'identité ne le sont jamais). */
    public const MODIFIABLES = [
        'nom', 'reseau', 'statut', 'secteur_defaut', 'cible_defaut', 'qualite_defaut', 'clic_autorise', 'respect_robots',
        'plafond_jour', 'plafond_passage', 'delai_ms', 'concurrence', 'plage_horaire', 'jours', 'cgu_lues_le',
    ];

    public function __construct(private readonly AuditHashChain $audit = new AuditHashChain) {}

    /**
     * Réglages d'un site (null : introuvable dans cet espace).
     *
     * @return array<string,mixed>|null
     */
    public function lire(string $espace, string $siteId): ?array
    {
        $ligne = DB::table('collecte_sites')->where('workspace_id', $espace)->where('id', $siteId)
            ->first(array_merge(['id', 'domaine'], self::MODIFIABLES));

        return $ligne === null ? null : self::normaliser((array) $ligne);
    }

    /**
     * Applique des changements de réglages.
     *
     * @param  array<string,mixed>  $changements
     * @return array{statut: 'modifie'|'inchange'|'invalide'|'introuvable', erreurs: array<string,string>, avant: array<string,mixed>, apres: array<string,mixed>, audit_id: int|null}
     */
    public function modifier(string $espace, string $siteId, array $changements, ?string $auteur = null): array
    {
        $erreurs = self::valider($changements);
        if ($erreurs !== []) {
            return ['statut' => 'invalide', 'erreurs' => $erreurs, 'avant' => [], 'apres' => [], 'audit_id' => null];
        }
        $voulu = self::normaliser($changements);

        return DB::transaction(function () use ($espace, $siteId, $voulu, $auteur) {
            $ligne = DB::table('collecte_sites')->where('workspace_id', $espace)->where('id', $siteId)
                ->lockForUpdate()->first(self::MODIFIABLES);
            if ($ligne === null) {
                return ['statut' => 'introuvable', 'erreurs' => [], 'avant' => [], 'apres' => [], 'audit_id' => null];
            }
            $actuel = self::normaliser((array) $ligne);

            $avant = [];
            $apres = [];
            foreach ($voulu as $champ => $valeur) {
                if ($actuel[$champ] !== $valeur) {
                    $avant[$champ] = $actuel[$champ];
                    $apres[$champ] = $valeur;
                }
            }
            if ($apres === []) {
                return ['statut' => 'inchange', 'erreurs' => [], 'avant' => [], 'apres' => [], 'audit_id' => null];
            }

            $maj = $apres;
            if (array_key_exists('jours', $maj)) {
                $maj['jours'] = '{' . implode(',', $maj['jours']) . '}';
            }
            DB::table('collecte_sites')->where('workspace_id', $espace)->where('id', $siteId)
                ->update($maj + ['modifie_le' => DB::raw('now()')]);

            $auditId = $this->audit->record([
                'workspace_id' => $espace,
                'user_id' => $auteur,
                'method' => 'REGLAGES_SITE',
                'path' => self::resume($siteId, $avant, $apres),
                'status' => 200,
                'payload_hash' => hash('sha256', json_encode(['site' => $siteId, 'avant' => $avant, 'apres' => $apres], JSON_THROW_ON_ERROR)),
            ]);

            return ['statut' => 'modifie', 'erreurs' => [], 'avant' => $avant, 'apres' => $apres, 'audit_id' => $auditId];
        });
    }

    /**
     * Motifs par champ (vide : tout est valide). Miroir des CHECK SQL de V1-35.
     *
     * @param  array<string,mixed>  $c
     * @return array<string,string>
     */
    public static function valider(array $c): array
    {
        $e = [];
        foreach ($c as $champ => $v) {
            $champ = (string) $champ;
            $motif = match ($champ) {
                'nom', 'reseau' => $v === null || (is_string($v) && mb_strlen($v) <= 200) ? null : 'texte de 200 caractères au plus, ou vide',
                'secteur_defaut', 'cible_defaut', 'qualite_defaut' => $v === null || (is_string($v) && trim($v) !== '') ? null : 'texte non vide, ou vide',
                'statut' => in_array($v, self::STATUTS, true) ? null : 'statut inconnu',
                'clic_autorise', 'respect_robots' => is_bool($v) ? null : 'oui ou non attendu',
                'plafond_jour' => $v === null || (is_int($v) && $v > 0) ? null : 'entier positif, ou vide (pas de plafond)',
                'plafond_passage' => is_int($v) && $v >= 1 && $v <= 20000 ? null : 'entier entre 1 et 20000',
                'delai_ms' => is_int($v) && $v >= 1000 ? null : 'au moins 1000 ms',
                'concurrence' => is_int($v) && $v >= 1 && $v <= 2 ? null : '1 ou 2',
                'plage_horaire' => self::plageValide($v) ? null : 'plage HH:MM-HH:MM, début avant fin',
                'jours' => self::joursValides($v) ? null : 'de 1 à 7 jours, chacun entre 1 et 7',
                'cgu_lues_le' => $v === null || self::dateValide($v) ? null : 'date AAAA-MM-JJ, ou vide',
                default => 'réglage inconnu ou non modifiable',
            };
            if ($motif !== null) {
                $e[$champ] = $motif;
            }
        }

        return $e;
    }

    /**
     * @param  array<string,mixed>  $l
     * @return array<string,mixed>
     */
    private static function normaliser(array $l): array
    {
        foreach (['clic_autorise', 'respect_robots'] as $b) {
            if (array_key_exists($b, $l)) {
                $l[$b] = (bool) $l[$b];
            }
        }
        foreach (['plafond_passage', 'delai_ms', 'concurrence'] as $n) {
            if (array_key_exists($n, $l)) {
                $l[$n] = (int) $l[$n];
            }
        }
        if (array_key_exists('plafond_jour', $l)) {
            $l['plafond_jour'] = $l['plafond_jour'] === null ? null : (int) $l['plafond_jour'];
        }
        if (array_key_exists('jours', $l)) {
            $j = is_string($l['jours']) ? explode(',', trim($l['jours'], '{}')) : (array) $l['jours'];
            $j = array_values(array_unique(array_map('intval', $j)));
            sort($j);
            $l['jours'] = $j;
        }

        return $l;
    }

    /**
     * @param  array<string,mixed>  $avant
     * @param  array<string,mixed>  $apres
     */
    private static function resume(string $siteId, array $avant, array $apres): string
    {
        $parties = [];
        foreach ($apres as $champ => $v) {
            $parties[] = $champ . ': ' . json_encode($avant[$champ], JSON_UNESCAPED_UNICODE) . ' -> ' . json_encode($v, JSON_UNESCAPED_UNICODE);
        }

        return 'collecte/sites/' . $siteId . '/reglages | ' . implode(' | ', $parties);
    }

    private static function plageValide(mixed $v): bool
    {
        return is_string($v)
            && preg_match('/^([01]\d|2[0-3]):[0-5]\d-([01]\d|2[0-3]):[0-5]\d$/', $v) === 1
            && strcmp(substr($v, 0, 5), substr($v, 6, 5)) < 0;
    }

    private static function joursValides(mixed $v): bool
    {
        if (! is_array($v) || count($v) < 1 || count($v) > 7) {
            return false;
        }
        foreach ($v as $j) {
            if (! is_int($j) || $j < 1 || $j > 7) {
                return false;
            }
        }

        return true;
    }

    private static function dateValide(mixed $v): bool
    {
        if (! is_string($v) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) !== 1) {
            return false;
        }
        [$a, $m, $j] = array_map('intval', explode('-', $v));

        return checkdate($m, $j, $a);
    }
}
