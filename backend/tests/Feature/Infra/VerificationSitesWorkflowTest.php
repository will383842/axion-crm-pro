<?php

/**
 * GARDE DU BOUTON « vérifier les sites » : à la main seulement, à blanc par défaut, journal public en nombres.
 *
 * Le dernier groupe EXÉCUTE l'étape (ssh et docker remplacés par des simulacres locaux, valeurs inventées).
 * Aucun serveur, aucun lancement.
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

uses(TestCase::class);

function vsWorkflow(): array
{
    return (array) Yaml::parseFile((realpath(base_path('..')) ?: base_path('..')) . '/.github/workflows/entreprises-verifier-sites.yml');
}

function vsEtape(): string
{
    foreach ((array) vsWorkflow()['jobs']['verification']['steps'] as $etape) {
        if (($etape['name'] ?? '') === 'Lancer sur le serveur (nombres uniquement)') {
            return (string) $etape['run'];
        }
    }
    throw new RuntimeException('Étape introuvable.');
}

/** @return array{journal: string, code: int, appels: string} */
function vsLancer(array $entrees, string $docker = ''): array
{
    $dossier = sys_get_temp_dir() . '/verif-sites-' . bin2hex(random_bytes(4));
    mkdir($dossier);
    file_put_contents($dossier . '/etape.sh', vsEtape());
    file_put_contents($dossier . '/simu.sh', 'ssh(){ while [ "$1" = -o ]; do shift 2; done; shift; eval "$*"; }' . "\n"
        . 'docker(){ echo "$*" >> "' . $dossier . '/appels"; ' . ($docker !== '' ? $docker : ':') . "; }\n"
        . "cd(){ :; }\nsleep(){ :; }\nexport -f ssh docker cd sleep\n");
    $env = array_merge(
        ['COMMANDE' => 'verifier-sites', 'SEGMENT' => '', 'LIMITE' => '200', 'HEURE' => '', 'CONFIRMATION' => '', 'CONTINU' => 'non', 'CONCURRENCE' => '', 'TRANCHE' => ''],
        $entrees,
        ['HOST' => 'h', 'USER' => 'u', 'PASSAGE' => '42', 'GITHUB_STEP_SUMMARY' => $dossier . '/resume'],
    );
    $prefixe = implode(' ', array_map(static fn (string $k, string $v): string => $k . '=' . escapeshellarg($v), array_keys($env), $env));
    $sortie = [];
    $code = 0;
    exec('cd ' . escapeshellarg($dossier) . ' && env ' . $prefixe . ' bash -c ' . escapeshellarg('source ./simu.sh; bash -e ./etape.sh') . ' 2>&1', $sortie, $code);
    $appels = is_file($dossier . '/appels') ? (string) file_get_contents($dossier . '/appels') : '';
    array_map('unlink', glob($dossier . '/*') ?: []);
    rmdir($dossier);

    return ['journal' => implode("\n", $sortie), 'code' => $code, 'appels' => $appels];
}

it('se lance à la main seulement, à blanc par défaut, liste fermée', function (): void {
    $w = vsWorkflow();
    $declencheurs = (array) ($w['on'] ?? $w[true]);
    $entrees = $declencheurs['workflow_dispatch']['inputs'];

    expect(array_keys($declencheurs))->toBe(['workflow_dispatch'])
        ->and($entrees['commande']['type'])->toBe('choice')
        ->and($entrees['commande']['options'])->toBe(['verifier-sites', 'joignabilite', 'etat', 'arreter'])
        ->and($entrees['confirmation']['default'])->toBe('')
        ->and($w['concurrency']['cancel-in-progress'])->toBeFalse();
});

it('n\'insère jamais une entrée dans un script', function (): void {
    foreach ((array) vsWorkflow()['jobs']['verification']['steps'] as $etape) {
        expect((string) ($etape['run'] ?? ''))->not->toContain('${{');
    }
});

