<?php

declare(strict_types=1);

/*
 * L'origine d'une adresse d'entreprise (« site de l'entreprise », « annuaire public ») se note par la règle commune
 * (`PreuveOrigineAdresse` / `TraceLectureAdresse`). Deux listes FERMÉES, lues dans le code (commentaires ignorés). Un nouveau fichier, ou
 * un nouvel usage, rougit : passez par `TraceLectureAdresse` ; n'ajoutez une ligne ici qu'en disant pourquoi ce n'est pas une écriture
 * qui contourne la règle.
 */

/** @return array<string, string> fichier de `app/` => son code, sans commentaires ni blancs */
function oaarSources(): array
{
    $racine = dirname(__DIR__, 3) . '/app';
    $sources = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($racine, FilesystemIterator::SKIP_DOTS)) as $f) {
        if ($f->getExtension() !== 'php') {
            continue;
        }
        $code = '';
        foreach (PhpToken::tokenize((string) file_get_contents($f->getPathname())) as $t) {
            $code .= $t->is([T_COMMENT, T_DOC_COMMENT, T_WHITESPACE]) ? '' : $t->text;
        }
        $sources[substr($f->getPathname(), strlen($racine) + 1)] = $code;
    }
    ksort($sources);

    return $sources;
}

it('les origines que le message sait dire ne sont nommées qu’aux endroits connus, autant de fois que prévu', function () {
    $motif = '/EmailSiteVerifie::ORIGINE\b|ORIGINE_SITE_VERIFIE\b|[\'"]site-verifie[\'"]|ORIGINE_ANNUAIRE\b|EnrichissementAnnuaire::ORIGINE\b|[\'"]annuaire-service-public[\'"]/';
    $vus = array_filter(array_map(static fn (string $code): int => (int) preg_match_all($motif, $code), oaarSources()));

    expect($vus)->toBe([]);
});

it('les fichiers qui touchent à la fois l’adresse générale et les origines sont tous connus', function () {
    $vus = array_keys(array_filter(oaarSources(), static fn (string $code): bool => str_contains($code, 'email_generic') && str_contains($code, 'field_origins')));

    expect($vus)->toBe([]);
});
