<?php

namespace App\Crm\Collecte;

use App\Crm\Collecte\Recette\RecetteCourante;
use App\Services\Audit\AuditHashChain;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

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
 *   - Les décisions sont CITÉES dans le texte de la ligne d'audit : D2 pour `clic_autorise`,
 *     D1 pour `respect_robots`.
 *   - Un auteur (uuid) est obligatoire et doit être membre ACTIF de l'espace (non révoqué) avec un rôle
 *     d'écriture (`ROLES_ECRITURE`) pour changer QUELQUE réglage que ce soit : sinon `interdit` pour chaque
 *     champ demandé, sans écriture, audit ni journal. Les réglages de `REGLAGES_PROPRIETAIRE` (et la sortie
 *     d'archive) sont en plus réservés au rôle `owner`.
 *   - `actif` est refusé tant que l'interrupteur `collecte.sites_reel_enabled` (COLLECTE_SITES_REEL_ENABLED)
 *     est fermé (défaut : fermé), sauf reprise après une pause d'un site déjà actif (`reprendApresPause`), et tant que la version COURANTE de la recette n'a pas un essai réussi (B2, `refusActif`).
 *     Être `actif` n'allume rien : chaque passage revérifie l'interrupteur.
 *   - Les champs texte libres ne sont jamais recopiés dans `audit_logs.path` : « modifie ».
 *   - `lire()` / `modifier()` échouent si un contexte d'espace est posé et diffère de l'espace demandé.
 *   - Journal PAR SITE : chaque champ changé écrit une ligne `collecte_sites_journal` (avant, après, par,
 *     `decision_ref`) dans la MÊME transaction que le réglage et l'audit. Texte libre : avant/après non recopiés (NULL).
 *   - Bornes hautes applicatives : `plafond_jour` ≤ PLAFOND_JOUR_MAX, `delai_ms` ≤ DELAI_MS_MAX.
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

    /** Réglages que seul le rôle `owner` de l'espace peut changer. */
    public const REGLAGES_PROPRIETAIRE = ['clic_autorise', 'respect_robots', 'plafond_jour', 'plafond_passage'];

    /** Rôles de l'espace autorisés à changer un réglage (`viewer` : lecture seule). */
    public const ROLES_ECRITURE = ['owner', 'admin', 'operator'];

    /** Bornes hautes (la base ne borne que le bas). */
    public const PLAFOND_JOUR_MAX = 100000;

    public const DELAI_MS_MAX = 600000;

    /** Refus d'une plage que le planificateur (un départ par heure, à l'heure pile) ne servirait jamais. */
    public const PLAGE_SANS_HEURE_PILE = 'cette plage ne contient aucune heure pile : les passages partent à l\'heure pile (09:00, 10:00…), ce site ne serait jamais lu. Exemple accepté : 09:00-10:00';

    /** Décision citée dans l'audit et le journal quand le réglage change. */
    public const DECISIONS = ['clic_autorise' => 'D2', 'respect_robots' => 'D1'];

    /** Champs texte libres : leur valeur n'est jamais écrite dans `audit_logs.path`. */
    public const TEXTES_LIBRES = ['nom', 'reseau', 'secteur_defaut', 'cible_defaut', 'qualite_defaut'];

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
        self::verifierContexte($espace);
        $ligne = DB::table('collecte_sites')->where('workspace_id', $espace)->where('id', $siteId)
            ->first(array_merge(['id', 'domaine'], self::MODIFIABLES));

        return $ligne === null ? null : self::normaliser((array) $ligne);
    }

    /**
     * Applique des changements de réglages.
     *
     * @param  array<string,mixed>  $changements
     * @return array{statut: 'modifie'|'inchange'|'invalide'|'interdit'|'introuvable', erreurs: array<string,string>, avant: array<string,mixed>, apres: array<string,mixed>, audit_id: int|null}
     */
    public function modifier(string $espace, string $siteId, array $changements, string $auteur): array
    {
        self::verifierContexte($espace);
        if (! preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', trim($auteur))) {
            throw new InvalidArgumentException("L'auteur du changement doit être un uuid non vide.");
        }
        $auteur = trim($auteur);
        $erreurs = self::valider($changements);
        if ($erreurs !== []) {
            return ['statut' => 'invalide', 'erreurs' => $erreurs, 'avant' => [], 'apres' => [], 'audit_id' => null];
        }
        $voulu = self::normaliser($changements);

        return DB::transaction(function () use ($espace, $siteId, $voulu, $auteur) {
            // Appartenance et droit d'écriture, pour TOUS les réglages, avant même de chercher le site.
            $role = $this->roleActif($espace, $auteur);
            if (! in_array($role, self::ROLES_ECRITURE, true)) {
                $motif = $role === null ? 'auteur sans appartenance active à cet espace' : 'rôle en lecture seule';

                return ['statut' => 'interdit', 'erreurs' => array_fill_keys(array_map('strval', array_keys($voulu)), $motif), 'avant' => [], 'apres' => [], 'audit_id' => null];
            }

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

            if (($apres['statut'] ?? null) === 'actif' && ($refus = self::refusActif($espace, $siteId)) !== null) {
                return ['statut' => 'invalide', 'erreurs' => ['statut' => 'statut actif refusé : ' . $refus], 'avant' => [], 'apres' => [], 'audit_id' => null];
            }

            $interdits = [];
            foreach (array_keys($apres) as $champ) {
                if (in_array($champ, self::REGLAGES_PROPRIETAIRE, true)) {
                    $interdits[$champ] = 'réservé au propriétaire de l\'espace';
                }
            }
            if (array_key_exists('statut', $apres) && $avant['statut'] === 'archive') {
                $interdits['statut'] = 'sortir de l\'archive est réservé au propriétaire de l\'espace';
            }
            if ($interdits !== [] && $role !== 'owner') {
                return ['statut' => 'interdit', 'erreurs' => $interdits, 'avant' => [], 'apres' => [], 'audit_id' => null];
            }

            $maj = $apres;
            if (array_key_exists('jours', $maj)) {
                $maj['jours'] = '{' . implode(',', $maj['jours']) . '}';
            }
            DB::table('collecte_sites')->where('workspace_id', $espace)->where('id', $siteId)
                ->update($maj + ['modifie_le' => DB::raw('now()')]);

            $journal = [];
            foreach ($apres as $champ => $v) {
                $libre = in_array($champ, self::TEXTES_LIBRES, true);
                $journal[] = [
                    'workspace_id' => $espace,
                    'site_id' => $siteId,
                    'champ' => $champ,
                    'avant' => $libre ? null : json_encode($avant[$champ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    'apres' => $libre ? null : json_encode($v, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    'par' => $auteur,
                    'decision_ref' => self::DECISIONS[$champ] ?? null,
                ];
            }
            DB::table('collecte_sites_journal')->insert($journal);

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

    /** Tout ce qui empêche ce site de devenir `actif`, en clair, ou null. Lu sous le verrou du site : un import de recette l'attend. */
    public static function refusActif(string $espace, string $siteId): ?string
    {
        $motifs = array_filter([
            RecetteCourante::refus($espace, $siteId),
            filter_var(config('collecte.sites_reel_enabled', false), FILTER_VALIDATE_BOOLEAN) || self::reprendApresPause($espace, $siteId) ? null : 'la collecte réelle (COLLECTE_SITES_REEL_ENABLED) est fermée',
        ]);

        return $motifs === [] ? null : implode(' ; ', $motifs);
    }

    /**
     * Un site en pause qui a DÉJÀ été actif reprend son état, interrupteur ouvert ou non : la pause ne doit pas être sans retour. Rien ne
     * s'allume : chaque passage revérifie l'interrupteur, et la recette courante doit toujours avoir un essai réussi.
     */
    private static function reprendApresPause(string $espace, string $siteId): bool
    {
        return DB::table('collecte_sites')->where('workspace_id', $espace)->where('id', $siteId)->where('statut', 'en_pause')->exists()
            && DB::table('collecte_sites_journal')->where('workspace_id', $espace)->where('site_id', $siteId)->where('champ', 'statut')
                ->where(static fn ($q) => $q->whereRaw("avant::text = '\"actif\"'")->orWhereRaw("apres::text = '\"actif\"'"))->exists();
    }

    /** L'état à rendre à un site archivé : celui d'avant l'archive, lu au journal. Un site actif revient en pause ; sans journal, brouillon. */
    public static function statutApresArchive(string $espace, string $siteId): string
    {
        $avant = DB::table('collecte_sites_journal')->where('workspace_id', $espace)->where('site_id', $siteId)->where('champ', 'statut')
            ->whereRaw("apres::text = '\"archive\"'")->orderByDesc('le')->orderByDesc('id')->value('avant');
        $statut = is_string($avant) ? json_decode($avant, true) : null;

        return match (true) {
            $statut === 'actif' => 'en_pause',
            in_array($statut, ['brouillon', 'essai', 'en_pause'], true) => $statut,
            default => 'brouillon',
        };
    }

    /** Rôle de l'auteur dans l'espace (null : pas membre, ou membre révoqué). */
    private function roleActif(string $espace, string $auteur): ?string
    {
        $role = DB::table('user_workspaces')->where('workspace_id', $espace)->where('user_id', $auteur)
            ->whereNull('revoked_at')->value('role_slug');

        return is_string($role) ? $role : null;
    }

    private static function verifierContexte(string $espace): void
    {
        $courant = WorkspaceContext::current();
        if ($courant !== null && $courant !== $espace) {
            throw new LogicException('Contexte d\'espace différent de l\'espace demandé : accès refusé.');
        }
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
                'plafond_jour' => $v === null || (is_int($v) && $v > 0 && $v <= self::PLAFOND_JOUR_MAX) ? null : 'entier entre 1 et ' . self::PLAFOND_JOUR_MAX . ', ou vide (pas de plafond)',
                'plafond_passage' => is_int($v) && $v >= 1 && $v <= 20000 ? null : 'entier entre 1 et 20000',
                'delai_ms' => is_int($v) && $v >= 1000 && $v <= self::DELAI_MS_MAX ? null : 'entre 1000 et ' . self::DELAI_MS_MAX . ' ms',
                'concurrence' => is_int($v) && $v >= 1 && $v <= 2 ? null : '1 ou 2',
                'plage_horaire' => match (true) {
                    ! self::plageValide($v) => 'plage HH:MM-HH:MM, début avant fin',
                    ! self::contientHeurePile((string) $v) => self::PLAGE_SANS_HEURE_PILE,
                    default => null,
                },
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
            $champ = (string) $champ;
            if (in_array($champ, self::TEXTES_LIBRES, true)) {
                $parties[] = $champ . ': modifie';

                continue;
            }
            $partie = $champ . ': ' . json_encode($avant[$champ], JSON_UNESCAPED_UNICODE) . ' -> ' . json_encode($v, JSON_UNESCAPED_UNICODE);
            if (isset(self::DECISIONS[$champ])) {
                $partie .= ' (décision ' . self::DECISIONS[$champ] . ')';
            }
            $parties[] = $partie;
        }

        return 'collecte/sites/' . $siteId . '/reglages | ' . implode(' | ', $parties);
    }

    private static function plageValide(mixed $v): bool
    {
        return is_string($v)
            && preg_match('/^([01]\d|2[0-3]):[0-5]\d-([01]\d|2[0-3]):[0-5]\d$/D', $v) === 1
            && strcmp(substr($v, 0, 5), substr($v, 6, 5)) < 0;
    }

    /** La plage (valide, HH:MM-HH:MM, fin exclue) contient-elle au moins une heure pile ? */
    public static function contientHeurePile(string $plage): bool
    {
        [$debut, $fin] = array_map(static fn (string $h): int => (int) substr($h, 0, 2) * 60 + (int) substr($h, 3, 2), explode('-', $plage) + [1 => '']);

        return (int) ceil($debut / 60) * 60 < $fin;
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
        if (! is_string($v) || preg_match('/^\d{4}-\d{2}-\d{2}$/D', $v) !== 1) {
            return false;
        }
        [$a, $m, $j] = array_map('intval', explode('-', $v));

        return checkdate($m, $j, $a);
    }
}