it('refuse une entrée hors motif avant toute connexion', function (string $nom, string $valeur): void {
    $r = vsLancer([$nom => $valeur]);

    expect($r['code'])->not->toBe(0)->and($r['appels'])->toBe('');
})->with([
    ['COMMANDE', 'migrate'], ['SEGMENT', '1;id'], ['SEGMENT', "1\nid"], ['LIMITE', '$(id)'], ['LIMITE', ''],
    ['HEURE', '25:00'], ['HEURE', '18:00 --forcer'], ['LIMITE', '0'], ['LIMITE', '2001'],
]);

it('est à blanc sans le OUI exact, avec 3 requêtes à la fois et au premier plan', function (string $confirmation): void {
    $r = vsLancer(['CONFIRMATION' => $confirmation, 'SEGMENT' => '7', 'HEURE' => '18:30']);

    expect($r['code'])->toBe(0)
        ->and($r['appels'])->toContain('crm:entreprises:verifier-sites --concurrence=3 --dry-run --audience=7 --limite=200 --jusqua=18:30')
        ->and($r['appels'])->not->toContain('exec -d')
        ->and($r['appels'])->not->toContain('--forcer');
})->with(['', 'oui', 'OUI ']);

it('avec OUI, lance détaché, marqué, sans --dry-run, et dit qu\'un déploiement coupe le passage', function (): void {
    $r = vsLancer(['CONFIRMATION' => 'OUI', 'LIMITE' => '0'], 'case "$*" in *"kill -0"*) echo 1;; esac');

    expect($r['code'])->toBe(0)
        ->and($r['appels'])->toContain('exec -d -u www-data -e LANCEMENT_ATELIER=verifier-sites -e LANCEMENT_PASSAGE=42 api')
        ->and($r['appels'])->toContain('crm:entreprises:verifier-sites --concurrence=3')
        ->and($r['appels'])->not->toContain('--dry-run')
        ->and($r['appels'])->not->toContain('--limite')
        ->and($r['journal'])->toContain('passage lancé');
});

it('dit clairement qu\'un passage tourne déjà quand le verrou refuse', function (): void {
    $r = vsLancer(['CONFIRMATION' => 'OUI'], 'case "$*" in *"cat /tmp/"*) echo "Une autre exécution est en cours : refus.";; esac');

    expect($r['code'])->not->toBe(0)->and($r['journal'])->toContain('REFUS : un passage tourne déjà');
});

it('ne prend pas le premier passage pour le second, refusé par le verrou', function (): void {
    // Le premier vit toujours (même commande) ; le second, lui, n'a pas de processus.
    $r = vsLancer(['CONFIRMATION' => 'OUI'], 'case "$*" in *"grep -q \'^LANCEMENT_PASSAGE=42\$\'"*) ;; *"kill -0"*) echo 1;; *"cat /tmp/"*) echo "Une autre exécution est en cours : refus.";; esac');

    expect($r['code'])->not->toBe(0)->and($r['journal'])->toContain('REFUS : un passage tourne déjà');
});

it('refuse le recalcul pendant une vérification lancée d\'ici', function (): void {
    $r = vsLancer(['COMMANDE' => 'joignabilite', 'CONFIRMATION' => 'OUI'], 'case "$*" in *"environ"*) echo "verifier-sites 12";; esac');

    expect($r['code'])->not->toBe(0)->and($r['appels'])->not->toContain('exec -d');
});

/** Simulacre de docker : l'espace, puis le nombre de verrous de vérification tenus. */
function vsVerrou(string $tenus): string
{
    return 'case "$*" in *business_workspace*) echo zz-espace;; *psql*) cat >/dev/null; echo ' . $tenus . ';; *"kill -0"*) echo 1;; esac';
}

it('refuse le recalcul quand le verrou de la vérification est tenu, sans processus dans api', function (): void {
    $r = vsLancer(['COMMANDE' => 'joignabilite', 'CONFIRMATION' => 'OUI'], vsVerrou('1'));
    $illisible = vsLancer(['COMMANDE' => 'joignabilite', 'CONFIRMATION' => 'OUI'], 'case "$*" in *business_workspace*) echo zz-espace;; *psql*) cat >/dev/null; return 1;; esac');

    expect($r['code'])->not->toBe(0)->and($r['journal'])->toContain('tient le verrou')->and($r['appels'])->not->toContain('exec -d')
        ->and($illisible['code'])->not->toBe(0)->and($illisible['journal'])->toContain('état inconnu')->and($illisible['appels'])->not->toContain('exec -d');
});

