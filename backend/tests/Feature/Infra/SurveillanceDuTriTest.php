<?php

/**
 * La surveillance de 05:00 UTC dit aussi quand le tri automatique des archives hors site est bloqué ou incomplet.
 * `verifier-sauvegarde.sh` est JOUÉ : faux `sshpass` (une archive récente et assez grosse), faux journal, aucun réseau.
 */

use Symfony\Component\Process\Process;
use Tests\TestCase;

uses(TestCase::class);

const SURV_TRI_SSHPASS = <<<'SH'
#!/usr/bin/env bash
cat > /dev/null
echo "-rw-r--r-- 1 0 0 1010053968 Jan 1 03:00 axion_crm_$(date -u +%Y%m%dT%H%M%SZ).sql.gz.enc"
SH;

test('surveillance — un tri bloqué ou incomplet fait échouer le contrôle, un tri fait ou éteint non', function (?string $journal, int $code, string $dit) {
    $d = sys_get_temp_dir() . '/surv-tri-' . bin2hex(random_bytes(6));
    mkdir("{$d}/bin", 0700, true);
    file_put_contents("{$d}/bin/sshpass", SURV_TRI_SSHPASS);
    chmod("{$d}/bin/sshpass", 0700);
    if ($journal !== null) {
        file_put_contents("{$d}/journal.log", $journal . "\n");
    }
    $p = new Process(['bash', base_path('../infra/scripts/verifier-sauvegarde.sh')], null, [
        'PATH' => "{$d}/bin:" . getenv('PATH'), 'RACINE' => $d, 'BACKUP_DIR' => $d, 'JOURNAL_SAUVEGARDE' => "{$d}/journal.log",
        'SB_HOST' => 'depot.invalid', 'SB_USER' => 'essai', 'SB_PASSWORD' => 'essai',
    ]);
    $p->run();
    $sortie = $p->getOutput() . $p->getErrorOutput();

    expect($p->getExitCode())->toBe($code, $sortie);
    $dit === '' ? expect($sortie)->not->toContain('TRI :') : expect($sortie)->toContain("TRI : {$dit}");
})->with([
    'tri fait' => ['[x]   Rotation distante : 95 archive(s) réellement effacée(s), 0 encore présente(s).', 0, ''],
    'tri incomplet' => ['[x]   Rotation distante : 48 archive(s) réellement effacée(s), 10 encore présente(s).', 1, 'incomplet'],
    'bloqué par le plafond' => ['[x]   ⚠️ Plafond de sécurité : 9 effacement(s) prévu(s), 5 au plus : AUCUNE archive effacée.', 1, 'bloqué'],
    'bloqué puis réparé' => ["[x]   ⚠️ Plafond de sécurité : 9\n[y]   Rotation distante : 9 archive(s) réellement effacée(s), 0 encore présente(s).", 0, ''],
    'relecture impossible' => ['[x]   ⚠️ Relecture du dépôt impossible : nombre réellement effacé inconnu.', 1, 'résultat inconnu'],
    'tri éteint' => ['[x]   Rotation distante À BLANC : 95 archive(s) à effacer, aucune effacée, 33 gardée(s).', 0, ''],
    'journal absent' => [null, 0, ''],
]);
