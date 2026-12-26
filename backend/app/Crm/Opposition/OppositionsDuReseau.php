<?php

namespace App\Crm\Opposition;

use App\Envoi\Campagnes\SelectionRefusee;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;

/**
 * R1-C — « cet apporteur a-t-il refusé, dans l'espace du réseau OU dans l'espace commercial ? ». LECTURE SEULE : aucune opposition n'est écrite.
 *
 *  - Dans chacun des deux espaces : {@see StatutOpposition}, les demandes RGPD en cours et le refus LinkedIn d'une fiche (contact, journaliste,
 *    corbeille comprise) qui porte son adresse.
 *  - L'opposition suit la personne : les empreintes de toutes ses inscriptions passées sont relues aussi. Un rebond ou une syntaxe invalide sur une
 *    ancienne adresse ne compte pas : personne n'a rien refusé.
 *  - Un mauvais contexte d'espace ne fait pas d'erreur SQL, il rend zéro ligne : chaque lecture est encadrée par une vérification en base
 *    ({@see self::dans()}). Au moindre doute, le lot entier est refusé. Les deux espaces seuls sont lus.
 */
final class OppositionsDuReseau
{
    /** @param (\Closure(string, array<int|string, array{email: ?string, siren: ?string, empreinte?: string}>): array<int|string, array{opposee: bool, motifs: list<string>}>)|null $lecteur */
    public function __construct(private readonly ?\Closure $lecteur = null) {}

    /**
     * @return array{0: string, 1: string} l'espace du réseau et l'espace commercial
     *
     * @throws SelectionRefusee l'un des deux est introuvable, ou c'est le même
     */
    public static function espaces(string $reseau): array
    {
        $commercial = DB::selectOne('SELECT id::text AS id FROM workspaces WHERE slug = ? AND deleted_at IS NULL', [(string) config('crm.ingest.business_workspace')]);
        $existe = DB::selectOne('SELECT 1 AS e FROM workspaces WHERE id = ? AND deleted_at IS NULL', [$reseau]);
        if ($commercial === null || $existe === null || (string) $commercial->id === $reseau) {
            throw SelectionRefusee::lectureOppositionImpossible();
        }

        return [$reseau, (string) $commercial->id];
    }

    /**
     * Une lecture dans un espace : le contexte de la BASE est vérifié avant et après. Point de reprise propre : une erreur SQL est annulée avant que
     * le contexte précédent soit reposé.
     *
     * @template T
     *
     * @param  \Closure(): T  $lecture
     * @return T
     */
    public static function dans(string $espace, \Closure $lecture): mixed
    {
        return WorkspaceContext::run($espace, static fn (): mixed => DB::transaction(static function () use ($espace, $lecture): mixed {
            self::exiger($espace);
            $lu = $lecture();
            self::exiger($espace);

            return $lu;
        }));
    }