it('arreter dit « Arrêt demandé » quand le passage continu tourne dans le planificateur', function (string $tenus, string $attendu): void {
    $r = vsLancer(['COMMANDE' => 'arreter'], 'case "$*" in *"--arreter"*) echo "Mode continu arrêté.";; *business_workspace*) echo zz-espace;; *psql*) cat >/dev/null; echo ' . $tenus . ';; esac');

    expect($r['code'])->toBe(0)->and($r['journal'])->toContain($attendu)->and($r['appels'])->not->toContain('kill -TERM');
})->with([['1', 'Arrêt demandé'], ['0', 'Aucun passage']]);

it('le recalcul réel reprend un passage interrompu, l\'essai à blanc non', function (): void {
    $reel = vsLancer(['COMMANDE' => 'joignabilite', 'CONFIRMATION' => 'OUI'], vsVerrou('0'));
    $blanc = vsLancer(['COMMANDE' => 'joignabilite']);

    expect($reel['appels'])->toMatch('/crm:joignabilite:calculer --compteurs-seulement --reprendre/')
        ->and($blanc['appels'])->toContain('--dry-run')->not->toContain('--reprendre');
});

it('le recalcul se joue par tranches, à blanc comme en réel, sans point de reprise', function (): void {
    $blanc = vsLancer(['COMMANDE' => 'joignabilite', 'TRANCHE' => '2/6'], 'case "$*" in *artisan*) echo "Résultat partiel : tranche 2 sur 6, à additionner.";; esac');
    $reel = vsLancer(['COMMANDE' => 'joignabilite', 'TRANCHE' => '2/6', 'CONFIRMATION' => 'OUI'], vsVerrou('0'));

    expect($blanc['code'])->toBe(0)->and($blanc['appels'])->toContain('crm:joignabilite:calculer --compteurs-seulement --dry-run --tranche=2/6')
        ->and($blanc['journal'])->toContain('tranche 2/6')
        ->and($reel['code'])->toBe(0)->and($reel['appels'])->toContain('crm:joignabilite:calculer --compteurs-seulement --tranche=2/6')->not->toContain('--reprendre')
        ->and($reel['journal'])->toContain('passage lancé');
});

it('refuse une tranche mal écrite, ou demandée pour autre chose que le recalcul', function (array $entrees): void {
    $r = vsLancer($entrees);

    expect($r['code'])->not->toBe(0)->and($r['appels'])->toBe('');
})->with([
    [['COMMANDE' => 'joignabilite', 'TRANCHE' => '2/6 --workspace=x']], [['COMMANDE' => 'joignabilite', 'TRANCHE' => '$(id)']], [['COMMANDE' => 'joignabilite', 'TRANCHE' => "1/2\nid"]],
    [['COMMANDE' => 'verifier-sites', 'TRANCHE' => '2/6']],
]);

it('ne montre jamais un nom, une adresse, un chemin ni un message brut', function (bool $echec): void {
    $bruit = 'printf "%s\n" "| fiches lues | 200 |" "| ZZ SECRET SARL | zz-secret.test |" "Curseur : fiche 5 → fiche 9." "/opt/zz/secret.php"'
        . ' "SQLSTATE[1] mail=inventee@example.test"' . ($echec ? '; return 7' : '');
    $r = vsLancer([], 'case "$*" in *artisan*) ' . $bruit . ';; esac');

    expect($r['code'])->toBe($echec ? 7 : 0)
        ->and($r['journal'])->not->toMatch('/secret|SQLSTATE|example|\/opt/i');
    expect($r['journal'])->toContain($echec ? 'échec, code 7' : '| fiches lues | 200 |');
})->with([false, true]);

