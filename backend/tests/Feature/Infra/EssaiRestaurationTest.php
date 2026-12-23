<?php

/**
 * GARDE L8-14 — essai de restauration à blanc en CI.
 *
 * `backup-postgres.sh` est un script de production : une seule option est ajoutée
 * (`SAUVEGARDE_ESSAI_LOCAL=1`), le défaut reste strictement inchangé. On le prouve sur le
 * texte exécutable (commentaires exclus) : le chemin d'envoi hors site n'est atteint que
 * sans la variable.
 */

use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

uses(TestCase::class);

function racineL814(): string
{
    return realpath(base_path('..')) ?: base_path('..');
}

function codeL814(string $relatif): string
{
    $lignes = array_filter(
        preg_split('/\R/', (string) file_get_contents(racineL814() . '/' . $relatif)) ?: [],
        static fn (string $l): bool => ! str_starts_with(trim($l), '#'),
    );

    return implode("\n", $lignes);
}

const L814_SAUVEGARDE = 'infra/scripts/backup-postgres.sh';
const L814_ESSAI = 'infra/scripts/essai-restauration-ci.sh';
const L814_WORKFLOW = '.github/workflows/essai-restauration.yml';

test('L8-14 — l’option n’existe qu’une fois et sort AVANT l’envoi hors site', function () {
    $code = codeL814(L814_SAUVEGARDE);

    expect(substr_count($code, 'SAUVEGARDE_ESSAI_LOCAL'))->toBeGreaterThanOrEqual(2);
    $garde = strpos($code, 'Essai local');
    $sortie = strpos($code, 'exit 0', (int) $garde);
    $envoi = strpos($code, 'sb_scp "$BACKUP_DIR');
    expect($garde)->not->toBeFalse()->and($envoi)->not->toBeFalse();
    expect($garde)->toBeLessThan($envoi);
    expect($sortie)->toBeLessThan($envoi);
});

test('L8-14 — sans la variable, les contrôles et l’envoi d’origine sont conservés', function () {
    $code = codeL814(L814_SAUVEGARDE);

    expect($code)->toContain('if [ -z "$SB_PASSWORD" ]; then')
        ->toContain('sb_scp "$BACKUP_DIR/$BACKUP_FILE" "$SB_USER@$SB_HOST:$SB_PATH/"')
        ->toContain('Rotation distante')
        ->toContain('refus d\'envoyer en clair');
    // Les contrôles d'environnement d'envoi ne sont sautés que SOUS l'option.
    expect($code)->toMatch('/SAUVEGARDE_ESSAI_LOCAL:-\}" != "1" \]; then\s+if \[ -z "\$SB_PASSWORD" \]/');
});

test('L8-14 — l’option ne contourne ni le chiffrement ni les contrôles de droits et d’extensions', function () {
    $code = codeL814(L814_SAUVEGARDE);
    $garde = (int) strpos($code, 'Essai local');

    expect(strpos($code, 'openssl enc -aes-256-cbc'))->toBeLessThan($garde);
    expect(strpos($code, 'NB_GRANTS='))->toBeLessThan($garde);
    expect(strpos($code, 'EXT_MANQUANTES=""'))->toBeLessThan($garde);
    expect(substr($code, $garde, 400))->toContain('DROITS_OK')->toContain('EXTENSIONS_OK');
});

test('L8-14 — le script d’essai ne touche aucun hôte distant ni scp/sftp', function () {
    $code = codeL814(L814_ESSAI);

    expect($code)->not->toMatch('/\b(scp|sftp|sshpass|ssh|rsync)\b/')
        ->and($code)->toContain('SAUVEGARDE_ESSAI_LOCAL=1')
        ->and($code)->toContain('restore-postgres.sh')
        ->and($code)->toContain('audit:verify-chain')
        ->and($code)->toContain('set -euo pipefail');
});

test('L8-14 — le script d’essai compare table par table, lit contacts en rôle applicatif, vérifie les triggers', function () {
    $code = codeL814(L814_ESSAI);

    expect($code)->toContain('comptages')
        ->and($code)->toContain('SELECT count(*) FROM contacts')
        ->and($code)->toContain('axion_app')
        ->and($code)->toContain('business_events')
        ->and($code)->toContain('audit_logs')
        ->and($code)->toContain('pg_trigger');
});

test('L8-14 — le workflow n’a aucun secret, aucun hôte réel, une borne de durée et des droits minimaux', function () {
    $texte = (string) file_get_contents(racineL814() . '/' . L814_WORKFLOW);
    $wf = Yaml::parse($texte);

    expect($texte)->not->toMatch('/secrets\.(?!GITHUB_TOKEN)/')
        ->and($texte)->not->toMatch('/\b(your-storagebox|hetzner|sshpass|scp |sftp )/i')
        ->and(preg_replace('/127\.0\.0\.1/', '', $texte))->not->toMatch('/\b\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3}\b/')
        ->and($wf['permissions'])->toBe(['contents' => 'read']);
    $on = $wf['on'] ?? $wf[true] ?? [];
    expect($on)->toHaveKey('workflow_dispatch')->not->toHaveKey('push');
    foreach ($wf['jobs'] as $job) {
        expect($job['timeout-minutes'])->toBeInt()->toBeLessThanOrEqual(120);
    }
    expect($texte)->toContain('essai-restauration-ci.sh');
});

test('L8-14 — secret d’audit jetable avant migrate, chaîne non vide, partman comparé, option réservée à la CI', function () {
    $wf = (string) file_get_contents(racineL814() . '/' . L814_WORKFLOW);
    expect(strpos($wf, 'openssl rand -hex 32'))->toBeLessThan(strpos($wf, 'php artisan migrate'));
    expect($wf)->toContain('GITHUB_ENV')->toContain('droits-role-applicatif.sql');

    $essai = codeL814(L814_ESSAI);
    expect($essai)->toContain('partman.part_config')->toContain('FROM audit_logs');

    expect(codeL814(L814_SAUVEGARDE))->toContain('[ -z "${CI:-}" ]')->toContain('/opt/axion-crm-pro/.env');
});