    /**
     * @param  array<string, array{email: string, siren: ?string}>  $lignes  clé = identifiant de l'apporteur
     * @return array{opposees: array<string, bool>, rgpd: array<string, bool>} mêmes clés ; `rgpd` = demande en cours
     */
    public function lire(string $reseau, array $lignes): array
    {
        $opposees = array_map(static fn (): bool => false, $lignes);
        $rgpd = $opposees;
        if ($lignes === []) {
            return ['opposees' => $opposees, 'rgpd' => $rgpd];
        }
        $espaces = self::espaces($reseau);

        $passees = []; // apporteur => empreintes de ses inscriptions passées
        $anciennes = []; // lignes sans adresse en clair, une par empreinte
        $porteurs = []; // empreinte ou adresse sans alias => apporteurs
        foreach (self::dans($reseau, static fn (): array => DB::select(
            'SELECT DISTINCT reseau_apporteur_id::text AS id, empreinte_adresse AS h FROM envoi_inscriptions WHERE workspace_id = ? AND reseau_apporteur_id = ANY(?::uuid[])',
            [$reseau, self::tableau(array_keys($lignes))],
        )) as $i) {
            $h = trim((string) $i->h);
            $passees[(string) $i->id][] = $h;
            $anciennes[$i->id . '|' . $h] = ['email' => null, 'siren' => null, 'empreinte' => $h];
            $porteurs[$h][] = (string) $i->id;
        }
        $formes = [];
        $sansAlias = [];
        foreach ($lignes as $id => $l) {
            array_push($formes, ...FormesAdresse::variantes($l['email']));
            foreach (FormesAdresse::sansAlias($l['email']) as $forme) {
                $sansAlias[] = $forme;
                $porteurs[$forme][] = (string) $id;
            }
        }
        $empreintes = array_values(array_unique(array_merge([], ...array_values($passees))));

        $liens = []; // « apporteur|n » => profil LinkedIn d'une fiche à son adresse
        foreach ($espaces as $espace) {
            foreach (self::dans($espace, fn (): array => $this->statut($espace, $lignes, false)) as $id => $o) {
                $opposees[$id] = $opposees[$id] || $o;
            }
            if ($anciennes !== []) {
                foreach (self::dans($espace, fn (): array => $this->statut($espace, $anciennes, true)) as $cle => $o) {
                    $id = (string) strstr((string) $cle, '|', true);
                    $opposees[$id] = $opposees[$id] || $o;
                }
            }

            // Deux lectures : par adresse (index `idx_rgpd_subject`), puis, s'il y en a, par anciennes empreintes (calculées à la lecture).
            $demandes = [];
            foreach (self::dans($espace, static fn (): array => DB::select(
                "SELECT DISTINCT subject_email::text AS adresse FROM rgpd_requests WHERE workspace_id = ? AND status IN ('pending','processing') AND subject_email = ANY(?::citext[])",
                [$espace, self::tableau(FormesAdresse::toutesCasses($formes))],
            )) as $d) {
                $demandes[mb_strtolower((string) $d->adresse)] = true;
            }
            foreach ($empreintes === [] ? [] : self::dans($espace, static fn (): array => DB::select(
                "SELECT DISTINCT public.empreinte_adresse_sql(subject_email::text) AS h FROM rgpd_requests WHERE workspace_id = ? AND status IN ('pending','processing') AND public.empreinte_adresse_sql(subject_email::text) = ANY(?::text[])",
                [$espace, self::tableau($empreintes)],
            )) as $d) {
                $demandes[(string) $d->h] = true;
            }
            foreach ($lignes as $id => $l) {
                $cherchees = [...array_map('mb_strtolower', FormesAdresse::variantes($l['email'])), ...($passees[$id] ?? [])];
                $rgpd[$id] = $rgpd[$id] || array_intersect($cherchees, array_map('strval', array_keys($demandes))) !== [];
            }

            foreach (self::dans($espace, static fn (): array => self::fiches($espace, $sansAlias, $empreintes)) as $f) {
                foreach ($porteurs[(string) $f->cle] ?? [] as $id) {
                    $liens[$id . '|' . count($liens)] = (string) $f->lien;
                }
            }
        }
        // Un profil refusé dans l'un des deux espaces vaut quel que soit l'espace de la fiche qui le porte.
        foreach ($espaces as $espace) {
            foreach (array_keys(self::dans($espace, static fn (): array => (new StatutOpposition)->liensRefuses($espace, $liens))) as $cle) {
                $opposees[(string) strstr((string) $cle, '|', true)] = true;
            }
        }

        return ['opposees' => $opposees, 'rgpd' => $rgpd];
    }

    /**
     * @param  array<string, array{email: ?string, siren: ?string, empreinte?: string}>  $lignes
     * @return array<string, bool> une ligne absente de la réponse du lecteur est opposée
     */
    private function statut(string $espace, array $lignes, bool $sansRebondsDurs): array
    {
        $lus = $this->lecteur !== null ? ($this->lecteur)($espace, $lignes) : (new StatutOpposition)->pourLignes($espace, $lignes, sansRebondsDurs: $sansRebondsDurs);
        $sortie = [];
        foreach (array_keys($lignes) as $cle) {
            $sortie[$cle] = $lus[$cle]['opposee'] ?? true;
        }

        return $sortie;
    }

    /**
     * Les profils LinkedIn des fiches de l'espace à ces adresses (corbeille comprise : retirer une fiche ne retire pas le refus).
     *
     * @param  list<string>  $sansAlias
     * @param  list<string>  $empreintes
     * @return list<\stdClass> `cle` (ce qui a été trouvé) et `lien`
     */
    private static function fiches(string $espace, array $sansAlias, array $empreintes): array
    {
        $requetes = $liees = [];
        foreach (['contacts' => ['linkedin_url', 'linkedin_url'], 'journalists' => ['linkedin_slug', "'https://www.linkedin.com/in/' || linkedin_slug"]] as $table => [$colonne, $lien]) {
            $expression = FormesAdresse::sansAliasSql('email');
            $requetes[] = "SELECT {$expression} AS cle, {$lien} AS lien FROM {$table} WHERE workspace_id = ? AND {$colonne} IS NOT NULL AND strpos(email::text, '@') > 0 AND {$expression} = ANY(?::text[])";
            array_push($liees, $espace, self::tableau($sansAlias));
            if ($empreintes !== []) {
                $requetes[] = "SELECT public.empreinte_adresse_sql(email::text) AS cle, {$lien} AS lien FROM {$table} WHERE workspace_id = ? AND {$colonne} IS NOT NULL AND email IS NOT NULL AND public.empreinte_adresse_sql(email::text) = ANY(?::text[])";
                array_push($liees, $espace, self::tableau($empreintes));
            }
        }

        return array_values(DB::select(implode(' UNION ALL ', $requetes), $liees));
    }

    private static function exiger(string $espace): void
    {
        $courant = DB::selectOne("SELECT current_setting('" . WorkspaceContext::PG_SETTING . "', true) AS v");
        if ((string) ($courant->v ?? '') !== $espace) {
            throw SelectionRefusee::lectureOppositionImpossible();
        }
    }

    /** @param list<int|string> $valeurs */
    private static function tableau(array $valeurs): string
    {
        return '{' . implode(',', array_map(static fn (int|string $v): string => '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], (string) $v) . '"', $valeurs)) . '}';
    }
}