it('arreter envoie SIGTERM au seul passage lancé d\'ici', function (): void {
    $rien = vsLancer(['COMMANDE' => 'arreter']);
    $un = vsLancer(['COMMANDE' => 'arreter'], 'case "$*" in *"environ"*) echo "verifier-sites 12";; esac');

    expect($rien['appels'])->not->toContain('kill -TERM')
        ->and($un['appels'])->toContain('kill -TERM 12')
        ->and($un['appels'])->not->toContain('kill -9');
});

/** Les scripts envoyés au `sh` de l'image `api` (Alpine, outils BusyBox), tels que la source les écrit. */
function vsScriptsApi(): array
{
    preg_match_all('/(?:dans_api|sh -c)\s+(?:\'([^\']*)\'|"((?:[^"\\\\]|\\\\.)*)")/', vsEtape(), $m, PREG_SET_ORDER);

    return array_values(array_filter(array_map(static fn (array $x): string => ($x[1] ?? '') . ($x[2] ?? ''), $m), static fn (string $c): bool => $c !== '$1'));
}

it('n\'emploie dans le conteneur api aucune option absente de BusyBox', function (): void {
    $scripts = vsScriptsApi();

    expect(count($scripts))->toBeGreaterThanOrEqual(5);
    foreach ($scripts as $script) {
        expect($script)->not->toMatch('/\bgrep\b[^|;&]*?\s-[a-zA-Z]*[zPZ]/')
            ->and($script)->not->toMatch('/(^|\s)--[a-z]/')
            ->and($script)->not->toMatch('/\bsed\b[^|;&]*?\s-[a-zA-Z]*z|\bfind\b[^|;&]*-printf|\bps\b[^|;&]*\s-[a-zA-Z]*[ef]|\[\[|<<<|<\(/');
    }
});

it('avec le vrai busybox sh, retrouve le processus du passage et lui seul', function (): void {
    $busybox = trim((string) shell_exec('command -v busybox'));
    if ($busybox === '' || ! is_dir('/proc/self')) {
        $this->markTestSkipped('busybox absent de cette machine.');
    }
    $outils = sys_get_temp_dir() . '/bb-' . bin2hex(random_bytes(4));
    mkdir($outils);
    foreach (['sh', 'grep', 'tr', 'sed', 'cat'] as $nom) {
        symlink($busybox, $outils . '/' . $nom);
    }
    $passage = (string) random_int(100000000, 999999999);
    $temoin = proc_open(['sleep', '30'], [], $tubes, null, ['LANCEMENT_PASSAGE' => $passage, 'LANCEMENT_ATELIER' => 'verifier-sites']);
    $jouer = static function (string $script) use ($outils): string {
        return trim((string) shell_exec('env -i PATH=' . escapeshellarg($outils) . ' ' . escapeshellarg($outils . '/sh') . ' -c ' . escapeshellarg($script) . ' 2>/dev/null'));
    };
    // La ligne telle que le `bash` du serveur la transmet (ses `\$` deviennent `$`).
    $scripts = vsScriptsApi();
    $vivant = current(array_filter($scripts, static fn (string $c): bool => str_contains($c, 'kill -0')));
    $lances = current(array_filter($scripts, static fn (string $c): bool => str_contains($c, 'sed -n')));
    $ligne = static fn (string $n): string => str_replace(['\\$', '$PASSAGE'], ['$', $n], $vivant);

    try {
        expect($jouer($ligne($passage)))->toBe('1')
            ->and($jouer($ligne(substr($passage, 0, -1))))->toBe('')
            ->and($jouer($lances))->toContain('verifier-sites ' . proc_get_status($temoin)['pid']);
    } finally {
        proc_terminate($temoin);
        proc_close($temoin);
        array_map('unlink', glob($outils . '/*') ?: []);
        rmdir($outils);
    }
});

it('dit « état inconnu » quand la lecture échoue, jamais « ne tourne pas »', function (array $entrees, string $panne): void {
    $r = vsLancer($entrees, 'case "$*" in ' . $panne . ') return 1;; esac');

    expect($r['code'])->not->toBe(0)
        ->and($r['journal'])->toContain('état inconnu : relancer etat')
        ->and($r['journal'])->not->toContain('ne tourne');
})->with([
    'contrôle du processus' => [['CONFIRMATION' => 'OUI'], '*"kill -0"*'],
    'lecture de la trace' => [['CONFIRMATION' => 'OUI'], '*"cat /tmp/"*'],
    'liste avant arrêt' => [['COMMANDE' => 'arreter'], '*"environ"*'],
    'liste avant lancement' => [['CONFIRMATION' => 'OUI'], '*"environ"*'],
]);

it('marque aussi l\'essai à blanc, pour qu\'« arreter » le voie, et ne lance rien en root', function (): void {
    $r = vsLancer([]);

    expect($r['appels'])->toContain('exec -u www-data -T -e LANCEMENT_ATELIER=verifier-sites api php artisan')
        ->and($r['journal'])->toContain('essai à blanc : les sites sont lus ; aucune fiche ni curseur modifié ; une ligne d\'essai au journal des passages')
        ->and(vsEtape())->not->toContain('-u root')
        ->and(vsEtape())->toContain('umask 077; exec php artisan');
});

it('ne fait pas attendre « etat » et « arreter » derrière un long passage', function (): void {
    $groupe = (string) vsWorkflow()['concurrency']['group'];

    expect($groupe)->toContain("inputs.commande == 'etat'")
        ->and($groupe)->toContain("inputs.commande == 'arreter'")
        ->and($groupe)->toContain("'entreprises-verifier-sites-suivi'")
        ->and($groupe)->toContain("|| 'entreprises-verifier-sites'");
});

it('ne montre aucun numéro de fiche : seulement « reprise possible : oui/non »', function (string $fin, string $attendu): void {
    $sortie = 'printf "%s\n" "  lot 1 : ids 31 à 47" "Curseur : fiche 31 → fiche 47." "' . $fin . '" "Vérification appliquée."';
    $r = vsLancer(['CONFIRMATION' => 'OUI'], 'case "$*" in *"cat /tmp/"*) ' . $sortie . ';; esac');

    expect($r['code'])->toBe(0)
        ->and($r['journal'])->toContain('reprise possible : ' . $attendu)
        ->and($r['journal'])->not->toMatch('/\b(31|47)\b|Curseur|lot 1/');
})->with([['', 'oui'], ['Parcours terminé pour ce périmètre.', 'non']]);

it('écrit les textes exacts de l\'essai à blanc dans l\'en-tête, l\'entrée et la recette', function (): void {
    $texte = 'essai à blanc : les sites sont lus ; aucune fiche ni curseur modifié ; une ligne d\'essai au journal des passages';
    $racine = realpath(base_path('..')) ?: base_path('..');
    $w = vsWorkflow();
    $entrees = ((array) ($w['on'] ?? $w[true]))['workflow_dispatch']['inputs'];

    expect((string) file_get_contents($racine . '/.github/workflows/entreprises-verifier-sites.yml'))->toContain('#  - ' . $texte)
        ->and($entrees['confirmation']['description'])->toContain($texte)
        ->and((string) file_get_contents($racine . '/docs/recettes/VERIFIER-LES-SITES.md'))->toContain($texte);
});

it('etat : lit l\'espace par la configuration des commandes', function (): void {
    $r = vsLancer(['COMMANDE' => 'etat'], 'case "$*" in *business_workspace*) echo zz-espace;; *psql*) cat >/dev/null; echo "reprise possible : non";; esac');

    expect($r['code'])->toBe(0)
        ->and($r['appels'])->toContain('config("crm.ingest.business_workspace"')
        ->and($r['appels'])->toContain('slug=zz-espace')
        ->and($r['journal'])->toContain('reprise possible : non')
        ->and(vsEtape())->not->toContain("'axion-ia'");
});

it('etat : lecture seule, et son SQL tient sur le vrai schéma', function (): void {
    expect(preg_match("/<<'SQL'[^\n]*\n(.*?)\nSQL\n/s", vsEtape(), $m))->toBe(1)
        ->and(vsEtape())->toContain('default_transaction_read_only=on')
        ->and($m[1])->not->toMatch('/\b(insert|update|delete|drop|alter|truncate)\b/i');

    $lignes = DB::select(str_replace([":'curseur'", ":'slug'"], ["'entreprises:verifier-sites'", "'zz-absent'"], $m[1]));

    expect(implode(' ', array_map(static fn (object $l): string => (string) current((array) $l), $lignes)))
        ->toContain('reprise possible : non')->not->toContain('curseur');
});

it('en continu : OUI obligatoire, 16 requêtes, ni limite ni heure', function (): void {
    $sansOui = vsLancer(['CONTINU' => 'oui']);
    $r = vsLancer(['CONTINU' => 'oui', 'CONFIRMATION' => 'OUI', 'HEURE' => '18:00'], 'case "$*" in *"kill -0"*) echo 1;; esac');

    expect($sansOui['code'])->not->toBe(0)->and($sansOui['appels'])->toBe('')
        ->and($r['code'])->toBe(0)
        ->and($r['appels'])->toContain('crm:entreprises:verifier-sites --concurrence=16 --continu')
        ->and($r['appels'])->not->toContain('--limite')
        ->and($r['appels'])->not->toContain('--jusqua');
});

it('refuse une concurrence hors 3 à 24 avant toute connexion', function (string $valeur): void {
    $r = vsLancer(['CONCURRENCE' => $valeur]);

    expect($r['code'])->not->toBe(0)->and($r['appels'])->toBe('');
})->with(['2', '25', '030', '6;id']);

it('accepte une concurrence de 3 à 24', function (string $valeur): void {
    $r = vsLancer(['CONCURRENCE' => $valeur]);

    expect($r['code'])->toBe(0)->and($r['appels'])->toContain('--concurrence=' . $valeur . ' ');
})->with(['3', '9', '16', '24']);

it('etat : montre le débit, la fin estimée et le frein de la demande continue', function (): void {
    expect(preg_match("/<<'SQL'[^\n]*\n(.*?)\nSQL\n/s", vsEtape(), $m))->toBe(1);
    $espace = (string) Str::uuid();
    DB::beginTransaction();
    try {
        DB::table('workspaces')->insert([
            'id' => $espace, 'slug' => 'zz-debit', 'name' => 'ZZ', 'settings' => '{}',
            'cost_cap_eur' => 1, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::statement("INSERT INTO curseurs_traitements (workspace_id, traitement, dernier_id, mis_a_jour_le, demande)
            VALUES (?, 'entreprises:verifier-sites:continu', 0, now(), ?::jsonb)", [$espace, json_encode([
            'active' => true, 'debit_heure' => 9000, 'fin_estimee' => '2026-12-31 04:00', 'concurrence_courante' => 8,
            'freins' => 1, 'delais_depasses' => 12,
        ])]);
        $lignes = implode("\n", array_map(
            static fn (object $l): string => (string) current((array) $l),
            DB::select(str_replace([":'curseur'", ":'slug'"], ["'entreprises:verifier-sites'", "'zz-debit'"], $m[1])),
        ));
    } finally {
        DB::rollBack();
    }

    expect($lignes)->toContain('continu_fiches_par_heure : 9000')
        ->toContain('continu_fin_estimee : 2026-12-31 04:00')
        ->toContain('continu_requetes_a_la_fois : 8')
        ->toContain('continu_paliers_descendus : 1')
        ->toContain('continu_delais_depasses : 12');
});

it('arreter clôt d\'abord le mode continu', function (): void {
    $r = vsLancer(['COMMANDE' => 'arreter'], 'case "$*" in *"--arreter"*) echo "Mode continu arrêté.";; *"environ"*) echo "verifier-sites 12";; esac');

    expect($r['code'])->toBe(0)
        ->and($r['journal'])->toContain('il ne sera plus repris')
        ->and(strpos($r['appels'], '--arreter'))->toBeLessThan((int) strpos($r['appels'], 'kill -TERM 12'));
});
